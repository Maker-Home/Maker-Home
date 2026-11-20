package screens

import (
	"context"
	"errors"
	"log/slog"
	"time"

	"makerhome/referenceWallDisplay/internal/server"
)

// The loop's waits, as the reader's are: the pace until a heartbeat names one, the wait after a
// failure, the fewest seconds between two reads, and how many heartbeats in a row fail before the
// server is shown as out of reach.
const (
	FirstPace = 60 * time.Second
	Retry     = 10 * time.Second
	Shortest  = 10 * time.Second
	Misses    = 2
)

// Caller is the server, read with the display's key.
type Caller interface {
	Source
	Current(ctx context.Context) (server.Hardware, error)
}

// Loop reads the server and sets the board: every half of the heartbeat's pace, the key's own state,
// then the read of the screen it names.
type Loop struct {
	Board *Board
	// Connect is the server with the display's key, or server.ErrNoKey or server.ErrNoServer where it
	// is not set up.
	Connect func() (Caller, error)
	// KeyRefused removes the saved key, which the server no longer takes.
	KeyRefused func()
	// Address is the device's own address on the network, empty where it has none.
	Address func() string
	Log     *slog.Logger

	every  time.Duration
	misses int
}

// Run steps until ctx ends, waiting between steps as each step says.
func (l *Loop) Run(ctx context.Context) {
	for {
		wait := l.Step(ctx)
		timer := time.NewTimer(wait)
		select {
		case <-ctx.Done():
			timer.Stop()
			return
		case <-timer.C:
		}
	}
}

// Step reads the server once, sets the board, and answers how long to wait before the next step.
func (l *Loop) Step(ctx context.Context) time.Duration {
	caller, err := l.Connect()
	if err != nil {
		if !errors.Is(err, server.ErrNoKey) && !errors.Is(err, server.ErrNoServer) {
			l.log().Error("the display's key or server cannot be read", "error", err)
		}
		l.misses = 0
		l.Board.ShowOwn(NotSetUp(l.address()), "")
		return Retry
	}
	hardware, err := caller.Current(ctx)
	if err != nil {
		return l.failed(err, "")
	}
	if hardware.Every > 0 {
		l.every = hardware.Every
	}
	switch entry, known := layouts[hardware.Layout]; {
	case hardware.Layout == "":
		l.Board.ShowOwn(NoScreen(hardware.Name), hardware.Name)
	case !known:
		l.Board.ShowOwn(Unknown(hardware.Layout), hardware.Name)
	default:
		data, err := entry.layout.Read(ctx, caller, l.Board.now().In(l.Board.zone()))
		if err != nil {
			return l.failed(err, hardware.Name)
		}
		l.Board.ShowLayout(hardware.Layout, data, hardware.Name)
	}
	l.misses = 0
	return l.pace()
}

// pace is half the heartbeat's pace, and never under Shortest.
func (l *Loop) pace() time.Duration {
	every := l.every
	if every <= 0 {
		every = FirstPace
	}
	return max(every/2, Shortest)
}

// failed is what a call that failed shows, and how long to wait before the next step. name is the
// hardware's, where the heartbeat answered.
func (l *Loop) failed(err error, name string) time.Duration {
	l.log().Info("a call to the server failed", "error", err)
	switch {
	case errors.Is(err, server.ErrKeyRefused):
		l.KeyRefused()
		l.misses = 0
		l.Board.ShowOwn(NotSetUp(l.address()), "")
		return Retry
	case errors.Is(err, server.ErrAddressNotAllowed):
		l.Board.ShowOwn(NetworkRefused, name)
		return l.pace()
	case errors.Is(err, server.ErrMayNotAsk):
		l.Board.ShowOwn(ScreenRefused, name)
		return l.pace()
	case errors.Is(err, server.ErrOverLimit):
		if wait := server.RetryAfter(err); wait > 0 {
			return wait
		}
		return l.pace()
	case errors.Is(err, server.ErrClockNotSet):
		l.Board.ShowOwn(Starting, name)
		return Retry
	}
	l.misses++
	if l.misses >= Misses {
		l.Board.ShowOwn(CannotReach, name)
	}
	return Retry
}

// address is the device's own address.
func (l *Loop) address() string {
	if l.Address == nil {
		return ""
	}
	return l.Address()
}

// log is the loop's logger.
func (l *Loop) log() *slog.Logger {
	if l.Log == nil {
		return slog.New(slog.DiscardHandler)
	}
	return l.Log
}
