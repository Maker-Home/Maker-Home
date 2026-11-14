package pin

import (
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestARelayNeedsItsPin(t *testing.T) {
	for text, good := range map[string]bool{
		`{"kind":"pin","pin":"GPIO16"}`:                 true,
		`{"kind":"pin","pin":"GPIO5","activeLow":true}`: true,
		`{"kind":"pin"}`:                                false,
		`{"kind":"pin","pin":"GPIO16","openFor":5}`:     false,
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

func TestAPinWhosePowerOnLevelWouldSwitchTheRelayOnIsRefused(t *testing.T) {
	for text, good := range map[string]bool{
		`{"kind":"pin","pin":"GPIO5"}`:                   false,
		`{"kind":"pin","pin":"GPIO0"}`:                   false,
		`{"kind":"pin","pin":"GPIO8"}`:                   false,
		`{"kind":"pin","pin":"GPIO9"}`:                   true,
		`{"kind":"pin","pin":"GPIO26"}`:                  true,
		`{"kind":"pin","pin":"GPIO16","activeLow":true}`: false,
		`{"kind":"pin","pin":"GPIO6","activeLow":true}`:  true,
		`{"kind":"pin","pin":"P1_36"}`:                   true,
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
