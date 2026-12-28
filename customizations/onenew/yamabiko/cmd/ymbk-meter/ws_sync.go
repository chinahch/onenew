package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha1"
	"crypto/tls"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"math/big"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	wsGUID           = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"
	wsMaxMessageSize = 1 << 20 // 1 MiB
	wsReadTimeout    = 120 * time.Second
	wsWriteTimeout   = 15 * time.Second
	wsPingInterval   = 45 * time.Second
	wsDialTimeout    = 15 * time.Second
)

var (
	wsServerIDPathRe = regexp.MustCompile(`/server/(\d+)/`)
	wsOpClose        = byte(0x8)
	wsOpPing         = byte(0x9)
	wsOpPong         = byte(0xA)
	wsOpText         = byte(0x1)
	wsOpCont         = byte(0x0)
)

type wsAuthConfig struct {
	serverID int64
	wsURL    string
	token    string
	rawHost  string
}

type wsEnvelope struct {
	Event string          `json:"event"`
	Data  json.RawMessage `json:"data,omitempty"`
}

type wsAuthSuccessData struct {
	YmbkServerID int64 `json:"ymbk_server_id"`
	WantedRev    int64 `json:"wanted_rev"`
}

type wsSyncEventData struct {
	ServerID int64  `json:"server_id"`
	NodeID   int64  `json:"node_id"`
	Reason   string `json:"reason"`
	Rev      int64  `json:"rev"`
}

type wsSyncedAck struct {
	Event string          `json:"event"`
	Data  wsSyncedAckData `json:"data"`
}

type wsSyncedAckData struct {
	Rev   int64  `json:"rev"`
	OK    bool   `json:"ok"`
	MS    int64  `json:"ms"`
	Scope string `json:"scope"`
}

func deriveWSConfig(curlCfg string, serverIDOverride int64) (wsAuthConfig, error) {
	manifestURL, headers, err := parseCurlConfig(curlCfg)
	if err != nil {
		return wsAuthConfig{}, err
	}
	u, err := url.Parse(manifestURL)
	if err != nil {
		return wsAuthConfig{}, fmt.Errorf("invalid manifest url %q: %w", manifestURL, err)
	}
	var scheme string
	switch strings.ToLower(u.Scheme) {
	case "https", "wss":
		scheme = "wss"
	case "http", "ws":
		scheme = "ws"
	default:
		return wsAuthConfig{}, fmt.Errorf("unsupported url scheme %q", u.Scheme)
	}

	sid := serverIDOverride
	if sid <= 0 {
		m := wsServerIDPathRe.FindStringSubmatch(u.Path)
		if m == nil {
			return wsAuthConfig{}, fmt.Errorf("cannot parse server id from url path %q (pass -server-id)", u.Path)
		}
		sid, err = strconv.ParseInt(m[1], 10, 64)
		if err != nil || sid <= 0 {
			return wsAuthConfig{}, fmt.Errorf("invalid server id in url path %q", u.Path)
		}
	}

	var token string
	for k, v := range headers {
		if strings.EqualFold(k, "Authorization") {
			fields := strings.Fields(v)
			if len(fields) == 2 && strings.EqualFold(fields[0], "Bearer") {
				token = strings.TrimSpace(fields[1])
				break
			}
		}
	}
	if token == "" {
		token = strings.TrimSpace(u.Query().Get("token"))
	}
	if token == "" {
		return wsAuthConfig{}, errors.New("no bearer token found in curl config")
	}

	q := url.Values{}
	q.Set("ymbk_server_id", strconv.FormatInt(sid, 10))
	wsURL := url.URL{
		Scheme:   scheme,
		Host:     u.Host,
		Path:     "/ws",
		RawQuery: q.Encode(),
	}
	return wsAuthConfig{
		serverID: sid,
		wsURL:    wsURL.String(),
		token:    token,
		rawHost:  u.Host,
	}, nil
}

type wsConn struct {
	conn    net.Conn
	br      *bufio.Reader
	writeMu sync.Mutex
	closed  chan struct{}
	once    sync.Once
}

func dialWS(ctx context.Context, cfg wsAuthConfig) (*wsConn, error) {
	u, err := url.Parse(cfg.wsURL)
	if err != nil {
		return nil, err
	}
	host := u.Hostname()
	port := u.Port()
	if port == "" {
		if u.Scheme == "wss" {
			port = "443"
		} else {
			port = "80"
		}
	}
	addr := net.JoinHostPort(host, port)

	dialer := &net.Dialer{Timeout: wsDialTimeout}
	rawConn, err := dialer.DialContext(ctx, "tcp", addr)
	if err != nil {
		return nil, err
	}

	var conn net.Conn = rawConn
	if u.Scheme == "wss" {
		tlsConn := tls.Client(rawConn, &tls.Config{
			ServerName: host,
			MinVersion: tls.VersionTLS12,
		})
		_ = tlsConn.SetDeadline(time.Now().Add(wsDialTimeout))
		if err := tlsConn.HandshakeContext(ctx); err != nil {
			_ = rawConn.Close()
			return nil, err
		}
		conn = tlsConn
	}

	keyBytes := make([]byte, 16)
	if _, err := rand.Read(keyBytes); err != nil {
		_ = conn.Close()
		return nil, err
	}
	wsKey := base64.StdEncoding.EncodeToString(keyBytes)
	reqURI := u.RequestURI()
	if reqURI == "" {
		reqURI = "/ws"
	}

	var reqBuf bytes.Buffer
	fmt.Fprintf(&reqBuf, "GET %s HTTP/1.1\r\n", reqURI)
	fmt.Fprintf(&reqBuf, "Host: %s\r\n", u.Host)
	reqBuf.WriteString("Upgrade: websocket\r\n")
	reqBuf.WriteString("Connection: Upgrade\r\n")
	fmt.Fprintf(&reqBuf, "Sec-WebSocket-Key: %s\r\n", wsKey)
	reqBuf.WriteString("Sec-WebSocket-Version: 13\r\n")
	fmt.Fprintf(&reqBuf, "Authorization: Bearer %s\r\n", cfg.token)
	reqBuf.WriteString("\r\n")

	_ = conn.SetDeadline(time.Now().Add(wsDialTimeout))
	if _, err := conn.Write(reqBuf.Bytes()); err != nil {
		_ = conn.Close()
		return nil, err
	}

	br := bufio.NewReaderSize(conn, 8192)
	dummyReq := &http.Request{Method: http.MethodGet}
	resp, err := http.ReadResponse(br, dummyReq)
	if err != nil {
		_ = conn.Close()
		return nil, err
	}
	_ = resp.Body.Close()

	if resp.StatusCode != http.StatusSwitchingProtocols {
		_ = conn.Close()
		return nil, fmt.Errorf("unexpected HTTP status %d", resp.StatusCode)
	}
	if !strings.EqualFold(resp.Header.Get("Upgrade"), "websocket") {
		_ = conn.Close()
		return nil, fmt.Errorf("missing websocket Upgrade header")
	}
	expectedAccept := computeWSAccept(wsKey)
	if got := strings.TrimSpace(resp.Header.Get("Sec-WebSocket-Accept")); got != expectedAccept {
		_ = conn.Close()
		return nil, fmt.Errorf("invalid Sec-WebSocket-Accept: got %q want %q", got, expectedAccept)
	}
	_ = conn.SetDeadline(time.Time{})

	return &wsConn{
		conn:   conn,
		br:     br,
		closed: make(chan struct{}),
	}, nil
}

func computeWSAccept(key string) string {
	h := sha1.Sum([]byte(key + wsGUID))
	return base64.StdEncoding.EncodeToString(h[:])
}

func (c *wsConn) close() {
	c.once.Do(func() {
		close(c.closed)
		_ = c.conn.Close()
	})
}

func (c *wsConn) writeFrame(opcode byte, payload []byte) error {
	c.writeMu.Lock()
	defer c.writeMu.Unlock()

	var mask [4]byte
	if _, err := rand.Read(mask[:]); err != nil {
		return err
	}
	plen := len(payload)
	header := make([]byte, 0, 14)
	header = append(header, 0x80|opcode)
	switch {
	case plen <= 125:
		header = append(header, 0x80|byte(plen))
	case plen <= 65535:
		header = append(header, 0x80|126, byte(plen>>8), byte(plen))
	default:
		var lenBuf [8]byte
		binary.BigEndian.PutUint64(lenBuf[:], uint64(plen))
		header = append(header, 0x80|127)
		header = append(header, lenBuf[:]...)
	}
	header = append(header, mask[:]...)

	masked := make([]byte, plen)
	for i := 0; i < plen; i++ {
		masked[i] = payload[i] ^ mask[i&3]
	}

	_ = c.conn.SetWriteDeadline(time.Now().Add(wsWriteTimeout))
	if _, err := c.conn.Write(header); err != nil {
		return err
	}
	if plen > 0 {
		if _, err := c.conn.Write(masked); err != nil {
			return err
		}
	}
	return nil
}

func (c *wsConn) writeJSON(v any) error {
	b, err := json.Marshal(v)
	if err != nil {
		return err
	}
	return c.writeFrame(wsOpText, b)
}

func (c *wsConn) readFrame() (fin bool, opcode byte, payload []byte, err error) {
	_ = c.conn.SetReadDeadline(time.Now().Add(wsReadTimeout))
	var head [2]byte
	if _, err = io.ReadFull(c.br, head[:]); err != nil {
		return false, 0, nil, err
	}
	fin = (head[0] & 0x80) != 0
	opcode = head[0] & 0x0F
	masked := (head[1] & 0x80) != 0
	plen := uint64(head[1] & 0x7F)
	switch plen {
	case 126:
		var ext [2]byte
		if _, err = io.ReadFull(c.br, ext[:]); err != nil {
			return false, 0, nil, err
		}
		plen = uint64(binary.BigEndian.Uint16(ext[:]))
	case 127:
		var ext [8]byte
		if _, err = io.ReadFull(c.br, ext[:]); err != nil {
			return false, 0, nil, err
		}
		plen = binary.BigEndian.Uint64(ext[:])
	}
	if plen > wsMaxMessageSize {
		return false, 0, nil, fmt.Errorf("frame payload too large: %d", plen)
	}
	var mask [4]byte
	if masked {
		if _, err = io.ReadFull(c.br, mask[:]); err != nil {
			return false, 0, nil, err
		}
	}
	if plen > 0 {
		payload = make([]byte, int(plen))
		if _, err = io.ReadFull(c.br, payload); err != nil {
			return false, 0, nil, err
		}
		if masked {
			for i := range payload {
				payload[i] ^= mask[i&3]
			}
		}
	}
	return fin, opcode, payload, nil
}

func (c *wsConn) readMessage() ([]byte, error) {
	var fragBuf bytes.Buffer
	inFrag := false
	for {
		fin, op, payload, err := c.readFrame()
		if err != nil {
			return nil, err
		}
		switch op {
		case wsOpPing:
			_ = c.writeFrame(wsOpPong, payload)
			continue
		case wsOpPong:
			continue
		case wsOpClose:
			_ = c.writeFrame(wsOpClose, nil)
			return nil, io.EOF
		case wsOpText:
			if fin && !inFrag {
				return payload, nil
			}
			inFrag = true
			fragBuf.Reset()
			if fragBuf.Len()+len(payload) > wsMaxMessageSize {
				return nil, fmt.Errorf("message exceeds %d bytes", wsMaxMessageSize)
			}
			fragBuf.Write(payload)
			if fin {
				inFrag = false
				return append([]byte(nil), fragBuf.Bytes()...), nil
			}
		case wsOpCont:
			if !inFrag {
				continue
			}
			if fragBuf.Len()+len(payload) > wsMaxMessageSize {
				return nil, fmt.Errorf("message exceeds %d bytes", wsMaxMessageSize)
			}
			fragBuf.Write(payload)
			if fin {
				inFrag = false
				return append([]byte(nil), fragBuf.Bytes()...), nil
			}
		default:
			// Ignore binary/reserved opcodes for text JSON protocol
			continue
		}
	}
}

type wsSyncOptions struct {
	curlCfg          string
	syncCmd          string
	serverIDOverride int64
	peersBinDir      string // defaults to /usr/local/bin
}

type wsSyncRunner struct {
	opts wsSyncOptions

	mu            sync.Mutex
	wantedRev     int64
	lastAckedRev  int64
	activeConn    *wsConn
	peersNodeIDs  map[int64]struct{}
	peersAll      bool
	peersWantedRv int64

	fullWake  chan struct{}
	peersWake chan struct{}
}

func newWSSyncRunner(opts wsSyncOptions) *wsSyncRunner {
	if strings.TrimSpace(opts.peersBinDir) == "" {
		opts.peersBinDir = "/usr/local/bin"
	}
	return &wsSyncRunner{
		opts:         opts,
		peersNodeIDs: make(map[int64]struct{}),
		fullWake:     make(chan struct{}, 1),
		peersWake:    make(chan struct{}, 1),
	}
}

func (r *wsSyncRunner) setConn(c *wsConn) {
	r.mu.Lock()
	r.activeConn = c
	r.mu.Unlock()
}

func (r *wsSyncRunner) clearConn(c *wsConn) {
	r.mu.Lock()
	if r.activeConn == c {
		r.activeConn = nil
	}
	r.mu.Unlock()
}

func (r *wsSyncRunner) sendAck(rev int64, ok bool, ms int64, scope string) {
	r.mu.Lock()
	c := r.activeConn
	if ok && scope == "full" && rev > r.lastAckedRev {
		r.lastAckedRev = rev
	}
	r.mu.Unlock()
	if c == nil {
		return
	}
	_ = c.writeJSON(wsSyncedAck{
		Event: "ymbk.synced",
		Data: wsSyncedAckData{
			Rev:   rev,
			OK:    ok,
			MS:    ms,
			Scope: scope,
		},
	})
}

func (r *wsSyncRunner) triggerFull(rev int64) {
	r.mu.Lock()
	if rev > r.wantedRev {
		r.wantedRev = rev
	}
	r.mu.Unlock()
	select {
	case r.fullWake <- struct{}{}:
	default:
	}
}

func (r *wsSyncRunner) triggerPeers(nodeID int64, rev int64) {
	r.mu.Lock()
	if rev > r.peersWantedRv {
		r.peersWantedRv = rev
	}
	if nodeID > 0 {
		r.peersNodeIDs[nodeID] = struct{}{}
	} else {
		r.peersAll = true
	}
	r.mu.Unlock()
	select {
	case r.peersWake <- struct{}{}:
	default:
	}
}

func (r *wsSyncRunner) runFullWorker(ctx context.Context) {
	var lastOKRev int64
	for {
		select {
		case <-ctx.Done():
			return
		case <-r.fullWake:
		}
		for {
			if ctx.Err() != nil {
				return
			}
			r.mu.Lock()
			targetRev := r.wantedRev
			skip := targetRev > 0 && targetRev <= lastOKRev
			r.mu.Unlock()
			if skip {
				break
			}

			start := time.Now()
			ok := r.execSyncCmd(ctx, r.opts.syncCmd, 120*time.Second)
			ms := time.Since(start).Milliseconds()
			if ms < 0 {
				ms = 0
			}
			if ctx.Err() != nil {
				return
			}
			if ok && targetRev > lastOKRev {
				lastOKRev = targetRev
			}
			log.Printf("[ws-sync] full sync rev=%d ok=%v ms=%d", targetRev, ok, ms)
			r.sendAck(targetRev, ok, ms, "full")

			r.mu.Lock()
			more := r.wantedRev > targetRev
			r.mu.Unlock()
			if !more {
				break
			}
		}
	}
}

func (r *wsSyncRunner) runPeersWorker(ctx context.Context) {
	for {
		select {
		case <-ctx.Done():
			return
		case <-r.peersWake:
		}
		for {
			if ctx.Err() != nil {
				return
			}
			r.mu.Lock()
			targetRev := r.peersWantedRv
			runAll := r.peersAll
			var nodeIDs []int64
			for id := range r.peersNodeIDs {
				nodeIDs = append(nodeIDs, id)
			}
			r.peersAll = false
			r.peersNodeIDs = make(map[int64]struct{})
			r.mu.Unlock()

			start := time.Now()
			ok := r.execPeersSync(ctx, runAll, nodeIDs)
			ms := time.Since(start).Milliseconds()
			if ms < 0 {
				ms = 0
			}
			log.Printf("[ws-sync] peers sync rev=%d ok=%v ms=%d", targetRev, ok, ms)
			r.sendAck(targetRev, ok, ms, "peers")

			r.mu.Lock()
			more := r.peersWantedRv > targetRev || r.peersAll || len(r.peersNodeIDs) > 0
			r.mu.Unlock()
			if !more {
				break
			}
		}
	}
}

func (r *wsSyncRunner) execSyncCmd(parent context.Context, scriptPath string, timeout time.Duration) bool {
	if strings.TrimSpace(scriptPath) == "" {
		return false
	}
	cctx, cancel := context.WithTimeout(parent, timeout)
	defer cancel()
	cmd := exec.CommandContext(cctx, scriptPath)
	cmd.Env = append(os.Environ(), "YMBK_SYNC_WAIT=1", "YMBK_FROM_WS=1")
	out, err := cmd.CombinedOutput()
	if err != nil {
		if len(out) > 0 {
			log.Printf("[ws-sync] %s failed: %v (%s)", scriptPath, err, strings.TrimSpace(string(out)))
		} else {
			log.Printf("[ws-sync] %s failed: %v", scriptPath, err)
		}
		return false
	}
	return true
}

func isExecutable(path string) bool {
	st, err := os.Stat(path)
	if err != nil || st.IsDir() {
		return false
	}
	return st.Mode()&0o111 != 0
}

func (r *wsSyncRunner) execPeersSync(ctx context.Context, runAll bool, nodeIDs []int64) bool {
	var scripts []string
	seen := make(map[string]struct{})
	addScript := func(p string) {
		if _, exists := seen[p]; exists {
			return
		}
		if isExecutable(p) {
			seen[p] = struct{}{}
			scripts = append(scripts, p)
		}
	}
	if runAll || len(nodeIDs) == 0 {
		matches, _ := filepath.Glob(filepath.Join(r.opts.peersBinDir, "tsubasa-node-*-peers-sync.sh"))
		for _, m := range matches {
			addScript(m)
		}
	} else {
		for _, id := range nodeIDs {
			addScript(filepath.Join(r.opts.peersBinDir, fmt.Sprintf("tsubasa-node-%d-peers-sync.sh", id)))
		}
	}
	addScript(filepath.Join(r.opts.peersBinDir, "ymbk-meter-sync.sh"))

	allOK := true
	for _, s := range scripts {
		if !r.execSyncCmd(ctx, s, 30*time.Second) {
			allOK = false
		}
	}
	return allOK
}

func withJitter(d time.Duration) time.Duration {
	if d <= 0 {
		return d
	}
	// ±20% jitter using crypto/rand
	spread := int64(d / 5) // 20%
	if spread <= 0 {
		return d
	}
	n, err := rand.Int(rand.Reader, big.NewInt(spread*2+1))
	if err != nil {
		return d
	}
	return d - time.Duration(spread) + time.Duration(n.Int64())
}

func runWSSync(ctx context.Context, opts wsSyncOptions) error {
	if strings.TrimSpace(opts.curlCfg) == "" || strings.TrimSpace(opts.syncCmd) == "" {
		return errors.New("curl-cfg and sync-cmd are required")
	}

	runner := newWSSyncRunner(opts)
	var wg sync.WaitGroup
	wg.Add(2)
	go func() {
		defer wg.Done()
		runner.runFullWorker(ctx)
	}()
	go func() {
		defer wg.Done()
		runner.runPeersWorker(ctx)
	}()
	defer wg.Wait()

	backoffs := []time.Duration{
		1 * time.Second,
		2 * time.Second,
		4 * time.Second,
		8 * time.Second,
		15 * time.Second,
		30 * time.Second,
	}
	attempt := 0

	for {
		if ctx.Err() != nil {
			return nil
		}
		cfg, err := deriveWSConfig(opts.curlCfg, opts.serverIDOverride)
		if err != nil {
			log.Printf("[ws-sync] config error: %v", err)
			wait := withJitter(backoffs[attempt])
			if attempt < len(backoffs)-1 {
				attempt++
			}
			if !sleepCtx(ctx, wait) {
				return nil
			}
			continue
		}

		c, err := dialWS(ctx, cfg)
		if err != nil {
			log.Printf("[ws-sync] connect %s failed: %v", cfg.wsURL, err)
			wait := withJitter(backoffs[attempt])
			if attempt < len(backoffs)-1 {
				attempt++
			}
			if !sleepCtx(ctx, wait) {
				return nil
			}
			continue
		}

		connectedAt := time.Now()
		log.Printf("[ws-sync] connected server=%d (%s)", cfg.serverID, cfg.wsURL)
		authed := runner.serveConn(ctx, c)
		c.close()

		if authed || time.Since(connectedAt) > 15*time.Second {
			attempt = 0
		} else if attempt < len(backoffs)-1 {
			attempt++
		}
		wait := withJitter(backoffs[attempt])
		if ctx.Err() != nil {
			return nil
		}
		log.Printf("[ws-sync] disconnected; reconnecting in %s", wait.Round(100*time.Millisecond))
		if !sleepCtx(ctx, wait) {
			return nil
		}
	}
}

func (r *wsSyncRunner) serveConn(ctx context.Context, c *wsConn) bool {
	r.setConn(c)
	defer r.clearConn(c)

	pingDone := make(chan struct{})
	connCtx, connCancel := context.WithCancel(ctx)
	defer connCancel()
	go func() {
		defer close(pingDone)
		t := time.NewTicker(wsPingInterval)
		defer t.Stop()
		for {
			select {
			case <-connCtx.Done():
				_ = c.writeFrame(wsOpClose, nil)
				c.close()
				return
			case <-t.C:
				if err := c.writeFrame(wsOpPing, nil); err != nil {
					c.close()
					return
				}
			}
		}
	}()
	defer func() {
		connCancel()
		<-pingDone
	}()

	authed := false
	for {
		msg, err := c.readMessage()
		if err != nil {
			return authed
		}
		var env wsEnvelope
		if err := json.Unmarshal(msg, &env); err != nil {
			continue
		}
		switch env.Event {
		case "ping":
			_ = c.writeJSON(map[string]string{"event": "pong"})
		case "auth.success":
			authed = true
			var data wsAuthSuccessData
			if err := json.Unmarshal(env.Data, &data); err == nil {
				r.mu.Lock()
				needCatchUp := data.WantedRev > r.lastAckedRev
				r.mu.Unlock()
				if needCatchUp {
					log.Printf("[ws-sync] catch-up sync wanted_rev=%d", data.WantedRev)
					r.triggerFull(data.WantedRev)
				}
			}
		case "ymbk.sync":
			var data wsSyncEventData
			_ = json.Unmarshal(env.Data, &data)
			r.triggerFull(data.Rev)
		case "ymbk.peers":
			var data wsSyncEventData
			_ = json.Unmarshal(env.Data, &data)
			r.triggerPeers(data.NodeID, data.Rev)
		case "error":
			log.Printf("[ws-sync] server error: %s", strings.TrimSpace(string(env.Data)))
			return authed
		}
	}
}

func sleepCtx(ctx context.Context, d time.Duration) bool {
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-t.C:
		return true
	}
}
