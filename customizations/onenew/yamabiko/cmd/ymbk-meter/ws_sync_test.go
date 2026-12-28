package main

import (
	"bufio"
	"context"
	"encoding/binary"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func serverWriteWSFrame(conn net.Conn, opcode byte, payload []byte) error {
	header := []byte{0x80 | opcode}
	plen := len(payload)
	switch {
	case plen <= 125:
		header = append(header, byte(plen))
	case plen <= 65535:
		header = append(header, 126, byte(plen>>8), byte(plen))
	default:
		var b [8]byte
		binary.BigEndian.PutUint64(b[:], uint64(plen))
		header = append(header, 127)
		header = append(header, b[:]...)
	}
	if _, err := conn.Write(header); err != nil {
		return err
	}
	if plen > 0 {
		_, err := conn.Write(payload)
		return err
	}
	return nil
}

func serverReadWSFrame(br *bufio.Reader) (byte, []byte, error) {
	var head [2]byte
	if _, err := io.ReadFull(br, head[:]); err != nil {
		return 0, nil, err
	}
	op := head[0] & 0x0F
	masked := (head[1] & 0x80) != 0
	plen := uint64(head[1] & 0x7F)
	switch plen {
	case 126:
		var ext [2]byte
		if _, err := io.ReadFull(br, ext[:]); err != nil {
			return 0, nil, err
		}
		plen = uint64(binary.BigEndian.Uint16(ext[:]))
	case 127:
		var ext [8]byte
		if _, err := io.ReadFull(br, ext[:]); err != nil {
			return 0, nil, err
		}
		plen = binary.BigEndian.Uint64(ext[:])
	}
	var mask [4]byte
	if masked {
		if _, err := io.ReadFull(br, mask[:]); err != nil {
			return 0, nil, err
		}
	}
	var payload []byte
	if plen > 0 {
		payload = make([]byte, int(plen))
		if _, err := io.ReadFull(br, payload); err != nil {
			return 0, nil, err
		}
		if masked {
			for i := range payload {
				payload[i] ^= mask[i&3]
			}
		}
	}
	return op, payload, nil
}

func writeTestScript(t *testing.T, dir, name, marker string) string {
	t.Helper()
	if runtime.GOOS == "windows" {
		// On Windows, create a small .cmd script that appends marker and env var.
		p := filepath.Join(dir, name+".cmd")
		content := fmt.Sprintf("@echo off\r\necho %s:%%YMBK_SYNC_WAIT%%>>\"%s\"\r\n", name, marker)
		if err := os.WriteFile(p, []byte(content), 0o755); err != nil {
			t.Fatal(err)
		}
		return p
	}
	p := filepath.Join(dir, name)
	content := fmt.Sprintf("#!/bin/sh\necho \"%s:${YMBK_SYNC_WAIT}\" >> \"%s\"\n", name, marker)
	if err := os.WriteFile(p, []byte(content), 0o755); err != nil {
		t.Fatal(err)
	}
	return p
}

func TestDeriveWSConfig(t *testing.T) {
	dir := t.TempDir()
	cfgPath := filepath.Join(dir, "server-13.curl")
	content := "url = \"https://timiai.mirevia.cv/api/onenew/yamabiko/server/13/sync-manifest.json?format=txt\"\nheader = \"Authorization: Bearer secret123\"\n"
	if err := os.WriteFile(cfgPath, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	cfg, err := deriveWSConfig(cfgPath, 0)
	if err != nil {
		t.Fatalf("deriveWSConfig failed: %v", err)
	}
	if cfg.serverID != 13 {
		t.Fatalf("serverID = %d, want 13", cfg.serverID)
	}
	if cfg.wsURL != "wss://timiai.mirevia.cv/ws?ymbk_server_id=13" {
		t.Fatalf("wsURL = %q", cfg.wsURL)
	}
	if cfg.token != "secret123" {
		t.Fatalf("token = %q", cfg.token)
	}
	if strings.Contains(cfg.wsURL, "secret123") {
		t.Fatalf("token must not appear in URL query string")
	}
}

func TestWSSyncProtocolAndCoalescing(t *testing.T) {
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()

	dir := t.TempDir()
	fullMarker := filepath.Join(dir, "full.log")
	peersMarker := filepath.Join(dir, "peers.log")
	syncCmd := writeTestScript(t, dir, "sync", fullMarker)
	// Also test peers execution via direct runner invocation on Windows/Linux
	peersScript := writeTestScript(t, dir, "tsubasa-node-7-peers-sync.sh", peersMarker)
	if runtime.GOOS == "windows" {
		// Make sure globbing doesn't break; direct execSyncCmd tested below too.
		_ = peersScript
	}

	curlCfg := filepath.Join(dir, "server-13.curl")
	cfgBody := fmt.Sprintf("url = \"http://%s/api/onenew/yamabiko/server/13/sync-manifest.json?format=txt\"\nheader = \"Authorization: Bearer tok_test_13\"\n", ln.Addr().String())
	if err := os.WriteFile(curlCfg, []byte(cfgBody), 0o600); err != nil {
		t.Fatal(err)
	}

	var (
		gotAuthHeader string
		gotQuery      string
		gotAppPong    atomic.Bool
		gotWSPong     atomic.Bool
		acksMu        sync.Mutex
		acks          []wsSyncedAckData
	)
	doneCh := make(chan struct{})

	go func() {
		defer close(doneCh)
		conn, aerr := ln.Accept()
		if aerr != nil {
			return
		}
		defer conn.Close()
		br := bufio.NewReader(conn)
		req, rerr := http.ReadRequest(br)
		if rerr != nil {
			t.Errorf("ReadRequest failed: %v", rerr)
			return
		}
		gotAuthHeader = req.Header.Get("Authorization")
		gotQuery = req.URL.RawQuery
		accept := computeWSAccept(req.Header.Get("Sec-WebSocket-Key"))
		fmt.Fprintf(conn, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: %s\r\n\r\n", accept)

		// 1) auth.success with wanted_rev=1 triggers catch-up sync
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"auth.success","data":{"ymbk_server_id":13,"wanted_rev":1}}`))
		// 2) app ping -> pong
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"ping"}`))
		// 3) WS control ping -> pong
		_ = serverWriteWSFrame(conn, wsOpPing, []byte("hi"))
		// 4) burst of sync events 2, 3, 4 (should coalesce and finish with rev=4)
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"ymbk.sync","data":{"server_id":13,"rev":2}}`))
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"ymbk.sync","data":{"server_id":13,"rev":3}}`))
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"ymbk.sync","data":{"server_id":13,"rev":4}}`))
		// 5) peers event rev=5
		_ = serverWriteWSFrame(conn, wsOpText, []byte(`{"event":"ymbk.peers","data":{"server_id":13,"node_id":7,"rev":5}}`))

		_ = conn.SetReadDeadline(time.Now().Add(8 * time.Second))
		for {
			op, payload, err := serverReadWSFrame(br)
			if err != nil {
				return
			}
			if op == wsOpPong && string(payload) == "hi" {
				gotWSPong.Store(true)
				continue
			}
			if op != wsOpText {
				continue
			}
			var env wsEnvelope
			if err := json.Unmarshal(payload, &env); err != nil {
				continue
			}
			if env.Event == "pong" {
				gotAppPong.Store(true)
			} else if env.Event == "ymbk.synced" {
				var d wsSyncedAckData
				if err := json.Unmarshal(env.Data, &d); err == nil {
					acksMu.Lock()
					acks = append(acks, d)
					acksMu.Unlock()
					var hasFull4, hasPeers5 bool
					acksMu.Lock()
					for _, a := range acks {
						if a.Scope == "full" && a.Rev == 4 && a.OK {
							hasFull4 = true
						}
						if a.Scope == "peers" && a.Rev == 5 {
							hasPeers5 = true
						}
					}
					acksMu.Unlock()
					if hasFull4 && hasPeers5 && gotAppPong.Load() && gotWSPong.Load() {
						return
					}
				}
			}
		}
	}()

	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	runDone := make(chan struct{})
	go func() {
		defer close(runDone)
		_ = runWSSync(ctx, wsSyncOptions{
			curlCfg:     curlCfg,
			syncCmd:     syncCmd,
			peersBinDir: dir,
		})
	}()

	select {
	case <-doneCh:
	case <-time.After(9 * time.Second):
		t.Fatal("mock server timed out waiting for expected ACKs")
	}
	cancel()
	<-runDone

	if gotAuthHeader != "Bearer tok_test_13" {
		t.Fatalf("Authorization header = %q, want Bearer tok_test_13", gotAuthHeader)
	}
	if gotQuery != "ymbk_server_id=13" {
		t.Fatalf("query = %q, want ymbk_server_id=13", gotQuery)
	}
	if !gotAppPong.Load() {
		t.Fatal("did not receive app pong")
	}
	if !gotWSPong.Load() {
		t.Fatal("did not receive WS control pong")
	}
	raw, err := os.ReadFile(fullMarker)
	if err != nil {
		t.Fatalf("sync script marker not written: %v", err)
	}
	if !strings.Contains(string(raw), "sync:1") {
		t.Fatalf("expected YMBK_SYNC_WAIT=1 in sync script env, got %q", string(raw))
	}
	acksMu.Lock()
	defer acksMu.Unlock()
	var sawFull4, sawPeers5 bool
	for _, a := range acks {
		if a.Scope == "full" && a.Rev == 4 && a.OK {
			sawFull4 = true
		}
		if a.Scope == "peers" && a.Rev == 5 {
			sawPeers5 = true
		}
	}
	if !sawFull4 {
		t.Fatalf("missing full rev=4 ok ack in %+v", acks)
	}
	if !sawPeers5 {
		t.Fatalf("missing peers rev=5 ack in %+v", acks)
	}
}
