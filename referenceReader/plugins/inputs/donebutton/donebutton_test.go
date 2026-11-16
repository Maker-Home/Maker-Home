package donebutton

import (
	"context"
	"encoding/json"
	"sync"
	"testing"
	"time"

	"periph.io/x/conn/v3/gpio"

	"makerhome/referenceReader/plugins"
)

func TestADoneButtonNeedsItsPinAndSaneSettings(t *testing.T) {
	for text, good := range map[string]bool{
		`{"type":"doneButton","pin":"GPIO16"}`:                                            true,
		`{"type":"doneButton","pin":"GPIO16","pressed":"high","debounceMilliseconds":20}`: true,
		`{"type":"doneButton"}`:                                                           false,
		`{"type":"doneButton","pin":"GPIO16","pressed":"down"}`:                           false,
		`{"type":"doneButton","pin":"GPIO16","debounceMilliseconds":5000}`:                false,
		`{"type":"doneButton","pin":"GPIO16","debounce":50}`:                              false,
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

// bouncing is a button whose level follows a script, one level for each read.
type bouncing struct {
	mu     sync.Mutex
	levels []gpio.Level
}

func (b *bouncing) read() gpio.Level {
	b.mu.Lock()
	defer b.mu.Unlock()
	if len(b.levels) == 1 {
		return b.levels[0]
	}
	level := b.levels[0]
	b.levels = b.levels[1:]
	return level
}

func TestEachPressIsOneDoneAndABounceOrAHeldButtonIsNot(t *testing.T) {
	// Released, then a press that bounces, then released, then held from there on.
	button := &bouncing{levels: []gpio.Level{gpio.High, gpio.Low, gpio.Low, gpio.High, gpio.High, gpio.Low}}
	ctx, cancel := context.WithCancel(context.Background())
	events := make(chan plugins.Event, 8)
	done := make(chan error)
	go func() {
		done <- Watch(ctx, Line{Wait: func(time.Duration) bool { time.Sleep(time.Millisecond); return true }, Read: button.read}, gpio.Low, time.Millisecond, events)
	}()
	time.Sleep(100 * time.Millisecond)
	cancel()
	<-done
	close(events)
	count := 0
	for event := range events {
		if !event.Done || event.Credential != "" {
			t.Fatalf("the button reported %+v", event)
		}
		count++
	}
	if count != 2 {
		t.Fatalf("two presses were reported as %d", count)
	}
}

func TestAButtonHeldAsTheReaderStartsIsNoPress(t *testing.T) {
	button := &bouncing{levels: []gpio.Level{gpio.Low}}
	ctx, cancel := context.WithTimeout(context.Background(), 50*time.Millisecond)
	defer cancel()
	events := make(chan plugins.Event, 1)
	_ = Watch(ctx, Line{Wait: func(time.Duration) bool { time.Sleep(time.Millisecond); return true }, Read: button.read}, gpio.Low, 0, events)
	if len(events) != 0 {
		t.Fatal("a held button was reported as a press")
	}
}
