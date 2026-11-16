// Package standin is the latch standIn: a latch with nothing behind it, for a bench. It logs each
// change and switches nothing. It has no settings:
//
//	{"type": "standIn"}
package standin

import (
	"log/slog"
	"sync"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterLatch("standIn", read) }

func read(block plugins.Block) (plugins.MakeLatch, error) {
	if err := block.Decode(&struct{}{}); err != nil {
		return nil, err
	}
	return func(env plugins.Env) (plugins.Latch, error) { return &Latch{Log: env.Log}, nil }, nil
}

// Latch records each change. A test reads IsOn, from any goroutine.
type Latch struct {
	Log *slog.Logger

	mu sync.Mutex
	on bool
}

// Set records the change.
func (l *Latch) Set(on bool) error {
	l.mu.Lock()
	defer l.mu.Unlock()
	if l.Log != nil && on != l.on {
		l.Log.Info("the stand-in latch switched", "on", on)
	}
	l.on = on
	return nil
}

// IsOn is whether the latch is on.
func (l *Latch) IsOn() bool {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.on
}
