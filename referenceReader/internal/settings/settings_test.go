package settings

import (
	"encoding/json"
	"fmt"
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
	if s.Timing.Heartbeat != 60 || len(s.Inputs) != 1 || s.Latch.Type != "pin" || len(s.Outputs) != 4 {
		t.Fatalf("settings %+v", s)
	}
	for _, part := range s.Outputs {
		if part.Make == nil {
			t.Fatalf("the output %s cannot be made", part.Type)
		}
	}
}

// writtenWithKind is the example settings file as it was written before the word was type, as a
// bench Pi has it: every block names its type under kind.
const writtenWithKind = `{
  "server": "https://localhost:8443",
  "keyFile": "/etc/makerhome-reader/key",
  "device": "",
  "inputs": [
    {"kind": "serialScanner", "path": "/dev/serial/by-id/usb-Linux_4.9.84_Barcode_Scanner-if00"}
  ],
  "latch": {"kind": "pin", "pin": "GPIO16", "activeLow": false},
  "outputs": [
    {"kind": "log"},
    {"kind": "pin", "name": "light", "pin": "GPIO6", "on": ["allowed"]},
    {"kind": "pin", "name": "buzzer", "pin": "GPIO13", "pulse": {"allowed": 150, "refused": 600}},
    {
      "kind": "screen",
      "heading": "Welcome to Makerspace",
      "place": "Front Door",
      "link": "https://example.org/classes",
      "note": "Classes", "note2": "Scan for class info", "note3": "and docs",
      "showAnswers": false,
      "colours": "all",
      "panel": {"kind": "inky", "quickDraws": 30, "quietSeconds": 60, "clearOnReturn": "shake"}
    }
  ],
  "timing": {"heartbeat": 60, "misses": 2, "refusedFor": 5, "repeatGuard": 2, "keyCheck": 10, "callTimeout": 5, "openFor": 5}
}`

// typesOf is the type of every block read, inputs, then the latch, then outputs.
func typesOf(s Settings) string {
	var types []string
	for _, part := range s.Inputs {
		types = append(types, part.Type)
	}
	types = append(types, s.Latch.Type)
	for _, part := range s.Outputs {
		types = append(types, part.Type)
	}
	return strings.Join(types, " ")
}

func TestAFileWrittenWithTypeWithKindOrWithBothIsReadAlike(t *testing.T) {
	example, err := os.ReadFile("../../etc/settings.example.json")
	if err != nil {
		t.Fatal(err)
	}
	if strings.Contains(string(example), `"kind"`) {
		t.Fatal("the example settings still say kind")
	}
	mixed := strings.Replace(strings.Replace(writtenWithKind, `{"kind": "log"}`, `{"type": "log"}`, 1), `"kind": "screen"`, `"type": "screen"`, 1)
	both := strings.ReplaceAll(writtenWithKind, `"kind": "pin"`, `"kind": "pin", "type": "pin"`)
	for what, text := range map[string]string{
		"all in type":                                        string(example),
		"all in kind, as a bench has it":                     writtenWithKind,
		"mixed, with a screen in type and its panel in kind": mixed,
		"both, the same":                                     both,
	} {
		s, err := Read(write(t, text))
		if err != nil {
			t.Fatalf("%s: %v", what, err)
		}
		if got, want := typesOf(s), "serialScanner pin log pin pin screen"; got != want {
			t.Fatalf("%s: the types are %q, not %q", what, got, want)
		}
		for _, part := range s.Outputs {
			if part.Make == nil {
				t.Fatalf("%s: the output %s cannot be made", what, part.Type)
			}
		}
	}
}

func TestABlockThatGivesTwoTypesOrNoneIsRefusedAtEveryLevel(t *testing.T) {
	_, err := Read(write(t, `{
		"server": "https://x", "keyFile": "k",
		"inputs": [{"type": "typedLines", "kind": "serialScanner"}, {"echo": true}],
		"latch": {"kind": "standIn", "type": "pin"},
		"outputs": [
			{"type": "log", "kind": "screen"},
			{"type": "screen", "panel": {"type": "file", "kind": "inky", "path": "p"}},
			{"kind": "screen", "panel": {"path": "p"}}
		]
	}`))
	if err == nil {
		t.Fatal("blocks with two types, or none, were accepted")
	}
	for _, want := range []string{
		`the input: it gives "typedLines" as its type and "serialScanner" as its kind: give its type alone`,
		"the input: it has no type",
		`the latch: it gives "pin" as its type and "standIn" as its kind: give its type alone`,
		`the output: it gives "log" as its type and "screen" as its kind: give its type alone`,
		`the output screen: the panel: it gives "file" as its type and "inky" as its kind: give its type alone`,
		"the output screen: the panel: it has no type",
	} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the refusal does not mention %q: %v", want, err)
		}
	}
}

func TestSettingsThatWouldNotWorkAreRefusedWithEveryProblemNamed(t *testing.T) {
	_, err := Read(write(t, `{
		"server": "http://plain",
		"inputs": [{"type": "camera"}, {"type": "serialScanner"}],
		"latch": {"type": "pin"},
		"outputs": [
			{"type": "pin", "pin": "GPIO6", "on": ["alowed"]},
			{"type": "screen", "colours": "grey", "panel": {"type": "inky", "quickDraws": -1}},
			{"type": "screen", "panel": {"type": "slate"}},
			{"type": "log", "colour": "red"}
		]
	}`))
	if err == nil {
		t.Fatal("bad settings were accepted")
	}
	for _, want := range []string{
		"server must begin https://",
		"keyFile is missing",
		`"camera" is not a type of input: the types are doneButton, keyboardScanner, serialScanner, typedLines`,
		"the input serialScanner: path is missing",
		"the latch pin: pin is missing",
		`the output pin: "alowed" in on is not a state`,
		`the output screen: "grey" is not a choice of colours`,
		"the output screen: the panel inky: quickDraws cannot be below zero",
		`the output screen: "slate" is not a type of panel: the types are file, inky`,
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
	if _, err := Read(write(t, `{"server":"https://x","keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn","allowEveryone":true}}`)); err == nil {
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

func TestTheServerMayBeLeftOutAndWhereGivenIsHttps(t *testing.T) {
	s, err := Read(write(t, `{"keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`))
	if err != nil || s.Server != "" {
		t.Fatalf("settings with no server: %+v, %v", s, err)
	}
	s, err = Read(write(t, `{"server":"https://members.example.org","keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`))
	if err != nil || s.Server != "https://members.example.org" {
		t.Fatalf("settings with a server: %+v, %v", s, err)
	}
	if _, err := Read(write(t, `{"server":"members.example.org","keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)); err == nil || !strings.Contains(err.Error(), "server must begin https://") {
		t.Fatalf("a server with no https:// was answered %v", err)
	}
}

func TestEveryOutputIsOptional(t *testing.T) {
	s, err := Read(write(t, `{"server":"https://x","keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`))
	if err != nil {
		t.Fatal(err)
	}
	if len(s.Outputs) != 0 || s.Timing.OpenFor != 5 {
		t.Fatalf("settings %+v", s)
	}
}

func TestASettingsFileThatStillNamesSetUpLinkIsRead(t *testing.T) {
	path := write(t, `{"keyFile": "/etc/makerhome-reader/key", "setUpLink": "https://members.example.org/setUp",
		"inputs": [{"type": "typedLines"}], "latch": {"type": "standIn"}}`)
	if _, err := Read(path); err != nil {
		t.Fatalf("a settings file naming setUpLink was refused: %v", err)
	}
}

func TestACallTimeoutAboveTwentySecondsIsRefused(t *testing.T) {
	const block = `{"keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"},"timing":{"callTimeout":%d}}`
	if _, err := Read(write(t, fmt.Sprintf(block, 20))); err != nil {
		t.Fatal(err)
	}
	if _, err := Read(write(t, fmt.Sprintf(block, 21))); err == nil || !strings.Contains(err.Error(), "timing.callTimeout is 21 seconds") {
		t.Fatalf("a callTimeout of 21 answered %v", err)
	}
}

func TestTheHookPortIs8437UnlessGivenAndZeroIsNone(t *testing.T) {
	for given, want := range map[string]int{``: DefaultHookPort, `"hookPort": 0,`: 0, `"hookPort": 9000,`: 9000} {
		f := file{KeyFile: "k", Inputs: []json.RawMessage{json.RawMessage(`{"type":"typedLines"}`)}}
		if given != "" {
			if err := json.Unmarshal([]byte("{"+strings.TrimSuffix(given, ",")+"}"), &f); err != nil {
				t.Fatal(err)
			}
		}
		s, _ := f.read()
		if s.HookPort != want {
			t.Errorf("%q: port %d, want %d", given, s.HookPort, want)
		}
	}
	low := 80
	if _, problems := (file{KeyFile: "k", HookPort: &low}).read(); problems.Err() == nil || !strings.Contains(problems.Err().Error(), "hookPort") {
		t.Fatalf("a port below 1024 was taken: %v", problems.Err())
	}
}

func TestTheServersFingerprintMayBeFixedBesideItAsSixtyFourHexadecimalCharacters(t *testing.T) {
	pin := "0123456789ABCDEF0123456789abcdef0123456789abcdef0123456789abcdef"
	s, err := Read(write(t, `{"server":"https://192.0.2.5","serverCertificateFingerprint":"`+pin+`","keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`))
	if err != nil || s.ServerCertificateFingerprint != strings.ToLower(pin) {
		t.Fatalf("a fingerprint beside the server: %q, %v", s.ServerCertificateFingerprint, err)
	}
	for text, problem := range map[string]string{
		`"server":"https://192.0.2.5","serverCertificateFingerprint":"` + pin[2:] + `"`: "serverCertificateFingerprint is 64 hexadecimal characters",
		`"serverCertificateFingerprint":"` + pin + `"`:                                  "serverCertificateFingerprint is given only beside server",
	} {
		if _, err := Read(write(t, `{`+text+`,"keyFile":"k","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)); err == nil || !strings.Contains(err.Error(), problem) {
			t.Fatalf("%s was answered %v", problem, err)
		}
	}
}
