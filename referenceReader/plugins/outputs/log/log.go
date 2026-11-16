// Package log is the output log, which writes each change of state to the reader's log. It leaves out
// the two lines meant for the person, because they can name them and the log is kept. It has no
// settings:
//
//	{"type": "log"}
package log

import (
	"log/slog"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterOutput("log", read) }

func read(block plugins.Block) (plugins.MakeOutput, error) {
	if err := block.Decode(&struct{}{}); err != nil {
		return nil, err
	}
	return func(env plugins.Env) (plugins.Output, error) { return Output{Log: env.Log}, nil }, nil
}

// Output writes to one logger.
type Output struct {
	Log *slog.Logger
}

// Name names the output in the log.
func (Output) Name() string { return "log" }

// Show writes the state and the server's reason. In a demonstration it writes a line of its own that
// names the demonstration, with what is shown and never as a state, so that no line of a
// demonstration reads as a real answer.
func (o Output) Show(status plugins.Status) error {
	if status.Demonstration != "" {
		o.Log.Info("demonstration screen, nothing switched", "demonstration", status.Demonstration, "shows", status.State.String(), "reason", status.Reason)
		return nil
	}
	o.Log.Info("state", "state", status.State.String(), "reason", status.Reason)
	return nil
}
