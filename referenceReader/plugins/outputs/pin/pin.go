// Package pin is the output pin: a light or a buzzer on one of the Pi's pins. Its settings say which
// states hold the pin on, and for which states it is switched on for a moment, in milliseconds, as the
// state begins. The name is what the log calls it, and is "pin" and the pin's name when left out:
//
//	{"type": "pin", "name": "buzzer", "pin": "GPIO13", "on": ["allowed"], "pulse": {"refused": 600}}
//
// A state the block does not name leaves the pin off, unlocked among them: a light lit for allowed
// is not lit while the door is kept unlocked unless its block names unlocked too, and a buzzer never
// sounds for an unlock its block does not name.
package pin

import (
	"fmt"
	"maps"
	"slices"
	"strings"
	"time"

	"periph.io/x/conn/v3/gpio"

	"makerhome/referenceReader/internal/pins"
	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterOutput("pin", read) }

type settings struct {
	Name  string         `json:"name"`
	Pin   string         `json:"pin"`
	On    []string       `json:"on"`
	Pulse map[string]int `json:"pulse"`
}

func read(block plugins.Block) (plugins.MakeOutput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Pin == "" {
		problems.Add("pin is missing: it is the pin the light or buzzer is on, such as GPIO6")
	}
	known := make([]string, 0, len(plugins.States))
	for _, state := range plugins.States {
		known = append(known, state.String())
	}
	for _, name := range s.On {
		if !slices.Contains(known, name) {
			problems.Add("%q in on is not a state: the states are %s", name, strings.Join(known, ", "))
		}
	}
	for _, name := range slices.Sorted(maps.Keys(s.Pulse)) {
		milliseconds := s.Pulse[name]
		if !slices.Contains(known, name) {
			problems.Add("%q in pulse is not a state: the states are %s", name, strings.Join(known, ", "))
		}
		if milliseconds <= 0 {
			problems.Add("the pulse for %s is %d milliseconds, and must be above zero", name, milliseconds)
		}
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	if s.Name == "" {
		s.Name = "pin " + s.Pin
	}
	return func(plugins.Env) (plugins.Output, error) { return New(s.Name, s.Pin, s.On, s.Pulse) }, nil
}

// Output is one pin.
type Output struct {
	name  string
	pin   level
	on    map[string]bool
	pulse map[string]time.Duration
}

// level is what the output needs of a pin: setting its level.
type level interface{ Out(gpio.Level) error }

// New opens the pin and switches it off.
func New(name, pinName string, on []string, pulse map[string]int) (*Output, error) {
	pin, err := pins.Open(pinName)
	if err != nil {
		return nil, fmt.Errorf("opening the output %s: %w", name, err)
	}
	output := &Output{name: name, pin: pin, on: map[string]bool{}, pulse: map[string]time.Duration{}}
	for _, state := range on {
		output.on[state] = true
	}
	for state, milliseconds := range pulse {
		output.pulse[state] = time.Duration(milliseconds) * time.Millisecond
	}
	if err := pin.Out(gpio.Low); err != nil {
		return nil, fmt.Errorf("switching off the output %s: %w", name, err)
	}
	return output, nil
}

// Name names the output in the log.
func (o *Output) Name() string { return o.name }

// Show sets the pin for the state.
func (o *Output) Show(status plugins.Status) error {
	state := status.State.String()
	if length, ok := o.pulse[state]; ok {
		if err := o.pin.Out(gpio.High); err != nil {
			return fmt.Errorf("switching on the output %s for %s: %w", o.name, state, err)
		}
		time.Sleep(length)
	}
	if err := o.pin.Out(gpio.Level(o.on[state])); err != nil {
		return fmt.Errorf("setting the output %s for %s: %w", o.name, state, err)
	}
	return nil
}
