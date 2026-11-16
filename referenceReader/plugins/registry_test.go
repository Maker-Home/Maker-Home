package plugins

import (
	"encoding/json"
	"strings"
	"testing"
)

func TestATypeNotKnownIsRefusedWithTheTypesThatAre(t *testing.T) {
	r := NewRegistry[int]("input")
	r.Register("serialScanner", 1)
	r.Register("typedLines", 2)
	if read, err := r.Find("typedLines"); err != nil || read != 2 {
		t.Fatalf("got %v, %v", read, err)
	}
	_, err := r.Find("camera")
	if err == nil {
		t.Fatal("a type not known was found")
	}
	if want := `"camera" is not a type of input: the types are serialScanner, typedLines`; err.Error() != want {
		t.Fatalf("got %q, want %q", err, want)
	}
}

func TestATypeRegisteredTwiceIsAFaultAndIsNeverFound(t *testing.T) {
	r := NewRegistry[int]("output")
	r.Register("pin", 1)
	r.Register("pin", 2)
	r.Register("", 3)
	if _, err := r.Find("pin"); err == nil || !strings.Contains(err.Error(), "two plugins") {
		t.Fatalf("a type registered twice was found: %v", err)
	}
	faults := r.Faults()
	if len(faults) != 2 || !strings.Contains(faults[0], `"pin"`) || !strings.Contains(faults[1], "no type") {
		t.Fatalf("faults %q", faults)
	}
}

func TestABlockGivesItsPluginEverythingButItsType(t *testing.T) {
	block, err := ParseBlock(json.RawMessage(`{"type":"pin","pin":"GPIO6"}`))
	if err != nil {
		t.Fatal(err)
	}
	var s struct {
		Pin string `json:"pin"`
	}
	if err := block.Decode(&s); err != nil || block.Type != "pin" || s.Pin != "GPIO6" {
		t.Fatalf("type %q, settings %+v, err %v", block.Type, s, err)
	}
}

func TestAWordAPluginDoesNotKnowIsRefusedInPlainWords(t *testing.T) {
	block, err := ParseBlock(json.RawMessage(`{"type":"log","allowEveryone":true}`))
	if err != nil {
		t.Fatal(err)
	}
	err = block.Decode(&struct{}{})
	if err == nil || err.Error() != `"allowEveryone" is not one of its settings` {
		t.Fatalf("got %v", err)
	}
}

func TestABlockWithNoTypeIsRefused(t *testing.T) {
	for _, text := range []string{``, `null`, `{}`, `{"type":""}`, `{"type":3}`, `{"kind":""}`, `{"kind":3}`, `{"type":"pin","kind":null}`, `[1]`} {
		if _, err := ParseBlock(json.RawMessage(text)); err == nil {
			t.Errorf("the block %q was accepted", text)
		}
	}
	if _, err := ParseBlock(json.RawMessage(`{"pin":"GPIO6"}`)); err == nil || err.Error() != "it has no type" {
		t.Fatalf("a block with neither type nor kind: %v", err)
	}
}

func TestABlockNamesItsTypeUnderTypeOrUnderKindAndTypeIsReadFirst(t *testing.T) {
	for text, want := range map[string]string{
		`{"type":"pin","pin":"GPIO6"}`:              "pin",
		`{"kind":"pin","pin":"GPIO6"}`:              "pin",
		`{"type":"pin","kind":"pin","pin":"GPIO6"}`: "pin",
	} {
		block, err := ParseBlock(json.RawMessage(text))
		if err != nil || block.Type != want {
			t.Fatalf("%s: type %q, err %v", text, block.Type, err)
		}
		var s struct {
			Pin string `json:"pin"`
		}
		if err := block.Decode(&s); err != nil || s.Pin != "GPIO6" {
			t.Fatalf("%s: the plugin was handed %+v, err %v", text, s, err)
		}
	}
}

func TestABlockThatGivesTwoTypesIsRefusedPlainly(t *testing.T) {
	_, err := ParseBlock(json.RawMessage(`{"type":"pin","kind":"log"}`))
	if want := `it gives "pin" as its type and "log" as its kind: give its type alone`; err == nil || err.Error() != want {
		t.Fatalf("got %v, want %q", err, want)
	}
}

func TestProblemsAreReportedTogether(t *testing.T) {
	var problems Problems
	if problems.Err() != nil {
		t.Fatal("no problem was reported as one")
	}
	problems.Add("pin is missing")
	problems.Add("%q is not a state", "alowed")
	if got := problems.Err().Error(); got != `pin is missing; "alowed" is not a state` {
		t.Fatalf("got %q", got)
	}
}

func TestEveryStateHasTheNameTheSettingsUse(t *testing.T) {
	for _, state := range States {
		found, ok := StateNamed(state.String())
		if !ok || found != state {
			t.Fatalf("%v is not found by its name", state)
		}
	}
	if _, ok := StateNamed("open"); ok {
		t.Fatal("a name that is not a state was found")
	}
}
