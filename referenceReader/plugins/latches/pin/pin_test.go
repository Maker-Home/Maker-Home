package pin

import (
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestARelayNeedsItsPin(t *testing.T) {
	for text, good := range map[string]bool{
		`{"kind":"pin","pin":"GPIO5"}`:                  true,
		`{"kind":"pin","pin":"GPIO5","activeLow":true}`: true,
		`{"kind":"pin"}`:                                false,
		`{"kind":"pin","pin":"GPIO5","openFor":5}`:      false,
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
