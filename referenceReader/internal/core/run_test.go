package core

import (
	"context"
	"errors"
	"io"
	"log/slog"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

func TestABusyOutputIsGivenOnlyTheNewestStatus(t *testing.T) {
	holder := &newest{waiting: make(chan plugins.Status, 1)}
	holder.show(plugins.Status{State: plugins.Ready})
	holder.show(plugins.Status{State: plugins.Refused})
	holder.show(plugins.Status{State: plugins.Unreachable})
	if got := <-holder.waiting; got.State != plugins.Unreachable {
		t.Fatalf("the output was given %v", got.State)
	}
	select {
	case extra := <-holder.waiting:
		t.Fatalf("a missed status was kept: %v", extra.State)
	default:
	}
}

type recorded struct {
	mu    sync.Mutex
	shown []plugins.Status
}

func (*recorded) Name() string { return "recorded" }

func (r *recorded) Show(status plugins.Status) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.shown = append(r.shown, status)
	return nil
}

func (r *recorded) count() int {
	r.mu.Lock()
	defer r.mu.Unlock()
	return len(r.shown)
}

func TestAnOutputThatCouldNotBeOpenedIsTriedAgainAndThenShownTheNewestStatus(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	var tries atomic.Int32
	inner := &recorded{}
	output := Retry(ctx, "screen", func() (plugins.Output, error) {
		if tries.Add(1) < 3 {
			return nil, errors.New("the panel did not answer")
		}
		return inner, nil
	}, 5*time.Millisecond, make(chan FaultChange, 4), slog.New(slog.NewTextHandler(io.Discard, nil)))
	if err := output.Show(plugins.Status{State: plugins.Ready}); err != nil {
		t.Fatal(err)
	}
	_ = output.Show(plugins.Status{State: plugins.Unreachable})
	for deadline := time.Now().Add(time.Second); inner.count() == 0 && time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
	}
	if inner.count() != 1 || inner.shown[0].State != plugins.Unreachable {
		t.Fatalf("the opened output was shown %+v", inner.shown)
	}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	if inner.count() != 2 {
		t.Fatal("a status after the output opened was not shown")
	}
}

// failing is an input that fails at once a number of times and then runs until its context ends.
type failing struct{ fails atomic.Int32 }

func (*failing) Name() string { return "serialScanner" }

func (f *failing) Run(ctx context.Context, _ chan<- plugins.Event) error {
	if f.fails.Add(-1) >= 0 {
		return errors.New("opening the scanner's port: no such file")
	}
	<-ctx.Done()
	return ctx.Err()
}

func TestAnInputThatFailsIsReportedDownAndTriedAgain(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	steadyFor, restartAfter = 50*time.Millisecond, 10*time.Millisecond
	defer func() { steadyFor, restartAfter = 5*time.Second, 3*time.Second }()
	input := &failing{}
	input.fails.Store(1)
	faults := make(chan FaultChange, 4)
	go runInput(ctx, input, make(chan plugins.Event), faults, slog.New(slog.NewTextHandler(io.Discard, nil)))
	if fault := <-faults; !fault.Down || fault.Fault.Part != "serialScanner" || fault.Fault.Code != FaultInput {
		t.Fatalf("first %+v", fault)
	}
	select {
	case fault := <-faults:
		if fault.Down {
			t.Fatalf("second %+v", fault)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("the input was never reported back")
	}
}
