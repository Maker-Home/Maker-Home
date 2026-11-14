package serialscanner

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestCodesAreSplitAtTheirEndingsAndOtherwiseUnchanged(t *testing.T) {
	sent := "mb.v1.aE-s3_bV.x9==\r0526991279\r\n\n with spaces \n"
	events := make(chan plugins.Event, 8)
	_ = Read(context.Background(), strings.NewReader(sent), events)
	close(events)
	var got []string
	for event := range events {
		got = append(got, event.Credential)
	}
	want := []string{"mb.v1.aE-s3_bV.x9==", "0526991279", " with spaces "}
	if strings.Join(got, "|") != strings.Join(want, "|") {
		t.Fatalf("got %q, want %q", got, want)
	}
}

func TestTheScannersPortIsNeededAndNoOtherWord(t *testing.T) {
	for text, good := range map[string]bool{
		`{"kind":"serialScanner","path":"/dev/serial/by-id/x"}`:             true,
		`{"kind":"serialScanner"}`:                                          false,
		`{"kind":"serialScanner","path":"/dev/serial/by-id/x","baud":9600}`: false,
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
