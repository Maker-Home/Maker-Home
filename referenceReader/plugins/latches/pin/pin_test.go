package pin

import (
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestARelayNeedsItsPin(t *testing.T) {
	for text, good := range map[string]bool{
		`{"type":"pin","pin":"GPIO16"}`:                 true,
		`{"type":"pin","pin":"GPIO5","activeLow":true}`: true,
		`{"type":"pin"}`:                                false,
		`{"type":"pin","pin":"GPIO16","openFor":5}`:     false,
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
		`{"type":"pin","pin":"GPIO5"}`:                   false,
		`{"type":"pin","pin":"GPIO0"}`:                   false,
		`{"type":"pin","pin":"GPIO8"}`:                   false,
		`{"type":"pin","pin":"GPIO9"}`:                   true,
		`{"type":"pin","pin":"GPIO26"}`:                  true,
		`{"type":"pin","pin":"GPIO16","activeLow":true}`: false,
		`{"type":"pin","pin":"GPIO6","activeLow":true}`:  true,
		`{"type":"pin","pin":"P1_36"}`:                   true,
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
