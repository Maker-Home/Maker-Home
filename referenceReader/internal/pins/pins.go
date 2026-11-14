// Package pins opens the Pi's pins by name, such as GPIO5. It is the one place the pin library is
// started.
package pins

import (
	"fmt"
	"sync"

	"periph.io/x/conn/v3/gpio"
	"periph.io/x/conn/v3/gpio/gpioreg"
	"periph.io/x/host/v3"
)

var start = sync.OnceValue(func() error {
	_, err := host.Init()
	return err
})

// Start readies the Pi's pins and buses. It is safe to call more than once.
func Start() error {
	if err := start(); err != nil {
		return fmt.Errorf("starting the Pi's pins: %w", err)
	}
	return nil
}

// Open finds a pin by name.
func Open(name string) (gpio.PinIO, error) {
	if err := Start(); err != nil {
		return nil, err
	}
	pin := gpioreg.ByName(name)
	if pin == nil {
		return nil, fmt.Errorf("this Pi has no pin named %q", name)
	}
	return pin, nil
}

// Level is the level that switches a pin's load on or off.
func Level(on, activeLow bool) gpio.Level {
	return gpio.Level(on != activeLow)
}
