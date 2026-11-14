// Package pin is the latch pin: a relay on one of the Pi's pins. The relay is off from the moment the
// latch is made. activeLow is for a relay board that switches on when its pin is low:
//
//	{"kind": "pin", "pin": "GPIO16", "activeLow": false}
//
// From power on until a program drives it, each of the Pi's pins is pulled high or low (the BCM2835
// peripherals manual, section 6.2, Table 6-31): GPIO0 to GPIO8 high, GPIO9 to GPIO27 low. A relay on a
// pin pulled to its own "on" level would switch on while the Pi boots, so that pin is refused.
package pin

import (
	"fmt"
	"strconv"
	"strings"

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
		problems.Add("pin is missing: it is the relay's pin, such as GPIO16")
	}
	if high, known := pulledHighAtPowerOn(s.Pin); known && high != s.ActiveLow {
		if high {
			problems.Add("%s is pulled high from power on until the reader starts, so a relay that switches on when its pin is high would switch on while the Pi boots: use one of GPIO9 to GPIO27 that nothing else uses, such as GPIO16", s.Pin)
		} else {
			problems.Add("%s is pulled low from power on until the reader starts, so a relay that switches on when its pin is low would switch on while the Pi boots: use one of GPIO4 to GPIO6 that nothing else uses, or a relay that switches on when its pin is high", s.Pin)
		}
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(plugins.Env) (plugins.Latch, error) { return New(s.Pin, s.ActiveLow) }, nil
}

// pulledHighAtPowerOn says whether a pin named GPIOn is pulled high or low from power on, and whether
// that is known: it is for GPIO0 to GPIO27, the pins of the Pi's header.
func pulledHighAtPowerOn(name string) (high, known bool) {
	number, err := strconv.Atoi(strings.TrimPrefix(name, "GPIO"))
	if err != nil || !strings.HasPrefix(name, "GPIO") || number < 0 || number > 27 {
		return false, false
	}
	return number <= 8, true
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
