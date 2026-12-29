package fec

import "testing"

func TestSecurityRejectsTinySymbolE1(t *testing.T) {
	dec := NewDecoder(0)
	// Must NOT panic with e=1 (below symLenHdr=2).
	if rec := dec.AddRepair(RepairMeta{Gen: 1, K: 2, E: 1, Seed: 7}, []byte{0x42}); len(rec) != 0 {
		t.Fatalf("expected no recovery for e=1, got %d", len(rec))
	}
	// Direct rebuild call with e=1 must return false instead of panicking.
	have := [][]byte{[]byte{0xaa, 0xbb}, nil}
	ok := rebuild(have, 1, func(int) (uint32, []byte, bool) {
		return 1, []byte{0x11}, false
	}, 1, func(int, []byte) {
		t.Fatal("emit must not be called for e=1")
	})
	if ok {
		t.Fatal("expected rebuild to return false for e=1")
	}
}
