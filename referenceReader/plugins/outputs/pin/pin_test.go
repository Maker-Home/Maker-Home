package pin

import (
	"encoding/json"
	"strings"
	"testing"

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
