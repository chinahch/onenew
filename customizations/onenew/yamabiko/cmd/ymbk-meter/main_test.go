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

func socksConnectLoopback(t *testing.T, proxyAddr, user, pass string, targetAddr string) net.Conn {
	t.Helper()
	// ymbk-meter blocks loopback destinations intentionally, so this helper dials
	// the test server via a direct local upstream SOCKS5 isn't needed if we inject
	// via handleConn or a tiny test upstream. See below.
	c, err := net.DialTimeout("tcp", proxyAddr, 2*time.Second)
	if err != nil {
		t.Fatalf("dial proxy: %v", err)
	}
	_ = c.SetDeadline(time.Now().Add(2 * time.Second))
	if _, err := c.Write([]byte{0x05, 0x01, 0x02}); err != nil {
		t.Fatalf("greeting write: %v", err)
	}
	rep := make([]byte, 2)
	if _, err := io.ReadFull(c, rep); err != nil || rep[1] != 0x02 {
		t.Fatalf("greeting reply: %v %v", rep, err)
	}
	auth := append([]byte{0x01, byte(len(user))}, []byte(user)...)
	auth = append(auth, byte(len(pass)))
	auth = append(auth, []byte(pass)...)
	if _, err := c.Write(auth); err != nil {
		t.Fatalf("auth write: %v", err)
	}
	authRep := make([]byte, 2)
	if _, err := io.ReadFull(c, authRep); err != nil || authRep[1] != 0x00 {
		t.Fatalf("auth reply: %v %v", authRep, err)
	}
	host, portStr, _ := net.SplitHostPort(targetAddr)
	var port int
	fmt.Sscanf(portStr, "%d", &port)
	req := []byte{0x05, 0x01, 0x00, 0x03, byte(len(host))}
	req = append(req, []byte(host)...)
	req = append(req, byte(port>>8), byte(port&0xff))
	if _, err := c.Write(req); err != nil {
		t.Fatalf("connect write: %v", err)
	}
	head := make([]byte, 10)
	if _, err := io.ReadFull(c, head); err != nil || head[1] != 0x00 {
		t.Fatalf("connect reply: %v %v", head, err)
	}
	_ = c.SetDeadline(time.Time{})
	return c
}

func startTestUpstreamSocks(t *testing.T, targetAddr string) string {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("upstream listen: %v", err)
	}
	t.Cleanup(func() { _ = ln.Close() })
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go func(cc net.Conn) {
				defer cc.Close()
				buf := make([]byte, 3)
				_, _ = io.ReadFull(cc, buf)
				_, _ = cc.Write([]byte{0x05, 0x00})
				head := make([]byte, 4)
				if _, err := io.ReadFull(cc, head); err != nil {
					return
				}
				switch head[3] {
				case 0x01:
					_, _ = io.ReadFull(cc, make([]byte, 6))
				case 0x03:
					l := make([]byte, 1)
					_, _ = io.ReadFull(cc, l)
					_, _ = io.ReadFull(cc, make([]byte, int(l[0])+2))
				case 0x04:
					_, _ = io.ReadFull(cc, make([]byte, 18))
				}
				rc, err := net.DialTimeout("tcp", targetAddr, 2*time.Second)
				if err != nil {
					return
				}
				defer rc.Close()
				_, _ = cc.Write([]byte{0x05, 0x00, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
				done := make(chan struct{}, 2)
				go func() {
					_, _ = io.Copy(rc, cc)
					if tc, ok := rc.(*net.TCPConn); ok {
						_ = tc.CloseWrite()
					}
					done <- struct{}{}
				}()
				go func() {
					_, _ = io.Copy(cc, rc)
					if tc, ok := cc.(*net.TCPConn); ok {
						_ = tc.CloseWrite()
					}
					done <- struct{}{}
				}()
				<-done
				<-done
			}(c)
		}
	}()
	return ln.Addr().String()
}

func TestHalfCloseTimeoutAndActiveProgress(t *testing.T) {
	// Target 1: stalls after client half-closes (never replies or closes).
	stallLn, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("stall listen: %v", err)
	}
	defer stallLn.Close()
	stallClosed := make(chan struct{}, 1)
	go func() {
		c, err := stallLn.Accept()
		if err != nil {
			return
		}
		defer c.Close()
		_, _ = io.Copy(io.Discard, c)
		// Hold open without writing back so meter must reap it via half-close timeout.
		time.Sleep(3 * time.Second)
		stallClosed <- struct{}{}
	}()

	upstreamAddr := startTestUpstreamSocks(t, stallLn.Addr().String())
	dir := t.TempDir()
	uFile := filepath.Join(dir, "u.json")
	writeJSON(t, uFile, UsersFile{Users: []UserEntry{{UserID: 7, Username: "u7", Password: "p7"}}})

	mAddr := freeAddr(t)
	m := newMeter(mAddr, meterSettings{
		usersFile:        uFile,
		upstreamAddr:     upstreamAddr,
		halfCloseTimeout: 160 * time.Millisecond,
	})
	if err := m.loadUsers(); err != nil {
		t.Fatalf("loadUsers: %v", err)
	}
	ln, err := net.Listen("tcp", mAddr)
	if err != nil {
		t.Fatalf("meter listen: %v", err)
	}
	defer ln.Close()
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go m.handleConn(c)
		}
	}()

	// Case 1: stalled half-close should be closed quickly (< 1s).
	client := socksConnectLoopback(t, mAddr, "u7", "p7", "example.com:80")
	defer client.Close()
	_, _ = client.Write([]byte("hello"))
	_ = client.(*net.TCPConn).CloseWrite()
	start := time.Now()
	_ = client.SetReadDeadline(time.Now().Add(1500 * time.Millisecond))
	buf := make([]byte, 16)
	_, rerr := client.Read(buf)
	elapsed := time.Since(start)
	if rerr == nil || elapsed > 1200*time.Millisecond {
		t.Fatalf("expected stalled half-close reap within 1.2s, got err=%v elapsed=%v", rerr, elapsed)
	}

	// Case 2: active reverse streaming after client half-close must NOT be cut off prematurely.
	streamLn, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("stream listen: %v", err)
	}
	defer streamLn.Close()
	go func() {
		c, err := streamLn.Accept()
		if err != nil {
			return
		}
		defer c.Close()
		_, _ = io.Copy(io.Discard, c) // wait for client EOF
		for i := 0; i < 6; i++ {
			time.Sleep(60 * time.Millisecond)
			if _, err := c.Write([]byte("x")); err != nil {
				return
			}
		}
	}()
	upstream2 := startTestUpstreamSocks(t, streamLn.Addr().String())
	m.updateSettings(meterSettings{
		usersFile:        uFile,
		upstreamAddr:     upstream2,
		halfCloseTimeout: 160 * time.Millisecond,
	})
	client2 := socksConnectLoopback(t, mAddr, "u7", "p7", "example.com:80")
	defer client2.Close()
	_ = client2.(*net.TCPConn).CloseWrite()
	_ = client2.SetReadDeadline(time.Now().Add(2 * time.Second))
	got, err := io.ReadAll(client2)
	if err != nil || string(got) != "xxxxxx" {
		t.Fatalf("active half-close response truncated: got=%q err=%v", string(got), err)
	}
}

func TestLoadUsersKicksRevokedAndRotatedUsers(t *testing.T) {
	echoLn, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("echo listen: %v", err)
	}
	defer echoLn.Close()
	go func() {
		for {
			c, err := echoLn.Accept()
			if err != nil {
				return
			}
			go func(cc net.Conn) {
				defer cc.Close()
				_, _ = io.Copy(cc, cc)
			}(c)
		}
	}()

	upstreamAddr := startTestUpstreamSocks(t, echoLn.Addr().String())
	dir := t.TempDir()
	uFile := filepath.Join(dir, "u.json")
	writeJSON(t, uFile, UsersFile{Users: []UserEntry{
		{UserID: 10, Username: "u10", Password: "p10"},
		{UserID: 20, Username: "u20", Password: "p20"},
		{UserID: 30, Username: "u30", Password: "p30"},
	}})

	mAddr := freeAddr(t)
	m := newMeter(mAddr, meterSettings{
		usersFile:        uFile,
		upstreamAddr:     upstreamAddr,
		halfCloseTimeout: 5 * time.Second,
	})
	if err := m.loadUsers(); err != nil {
		t.Fatalf("loadUsers: %v", err)
	}
	ln, err := net.Listen("tcp", mAddr)
	if err != nil {
		t.Fatalf("meter listen: %v", err)
	}
	defer ln.Close()
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go m.handleConn(c)
		}
	}()

	c10 := socksConnectLoopback(t, mAddr, "u10", "p10", "example.com:80")
	defer c10.Close()
	c20 := socksConnectLoopback(t, mAddr, "u20", "p20", "example.com:80")
	defer c20.Close()
	c30 := socksConnectLoopback(t, mAddr, "u30", "p30", "example.com:80")
	defer c30.Close()

	// Remove u10, rotate u20 password, keep u30 untouched.
	writeJSON(t, uFile, UsersFile{Users: []UserEntry{
		{UserID: 20, Username: "u20", Password: "p20-new"},
		{UserID: 30, Username: "u30", Password: "p30"},
	}})
	if err := m.loadUsers(); err != nil {
		t.Fatalf("reload loadUsers: %v", err)
	}

	_ = c10.SetReadDeadline(time.Now().Add(500 * time.Millisecond))
	if _, err := c10.Read(make([]byte, 8)); err == nil {
		t.Fatalf("expected removed user u10 connection to be closed")
	}
	_ = c20.SetReadDeadline(time.Now().Add(500 * time.Millisecond))
	if _, err := c20.Read(make([]byte, 8)); err == nil {
		t.Fatalf("expected rotated user u20 connection to be closed")
	}
	_ = c30.SetDeadline(time.Now().Add(1 * time.Second))
	if _, err := c30.Write([]byte("ping")); err != nil {
		t.Fatalf("u30 write failed: %v", err)
	}
	buf := make([]byte, 4)
	if _, err := io.ReadFull(c30, buf); err != nil || string(buf) != "ping" {
		t.Fatalf("expected unaffected user u30 to stay connected: got=%q err=%v", string(buf), err)
	}
}

func TestIsBlockedDestIPAndHost(t *testing.T) {
	blockedIPs := []string{
		"127.0.0.1",
		"::1",
		"::ffff:127.0.0.1",
		"10.9.0.1",
		"10.0.0.5",
		"172.16.0.1",
		"172.17.0.1",
		"192.168.1.1",
		"169.254.169.254",
		"100.100.100.200",
		"fc00::1",
		"fd00:ec2::254",
		"fe80::1",
		"0.0.0.0",
		"224.0.0.1",
		"198.18.0.1",
		"240.0.0.1",
	}
	for _, s := range blockedIPs {
		ip := net.ParseIP(s)
		if !isBlockedDestIP(ip) {
			t.Errorf("expected %s to be blocked", s)
		}
		if !isBlockedDestHost(s) {
			t.Errorf("expected host %s to be blocked", s)
		}
	}
	if !isBlockedDestHost("localhost") || !isBlockedDestHost("foo.localhost.") || !isBlockedDestHost("ip6-localhost") {
		t.Errorf("expected localhost variants to be blocked")
	}
	for _, s := range []string{"1.1.1.1", "8.8.8.8", "2606:4700:4700::1111"} {
		ip := net.ParseIP(s)
		if isBlockedDestIP(ip) {
			t.Errorf("expected public IP %s to be allowed", s)
		}
	}
	if isBlockedDestHost("example.com") {
		t.Errorf("expected example.com to be allowed by literal host check")
	}
}

func TestMeterBlocksSSRFTargets(t *testing.T) {
	// Start a dummy local TCP server that must never be reached.
	victim, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatalf("victim listen: %v", err)
	}
	defer victim.Close()
	_, victimPortStr, _ := net.SplitHostPort(victim.Addr().String())
	var victimPort uint16
	fmt.Sscanf(victimPortStr, "%d", &victimPort)

	dir := t.TempDir()
	uFile := filepath.Join(dir, "u.json")
	writeJSON(t, uFile, UsersFile{Users: []UserEntry{{UserID: 1, Username: "u1", Password: "p1"}}})

	mAddr := freeAddr(t)
	m := newMeter(mAddr, meterSettings{usersFile: uFile, halfCloseTimeout: 5 * time.Second})
	if err := m.loadUsers(); err != nil {
		t.Fatalf("loadUsers: %v", err)
	}
	ln, err := net.Listen("tcp", mAddr)
	if err != nil {
		t.Fatalf("meter listen: %v", err)
	}
	defer ln.Close()
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			go m.handleConn(c)
		}
	}()

	tryConnect := func(ip net.IP, port uint16) byte {
		t.Helper()
		c, err := net.DialTimeout("tcp", mAddr, 2*time.Second)
		if err != nil {
			t.Fatalf("dial meter: %v", err)
		}
		defer c.Close()
		_ = c.SetDeadline(time.Now().Add(2 * time.Second))
		_, _ = c.Write([]byte{0x05, 0x01, 0x02})
		io.ReadFull(c, make([]byte, 2))
		auth := []byte{0x01, 2, 'u', '1', 2, 'p', '1'}
		_, _ = c.Write(auth)
		io.ReadFull(c, make([]byte, 2))
		ip4 := ip.To4()
		req := []byte{0x05, 0x01, 0x00, 0x01, ip4[0], ip4[1], ip4[2], ip4[3], byte(port >> 8), byte(port)}
		_, _ = c.Write(req)
		rep := make([]byte, 10)
		if _, err := io.ReadFull(c, rep); err != nil {
			t.Fatalf("read socks reply: %v", err)
		}
		return rep[1]
	}

	if code := tryConnect(net.ParseIP("127.0.0.1"), victimPort); code != 0x02 {
		t.Fatalf("expected SOCKS reply 0x02 for 127.0.0.1, got 0x%02x", code)
	}
	if code := tryConnect(net.ParseIP("169.254.169.254"), 80); code != 0x02 {
		t.Fatalf("expected SOCKS reply 0x02 for 169.254.169.254, got 0x%02x", code)
	}
	if code := tryConnect(net.ParseIP("100.100.100.200"), 80); code != 0x02 {
		t.Fatalf("expected SOCKS reply 0x02 for 100.100.100.200, got 0x%02x", code)
	}
}
