package main

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func freeAddr(t *testing.T) string {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("freeAddr: %v", err)
	}
	addr := ln.Addr().String()
	_ = ln.Close()
	return addr
}

func writeJSON(t *testing.T, path string, v any) {
	t.Helper()
	raw, err := json.Marshal(v)
	if err != nil {
		t.Fatalf("marshal: %v", err)
	}
	tmp := path + ".tmp"
	if err := os.WriteFile(tmp, raw, 0600); err != nil {
		t.Fatalf("write %s: %v", tmp, err)
	}
	if err := os.Rename(tmp, path); err != nil {
		t.Fatalf("rename %s: %v", path, err)
	}
}

func socksAuthCheck(proxyAddr, user, pass string) (bool, error) {
	c, err := net.DialTimeout("tcp", proxyAddr, 2*time.Second)
	if err != nil {
		return false, err
	}
	defer c.Close()
	_ = c.SetDeadline(time.Now().Add(2 * time.Second))
	if _, err := c.Write([]byte{0x05, 0x01, 0x02}); err != nil {
		return false, err
	}
	rep := make([]byte, 2)
	if _, err := io.ReadFull(c, rep); err != nil || rep[0] != 0x05 || rep[1] != 0x02 {
		return false, fmt.Errorf("unexpected method reply: %v %v", rep, err)
	}
	auth := append([]byte{0x01, byte(len(user))}, []byte(user)...)
	auth = append(auth, byte(len(pass)))
	auth = append(auth, []byte(pass)...)
	if _, err := c.Write(auth); err != nil {
		return false, err
	}
	authRep := make([]byte, 2)
	if _, err := io.ReadFull(c, authRep); err != nil {
		return false, err
	}
	return authRep[0] == 0x01 && authRep[1] == 0x00, nil
}

func TestManagerMultiNodeHotReload(t *testing.T) {
	dir := t.TempDir()
	u1 := filepath.Join(dir, "u1.json")
	u2 := filepath.Join(dir, "u2.json")
	u3 := filepath.Join(dir, "u3.json")
	cfgPath := filepath.Join(dir, "config.json")

	writeJSON(t, u1, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1"}}})
	writeJSON(t, u2, UsersFile{Users: []UserEntry{{UserID: 2, Username: "u2", Password: "p2"}}})
	writeJSON(t, u3, UsersFile{Users: []UserEntry{{UserID: 3, Username: "u3", Password: "p3"}}})

	a1 := freeAddr(t)
	a2 := freeAddr(t)
	a3 := freeAddr(t)

	writeJSON(t, cfgPath, ConfigFile{Nodes: []NodeConfig{
		{ID: 1, Listen: a1, Users: u1},
		{ID: 2, Listen: a2, Users: u2},
	}})

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	mg := newManager(ctx, cfgPath)
	defer mg.stopAll()

	if err := mg.reconcile(); err != nil {
		t.Fatalf("initial reconcile: %v", err)
	}

	// Verify node 1 and node 2 have isolated user tables.
	if ok, err := socksAuthCheck(a1, "u1", "p1"); err != nil || !ok {
		t.Fatalf("node1 valid auth failed: ok=%v err=%v", ok, err)
	}
	if ok, err := socksAuthCheck(a1, "u2", "p2"); err != nil || ok {
		t.Fatalf("node1 should reject u2: ok=%v err=%v", ok, err)
	}
	if ok, err := socksAuthCheck(a2, "u2", "p2"); err != nil || !ok {
		t.Fatalf("node2 valid auth failed: ok=%v err=%v", ok, err)
	}

	// Keep a TCP connection open on node 1 across hot-reload to verify zero disruption.
	pinned, err := net.DialTimeout("tcp", a1, 2*time.Second)
	if err != nil {
		t.Fatalf("dial node1: %v", err)
	}
	defer pinned.Close()

	// Hot-add node 3, hot-remove node 2, and hot-swap node 1 users file in-place.
	writeJSON(t, u1, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1-new"}}})
	u1Alt := filepath.Join(dir, "u1-alt.json")
	writeJSON(t, u1Alt, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1-new"}}})
	writeJSON(t, cfgPath, ConfigFile{Nodes: []NodeConfig{
		{ID: 1, Listen: a1, Users: u1Alt, IPPrefer: "v4"},
		{ID: 3, Listen: a3, Users: u3},
	}})

	if err := mg.reconcile(); err != nil {
		t.Fatalf("reload reconcile: %v", err)
	}

	// Pinned connection on node 1 should still be accepted/readable (listener was never closed).
	_ = pinned.SetDeadline(time.Now().Add(2 * time.Second))
	if _, err := pinned.Write([]byte{0x05, 0x01, 0x02}); err != nil {
		t.Fatalf("pinned write failed: %v", err)
	}
	rep := make([]byte, 2)
	if _, err := io.ReadFull(pinned, rep); err != nil || rep[1] != 0x02 {
		t.Fatalf("pinned node1 connection disrupted: rep=%v err=%v", rep, err)
	}

	if ok, err := socksAuthCheck(a1, "u1", "p1-new"); err != nil || !ok {
		t.Fatalf("node1 in-place users reload failed: ok=%v err=%v", ok, err)
	}
	if ok, err := socksAuthCheck(a3, "u3", "p3"); err != nil || !ok {
		t.Fatalf("node3 hot-add failed: ok=%v err=%v", ok, err)
	}
	if _, err := socksAuthCheck(a2, "u2", "p2"); err == nil {
		t.Fatalf("node2 should be closed after removal")
	}

	// Invalid JSON reload must keep existing listeners alive.
	if err := os.WriteFile(cfgPath, []byte("{bad-json"), 0600); err != nil {
		t.Fatalf("write bad json: %v", err)
	}
	if err := mg.reconcile(); err == nil {
		t.Fatalf("expected error on bad json")
	}
	if ok, err := socksAuthCheck(a3, "u3", "p3"); err != nil || !ok {
		t.Fatalf("node3 should stay alive after bad json: ok=%v err=%v", ok, err)
	}
}

func TestManagerBindFailureDoesNotStopOthers(t *testing.T) {
	dir := t.TempDir()
	u1 := filepath.Join(dir, "u1.json")
	writeJSON(t, u1, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1"}}})

	goodAddr := freeAddr(t)
	cfgPath := filepath.Join(dir, "config.json")
	writeJSON(t, cfgPath, ConfigFile{Nodes: []NodeConfig{
		{ID: 1, Listen: goodAddr, Users: u1},
		{ID: 2, Listen: "198.51.100.1:18999", Users: u1}, // unassignable TEST-NET-2 IP
	}})

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	mg := newManager(ctx, cfgPath)
	defer mg.stopAll()

	if err := mg.reconcile(); err != nil {
		t.Fatalf("reconcile: %v", err)
	}
	if ok, err := socksAuthCheck(goodAddr, "u1", "p1"); err != nil || !ok {
		t.Fatalf("good node should run despite sibling bind failure: ok=%v err=%v", ok, err)
	}
}

func TestManagerRejectsMalformedConfigsWithoutDroppingListeners(t *testing.T) {
	dir := t.TempDir()
	u1 := filepath.Join(dir, "u1.json")
	u2 := filepath.Join(dir, "u2.json")
	writeJSON(t, u1, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1"}}})
	writeJSON(t, u2, UsersFile{Users: []UserEntry{{UserID: 2, Username: "u2", Password: "p2"}}})

	a1 := freeAddr(t)
	a2 := freeAddr(t)
	cfgPath := filepath.Join(dir, "config.json")
	writeJSON(t, cfgPath, ConfigFile{Nodes: []NodeConfig{
		{ID: 1, Listen: a1, Users: u1},
		{ID: 2, Listen: a2, Users: u2},
	}})

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	mg := newManager(ctx, cfgPath)
	defer mg.stopAll()

	if err := mg.reconcile(); err != nil {
		t.Fatalf("initial reconcile: %v", err)
	}

	malformed := []string{
		`{bad-json`,
		`{}`,
		`{"nodes":null}`,
		`{"nodes":[{"id":1},{"id":2}]}`,
		fmt.Sprintf(`{"nodes":[{"id":1,"listen":%q,"users":%q},{"id":2,"listen":%q,"users":%q}]}`, a1, u1, a1, u2),
	}
	for _, body := range malformed {
		if err := os.WriteFile(cfgPath, []byte(body), 0600); err != nil {
			t.Fatalf("write malformed: %v", err)
		}
		if err := mg.reconcile(); err == nil {
			t.Fatalf("expected error for malformed config: %s", body)
		}
		if ok, err := socksAuthCheck(a1, "u1", "p1"); err != nil || !ok {
			t.Fatalf("listener 1 dropped after malformed %s: ok=%v err=%v", body, ok, err)
		}
		if ok, err := socksAuthCheck(a2, "u2", "p2"); err != nil || !ok {
			t.Fatalf("listener 2 dropped after malformed %s: ok=%v err=%v", body, ok, err)
		}
	}

	// Explicit empty array IS valid and stops all listeners.
	if err := os.WriteFile(cfgPath, []byte(`{"nodes":[]}`), 0600); err != nil {
		t.Fatalf("write empty nodes: %v", err)
	}
	if err := mg.reconcile(); err != nil {
		t.Fatalf("explicit empty nodes should succeed: %v", err)
	}
	if _, err := socksAuthCheck(a1, "u1", "p1"); err == nil {
		t.Fatalf("listener 1 should close on explicit empty nodes")
	}
	if _, err := socksAuthCheck(a2, "u2", "p2"); err == nil {
		t.Fatalf("listener 2 should close on explicit empty nodes")
	}
}
