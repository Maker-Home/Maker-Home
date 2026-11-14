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
		`{"kind":"keyboardScanner","path":"/dev/input/by-id/x"}`:               true,
		`{"kind":"keyboardScanner"}`:                                           false,
		`{"kind":"keyboardScanner","path":"/dev/input/by-id/x","layout":"uk"}`: false,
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
