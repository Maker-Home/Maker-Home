package pin

import (
	"encoding/json"
	"maps"
	"strings"
	"testing"
	"time"

	"periph.io/x/conn/v3/gpio"

	"makerhome/referenceReader/plugins"
)

func TestAPinOutputNamesItsPinAndOnlyStatesThatExist(t *testing.T) {
	for text, good := range map[string]bool{
		`{"type":"pin","pin":"GPIO6","on":["allowed"]}`:                       true,
		`{"type":"pin","pin":"GPIO13","pulse":{"allowed":150,"refused":600}}`: true,
		`{"type":"pin","on":["allowed"]}`:                                     false,
		`{"type":"pin","pin":"GPIO6","on":["open"]}`:                          false,
		`{"type":"pin","pin":"GPIO6","pulse":{"refused":0}}`:                  false,
		`{"type":"pin","pin":"GPIO6","activeLow":true}`:                       false,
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

func TestEveryProblemWithAPinOutputIsNamed(t *testing.T) {
	block, err := plugins.ParseBlock(json.RawMessage(`{"type":"pin","on":["open"],"pulse":{"shut":-1}}`))
	if err != nil {
		t.Fatal(err)
	}
	_, err = read(block)
	if err == nil {
		t.Fatal("the output was accepted")
	}
	for _, want := range []string{"pin is missing", `"open" in on`, `"shut" in pulse`, "must be above zero"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the refusal does not mention %q: %v", want, err)
		}
	}
}

// fakePin keeps the level it was last set to.
type fakePin struct{ level gpio.Level }

func (p *fakePin) Out(l gpio.Level) error { p.level = l; return nil }

func TestUnlockedIsShownOnlyWhereTheBlockNamesIt(t *testing.T) {
	for name, c := range map[string]struct {
		on    []string
		pulse map[string]time.Duration
		lit   bool
	}{
		"allowed alone leaves it off": {on: []string{"allowed"}},
		"its own word lights it":      {on: []string{"unlocked"}, lit: true},
		"its own pulse leaves it off": {on: []string{"allowed"}, pulse: map[string]time.Duration{"unlocked": time.Millisecond}},
		"nothing of it is off":        {on: []string{"refused"}},
	} {
		t.Run(name, func(t *testing.T) {
			pin := &fakePin{}
			output := &Output{name: "light", pin: pin, on: map[string]bool{}, pulse: map[string]time.Duration{}}
			for _, state := range c.on {
				output.on[state] = true
			}
			maps.Copy(output.pulse, c.pulse)
			if err := output.Show(plugins.Status{State: plugins.Unlocked}); err != nil {
				t.Fatal(err)
			}
			if lit := pin.level == gpio.High; lit != c.lit {
				t.Fatalf("the pin is lit %v", lit)
			}
		})
	}
}

func TestABlockMayNameUnlocked(t *testing.T) {
	block, err := plugins.ParseBlock(json.RawMessage(`{"type":"pin","pin":"GPIO6","on":["unlocked"],"pulse":{"unlocked":150}}`))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := read(block); err != nil {
		t.Fatal(err)
	}
}
