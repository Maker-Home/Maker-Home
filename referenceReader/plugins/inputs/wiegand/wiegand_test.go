package wiegand

import (
	"context"
	"os"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// frame is an H10301 frame for a facility and a card, with its parity bits set, or set wrong where
// asked.
func frame(facility, card uint32, wrongParity bool) []byte {
	bits := make([]byte, 26)
	data := facility<<16 | card
	for i := range 24 {
		bits[1+i] = byte(data >> (23 - i) & 1)
	}
	bits[0] = byte(ones(bits[1:13]) % 2)
	bits[25] = byte(1 - ones(bits[13:25])%2)
	if wrongParity {
		bits[25] ^= 1
	}
	return bits
}

func TestA26BitCardIsItsFacilityThenItsCardInFiveDigits(t *testing.T) {
	for _, c := range []struct {
		facility, card uint32
		want           string
	}{{123, 45678, "12345678"}, {123, 4567, "12304567"}, {7, 12, "700012"}, {255, 65535, "25565535"}} {
		if got, problem := Decode(frame(c.facility, c.card, false)); problem != "" || got != c.want {
			t.Fatalf("%d-%d: got %q, %q", c.facility, c.card, got, problem)
		}
	}
}

func TestAMisreadCardIsDropped(t *testing.T) {
	if _, problem := Decode(frame(123, 45678, true)); problem == "" {
		t.Fatal("a frame with a wrong parity bit was taken")
	}
	first := frame(123, 45678, false)
	first[0] ^= 1
	if _, problem := Decode(first); problem == "" {
		t.Fatal("a frame with a wrong first parity bit was taken")
	}
}

func TestAnotherLengthIsTheNumberItsBitsMakeAndNoiseIsNot(t *testing.T) {
	if got, problem := Decode([]byte{1, 0, 1, 1, 0}); problem != "" || got != "22" {
		t.Fatalf("got %q, %q", got, problem)
	}
	if _, problem := Decode([]byte{1, 0}); problem == "" {
		t.Fatal("two bits were taken as a card")
	}
	if _, problem := Decode(make([]byte, 65)); problem == "" {
		t.Fatal("65 bits were taken as a card")
	}
}

// pulses feeds Read the bits of each frame, then a wait that runs out, as a reader sends them.
func pulses(frames ...[]byte) func(time.Duration) (int, error) {
	var queue []int
	for _, f := range frames {
		for _, bit := range f {
			queue = append(queue, int(bit))
		}
		queue = append(queue, -2)
	}
	return func(time.Duration) (int, error) {
		if len(queue) == 0 {
			time.Sleep(time.Millisecond)
			return 0, os.ErrDeadlineExceeded
		}
		next := queue[0]
		queue = queue[1:]
		if next == -2 {
			return 0, os.ErrDeadlineExceeded
		}
		return next, nil
	}
}

func TestFramesAreSplitByTheGapAndAMisreadOneSendsNothing(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	events := make(chan plugins.Event, 4)
	done := make(chan error, 1)
	go func() {
		done <- Read(ctx, pulses(frame(1, 2, false), frame(9, 9, true), frame(3, 4, false)), 25*time.Millisecond, nil, events)
	}()
	for _, want := range []string{"100002", "300004"} {
		select {
		case got := <-events:
			if got.Credential != want {
				t.Fatalf("got %q, want %q", got.Credential, want)
			}
		case <-time.After(time.Second):
			t.Fatal("no card came")
		}
	}
	cancel()
	<-done
	if len(events) != 0 {
		t.Fatal("a misread frame was sent")
	}
}

func TestSettingsAreCheckedBeforeAnythingIsOpened(t *testing.T) {
	for _, block := range []string{
		`{"type":"wiegand","d1":"GPIO7"}`,
		`{"type":"wiegand","d0":"GPIO4","d1":"GPIO4"}`,
		`{"type":"wiegand","d0":"GPIO4","d1":"GPIO7","number":"card"}`,
		`{"type":"wiegand","d0":"GPIO4","d1":"GPIO7","frameGapMilliseconds":900}`,
	} {
		if _, err := read(parse(t, block)); err == nil {
			t.Fatalf("%s was taken", block)
		}
	}
	if _, err := read(parse(t, `{"type":"wiegand","d0":"GPIO4","d1":"GPIO7"}`)); err != nil {
		t.Fatal(err)
	}
}

func parse(t *testing.T, text string) plugins.Block {
	t.Helper()
	block, err := plugins.ParseBlock([]byte(text))
	if err != nil {
		t.Fatal(err)
	}
	return block
}
