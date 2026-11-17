package keyboardscanner

import (
	"bytes"
	"context"
	"encoding/binary"
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func key(code uint16, value uint32) []byte {
	raw := make([]byte, eventSize)
	binary.LittleEndian.PutUint16(raw[16:], typeKey)
	binary.LittleEndian.PutUint16(raw[18:], code)
	binary.LittleEndian.PutUint32(raw[20:], value)
	return raw
}

func press(code uint16) []byte { return append(key(code, 1), key(code, 0)...) }

func TestKeyPressesBecomeTheCodeWithShiftKept(t *testing.T) {
	var typed bytes.Buffer
	typed.Write(press(50))         // m
	typed.Write(key(keyShiftL, 1)) // shift down
	typed.Write(press(48))         // B
	typed.Write(press(12))         // _
	typed.Write(key(keyShiftL, 0)) // shift up
	typed.Write(press(12))         // -
	typed.Write(press(52))         // .
	typed.Write(press(2))          // 1
	typed.Write(press(keyEnter))
	events := make(chan plugins.Event, 2)
	_ = Read(context.Background(), &typed, events)
	close(events)
	got := <-events
	if got.Credential != "mB_-.1" {
		t.Fatalf("got %q", got.Credential)
	}
}

func TestTheScannersKeyboardIsNeededAndNoOtherWord(t *testing.T) {
	for text, good := range map[string]bool{
		`{"type":"keyboardScanner","path":"/dev/input/by-id/x"}`:               true,
		`{"type":"keyboardScanner"}`:                                           false,
		`{"type":"keyboardScanner","path":"/dev/input/by-id/x","layout":"uk"}`: false,
	} {
		block, err := plugins.ParseBlock(json.RawMessage(text))
		if err != nil {
			t.Fatal(err)
		}
		if _, err := read(block); (err == nil) != good {
			t.Errorf("%s: %v", text, err)
		}
	}
}

// aBadge is a phone badge's form at its full length: mb.v1., two parts of letters of both cases,
// digits, dashes and underscores, and the dot between them, 168 characters in all.
func aBadge() string {
	const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_"
	part := func(n, from int) string {
		var b []byte
		for i := range n {
			b = append(b, alphabet[(from+i*7)%len(alphabet)])
		}
		return string(b)
	}
	return "mb.v1." + part(100, 0) + "." + part(61, 3)
}

func TestABadgeTypedByTheScannerIsTheCodeWholeAndUnchanged(t *testing.T) {
	badge := aBadge()
	if len(badge) != 168 {
		t.Fatalf("the badge is %d characters", len(badge))
	}
	var typed bytes.Buffer
	for _, c := range []byte(badge) {
		if code := bytes.IndexByte([]byte(plain), c); code > 0 {
			typed.Write(press(uint16(code)))
			continue
		}
		code := bytes.IndexByte([]byte(shifted), c)
		if code <= 0 {
			t.Fatalf("%q has no key", c)
		}
		typed.Write(key(keyShiftL, 1))
		typed.Write(press(uint16(code)))
		typed.Write(key(keyShiftL, 0))
	}
	typed.Write(press(keyEnter))
	events := make(chan plugins.Event, 2)
	_ = Read(context.Background(), &typed, events)
	close(events)
	if got := <-events; got.Credential != badge {
		t.Fatalf("got %q, want %q", got.Credential, badge)
	}
}
