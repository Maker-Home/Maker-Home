package log

import (
	"bytes"
	"log/slog"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

func TestTheLogWritesTheStateAndReasonAndNeverWordsForAPerson(t *testing.T) {
	var logged bytes.Buffer
	output := Output{Log: slog.New(slog.NewTextHandler(&logged, nil))}
	screen := plugins.NewScreen("classInSession", []plugins.Value{{Name: "title", Text: "Laser Basics with Sam"}})
	_ = output.Show(plugins.Status{State: plugins.Ready, Screen: screen})
	_ = output.Show(plugins.Status{State: plugins.Allowed, Reason: "", Line1: "Sam Rivera", Line2: "Laser 1 ready", Session: true, Until: time.Now()})
	_ = output.Show(plugins.Status{State: plugins.Refused, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"})
	_ = output.Show(plugins.Status{State: plugins.Unlocked, Reason: "unlocked", Line1: "Unlocked", Line2: "No scan needed"})
	text := logged.String()
	for _, word := range []string{"Sam", "Laser", "certified"} {
		if strings.Contains(text, word) {
			t.Fatalf("the log wrote %q: %s", word, text)
		}
	}
	if !strings.Contains(text, "state=refused") || !strings.Contains(text, "reason=certificationMissing") || !strings.Contains(text, "state=unlocked") || strings.Contains(text, "No scan") {
		t.Fatalf("the log did not write the state and reason: %s", text)
	}
}
