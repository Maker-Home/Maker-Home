// Package pin is the latch pin: a relay on one of the Pi's pins. The relay is off from the moment the
// latch is made. activeLow is for a relay board that switches on when its pin is low:
//
//	{"kind": "pin", "pin": "GPIO5", "activeLow": false}
package pin

import (
	"fmt"

	"periph.io/x/conn/v3/gpio"

	"makerhome/referenceReader/internal/pins"
	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterLatch("pin", read) }

type settings struct {
	Pin       string `json:"pin"`
	ActiveLow bool   `json:"activeLow"`
}

func read(block plugins.Block) (plugins.MakeLatch, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Pin == "" {
		problems.Add("pin is missing: it is the relay's pin, such as GPIO5")
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(plugins.Env) (plugins.Latch, error) { return New(s.Pin, s.ActiveLow) }, nil
}

// Latch is a relay on one pin.
type Latch struct {
	pin       gpio.PinIO
	activeLow bool
}

// New opens the pin and switches the relay off.
func New(name string, activeLow bool) (*Latch, error) {
	pin, err := pins.Open(name)
	if err != nil {
		return nil, fmt.Errorf("opening the latch: %w", err)
	}
	latch := &Latch{pin: pin, activeLow: activeLow}
	if err := latch.Set(false); err != nil {
		return nil, err
	}
	return latch, nil
}

// Set switches the relay.
func (l *Latch) Set(on bool) error {
	if err := l.pin.Out(pins.Level(on, l.activeLow)); err != nil {
		return fmt.Errorf("switching the latch on pin %s: %w", l.pin.Name(), err)
	}
	return nil
}
