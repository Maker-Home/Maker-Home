// Package donebutton is the input doneButton: a push button on one of the Pi's pins that a person
// presses when they have finished with a device, which ends their session. It reports a press of Done
// and never a credential. Pressed is the level the pin reads while the button is held: low, the
// default, for a button wired to ground, which the pin's pull-up holds high otherwise; high for one
// wired to 3.3 V. DebounceMilliseconds is how long the pin must settle after it changes before it is
// read, 50 when left out:
//
//	{"type": "doneButton", "pin": "GPIO16", "pressed": "low", "debounceMilliseconds": 50}
package donebutton

import (
	"context"
	"fmt"
	"time"

	"periph.io/x/conn/v3/gpio"

	"makerhome/referenceReader/internal/pins"
	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterInput("doneButton", read) }

type settings struct {
	Pin                  string `json:"pin"`
	Pressed              string `json:"pressed"`
	DebounceMilliseconds int    `json:"debounceMilliseconds"`
}

func read(block plugins.Block) (plugins.MakeInput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Pin == "" {
		problems.Add("pin is missing: it is the button's pin, such as GPIO16")
	}
	if s.Pressed != "" && s.Pressed != "low" && s.Pressed != "high" {
		problems.Add("%q is not a level for pressed: it is low or high", s.Pressed)
	}
	if s.DebounceMilliseconds < 0 || s.DebounceMilliseconds > 1000 {
		problems.Add("debounceMilliseconds is %d, and must be from 0 to 1000", s.DebounceMilliseconds)
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	if s.DebounceMilliseconds == 0 {
		s.DebounceMilliseconds = 50
	}
	input := &Input{Pin: s.Pin, PressedHigh: s.Pressed == "high", Debounce: time.Duration(s.DebounceMilliseconds) * time.Millisecond}
	return func(plugins.Env) (plugins.Input, error) { return input, nil }, nil
}

// Input is one button.
type Input struct {
	Pin         string
	PressedHigh bool
	Debounce    time.Duration
}

// Name names the input in the log.
func (i *Input) Name() string { return "doneButton " + i.Pin }

// Run opens the pin and reports each press until the context ends. It waits for the pin to change
// where the Pi can tell it so, and looks at it every few milliseconds where it cannot.
func (i *Input) Run(ctx context.Context, events chan<- plugins.Event) error {
	pin, err := pins.Open(i.Pin)
	if err != nil {
		return fmt.Errorf("opening the Done button: %w", err)
	}
	pull := gpio.PullUp
	if i.PressedHigh {
		pull = gpio.PullDown
	}
	wait := pin.WaitForEdge
	if err := pin.In(pull, gpio.BothEdges); err != nil {
		if err := pin.In(pull, gpio.NoEdge); err != nil {
			return fmt.Errorf("setting up the Done button's pin %s: %w", i.Pin, err)
		}
		wait = func(time.Duration) bool { time.Sleep(20 * time.Millisecond); return true }
	}
	defer pin.In(gpio.PullNoChange, gpio.NoEdge)
	return Watch(ctx, Line{Wait: wait, Read: pin.Read}, gpio.Level(i.PressedHigh), i.Debounce, events)
}

// Line is what Watch reads a button through: Wait returns when the pin may have changed, or after the
// time given, and Read reads its level.
type Line struct {
	Wait func(time.Duration) bool
	Read func() gpio.Level
}

// Watch reports a press of Done each time the button goes from released to pressed and stays pressed
// past the debounce. A button already held when it starts is not a press. It is apart from Run so that
// a test can feed it.
func Watch(ctx context.Context, line Line, pressed gpio.Level, debounce time.Duration, events chan<- plugins.Event) error {
	held := line.Read() == pressed
	for ctx.Err() == nil {
		if line.Wait(250*time.Millisecond) && debounce > 0 {
			select {
			case <-ctx.Done():
				return ctx.Err()
			case <-time.After(debounce):
			}
		}
		now := line.Read() == pressed
		if now && !held {
			select {
			case events <- plugins.Event{Done: true}:
			case <-ctx.Done():
				return ctx.Err()
			}
		}
		held = now
	}
	return ctx.Err()
}
