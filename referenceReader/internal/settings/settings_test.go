package settings

import (
	"os"
	"path/filepath"
	"strings"
	"testing"

	_ "makerhome/referenceReader/plugins/builtin"
)

func write(t *testing.T, text string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "settings.json")
	if err := os.WriteFile(path, []byte(text), 0o644); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestTheExampleSettingsAreRead(t *testing.T) {
	s, err := Read("../../etc/settings.example.json")
	if err != nil {
		t.Fatal(err)
	}
	if s.Timing.Heartbeat != 60 || len(s.Inputs) != 1 || s.Latch.Kind != "pin" || len(s.Outputs) != 4 {
		t.Fatalf("settings %+v", s)
	}
	for _, part := range s.Outputs {
		if part.Make == nil {
			t.Fatalf("the output %s cannot be made", part.Kind)
		}
	}
}

func TestSettingsThatWouldNotWorkAreRefusedWithEveryProblemNamed(t *testing.T) {
	_, err := Read(write(t, `{
		"server": "http://plain",
		"inputs": [{"kind": "camera"}, {"kind": "serialScanner"}],
		"latch": {"kind": "pin"},
		"outputs": [
			{"kind": "pin", "pin": "GPIO6", "on": ["alowed"]},
			{"kind": "screen", "colours": "grey", "panel": {"kind": "inky", "quickDraws": -1}},
			{"kind": "screen", "panel": {"kind": "slate"}},
			{"kind": "log", "colour": "red"}
		]
	}`))
	if err == nil {
		t.Fatal("bad settings were accepted")
	}
	for _, want := range []string{
		"server must begin https://",
		"keyFile is missing",
		`"camera" is not a kind of input: the kinds are doneButton, keyboardScanner, serialScanner, typedLines`,
		"the input serialScanner: path is missing",
		"the latch pin: pin is missing",
		`the output pin: "alowed" in on is not a state`,
		`the output screen: "grey" is not a choice of colours`,
		"the output screen: the panel inky: quickDraws cannot be below zero",
		`the output screen: "slate" is not a kind of panel: the kinds are file, inky`,
		`the output log: "colour" is not one of its settings`,
	} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the refusal does not mention %q: %v", want, err)
		}
	}
}

func TestAWordTheSettingsDoNotKnowIsRefused(t *testing.T) {
	if _, err := Read(write(t, `{"allowEveryone":true}`)); err == nil {
		t.Fatal("an unknown setting was accepted")
	}
	if _, err := Read(write(t, `{"server":"https://x","keyFile":"k","inputs":[{"kind":"typedLines"}],"latch":{"kind":"standIn","allowEveryone":true}}`)); err == nil {
		t.Fatal("an unknown setting of a plugin was accepted")
	}
}

func TestALatchAndAnInputAreNeeded(t *testing.T) {
	_, err := Read(write(t, `{"server":"https://x","keyFile":"k"}`))
	if err == nil {
		t.Fatal("settings with no latch and no input were accepted")
	}
	for _, want := range []string{"there is no input", "the latch: it is missing"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the refusal does not mention %q: %v", want, err)
		}
	}
}

func TestEveryOutputIsOptional(t *testing.T) {
	s, err := Read(write(t, `{"server":"https://x","keyFile":"k","inputs":[{"kind":"typedLines"}],"latch":{"kind":"standIn"}}`))
	if err != nil {
		t.Fatal(err)
	}
	if len(s.Outputs) != 0 || s.Timing.OpenFor != 5 {
		t.Fatalf("settings %+v", s)
	}
}

func TestNoSettingStartsADemonstration(t *testing.T) {
	for _, text := range []string{
		`{"server": "https://members.example.org", "demonstration": "frontDoor", "inputs": [{"kind": "typedLines"}], "latch": {"kind": "standIn"}}`,
		`{"server": "https://members.example.org", "inputs": [{"kind": "typedLines"}], "latch": {"kind": "standIn"}, "outputs": [{"kind": "screen", "demonstration": true, "panel": {"kind": "file", "path": "/tmp/x.png"}}]}`,
	} {
		if _, err := Read(write(t, text)); err == nil || !strings.Contains(err.Error(), "demonstration") {
			t.Fatalf("a setting naming a demonstration answered %v", err)
		}
	}
}
