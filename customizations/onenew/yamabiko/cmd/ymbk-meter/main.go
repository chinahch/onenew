package main

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"log"
	"net"
	"net/http"
	"os"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type UserEntry struct {
	UserID   int64  `json:"user_id"`
	Username string `json:"username"`
	Password string `json:"password"`
}

type UsersFile struct {
	Users []UserEntry `json:"users"`
}

type userCounters struct {
	up   atomic.Int64
	down atomic.Int64
}

type Meter struct {
	listenAddr   string
	usersFile    string
	reportURL    string
	reportEvery  time.Duration
	upstreamAddr string
	ipPrefer     string // "", "v4", "v6"

	mu    sync.RWMutex
	users map[string]UserEntry // username -> entry

	statsMu sync.Mutex
	stats   map[int64]*userCounters // userID -> counters

	client *http.Client
}

func (m *Meter) loadUsers() error {
	raw, err := os.ReadFile(m.usersFile)
	if err != nil {
		return err
	}
	var uf UsersFile
	if err := json.Unmarshal(raw, &uf); err != nil {
		return err
	}
	next := make(map[string]UserEntry, len(uf.Users))
	for _, u := range uf.Users {
		if u.Username != "" && u.Password != "" && u.UserID > 0 {
			next[u.Username] = u
		}
	}
	m.mu.Lock()
	m.users = next
	m.mu.Unlock()
	return nil
}

func (m *Meter) auth(username, password string) (int64, bool) {
	m.mu.RLock()
	u, ok := m.users[username]
	m.mu.RUnlock()
	if !ok || u.Password != password {
		return 0, false
	}
	return u.UserID, true
}

func (m *Meter) counterFor(userID int64) *userCounters {
	m.statsMu.Lock()
	defer m.statsMu.Unlock()
	c, ok := m.stats[userID]
	if !ok {
		c = &userCounters{}
		m.stats[userID] = c
	}
	return c
}

type trafficDelta struct {
	UserID int64 `json:"user_id"`
	U      int64 `json:"u"`
	D      int64 `json:"d"`
}

type trafficPayload struct {
	Users []trafficDelta `json:"users"`
}

func (m *Meter) flushAndReport() {
	if m.reportURL == "" {
		return
	}
	m.statsMu.Lock()
	var deltas []trafficDelta
	for uid, c := range m.stats {
		u := c.up.Swap(0)
		d := c.down.Swap(0)
		if u > 0 || d > 0 {
			deltas = append(deltas, trafficDelta{UserID: uid, U: u, D: d})
		}
	}
	m.statsMu.Unlock()

	if len(deltas) == 0 {
		return
	}

	body, err := json.Marshal(trafficPayload{Users: deltas})
	if err != nil {
		m.restore(deltas)
		return
	}

	req, err := http.NewRequest(http.MethodPost, m.reportURL, bytes.NewReader(body))
	if err != nil {
		m.restore(deltas)
		return
	}
	req.Header.Set("Content-Type", "application/json")

	resp, err := m.client.Do(req)
	if err != nil {
		log.Printf("[report] failed")
		m.restore(deltas)
		return
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, resp.Body)
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		log.Printf("[report] HTTP %d", resp.StatusCode)
		m.restore(deltas)
		return
	}
	log.Printf("[report] ok")
}

func (m *Meter) restore(deltas []trafficDelta) {
	for _, item := range deltas {
		c := m.counterFor(item.UserID)
		c.up.Add(item.U)
		c.down.Add(item.D)
	}
}

func (m *Meter) dialTarget(target string) (net.Conn, error) {
	if m.upstreamAddr == "" {
		if m.ipPrefer == "v4" || m.ipPrefer == "v6" {
			host, portStr, err := net.SplitHostPort(target)
			if err == nil && net.ParseIP(host) == nil {
				ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
				ips, rerr := net.DefaultResolver.LookupIPAddr(ctx, host)
				cancel()
				if rerr == nil && len(ips) > 0 {
					var v4, v6 []net.IP
					for _, ipa := range ips {
						if ip4 := ipa.IP.To4(); ip4 != nil {
							v4 = append(v4, ip4)
						} else {
							v6 = append(v6, ipa.IP)
						}
					}
					ordered := make([]net.IP, 0, len(v4)+len(v6))
					if m.ipPrefer == "v4" {
						ordered = append(ordered, v4...)
						ordered = append(ordered, v6...)
					} else {
						ordered = append(ordered, v6...)
						ordered = append(ordered, v4...)
					}
					var lastErr error
					for _, ip := range ordered {
						addr := net.JoinHostPort(ip.String(), portStr)
						c, derr := net.DialTimeout("tcp", addr, 8*time.Second)
						if derr == nil {
							return c, nil
						}
						lastErr = derr
					}
					if lastErr != nil {
						return nil, lastErr
					}
				}
			}
		}
		return net.DialTimeout("tcp", target, 12*time.Second)
	}
	// Dial upstream plain SOCKS5 (e.g. local landing forwarder if any)
	conn, err := net.DialTimeout("tcp", m.upstreamAddr, 12*time.Second)
	if err != nil {
		return nil, err
	}
	_ = conn.SetDeadline(time.Now().Add(12 * time.Second))
	if _, err := conn.Write([]byte{0x05, 0x01, 0x00}); err != nil {
		conn.Close()
		return nil, err
	}
	rep := make([]byte, 2)
	if _, err := io.ReadFull(conn, rep); err != nil || rep[0] != 0x05 || rep[1] != 0x00 {
		conn.Close()
		return nil, fmt.Errorf("upstream socks5 greeting failed")
	}
	host, portStr, err := net.SplitHostPort(target)
	if err != nil {
		conn.Close()
		return nil, err
	}
	port, _ := strconv.Atoi(portStr)
	req := []byte{0x05, 0x01, 0x00}
	if ip := net.ParseIP(host); ip != nil {
		if ip4 := ip.To4(); ip4 != nil {
			req = append(req, 0x01)
			req = append(req, ip4...)
		} else {
			req = append(req, 0x04)
			req = append(req, ip.To16()...)
		}
	} else {
		req = append(req, 0x03, byte(len(host)))
		req = append(req, host...)
	}
	req = append(req, byte(port>>8), byte(port&0xff))
	if _, err := conn.Write(req); err != nil {
		conn.Close()
		return nil, err
	}
	head := make([]byte, 4)
	if _, err := io.ReadFull(conn, head); err != nil || head[1] != 0x00 {
		conn.Close()
		return nil, fmt.Errorf("upstream socks5 connect failed")
	}
	var skip int
	switch head[3] {
	case 0x01:
		skip = 4 + 2
	case 0x04:
		skip = 16 + 2
	case 0x03:
		l := make([]byte, 1)
		if _, err := io.ReadFull(conn, l); err != nil {
			conn.Close()
			return nil, err
		}
		skip = int(l[0]) + 2
	}
	if skip > 0 {
		if _, err := io.ReadFull(conn, make([]byte, skip)); err != nil {
			conn.Close()
			return nil, err
		}
	}
	_ = conn.SetDeadline(time.Time{})
	return conn, nil
}

func (m *Meter) handleConn(c net.Conn) {
	defer c.Close()
	_ = c.SetDeadline(time.Now().Add(15 * time.Second))

	head := make([]byte, 2)
	if _, err := io.ReadFull(c, head); err != nil || head[0] != 0x05 {
		return
	}
	methods := make([]byte, int(head[1]))
	if _, err := io.ReadFull(c, methods); err != nil {
		return
	}
	hasUserPass := false
	for _, mt := range methods {
		if mt == 0x02 {
			hasUserPass = true
			break
		}
	}
	if !hasUserPass {
		_, _ = c.Write([]byte{0x05, 0xFF})
		return
	}
	if _, err := c.Write([]byte{0x05, 0x02}); err != nil {
		return
	}

	// RFC 1929 user/pass auth
	verLen := make([]byte, 2)
	if _, err := io.ReadFull(c, verLen); err != nil || verLen[0] != 0x01 {
		return
	}
	uBuf := make([]byte, int(verLen[1]))
	if _, err := io.ReadFull(c, uBuf); err != nil {
		return
	}
	pLen := make([]byte, 1)
	if _, err := io.ReadFull(c, pLen); err != nil {
		return
	}
	pBuf := make([]byte, int(pLen[0]))
	if _, err := io.ReadFull(c, pBuf); err != nil {
		return
	}

	uid, ok := m.auth(string(uBuf), string(pBuf))
	if !ok {
		_, _ = c.Write([]byte{0x01, 0x01})
		return
	}
	if _, err := c.Write([]byte{0x01, 0x00}); err != nil {
		return
	}

	// SOCKS5 request
	req := make([]byte, 4)
	if _, err := io.ReadFull(c, req); err != nil || req[0] != 0x05 {
		return
	}
	if req[1] != 0x01 { // CONNECT only
		_, _ = c.Write([]byte{0x05, 0x07, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
		return
	}

	var host string
	switch req[3] {
	case 0x01:
		b := make([]byte, 4)
		if _, err := io.ReadFull(c, b); err != nil {
			return
		}
		host = net.IP(b).String()
	case 0x03:
		l := make([]byte, 1)
		if _, err := io.ReadFull(c, l); err != nil {
			return
		}
		b := make([]byte, int(l[0]))
		if _, err := io.ReadFull(c, b); err != nil {
			return
		}
		host = string(b)
	case 0x04:
		b := make([]byte, 16)
		if _, err := io.ReadFull(c, b); err != nil {
			return
		}
		host = net.IP(b).String()
	default:
		_, _ = c.Write([]byte{0x05, 0x08, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
		return
	}
	portBuf := make([]byte, 2)
	if _, err := io.ReadFull(c, portBuf); err != nil {
		return
	}
	port := binary.BigEndian.Uint16(portBuf)
	target := net.JoinHostPort(host, strconv.Itoa(int(port)))

	// Block loopback destinations to prevent recursive self-dialing
	if strings.EqualFold(host, "localhost") {
		_, _ = c.Write([]byte{0x05, 0x02, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
		return
	}
	if ip := net.ParseIP(host); ip != nil && ip.IsLoopback() {
		_, _ = c.Write([]byte{0x05, 0x02, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
		return
	}

	remote, err := m.dialTarget(target)
	if err != nil {
		_, _ = c.Write([]byte{0x05, 0x05, 0x00, 0x01, 0, 0, 0, 0, 0, 0})
		return
	}
	defer remote.Close()

	if _, err := c.Write([]byte{0x05, 0x00, 0x00, 0x01, 0, 0, 0, 0, 0, 0}); err != nil {
		return
	}
	_ = c.SetDeadline(time.Time{})

	counters := m.counterFor(uid)
	var wg sync.WaitGroup
	wg.Add(2)
	go func() {
		defer wg.Done()
		n, _ := io.Copy(remote, c)
		if n > 0 {
			counters.up.Add(n)
		}
		if tc, ok := remote.(*net.TCPConn); ok {
			_ = tc.CloseWrite()
		}
	}()
	go func() {
		defer wg.Done()
		n, _ := io.Copy(c, remote)
		if n > 0 {
			counters.down.Add(n)
		}
		if tc, ok := c.(*net.TCPConn); ok {
			_ = tc.CloseWrite()
		}
	}()
	wg.Wait()
}

func main() {
	listen := flag.String("listen", "127.0.0.1:18001", "local SOCKS5 listen address")
	usersFile := flag.String("users", "/etc/ymbk-meter/users.json", "users JSON file")
	reportURL := flag.String("report-url", "", "panel POST endpoint for traffic delta reporting")
	reportURLFile := flag.String("report-url-file", "", "file containing POST endpoint for traffic delta reporting")
	reportSec := flag.Int("report-interval", 60, "traffic report interval in seconds")
	upstream := flag.String("upstream", "", "optional upstream plain SOCKS5 address")
	ipPrefer := flag.String("ip-prefer", "", "outbound IP preference: v4, v6, or empty for default")
	flag.Parse()

	pref := strings.ToLower(strings.TrimSpace(*ipPrefer))
	if pref != "v4" && pref != "v6" {
		pref = ""
	}

	resolvedReportURL := strings.TrimSpace(*reportURL)
	if resolvedReportURL == "" && strings.TrimSpace(*reportURLFile) != "" {
		if raw, err := os.ReadFile(strings.TrimSpace(*reportURLFile)); err == nil {
			resolvedReportURL = strings.TrimSpace(string(raw))
		}
	}
	if resolvedReportURL == "" {
		resolvedReportURL = strings.TrimSpace(os.Getenv("YMBK_REPORT_URL"))
	}

	m := &Meter{
		listenAddr:   *listen,
		usersFile:    *usersFile,
		reportURL:    resolvedReportURL,
		reportEvery:  time.Duration(*reportSec) * time.Second,
		upstreamAddr: *upstream,
		ipPrefer:     pref,
		users:        make(map[string]UserEntry),
		stats:        make(map[int64]*userCounters),
		client:       &http.Client{Timeout: 15 * time.Second},
	}

	if err := m.loadUsers(); err != nil {
		log.Printf("[users] initial load failed")
	}

	// Reload users file every 15s (zero restart needed)
	go func() {
		t := time.NewTicker(15 * time.Second)
		defer t.Stop()
		for range t.C {
			_ = m.loadUsers()
		}
	}()

	// Periodic traffic delta report
	go func() {
		t := time.NewTicker(m.reportEvery)
		defer t.Stop()
		for range t.C {
			m.flushAndReport()
		}
	}()

	ln, err := net.Listen("tcp", m.listenAddr)
	if err != nil {
		log.Fatalf("listen %s failed: %v", m.listenAddr, err)
	}
	log.Printf("listening on %s", m.listenAddr)
	for {
		conn, err := ln.Accept()
		if err != nil {
			continue
		}
		go m.handleConn(conn)
	}
}
