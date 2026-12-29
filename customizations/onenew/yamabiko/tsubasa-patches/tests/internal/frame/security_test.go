package frame

import "testing"

func TestSecurityReassemblerByteCap(t *testing.T) {
	r := NewReassembler(0)
	if r.cap != 64 {
		t.Fatalf("expected default cap 64, got %d", r.cap)
	}
	for i := 0; i < 500; i++ {
		f := Frame{
			Type:  TypeFrag,
			Seq:   uint32(i + 1),
			MsgID: uint16(i + 1),
			Off:   0,
			Total: 65535,
			Data:  []byte{0x41},
		}
		r.Push(f)
		if r.held > maxReasmBytes {
			t.Fatalf("held bytes %d exceeded cap %d at iter %d", r.held, maxReasmBytes, i)
		}
	}
}
