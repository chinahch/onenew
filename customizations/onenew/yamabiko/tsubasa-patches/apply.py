#!/usr/bin/env python3
"""Apply hardened security & MaxClients patches to AFK-in-RL/tsubasa@v313.70.

Fails loudly (non-zero exit) if any expected anchor string is missing.
Usage: python3 apply.py <tsubasa_src_dir> <max_clients>
"""

from __future__ import annotations

import pathlib
import sys


def replace_once(path: pathlib.Path, old: str, new: str, label: str) -> None:
    text = path.read_text(encoding="utf-8")
    count = text.count(old)
    if count != 1:
        raise RuntimeError(
            f"[{label}] expected exactly 1 match in {path}, found {count}:\n{old!r}"
        )
    path.write_text(text.replace(old, new, 1), encoding="utf-8")


def apply_patches(root: pathlib.Path, max_clients: int) -> None:
    if max_clients < 64 or max_clients > 1024:
        raise ValueError(f"max_clients {max_clients} out of safe range [64, 1024]")

    # Patch 1: Expand MaxClients in relay/peers.go
    replace_once(
        root / "relay/peers.go",
        "\tMaxClients = 64\n\tmaxPeers   = MaxClients + 1",
        f"\tMaxClients = {max_clients}\n\tmaxPeers   = MaxClients + 1",
        "patch1:MaxClients",
    )

    # Patch 2: Fix remote 2-packet authenticated crash (e = 1) + FEC repair seed dedup
    replace_once(
        root / "internal/fec/fec.go",
        "\tif k <= 0 || k > MaxGenK || e <= 0 || e > MaxSymE || len(coded) != e {",
        "\tif k <= 0 || k > MaxGenK || e < symLenHdr || e > MaxSymE || len(coded) != e {",
        "patch2:fec.AddRepair",
    )
    replace_once(
        root / "internal/fec/fec.go",
        "func rebuild(have [][]byte, nReps int, repAt func(int) (seed uint32, coded []byte, mixed bool), e int, emit func(idx int, sym []byte)) bool {\n\tvar missBuf [512]int",
        "func rebuild(have [][]byte, nReps int, repAt func(int) (seed uint32, coded []byte, mixed bool), e int, emit func(idx int, sym []byte)) bool {\n\tif e < symLenHdr {\n\t\treturn false\n\t}\n\tvar missBuf [512]int",
        "patch2:fec.rebuild",
    )
    replace_once(
        root / "internal/stream/stripe.go",
        "if k < 1 || k > stripeMax || span >= maxStripeSpan || uint64(k) > span+1 || len(f.data) == 0 || first < c.store.base || first == 0 || !c.setFits(first, first+span) {",
        "if k < 1 || k > stripeMax || span >= maxStripeSpan || uint64(k) > span+1 || len(f.data) < 2 || first < c.store.base || first == 0 || !c.setFits(first, first+span) {",
        "patch2:stripe.onRepair.minlen",
    )
    replace_once(
        root / "internal/stream/stripe.go",
        "\tif set.span != span || set.k != k || len(f.data) != set.e || set.uncut != f.uncut || len(set.repairs) >= 2*k+8 {\n\t\treturn\n\t}\n\tset.repairs = append(set.repairs, recvRepair{f.seed, append([]byte(nil), f.data...)})",
        "\tif set.span != span || set.k != k || len(f.data) != set.e || set.uncut != f.uncut || len(set.repairs) >= 2*k+8 {\n\t\treturn\n\t}\n\tfor _, existing := range set.repairs {\n\t\tif existing.seed == f.seed {\n\t\t\treturn\n\t\t}\n\t}\n\tset.repairs = append(set.repairs, recvRepair{f.seed, append([]byte(nil), f.data...)})",
        "patch2:stripe.onRepair.dedup",
    )

    # Patch 3: Fix SIGHUP handover nil-pointer crash in relay/room.go
    replace_once(
        root / "relay/room.go",
        '\tif st := s.longestGone(); st != nil {\n\t\ts.cfg.logf("memory is short (%d MB in use): the streams of session %d, whose client answers nothing, are given up", used>>20, st.cur.Load().link.ID())\n\t\tst.conn.Close()\n\t}',
        '\tif st := s.longestGone(); st != nil {\n\t\tvar sid uint32\n\t\tif ss := st.cur.Load(); ss != nil && ss.link != nil {\n\t\t\tsid = ss.link.ID()\n\t\t}\n\t\ts.cfg.logf("memory is short (%d MB in use): the streams of session %d, whose client answers nothing, are given up", used>>20, sid)\n\t\tst.conn.Close()\n\t}',
        "patch3:room.makeRoom",
    )
    replace_once(
        root / "relay/room.go",
        "\t\tss := st.cur.Load()\n\t\tif at := ss.heardAt(); (longest == nil || at.Before(heard)) && ss.gone() {",
        "\t\tss := st.cur.Load()\n\t\tif ss == nil {\n\t\t\tcontinue\n\t\t}\n\t\tif at := ss.heardAt(); (longest == nil || at.Before(heard)) && ss.gone() {",
        "patch3:room.longestGone",
    )

    # Patch 4: Harden -streams SSRF (relay/streams.go)
    replace_once(
        root / "relay/streams.go",
        '\t"net/netip"\n\t"strings"\n\t"sync/atomic"',
        '\t"net/netip"\n\t"strings"\n\t"sync"\n\t"sync/atomic"',
        "patch4:streams.imports",
    )
    replace_once(
        root / "relay/streams.go",
        """func refuseLocalTarget(_, address string, _ syscall.RawConn) error {
	ap, err := netip.ParseAddrPort(address)
	if err != nil {
		return err
	}
	a := ap.Addr().Unmap()
	if a.IsLoopback() || a.IsUnspecified() || a.IsLinkLocalUnicast() || a.IsMulticast() {
		return fmt.Errorf("refusing a stream to %v", a)
	}
	return nil
}""",
        """var (
	blockedTargetPrefixes = []netip.Prefix{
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
	localAddrsMu    sync.Mutex
	localAddrsCache map[netip.Addr]struct{}
	localAddrsAt    time.Time
)

func localHostAddrs() map[netip.Addr]struct{} {
	localAddrsMu.Lock()
	defer localAddrsMu.Unlock()
	if localAddrsCache != nil && time.Since(localAddrsAt) < 30*time.Second {
		return localAddrsCache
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
	localAddrsCache = m
	localAddrsAt = time.Now()
	return m
}

func refuseLocalTarget(_, address string, _ syscall.RawConn) error {
	ap, err := netip.ParseAddrPort(address)
	if err != nil {
		return err
	}
	a := ap.Addr().Unmap()
	if !a.IsValid() || !a.IsGlobalUnicast() || a.IsLoopback() || a.IsPrivate() ||
		a.IsUnspecified() || a.IsLinkLocalUnicast() || a.IsLinkLocalMulticast() || a.IsMulticast() {
		return fmt.Errorf("refusing a stream to %v", a)
	}
	for _, p := range blockedTargetPrefixes {
		if p.Contains(a) {
			return fmt.Errorf("refusing a stream to %v", a)
		}
	}
	if _, own := localHostAddrs()[a]; own {
		return fmt.Errorf("refusing a stream to %v (local host address)", a)
	}
	return nil
}""",
        "patch4:streams.refuseLocalTarget",
    )

    # Patch 5: Fix TypeProbeReq synchronous amplification & recvLoop freeze
    replace_once(
        root / "relay/relay.go",
        "\treclaimed atomic.Int64  // when its inner addresses were last looked for elsewhere (reclaim)",
        "\treclaimed atomic.Int64  // when its inner addresses were last looked for elsewhere (reclaim)\n\tlastProbe atomic.Int64  // rate-limit TypeProbeReq responses per session",
        "patch5:relay.lastProbeField",
    )
    replace_once(
        root / "relay/relay.go",
        """func (s *Server) respondProbeReq(ss *serverSession, gen uint32, specs []frame.ProbeSpec) {
	peer, _ := ss.snapshot()
	if peer == nil {
		return
	}
	for _, size := range probeSizes(specs) {
		wire, err := ss.link.EncodeProbe(gen, size)
		if err != nil {
			continue
		}
		if _, err := s.writeTo(ss, wire, peer); err != nil {
			return
		}
	}
}""",
        """const maxProbeBurst = 32

func (s *Server) respondProbeReq(ss *serverSession, gen uint32, specs []frame.ProbeSpec) {
	peer, _ := ss.snapshot()
	if peer == nil {
		return
	}
	now := time.Now().UnixNano()
	prev := ss.lastProbe.Load()
	if prev > 0 && now-prev < int64(200*time.Millisecond) {
		return
	}
	if !ss.lastProbe.CompareAndSwap(prev, now) {
		return
	}
	maxWire := s.cfg.MaxWire
	if maxWire <= 0 || maxWire > 1600 {
		maxWire = 1600
	}
	sent := 0
	for _, size := range probeSizes(specs) {
		if sent >= maxProbeBurst {
			break
		}
		if size <= 0 || size > maxWire {
			continue
		}
		wire, err := ss.link.EncodeProbe(gen, size)
		if err != nil {
			continue
		}
		if _, err := s.writeTo(ss, wire, peer); err != nil {
			return
		}
		sent++
	}
}""",
        "patch5:relay.respondProbeReq",
    )
    replace_once(
        root / "relay/probeorder.go",
        """func probeSizes(specs []frame.ProbeSpec) []int {
	var sizes []int
	for _, sp := range specs {
		for i := 0; i < int(sp.Count); i++ {
			sizes = append(sizes, int(sp.Size))
		}
	}
	mrand.Shuffle(len(sizes), func(i, j int) { sizes[i], sizes[j] = sizes[j], sizes[i] })
	return sizes
}""",
        """const maxProbeSizes = 64

func probeSizes(specs []frame.ProbeSpec) []int {
	var sizes []int
	for _, sp := range specs {
		for i := 0; i < int(sp.Count); i++ {
			if len(sizes) >= maxProbeSizes {
				mrand.Shuffle(len(sizes), func(i, j int) { sizes[i], sizes[j] = sizes[j], sizes[i] })
				return sizes
			}
			sizes = append(sizes, int(sp.Size))
		}
	}
	mrand.Shuffle(len(sizes), func(i, j int) { sizes[i], sizes[j] = sizes[j], sizes[i] })
	return sizes
}""",
        "patch5:probeorder.cap",
    )

    # Patch 6A: Bomb A — frame.Reassembler bounds (64 msgs, 2 MiB max bytes)
    replace_once(
        root / "internal/frame/reasm.go",
        """type Reassembler struct {
	msgs map[uint16]*partial
	cap  int
}""",
        """const maxReasmBytes = 2 << 20

type Reassembler struct {
	msgs  map[uint16]*partial
	cap   int
	held  int
	bytes int
}""",
        "patch6a:reasm.struct",
    )
    replace_once(
        root / "internal/frame/reasm.go",
        """func NewReassembler(maxInFlight int) *Reassembler {
	if maxInFlight <= 0 {
		maxInFlight = 512
	}
	return &Reassembler{msgs: make(map[uint16]*partial), cap: maxInFlight}
}""",
        """func NewReassembler(maxInFlight int) *Reassembler {
	if maxInFlight <= 0 {
		maxInFlight = 64
	}
	return &Reassembler{msgs: make(map[uint16]*partial), cap: maxInFlight, bytes: maxReasmBytes}
}""",
        "patch6a:reasm.new",
    )
    replace_once(
        root / "internal/frame/reasm.go",
        """\tif f.Total == 0 {
		// An empty datagram is complete by itself. Drop an older incomplete
		// message with the same wrapped MsgID so it cannot remain resident until
		// an unrelated capacity eviction.
		delete(r.msgs, f.MsgID)
		return []byte{}, true
	}
	p := r.msgs[f.MsgID]
	if p == nil || p.seq != f.Seq || len(p.buf) != int(f.Total) {
		// New message, or a msgID reused after wrap. Seq is part of the partial
		// identity so stale fragments cannot mix into a fresh same-size message.
		p = &partial{
			seq:     f.Seq,
			buf:     make([]byte, f.Total),
			covered: make([]bool, f.Total),
		}
		r.msgs[f.MsgID] = p
		r.evict()
	}""",
        """\tif f.Total == 0 {
		// An empty datagram is complete by itself. Drop an older incomplete
		// message with the same wrapped MsgID so it cannot remain resident until
		// an unrelated capacity eviction.
		if old := r.msgs[f.MsgID]; old != nil {
			r.held -= len(old.buf) + len(old.covered)
			delete(r.msgs, f.MsgID)
		}
		return []byte{}, true
	}
	p := r.msgs[f.MsgID]
	if p == nil || p.seq != f.Seq || len(p.buf) != int(f.Total) {
		// New message, or a msgID reused after wrap. Seq is part of the partial
		// identity so stale fragments cannot mix into a fresh same-size message.
		if p != nil {
			r.held -= len(p.buf) + len(p.covered)
			delete(r.msgs, f.MsgID)
		}
		p = &partial{
			seq:     f.Seq,
			buf:     make([]byte, f.Total),
			covered: make([]bool, f.Total),
		}
		r.msgs[f.MsgID] = p
		r.held += len(p.buf) + len(p.covered)
		r.evict()
	}""",
        "patch6a:reasm.push",
    )
    replace_once(
        root / "internal/frame/reasm.go",
        """\tif p.got >= int(f.Total) {
		delete(r.msgs, f.MsgID)
		return p.buf, true
	}
	return nil, false
}

// evict drops arbitrary incomplete messages until under the cap.
func (r *Reassembler) evict() {
	for len(r.msgs) > r.cap {
		for id := range r.msgs {
			delete(r.msgs, id)
			break
		}
	}
}""",
        """\tif p.got >= int(f.Total) {
		r.held -= len(p.buf) + len(p.covered)
		delete(r.msgs, f.MsgID)
		return p.buf, true
	}
	return nil, false
}

// evict drops arbitrary incomplete messages until under count and byte caps.
func (r *Reassembler) evict() {
	for len(r.msgs) > r.cap || (r.bytes > 0 && r.held > r.bytes && len(r.msgs) > 1) {
		for id, old := range r.msgs {
			r.held -= len(old.buf) + len(old.covered)
			delete(r.msgs, id)
			break
		}
	}
}""",
        "patch6a:reasm.evict",
    )

    # Patch 6B: Bomb B — lower maxRecvSpan in internal/stream/stripe.go
    replace_once(
        root / "internal/stream/stripe.go",
        "\tmaxRecvSpan = 1 << 18 // packet numbers above the watermark a receiver keeps track of",
        "\tmaxRecvSpan = 1 << 15 // packet numbers above the watermark a receiver keeps track of",
        "patch6b:stripe.maxRecvSpan",
    )

    # Patch 6C: Bomb C — lower maxDatagramsYet & cap phantom unopened datagram streams
    replace_once(
        root / "internal/stream/datagram.go",
        "\tmaxDatagramsYet  = 128 << 10             // and before anybody has asked for one",
        "\tmaxDatagramsYet  = 8 << 10               // and before anybody has asked for one",
        "patch6c:datagram.maxDatagramsYet",
    )
    replace_once(
        root / "internal/stream/datagram.go",
        """func (c *Conn) Datagram(stream uint64, p []byte) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if s, _ := c.peerStreamLocked(stream); s != nil {
		if c.dgRecv++; s.pushDatagram(p) {
			c.dgOverrun++
		}
	}
}""",
        """const maxDatagramUnopenedStreams = 32

func (c *Conn) Datagram(stream uint64, p []byte) {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.streams[stream] == nil {
		unopened := 0
		for _, existing := range c.streams {
			if existing.addr == "" {
				unopened++
				if unopened >= maxDatagramUnopenedStreams {
					return
				}
			}
		}
	}
	if s, _ := c.peerStreamLocked(stream); s != nil {
		if c.dgRecv++; s.pushDatagram(p) {
			c.dgOverrun++
		}
	}
}""",
        "patch6c:datagram.capPhantom",
    )

    # Patch 6D: Per-user active session cap in relay/relay.go (adopt)
    replace_once(
        root / "relay/relay.go",
        """\ts.mu.Lock()
	if _, exists := s.sessions[l.ID()]; exists || s.leaves.Load() {
		s.mu.Unlock()
		_ = up.Close()
		if exists {
			s.cfg.logf("session id collision %d; rejecting new handshake", l.ID())
		}
		return
	}
	s.sessions[l.ID()] = ss
	s.reaper.In(s.cfg.idle(), s.reap)
	s.mu.Unlock()""",
        """\tconst maxSessionsPerKey = 16
	var evicted []*serverSession
	s.mu.Lock()
	if _, exists := s.sessions[l.ID()]; exists || s.leaves.Load() {
		s.mu.Unlock()
		_ = up.Close()
		if exists {
			s.cfg.logf("session id collision %d; rejecting new handshake", l.ID())
		}
		return
	}
	if w.key != nil {
		for {
			count := 0
			var victimID uint32
			var victim *serverSession
			for sid, cur := range s.sessions {
				if cur.key != w.key {
					continue
				}
				count++
				if victim == nil {
					victimID, victim = sid, cur
					continue
				}
				curGone := cur.gone()
				vicGone := victim.gone()
				if (curGone && !vicGone) || (curGone == vicGone && cur.born < victim.born) {
					victimID, victim = sid, cur
				}
			}
			if count < maxSessionsPerKey || victim == nil {
				break
			}
			delete(s.sessions, victimID)
			evicted = append(evicted, victim)
		}
	}
	s.sessions[l.ID()] = ss
	s.reaper.In(s.cfg.idle(), s.reap)
	s.mu.Unlock()
	for _, old := range evicted {
		s.closeSession(old)
		s.cfg.logf("session %d evicted (per-user limit %d reached for %s)", old.link.ID(), maxSessionsPerKey, w.key.who())
	}""",
        "patch6d:relay.maxSessionsPerKey",
    )

    # Patch 6E: Sane server stream limits (MaxStreams + ConnWindow + SendBuffer + SendTotal)
    replace_once(
        root / "relay/streams.go",
        "\t\tStreamWindow: s.cfg.StreamWindow,\n\t\tConnWindow:   s.cfg.ConnWindow,",
        "\t\tMaxStreams:   512,\n\t\tStreamWindow: s.cfg.StreamWindow,\n\t\tConnWindow:   s.cfg.ConnWindow,",
        "patch6e:streams.MaxStreams",
    )
    replace_once(
        root / "cmd/tsubasa-tun/main.go",
        """\t\tif cfg.ConnWindow == 0 {
			cfg.ConnWindow = uint64(min(64<<20, debug.SetMemoryLimit(-1)/4))
		}""",
        """\t\tif cfg.ConnWindow == 0 {
			cfg.ConnWindow = uint64(min(16<<20, debug.SetMemoryLimit(-1)/8))
		}
		if cfg.StreamSendBuffer == 0 {
			cfg.StreamSendBuffer = 1 << 20
		}
		if cfg.StreamSendTotal == 0 {
			cfg.StreamSendTotal = 16 << 20
		}""",
        "patch6e:main.streamLimits",
    )

    # Patch 6F: Throttle crypto.Responder.once map scan & cap seen map
    replace_once(
        root / "crypto/crypto.go",
        "\tmu   sync.Mutex\n\tseen map[[pubSize]byte]taken // by ephC, for handshake replay rejection",
        "\tmu        sync.Mutex\n\tseen      map[[pubSize]byte]taken // by ephC, for handshake replay rejection\n\tlastPrune int64",
        "patch6f:crypto.lastPrune",
    )
    replace_once(
        root / "crypto/crypto.go",
        """\tfor k, t := range r.seen { // opportunistic prune
		if now-t.at > 2*maxSkewS {
			delete(r.seen, k)
		} else if t.began != nil && now-t.at > answeredFor {
			r.seen[k] = taken{at: t.at}
		}
	}
	r.seen[[pubSize]byte(ephC)] = taken{now, b}""",
        """\tif now-r.lastPrune >= 5 || len(r.seen) > 4096 {
		r.lastPrune = now
		for k, t := range r.seen { // throttled prune
			if now-t.at > 2*maxSkewS {
				delete(r.seen, k)
			} else if t.began != nil && now-t.at > answeredFor {
				r.seen[k] = taken{at: t.at}
			}
		}
	}
	if len(r.seen) >= 16384 {
		return nil, ErrReplay
	}
	r.seen[[pubSize]byte(ephC)] = taken{now, b}""",
        "patch6f:crypto.once",
    )

    # Patch 6G: Cap pre-auth PortSet.via map
    replace_once(
        root / "relay/ports.go",
        """\tp.mu.Lock()
	p.via[flow] = portVia{sock: uint8(sock), sure: sure || (ok && v.sure && int(v.sock) == sock), at: now}
	p.known.Store(int32(len(p.via)))
	p.mu.Unlock()""",
        """\tconst maxViaUnauth = 8192
	p.mu.Lock()
	if !sure && !ok && len(p.via) >= maxViaUnauth {
		p.mu.Unlock()
		p.old.In(time.Second, p.pruneNow)
		return
	}
	p.via[flow] = portVia{sock: uint8(sock), sure: sure || (ok && v.sure && int(v.sock) == sock), at: now}
	p.known.Store(int32(len(p.via)))
	p.mu.Unlock()""",
        "patch6g:ports.viaCap",
    )

    # Patch 7: FakeTCP lookSegment trialGate protection + SegAcceptor oldest-unanswered eviction
    replace_once(
        root / "relay/look.go",
        """func (s *Server) lookSegment(ctx context.Context, pkt []byte, addr *net.UDPAddr, f *faketcpServerConn) {
	o := s.segLook.Offer(f.came(), pkt)
	switch o.Verdict {
	case mimic.SegNotOurs:
		if n, due := s.keys.failed.count(time.Now()); due {""",
        """func (s *Server) lookSegment(ctx context.Context, pkt []byte, addr *net.UDPAddr, f *faketcpServerConn) {
	start := time.Now()
	if !s.keys.gate.open(start) {
		if _, _, known := s.hinted(addr.AddrPort()); !known {
			f.strange()
			return
		}
	}
	o := s.segLook.Offer(f.came(), pkt)
	switch o.Verdict {
	case mimic.SegNotOurs:
		s.keys.gate.spent(time.Since(start), time.Now())
		if n, due := s.keys.failed.count(time.Now()); due {""",
        "patch7:look.lookSegmentGate",
    )
    replace_once(
        root / "internal/mimic/tlsseg.go",
        """		if len(a.flights) >= acceptorMaxFlights {
			for addr, old := range a.flights {
				if now.Sub(old.born) > acceptorRemember {
					delete(a.flights, addr)
				}
			}
			if len(a.flights) >= acceptorMaxFlights {
				return SegOffered{Verdict: SegWait}
			}
		}""",
        """		if len(a.flights) >= acceptorMaxFlights {
			var oldest netip.AddrPort
			var oldestBorn time.Time
			found := false
			for addr, old := range a.flights {
				if now.Sub(old.born) > acceptorRemember {
					delete(a.flights, addr)
					continue
				}
				if old.answer == nil && (!found || old.born.Before(oldestBorn)) {
					oldest, oldestBorn, found = addr, old.born, true
				}
			}
			if len(a.flights) >= acceptorMaxFlights {
				if !found {
					return SegOffered{Verdict: SegWait}
				}
				delete(a.flights, oldest)
			}
		}""",
        "patch7:tlsseg.evictUnanswered",
    )

    # Patch 8: -look-site name@ip:port support for watchSite() flight cloning
    replace_once(
        root / "relay/look.go",
        '\t"slices"\n\t"sync"',
        '\t"slices"\n\t"strings"\n\t"sync"',
        "patch8:look.imports",
    )
    replace_once(
        root / "relay/look.go",
        """\tif s.cfg.LookTarget != "" {
		ua, err := net.ResolveUDPAddr("udp", s.cfg.LookTarget)
		if err != nil {
			return fmt.Errorf("relay: the look's target %q: %w", s.cfg.LookTarget, err)
		}
		lk.sites[""] = &lookSite{}
		lk.stand(ctx, lk.sites[""], "", s.cfg.LookTarget, unmapped(ua.AddrPort()))
	}""",
        """\tif s.cfg.LookTarget != "" {
		siteHostPort, dialAddr := ParseLookTarget(s.cfg.LookTarget)
		ua, err := net.ResolveUDPAddr("udp", dialAddr)
		if err != nil {
			return fmt.Errorf("relay: the look's target %q: %w", s.cfg.LookTarget, err)
		}
		lk.sites[""] = &lookSite{}
		lk.stand(ctx, lk.sites[""], "", siteHostPort, unmapped(ua.AddrPort()))
	}""",
        "patch8:look.startLook",
    )
    replace_once(
        root / "relay/look.go",
        "// maxSites is how many sites a server stands for at once.\nconst maxSites = 16",
        """// ParseLookTarget splits an optional "sni-host@dial-ip:port" look target into
// (siteHostPort, dialAddr). Plain "host:port" inputs return (raw, raw).
func ParseLookTarget(raw string) (siteHostPort, dialAddr string) {
	if sni, addr, ok := strings.Cut(raw, "@"); ok && sni != "" && addr != "" {
		_, port, err := net.SplitHostPort(addr)
		if err != nil || port == "" {
			port = "443"
		}
		return net.JoinHostPort(sni, port), addr
	}
	return raw, raw
}

// maxSites is how many sites a server stands for at once.
const maxSites = 16""",
        "patch8:look.ParseLookTarget",
    )
    replace_once(
        root / "cmd/tsubasa-tun/main.go",
        """\t\tif *lookSite != "" {
			if _, err := net.ResolveUDPAddr("udp", *lookSite); err != nil {
				anew.Fatalf("tsubasa-tun: -look-site: %v", err)
			}
		}""",
        """\t\tif *lookSite != "" {
			_, dialAddr := relay.ParseLookTarget(*lookSite)
			if _, err := net.ResolveUDPAddr("udp", dialAddr); err != nil {
				anew.Fatalf("tsubasa-tun: -look-site: %v", err)
			}
		}""",
        "patch8:main.lookSite",
    )
    replace_once(
        root / "cmd/tsubasa-tun/link.go",
        '\t"github.com/AFK-in-RL/tsubasa/netcfg"\n\t"github.com/AFK-in-RL/tsubasa/subscribe"',
        '\t"github.com/AFK-in-RL/tsubasa/netcfg"\n\t"github.com/AFK-in-RL/tsubasa/relay"\n\t"github.com/AFK-in-RL/tsubasa/subscribe"',
        "patch8:link.imports",
    )
    replace_once(
        root / "cmd/tsubasa-tun/link.go",
        "\t\tnode.SNI, _, _ = net.SplitHostPort(s.lookSite)",
        "\t\tsiteHostPort, _ := relay.ParseLookTarget(s.lookSite)\n\t\tnode.SNI, _, _ = net.SplitHostPort(siteHostPort)",
        "patch8:link.lookSite",
    )

    print(f"All 8 patch groups applied cleanly (MaxClients={max_clients}).")


def main() -> int:
    if len(sys.argv) != 3:
        print(f"Usage: {sys.argv[0]} <tsubasa_src_dir> <max_clients>", file=sys.stderr)
        return 2
    apply_patches(pathlib.Path(sys.argv[1]), int(sys.argv[2]))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
