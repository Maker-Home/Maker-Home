package inky

import (
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func block(t *testing.T, text string) plugins.Block {
	t.Helper()
	b, err := plugins.ParseBlock(json.RawMessage(text))
	if err != nil {
		t.Fatal(err)
	}
	return b
}

func TestQuickDrawsWaitForQuietForAMinuteUnlessTold(t *testing.T) {
	for text, quiet := range map[string]int{
		`{"type":"inky","quickDraws":5}`:                    60,
		`{"type":"inky","quickDraws":30,"quietSeconds":20}`: 20,
		`{"type":"inky"}`:                                   0,
	} {
		var s settings
		if err := block(t, text).Decode(&s); err != nil {
			t.Fatal(err)
		}
		if err := s.check(); err != nil {
			t.Fatalf("%s: %v", text, err)
		}
		if s.QuietSeconds != quiet {
			t.Fatalf("%s was read as %+v", text, s)
		}
	}
}

func TestPanelSettingsThatWouldNotWorkAreRefused(t *testing.T) {
	for _, text := range []string{
		`{"type":"inky","quickDraws":-1}`,
		`{"type":"inky","quietSeconds":30}`,
		`{"type":"inky","quickDraws":5,"quietSeconds":-1}`,
		`{"type":"inky","colours":"all"}`,
		`{"type":"inky","quickDraws":"many"}`,
		`{"type":"inky","quickDraws":5,"clearOnReturn":"scrub"}`,
	} {
		if _, err := read(block(t, text)); err == nil {
			t.Errorf("the panel %s was accepted", text)
		}
	}
}

func TestAReturnIsShakenUnlessTheSettingsSayAnotherWay(t *testing.T) {
	for text, want := range map[string]Clearing{
		`{"type":"inky","quickDraws":5}`:                          ClearShake,
		`{"type":"inky","quickDraws":5,"clearOnReturn":"none"}`:   ClearNone,
		`{"type":"inky","quickDraws":5,"clearOnReturn":"longer"}`: ClearLonger,
		`{"type":"inky","quickDraws":5,"clearOnReturn":"twice"}`:  ClearTwice,
	} {
		var s settings
		if err := block(t, text).Decode(&s); err != nil {
			t.Fatal(err)
		}
		if err := s.check(); err != nil {
			t.Fatalf("%s: %v", text, err)
		}
		if Clearings[s.ClearOnReturn] != want {
			t.Errorf("%s was read as %s", text, Clearings[s.ClearOnReturn])
		}
	}
}
