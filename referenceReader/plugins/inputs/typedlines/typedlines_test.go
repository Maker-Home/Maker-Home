package typedlines

import (
	"context"
	"encoding/json"
	"strings"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestEachLineIsAScanAndDoneIsAPress(t *testing.T) {
	block, err := plugins.ParseBlock(json.RawMessage(`{"type":"typedLines"}`))
	if err != nil {
		t.Fatal(err)
	}
	makeInput, err := read(block)
	if err != nil {
		t.Fatal(err)
	}
	input, err := makeInput(plugins.Env{Terminal: strings.NewReader("abc 1\n/done\n")})
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	events := make(chan plugins.Event, 2)
	done := make(chan error)
	go func() { done <- input.Run(ctx, events) }()
	if first, second := <-events, <-events; first.Credential != "abc 1" || !second.Done {
		t.Fatalf("got %+v and %+v", first, second)
	}
	cancel()
	if err := <-done; err == nil {
		t.Fatal("the input ended with no error")
	}
}

func TestTypedLinesNeedATerminalAndTakeNoSettings(t *testing.T) {
	block, err := plugins.ParseBlock(json.RawMessage(`{"type":"typedLines"}`))
	if err != nil {
		t.Fatal(err)
	}
	makeInput, err := read(block)
	if err != nil {
		t.Fatal(err)
	}
	if _, err := makeInput(plugins.Env{}); err == nil {
		t.Fatal("typed lines were made with no terminal")
	}
	extra, err := plugins.ParseBlock(json.RawMessage(`{"type":"typedLines","echo":true}`))
	if err != nil {
		t.Fatal(err)
	}
	if _, err := read(extra); err == nil {
		t.Fatal("a setting typed lines do not have was accepted")
	}
}
