package plugins

import (
	"encoding/json"
	"strings"
	"testing"
)

func TestAKindNotKnownIsRefusedWithTheKindsThatAre(t *testing.T) {
	r := NewRegistry[int]("input")
	r.Register("serialScanner", 1)
	r.Register("typedLines", 2)
	if read, err := r.Find("typedLines"); err != nil || read != 2 {
		t.Fatalf("got %v, %v", read, err)
	}
	_, err := r.Find("camera")
	if err == nil {
		t.Fatal("a kind not known was found")
	}
	if want := `"camera" is not a kind of input: the kinds are serialScanner, typedLines`; err.Error() != want {
		t.Fatalf("got %q, want %q", err, want)
	}
}

func TestAKindRegisteredTwiceIsAFaultAndIsNeverFound(t *testing.T) {
	r := NewRegistry[int]("output")
	r.Register("pin", 1)
	r.Register("pin", 2)
	r.Register("", 3)
	if _, err := r.Find("pin"); err == nil || !strings.Contains(err.Error(), "two plugins") {
		t.Fatalf("a kind registered twice was found: %v", err)
	}
	faults := r.Faults()
	if len(faults) != 2 || !strings.Contains(faults[0], `"pin"`) || !strings.Contains(faults[1], "no kind") {
		t.Fatalf("faults %q", faults)
	}
}

func TestABlockGivesItsPluginEverythingButItsKind(t *testing.T) {
	block, err := ParseBlock(json.RawMessage(`{"kind":"pin","pin":"GPIO6"}`))
	if err != nil {
		t.Fatal(err)
	}
	var s struct {
		Pin string `json:"pin"`
	}
	if err := block.Decode(&s); err != nil || block.Kind != "pin" || s.Pin != "GPIO6" {
		t.Fatalf("kind %q, settings %+v, err %v", block.Kind, s, err)
	}
}

func TestAWordAPluginDoesNotKnowIsRefusedInPlainWords(t *testing.T) {
	block, err := ParseBlock(json.RawMessage(`{"kind":"log","allowEveryone":true}`))
	if err != nil {
		t.Fatal(err)
	}
	err = block.Decode(&struct{}{})
	if err == nil || err.Error() != `"allowEveryone" is not one of its settings` {
		t.Fatalf("got %v", err)
	}
}

func TestABlockWithNoKindIsRefused(t *testing.T) {
	for _, text := range []string{``, `null`, `{}`, `{"kind":""}`, `{"kind":3}`, `[1]`} {
		if _, err := ParseBlock(json.RawMessage(text)); err == nil {
			t.Errorf("the block %q was accepted", text)
		}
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
