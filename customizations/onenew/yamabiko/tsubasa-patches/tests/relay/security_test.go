package relay

import (
	"net/netip"
	"testing"

	"github.com/AFK-in-RL/tsubasa/internal/frame"
	rstream "github.com/AFK-in-RL/tsubasa/internal/stream"
)

func TestSecurityRefuseLocalTarget(t *testing.T) {
	blocked := []string{
		"127.0.0.1:19401",
		"[::1]:19401",
		"[::ffff:127.0.0.1]:19401",
		"10.9.0.1:18001",
		"10.0.0.5:80",
		"172.17.0.1:80",
		"192.168.1.1:80",
		"100.100.100.200:80",
		"169.254.169.254:80",
		"[fd00:ec2::254]:80",
		"[fe80::1]:80",
		"0.0.0.0:80",
		"224.0.0.1:53",
		"198.18.0.1:443",
		"240.0.0.1:443",
	}
	for _, addr := range blocked {
		if err := refuseLocalTarget("tcp", addr, nil); err == nil {
			t.Errorf("expected %s to be blocked by refuseLocalTarget", addr)
		}
	}
	allowed := []string{
		"1.1.1.1:443",
		"8.8.8.8:53",
		"[2606:4700:4700::1111]:443",
	}
	for _, addr := range allowed {
		ap := netip.MustParseAddrPort(addr)
		if _, own := localHostAddrs()[ap.Addr().Unmap()]; own {
			continue
		}
		if err := refuseLocalTarget("tcp", addr, nil); err != nil {
			t.Errorf("expected %s to be allowed, got: %v", addr, err)
		}
	}
}

func TestSecurityProbeSizesCap(t *testing.T) {
	specs := make([]frame.ProbeSpec, 10)
	for i := range specs {
		specs[i] = frame.ProbeSpec{Size: 1200, Count: 255}
	}
	sizes := probeSizes(specs)
	if len(sizes) != maxProbeSizes {
		t.Fatalf("expected probeSizes capped at %d, got %d", maxProbeSizes, len(sizes))
	}
}

func TestSecurityParseLookTarget(t *testing.T) {
	site, dial := ParseLookTarget("www.dell.com@127.0.0.1:28008")
	if site != "www.dell.com:28008" || dial != "127.0.0.1:28008" {
		t.Fatalf("got (%q, %q), want (www.dell.com:28008, 127.0.0.1:28008)", site, dial)
	}
	site, dial = ParseLookTarget("nobrand.chinaone.ggff.net@127.0.0.1:8443")
	if site != "nobrand.chinaone.ggff.net:8443" || dial != "127.0.0.1:8443" {
		t.Fatalf("got (%q, %q)", site, dial)
	}
	site, dial = ParseLookTarget("www.dell.com:443")
	if site != "www.dell.com:443" || dial != "www.dell.com:443" {
		t.Fatalf("got (%q, %q)", site, dial)
	}
}

func TestSecurityLongestGoneSkipsNilCur(t *testing.T) {
	c := rstream.New(rstream.Config{})
	defer c.Close()
	s := &Server{
		streamConns: map[streamKey]*serverStreams{
			{token: 1}: {conn: c}, // thawed stream with cur == nil
		},
	}
	if got := s.longestGone(); got != nil {
		t.Fatalf("expected nil from longestGone when cur is nil, got %v", got)
	}
}
