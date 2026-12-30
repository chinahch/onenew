package mimic

import (
	"net/netip"
	"testing"
	"time"
)

func TestSecuritySegAcceptorEvictsUnanswered(t *testing.T) {
	now := time.Unix(1700000000, 0)
	srv := NewServer([][]byte{make([]byte, 32)}, DefaultShape)
	acc := NewSegAcceptor(srv, func() time.Time { return now })

	for i := 0; i < acceptorMaxFlights; i++ {
		addr := netip.AddrPortFrom(netip.AddrFrom4([4]byte{192, 0, 2, byte(i & 0xff)}), uint16(10000+(i>>8)))
		acc.flights[addr] = &segFlight{told: told{born: now.Add(time.Duration(i) * time.Microsecond)}}
	}
	if len(acc.flights) != acceptorMaxFlights {
		t.Fatalf("expected %d flights, got %d", acceptorMaxFlights, len(acc.flights))
	}
	oldest := netip.AddrPortFrom(netip.AddrFrom4([4]byte{192, 0, 2, 0}), 10000)
	fresh := netip.AddrPortFrom(netip.AddrFrom4([4]byte{198, 51, 100, 1}), 44321)
	// Valid partial TLS ClientHello record (ContentType 0x16, version 0x0301, record len 512, hs type 1, hs len 508)
	hello := make([]byte, 100)
	copy(hello, []byte{0x16, 0x03, 0x01, 0x02, 0x00, 0x01, 0x00, 0x01, 0xfc})
	out := acc.Offer(SegFrom{Addr: fresh, At: 0}, hello, -1)
	if out.Verdict != SegWait {
		t.Fatalf("expected SegWait for partial ClientHello, got %v", out.Verdict)
	}
	if _, stillThere := acc.flights[oldest]; stillThere {
		t.Fatal("expected oldest unanswered flight to be evicted")
	}
	if _, added := acc.flights[fresh]; !added {
		t.Fatal("expected fresh flight to be admitted after eviction")
	}
}
