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
	"net/netip"
	"os"
	"os/signal"
	"reflect"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"
)

const (
	version                 = "1.4.1"
	defaultHalfCloseTimeout = 60 * time.Second
)

var (
	blockedDestPrefixes = []netip.Prefix{
		netip.MustParsePrefix("0.0.0.0/8"),
		netip.MustParsePrefix("100.64.0.0/10"),   // CGNAT / Alibaba IMDS 100.100.100.200
		netip.MustParsePrefix("192.0.0.0/24"),    // IETF protocol assignments
		netip.MustParsePrefix("192.0.2.0/24"),    // TEST-NET-1
		netip.MustParsePrefix("198.18.0.0/15"),   // benchmarking
		netip.MustParsePrefix("198.51.100.0/24"), // TEST-NET-2
		netip.MustParsePrefix("203.0.113.0/24"),  // TEST-NET-3
		netip.MustParsePrefix("240.0.0.0/4"),     // reserved / broadcast
		netip.MustParsePrefix("::/96"),
		netip.MustParsePrefix("64:ff9b::/96"),
		netip.MustParsePrefix("100::/64"),
	}
	meterLocalAddrsMu    sync.Mutex
	meterLocalAddrsCache map[netip.Addr]struct{}
	meterLocalAddrsAt    time.Time
)

func meterLocalHostAddrs() map[netip.Addr]struct{} {
	meterLocalAddrsMu.Lock()
	defer meterLocalAddrsMu.Unlock()
	if meterLocalAddrsCache != nil && time.Since(meterLocalAddrsAt) < 30*time.Second {
		return meterLocalAddrsCache
	}
	m := make(map[netip.Addr]struct{})
	if addrs, err := net.InterfaceAddrs(); err == nil {
		for _, raw := range addrs {
			var ip net.IP
			switch v := raw.(type) {
			case *net.IPNet:
				ip = v.IP
			case *net.IPAddr:
				ip = v.IP
			}
			if a, ok := netip.AddrFromSlice(ip); ok {
				m[a.Unmap()] = struct{}{}
			}
		}
	}
	meterLocalAddrsCache = m
	meterLocalAddrsAt = time.Now()
	return m
}

func isBlockedDestIP(ip net.IP) bool {
	if ip == nil {
		return true
	}
	a, ok := netip.AddrFromSlice(ip)
	if !ok {
		return true
	}
	a = a.Unmap()
	if !a.IsValid() || !a.IsGlobalUnicast() || a.IsLoopback() || a.IsPrivate() ||
		a.IsLinkLocalUnicast() || a.IsLinkLocalMulticast() || a.IsInterfaceLocalMulticast() ||
		a.IsMulticast() || a.IsUnspecified() {
		return true
	}
	for _, p := range blockedDestPrefixes {
		if p.Contains(a) {
			return true
		}
	}
	if _, own := meterLocalHostAddrs()[a]; own {
		return true
	}
	return false
}

func isBlockedDestHost(host string) bool {
	h := strings.TrimSuffix(strings.ToLower(strings.TrimSpace(host)), ".")
	if h == "" || h == "localhost" || strings.HasSuffix(h, ".localhost") || h == "ip6-localhost" {
		return true
	}
	if ip := net.ParseIP(h); ip != nil {
		return isBlockedDestIP(ip)
	}
	return false
}

var relayBufPool = sync.Pool{
	New: func() any {
		b := make([]byte, 32*1024)
		return &b
	},
}

type UserEntry struct {
	UserID   int64  `json:"user_id"`
	Username string `json:"username"`
	Password string `json:"password"`
}

type UsersFile struct {
	Users []UserEntry `json:"users"`
}

type NodeConfig struct {
	ID               int64  `json:"id"`
	Listen           string `json:"listen"`
	Users            string `json:"users"`
	ReportURL        string `json:"report_url,omitempty"`
	ReportURLFile    string `json:"report_url_file,omitempty"`
	ReportInterval   int    `json:"report_interval,omitempty"`
	Upstream         string `json:"upstream,omitempty"`
	IPPrefer         string `json:"ip_prefer,omitempty"`
	HalfCloseTimeout int    `json:"half_close_timeout,omitempty"` // seconds; 0=default 60s, <0=disabled
}

type ConfigFile struct {
	Nodes []NodeConfig `json:"nodes"`
}

type userCounters struct {
	up   atomic.Int64
	down atomic.Int64
}

type activePair struct {
	client net.Conn
	remote net.Conn
	once   sync.Once
}

func (p *activePair) closeBoth() {
	p.once.Do(func() {
		_ = p.client.Close()
		_ = p.remote.Close()
	})
}

type meterSettings struct {
	usersFile        string
	reportURL        string
	reportEvery      time.Duration
	upstreamAddr     string
	ipPrefer         string // "", "v4", "v6"
	halfCloseTimeout time.Duration
}

type Meter struct {
	listenAddr string

	cfgMu sync.RWMutex
	cfg   meterSettings

	mu    sync.RWMutex
	users map[string]UserEntry // username -> entry

	connMu      sync.Mutex
	activeConns map[int64]map[*activePair]struct{}

	statsMu sync.Mutex
	stats   map[int64]*userCounters // userID -> counters

	client *http.Client
}

func normalizeIPPrefer(v string) string {
	pref := strings.ToLower(strings.TrimSpace(v))
	if pref != "v4" && pref != "v6" {
		return ""
	}
	return pref
}

func resolveReportURL(direct, filePath string) string {
	u := strings.TrimSpace(direct)
	if u == "" && strings.TrimSpace(filePath) != "" {
		if raw, err := os.ReadFile(strings.TrimSpace(filePath)); err == nil {
			u = strings.TrimSpace(string(raw))
		}
	}
	return u
}

func normalizeNodeConfig(n NodeConfig) (NodeConfig, bool) {
	n.Listen = strings.TrimSpace(n.Listen)
	n.Users = strings.TrimSpace(n.Users)
	n.ReportURL = strings.TrimSpace(n.ReportURL)
	n.ReportURLFile = strings.TrimSpace(n.ReportURLFile)
	n.Upstream = strings.TrimSpace(n.Upstream)
	n.IPPrefer = normalizeIPPrefer(n.IPPrefer)
	if n.ReportInterval <= 0 {
		n.ReportInterval = 60
	}
	if n.Listen == "" || n.Users == "" {
		return n, false
	}
	return n, true
}

func halfCloseDurationFromSeconds(sec int) time.Duration {
	if sec < 0 {
		return 0
	}
	if sec == 0 {
		return defaultHalfCloseTimeout
	}
	return time.Duration(sec) * time.Second
}

func settingsFromNodeConfig(n NodeConfig) meterSettings {
	return meterSettings{
		usersFile:        n.Users,
		reportURL:        resolveReportURL(n.ReportURL, n.ReportURLFile),
		reportEvery:      time.Duration(n.ReportInterval) * time.Second,
		upstreamAddr:     n.Upstream,
		ipPrefer:         n.IPPrefer,
		halfCloseTimeout: halfCloseDurationFromSeconds(n.HalfCloseTimeout),
	}
}

func newMeter(listenAddr string, s meterSettings) *Meter {
	return &Meter{
		listenAddr:  listenAddr,
		cfg:         s,
		users:       make(map[string]UserEntry),
		activeConns: make(map[int64]map[*activePair]struct{}),
		stats:       make(map[int64]*userCounters),
		client:      &http.Client{Timeout: 15 * time.Second},
	}
}

func (m *Meter) registerConn(userID int64, p *activePair) {
	m.connMu.Lock()
	set, ok := m.activeConns[userID]
	if !ok {
		set = make(map[*activePair]struct{})
		m.activeConns[userID] = set
	}
	set[p] = struct{}{}
	m.connMu.Unlock()
}

func (m *Meter) unregisterConn(userID int64, p *activePair) {
	m.connMu.Lock()
	if set, ok := m.activeConns[userID]; ok {
		delete(set, p)
		if len(set) == 0 {
			delete(m.activeConns, userID)
		}
	}
	m.connMu.Unlock()
}

func (m *Meter) kickUsers(userIDs []int64) int {
	if len(userIDs) == 0 {
		return 0
	}
	var toClose []*activePair
	m.connMu.Lock()
	for _, uid := range userIDs {
		if set, ok := m.activeConns[uid]; ok {
			for p := range set {
				toClose = append(toClose, p)
			}
			delete(m.activeConns, uid)
		}
	}
	m.connMu.Unlock()
	for _, p := range toClose {
		p.closeBoth()
	}
	return len(toClose)
}

func (m *Meter) closeAllConns() {
	var toClose []*activePair
	m.connMu.Lock()
	for uid, set := range m.activeConns {
		for p := range set {
			toClose = append(toClose, p)
		}
		delete(m.activeConns, uid)
	}
	m.connMu.Unlock()
	for _, p := range toClose {
		p.closeBoth()
	}
}

func (m *Meter) getSettings() meterSettings {
	m.cfgMu.RLock()
	s := m.cfg
	m.cfgMu.RUnlock()
	return s
}

func (m *Meter) updateSettings(s meterSettings) {
	m.cfgMu.Lock()
	m.cfg = s
	m.cfgMu.Unlock()
}

func (m *Meter) loadUsers() error {
	usersFile := m.getSettings().usersFile
	if usersFile == "" {
		return fmt.Errorf("empty users file")
	}
	raw, err := os.ReadFile(usersFile)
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
	var revokedIDs []int64
	m.mu.Lock()
	for username, oldEntry := range m.users {
		newEntry, exists := next[username]
		if !exists || newEntry.Password != oldEntry.Password || newEntry.UserID != oldEntry.UserID {
			revokedIDs = append(revokedIDs, oldEntry.UserID)
		}
	}
	m.users = next
	m.mu.Unlock()
	if len(revokedIDs) > 0 {
		if kicked := m.kickUsers(revokedIDs); kicked > 0 {
			log.Printf("[users] kicked %d active connection(s) for revoked/rotated user(s)", kicked)
		}
	}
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
	reportURL := m.getSettings().reportURL
	if reportURL == "" {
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

	req, err := http.NewRequest(http.MethodPost, reportURL, bytes.NewReader(body))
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
	s := m.getSettings()
	if s.upstreamAddr == "" {
		host, portStr, err := net.SplitHostPort(target)
		if err != nil {
			return nil, err
		}
		if isBlockedDestHost(host) {
			return nil, fmt.Errorf("blocked destination %s", host)
		}
		var ordered []net.IP
		if ip := net.ParseIP(host); ip != nil {
			if isBlockedDestIP(ip) {
				return nil, fmt.Errorf("blocked destination %s", host)
			}
			ordered = []net.IP{ip}
		} else {
			ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
			ips, rerr := net.DefaultResolver.LookupIPAddr(ctx, host)
			cancel()
			if rerr != nil {
				return nil, rerr
			}
			if len(ips) == 0 {
				return nil, fmt.Errorf("no IP addresses found for %s", host)
			}
			var v4, v6 []net.IP
			for _, ipa := range ips {
				if isBlockedDestIP(ipa.IP) {
					return nil, fmt.Errorf("destination %s resolves to blocked address %s", host, ipa.IP.String())
				}
				if ip4 := ipa.IP.To4(); ip4 != nil {
					v4 = append(v4, ip4)
				} else {
					v6 = append(v6, ipa.IP)
				}
			}
			ordered = make([]net.IP, 0, len(v4)+len(v6))
			if s.ipPrefer == "v4" {
				ordered = append(ordered, v4...)
				ordered = append(ordered, v6...)
			} else if s.ipPrefer == "v6" {
				ordered = append(ordered, v6...)
				ordered = append(ordered, v4...)
			} else {
				for _, ipa := range ips {
					if ip4 := ipa.IP.To4(); ip4 != nil {
						ordered = append(ordered, ip4)
					} else {
						ordered = append(ordered, ipa.IP)
					}
				}
			}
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
		return nil, fmt.Errorf("failed to connect to %s", target)
	}
	// Dial upstream plain SOCKS5 (e.g. local landing forwarder if any)
	conn, err := net.DialTimeout("tcp", s.upstreamAddr, 12*time.Second)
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
	defer func() {
		if r := recover(); r != nil {
			log.Printf("[panic] %s: %v", m.listenAddr, r)
		}
	}()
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

	// Block loopback, private LAN, link-local, metadata, reserved, and local host destinations
	if isBlockedDestHost(host) {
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
	pair := &activePair{client: c, remote: remote}
	m.registerConn(uid, pair)
	defer m.unregisterConn(uid, pair)
	defer pair.closeBoth()

	timeout := m.getSettings().halfCloseTimeout
	var lastActivity atomic.Int64
	lastActivity.Store(time.Now().UnixNano())

	copyWithActivity := func(dst, src net.Conn, counter *atomic.Int64) {
		bufPtr := relayBufPool.Get().(*[]byte)
		defer relayBufPool.Put(bufPtr)
		buf := *bufPtr
		for {
			nr, rerr := src.Read(buf)
			if nr > 0 {
				lastActivity.Store(time.Now().UnixNano())
				written := 0
				for written < nr {
					nw, werr := dst.Write(buf[written:nr])
					if nw > 0 {
						written += nw
						counter.Add(int64(nw))
						lastActivity.Store(time.Now().UnixNano())
					}
					if werr != nil {
						return
					}
					if nw == 0 {
						return
					}
				}
			}
			if rerr != nil {
				return
			}
		}
	}

	halfClosedCh := make(chan struct{})
	var halfCloseOnce sync.Once
	allDoneCh := make(chan struct{})
	var wg sync.WaitGroup
	wg.Add(2)

	if timeout > 0 {
		wg.Add(1)
		go func() {
			defer wg.Done()
			select {
			case <-allDoneCh:
				return
			case <-halfClosedCh:
			}
			poll := timeout / 4
			if poll > 2*time.Second {
				poll = 2 * time.Second
			}
			if poll < 20*time.Millisecond {
				poll = 20 * time.Millisecond
			}
			ticker := time.NewTicker(poll)
			defer ticker.Stop()
			for {
				select {
				case <-allDoneCh:
					return
				case <-ticker.C:
					if time.Since(time.Unix(0, lastActivity.Load())) >= timeout {
						pair.closeBoth()
						return
					}
				}
			}
		}()
	}

	var copyWG sync.WaitGroup
	copyWG.Add(2)
	go func() {
		defer copyWG.Done()
		defer wg.Done()
		copyWithActivity(remote, c, &counters.up)
		if tc, ok := remote.(*net.TCPConn); ok {
			_ = tc.CloseWrite()
		}
		halfCloseOnce.Do(func() { close(halfClosedCh) })
	}()
	go func() {
		defer copyWG.Done()
		defer wg.Done()
		copyWithActivity(c, remote, &counters.down)
		if tc, ok := c.(*net.TCPConn); ok {
			_ = tc.CloseWrite()
		}
		halfCloseOnce.Do(func() { close(halfClosedCh) })
	}()
	copyWG.Wait()
	close(allDoneCh)
	wg.Wait()
}

type nodeRunner struct {
	key    string
	spec   NodeConfig
	meter  *Meter
	ln     net.Listener
	cancel context.CancelFunc
	done   chan struct{}
}

func (r *nodeRunner) start(parent context.Context) error {
	ln, err := net.Listen("tcp", r.spec.Listen)
	if err != nil {
		return err
	}
	r.ln = ln
	ctx, cancel := context.WithCancel(parent)
	r.cancel = cancel
	r.done = make(chan struct{})

	if err := r.meter.loadUsers(); err != nil {
		log.Printf("[node %s] initial users load failed", r.key)
	}

	go func() {
		defer close(r.done)
		var loops sync.WaitGroup

		loops.Add(2)
		go func() {
			defer loops.Done()
			t := time.NewTicker(15 * time.Second)
			defer t.Stop()
			for {
				select {
				case <-ctx.Done():
					return
				case <-t.C:
					_ = r.meter.loadUsers()
				}
			}
		}()
		go func() {
			defer loops.Done()
			curInterval := r.meter.getSettings().reportEvery
			if curInterval <= 0 {
				curInterval = 60 * time.Second
			}
			t := time.NewTicker(curInterval)
			defer t.Stop()
			for {
				select {
				case <-ctx.Done():
					r.meter.flushAndReport()
					return
				case <-t.C:
					r.meter.flushAndReport()
					nextInterval := r.meter.getSettings().reportEvery
					if nextInterval > 0 && nextInterval != curInterval {
						curInterval = nextInterval
						t.Reset(curInterval)
					}
				}
			}
		}()

		log.Printf("[node %s] listening on %s", r.key, r.ln.Addr().String())
		for {
			conn, err := r.ln.Accept()
			if err != nil {
				if ctx.Err() != nil {
					break
				}
				time.Sleep(10 * time.Millisecond)
				continue
			}
			go r.meter.handleConn(conn)
		}
		loops.Wait()
	}()
	return nil
}

func (r *nodeRunner) stop() {
	if r.cancel != nil {
		r.cancel()
	}
	if r.ln != nil {
		_ = r.ln.Close()
	}
	if r.meter != nil {
		r.meter.closeAllConns()
	}
	if r.done != nil {
		<-r.done
	}
}

func nodeKey(n NodeConfig) string {
	if n.ID > 0 {
		return strconv.FormatInt(n.ID, 10)
	}
	return n.Listen
}

type Manager struct {
	configFile string
	rootCtx    context.Context

	mu      sync.Mutex
	runners map[string]*nodeRunner
}

func newManager(ctx context.Context, configFile string) *Manager {
	return &Manager{
		configFile: configFile,
		rootCtx:    ctx,
		runners:    make(map[string]*nodeRunner),
	}
}

func (mg *Manager) loadConfig() (map[string]NodeConfig, error) {
	raw, err := os.ReadFile(mg.configFile)
	if err != nil {
		return nil, err
	}
	var root struct {
		Nodes *[]json.RawMessage `json:"nodes"`
	}
	if err := json.Unmarshal(raw, &root); err != nil {
		return nil, err
	}
	if root.Nodes == nil {
		return nil, fmt.Errorf("config missing required 'nodes' array")
	}
	desired := make(map[string]NodeConfig, len(*root.Nodes))
	usedListen := make(map[string]string, len(*root.Nodes))
	for i, itemRaw := range *root.Nodes {
		var rawNode NodeConfig
		if err := json.Unmarshal(itemRaw, &rawNode); err != nil {
			return nil, fmt.Errorf("node[%d] invalid JSON: %w", i, err)
		}
		n, ok := normalizeNodeConfig(rawNode)
		if !ok {
			return nil, fmt.Errorf("node[%d] missing required listen or users (id=%d)", i, rawNode.ID)
		}
		k := nodeKey(n)
		if _, dup := desired[k]; dup {
			return nil, fmt.Errorf("node[%d] duplicate node key=%s", i, k)
		}
		if prevKey, dup := usedListen[n.Listen]; dup {
			return nil, fmt.Errorf("node[%d] duplicate listen %s (already used by %s)", i, n.Listen, prevKey)
		}
		usedListen[n.Listen] = k
		desired[k] = n
	}
	return desired, nil
}

func (mg *Manager) reconcile() error {
	desired, err := mg.loadConfig()
	if err != nil {
		return err
	}

	mg.mu.Lock()
	defer mg.mu.Unlock()

	// Remove deleted nodes first so freed listen addresses can be reused immediately.
	for k, r := range mg.runners {
		if _, keep := desired[k]; !keep {
			log.Printf("[node %s] stopping removed listener %s", k, r.spec.Listen)
			r.stop()
			delete(mg.runners, k)
		}
	}

	// Add new nodes and update changed nodes.
	for k, spec := range desired {
		existing, ok := mg.runners[k]
		if !ok {
			nr := &nodeRunner{
				key:   k,
				spec:  spec,
				meter: newMeter(spec.Listen, settingsFromNodeConfig(spec)),
			}
			if err := nr.start(mg.rootCtx); err != nil {
				log.Printf("[node %s] listen %s failed (will retry): %v", k, spec.Listen, err)
				continue
			}
			mg.runners[k] = nr
			continue
		}
		if reflect.DeepEqual(existing.spec, spec) {
			continue
		}
		if existing.spec.Listen == spec.Listen {
			oldUsers := existing.spec.Users
			existing.spec = spec
			existing.meter.updateSettings(settingsFromNodeConfig(spec))
			if oldUsers != spec.Users {
				_ = existing.meter.loadUsers()
			}
			log.Printf("[node %s] updated in-place on %s", k, spec.Listen)
			continue
		}
		// Listen address changed: bind new listener first, then stop old.
		nr := &nodeRunner{
			key:   k,
			spec:  spec,
			meter: newMeter(spec.Listen, settingsFromNodeConfig(spec)),
		}
		if err := nr.start(mg.rootCtx); err != nil {
			log.Printf("[node %s] rebind %s failed (keeping %s): %v", k, spec.Listen, existing.spec.Listen, err)
			continue
		}
		log.Printf("[node %s] rebound from %s to %s", k, existing.spec.Listen, spec.Listen)
		existing.stop()
		mg.runners[k] = nr
	}
	return nil
}

func (mg *Manager) stopAll() {
	mg.mu.Lock()
	defer mg.mu.Unlock()
	var wg sync.WaitGroup
	for k, r := range mg.runners {
		wg.Add(1)
		go func(runner *nodeRunner) {
			defer wg.Done()
			runner.stop()
		}(r)
		delete(mg.runners, k)
	}
	wg.Wait()
}

func main() {
	configFile := flag.String("config", "", "multi-node JSON config file (single-process mode with hot reload)")
	listen := flag.String("listen", "127.0.0.1:18001", "local SOCKS5 listen address (single-node mode)")
	usersFile := flag.String("users", "/etc/ymbk-meter/users.json", "users JSON file (single-node mode)")
	reportURL := flag.String("report-url", "", "panel POST endpoint for traffic delta reporting")
	reportURLFile := flag.String("report-url-file", "", "file containing POST endpoint for traffic delta reporting")
	reportSec := flag.Int("report-interval", 60, "traffic report interval in seconds")
	upstream := flag.String("upstream", "", "optional upstream plain SOCKS5 address")
	ipPrefer := flag.String("ip-prefer", "", "outbound IP preference: v4, v6, or empty for default")
	halfCloseSec := flag.Int("half-close-timeout", 60, "TCP half-close inactivity timeout in seconds (0=default 60, <0=disable)")
	tsubasaReport := flag.Bool("tsubasa-report", false, "run one-shot tsubasa-tun traffic & online_count report and exit")
	ctrlURL := flag.String("ctrl-url", "", "tsubasa-tun /v1/users URL (for -tsubasa-report)")
	stateFile := flag.String("state-file", "", "durable state JSON file path (for -tsubasa-report)")
	curlCfg := flag.String("curl-cfg", "", "curl config file with url & header lines (for -tsubasa-report / -ws-sync)")
	wsSync := flag.Bool("ws-sync", false, "run persistent WebSocket push listener for instant server/node sync")
	syncCmd := flag.String("sync-cmd", "", "path to master sync script (for -ws-sync)")
	serverID := flag.Int64("server-id", 0, "optional server id override (for -ws-sync)")
	showVersion := flag.Bool("version", false, "print version and exit")
	checkConfig := flag.Bool("check", false, "validate -config JSON file and exit")
	flag.Parse()

	if *showVersion {
		fmt.Printf("ymbk-meter %s\n", version)
		return
	}

	if *wsSync {
		if strings.TrimSpace(*curlCfg) == "" || strings.TrimSpace(*syncCmd) == "" {
			fmt.Fprintln(os.Stderr, "error: -ws-sync requires -curl-cfg and -sync-cmd")
			os.Exit(1)
		}
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()
		sigCh := make(chan os.Signal, 2)
		signal.Notify(sigCh, syscall.SIGINT, syscall.SIGTERM)
		go func() {
			<-sigCh
			cancel()
		}()
		if err := runWSSync(ctx, wsSyncOptions{
			curlCfg:          strings.TrimSpace(*curlCfg),
			syncCmd:          strings.TrimSpace(*syncCmd),
			serverIDOverride: *serverID,
		}); err != nil {
			fmt.Fprintf(os.Stderr, "ws-sync error: %v\n", err)
			os.Exit(1)
		}
		return
	}

	if *tsubasaReport {
		if strings.TrimSpace(*ctrlURL) == "" || strings.TrimSpace(*stateFile) == "" || strings.TrimSpace(*curlCfg) == "" {
			fmt.Fprintln(os.Stderr, "error: -tsubasa-report requires -ctrl-url, -state-file, and -curl-cfg")
			os.Exit(1)
		}
		if err := runTsubasaReport(strings.TrimSpace(*ctrlURL), strings.TrimSpace(*stateFile), strings.TrimSpace(*curlCfg)); err != nil {
			fmt.Fprintf(os.Stderr, "tsubasa-report error: %v\n", err)
			os.Exit(1)
		}
		return
	}

	if *checkConfig {
		cfgPath := strings.TrimSpace(*configFile)
		if cfgPath == "" {
			fmt.Fprintln(os.Stderr, "error: -check requires -config")
			os.Exit(1)
		}
		mg := newManager(context.Background(), cfgPath)
		nodes, err := mg.loadConfig()
		if err != nil {
			fmt.Fprintf(os.Stderr, "config invalid: %v\n", err)
			os.Exit(1)
		}
		fmt.Printf("config ok (%d nodes)\n", len(nodes))
		return
	}

	if cfgPath := strings.TrimSpace(*configFile); cfgPath != "" {
		ctx, cancel := context.WithCancel(context.Background())
		defer cancel()

		mg := newManager(ctx, cfgPath)
		if err := mg.reconcile(); err != nil {
			log.Printf("[config] initial load failed (will retry): %v", err)
		}

		sigCh := make(chan os.Signal, 2)
		signal.Notify(sigCh, syscall.SIGINT, syscall.SIGTERM, syscall.SIGHUP)
		t := time.NewTicker(5 * time.Second)
		defer t.Stop()

		log.Printf("ymbk-meter %s running in multi-node mode (%s)", version, cfgPath)
		for {
			select {
			case <-t.C:
				if err := mg.reconcile(); err != nil {
					log.Printf("[config] reload failed (keeping active listeners): %v", err)
				}
			case sig := <-sigCh:
				if sig == syscall.SIGHUP {
					log.Printf("[config] SIGHUP received, reloading")
					if err := mg.reconcile(); err != nil {
						log.Printf("[config] reload failed: %v", err)
					}
					continue
				}
				log.Printf("shutting down (%v)", sig)
				cancel()
				mg.stopAll()
				return
			}
		}
	}

	pref := normalizeIPPrefer(*ipPrefer)
	resolvedReportURL := resolveReportURL(*reportURL, *reportURLFile)
	if resolvedReportURL == "" {
		resolvedReportURL = strings.TrimSpace(os.Getenv("YMBK_REPORT_URL"))
	}

	m := newMeter(*listen, meterSettings{
		usersFile:        *usersFile,
		reportURL:        resolvedReportURL,
		reportEvery:      time.Duration(*reportSec) * time.Second,
		upstreamAddr:     *upstream,
		ipPrefer:         pref,
		halfCloseTimeout: halfCloseDurationFromSeconds(*halfCloseSec),
	})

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
		t := time.NewTicker(m.getSettings().reportEvery)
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
