// Package typedlines is the input typedLines, the stand-in for a scanner: each line typed at the
// terminal is a scanned credential. The line /done is a press of Done. It has no settings:
//
//	{"type": "typedLines"}
package typedlines

import (
	"bufio"
	"context"
	"errors"
	"fmt"
	"io"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterInput("typedLines", read) }

func read(block plugins.Block) (plugins.MakeInput, error) {
	if err := block.Decode(&struct{}{}); err != nil {
		return nil, err
	}
	return func(env plugins.Env) (plugins.Input, error) {
		if env.Terminal == nil {
			return nil, errors.New("the reader was started with no terminal to read typed lines from")
		}
		return Input{From: env.Terminal}, nil
	}, nil
}

// Input reads lines from a reader, which is the terminal when the reader is run by hand.
type Input struct {
	From io.Reader
}

// Name names the input in the log.
func (Input) Name() string { return "typedLines" }

// Run reports each line until the lines end.
func (i Input) Run(ctx context.Context, events chan<- plugins.Event) error {
	scanner := bufio.NewScanner(i.From)
	for scanner.Scan() {
		event := plugins.Event{Credential: scanner.Text()}
		if scanner.Text() == "/done" {
			event = plugins.Event{Done: true}
		}
		select {
		case events <- event:
		case <-ctx.Done():
			return ctx.Err()
		}
	}
	if err := scanner.Err(); err != nil {
		return fmt.Errorf("reading the typed lines: %w", err)
	}
	<-ctx.Done()
	return errors.New("the typed lines ended")
}
