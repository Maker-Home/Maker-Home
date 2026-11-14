// Package log is the output log, which writes each change of state to the reader's log. It leaves out
// the two lines meant for the person, because they can name them and the log is kept. It has no
// settings:
//
//	{"kind": "log"}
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

// Show writes the state and the server's reason.
func (o Output) Show(status plugins.Status) error {
	o.Log.Info("state", "state", status.State.String(), "reason", status.Reason)
	return nil
}
