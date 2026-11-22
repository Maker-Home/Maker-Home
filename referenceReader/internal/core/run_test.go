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

// pressing is an input that hands on each event it is given.
type pressing struct{ events chan plugins.Event }

func (*pressing) Name() string { return "pressing" }

func (p *pressing) Run(ctx context.Context, events chan<- plugins.Event) error {
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case event := <-p.events:
			events <- event
		}
	}
}

// stalling is a checker whose state read waits until it is let go, as a loop stuck on a call.
type stalling struct {
	*fakeChecker
	letGo chan struct{}
}

func (s *stalling) State(ctx context.Context) (Guarded, error) {
	<-s.letGo
	return s.fakeChecker.State(ctx)
}

// running starts the loop with the checker given and an input it can be pressed through, and answers
// how many times the loop said it is alive, and a stop that waits for the loop to end.
func running(t *testing.T, checker Checker) (*atomic.Int32, *pressing, func()) {
	t.Helper()
	var alive atomic.Int32
	input := &pressing{events: make(chan plugins.Event)}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	o := Options{
		Latch: &fakeLatch{}, Log: slog.New(slog.DiscardHandler), Connect: func() (Checker, error) { return checker, nil },
		Heartbeat: time.Hour, Misses: 2, RefusedFor: time.Second, RepeatGuard: time.Second, KeyCheck: time.Hour,
		CallTimeout: time.Second, OpenFor: time.Second, Alive: func() { alive.Add(1) },
	}
	go func() {
		Run(ctx, o, nil, nil, []plugins.Input{input}, nil, time.Second)
		close(done)
	}()
	return &alive, input, func() { cancel(); <-done }
}

func TestTheLoopSaysItIsAliveOnEachPass(t *testing.T) {
	alive, input, stop := running(t, &fakeChecker{inService: true})
	defer stop()
	for range 3 {
		input.events <- plugins.Event{Done: true}
	}
	for deadline := time.Now().Add(2 * time.Second); alive.Load() < 4 && time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
	}
	if alive.Load() < 4 {
		t.Fatalf("the loop said it is alive %d times for its first pass and three events", alive.Load())
	}
}

func TestAStalledLoopSaysNothing(t *testing.T) {
	checker := &stalling{fakeChecker: &fakeChecker{inService: true}, letGo: make(chan struct{})}
	alive, _, stop := running(t, checker)
	// It says so once, before the call, and then nothing while the call does not end.
	time.Sleep(50 * time.Millisecond)
	stuck := alive.Load()
	time.Sleep(200 * time.Millisecond)
	if stuck > 1 || alive.Load() != stuck {
		t.Fatalf("a loop stuck on its state read said it is alive %d times, then %d", stuck, alive.Load())
	}
	close(checker.letGo)
	for deadline := time.Now().Add(2 * time.Second); alive.Load() == stuck && time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
	}
	if alive.Load() == stuck {
		t.Fatal("the loop said nothing once it was let go")
	}
	stop()
}

// slowServer answers each call only as its time runs out, and records how many times the loop had said
// it is alive when each call was made, and how long each call was given.
type slowServer struct {
	*fakeChecker
	alive *atomic.Int32
	seen  []int32
	given []time.Duration
}

func (s *slowServer) record(ctx context.Context) {
	deadline, _ := ctx.Deadline()
	s.seen, s.given = append(s.seen, s.alive.Load()), append(s.given, time.Until(deadline).Round(time.Second))
}

func (s *slowServer) State(ctx context.Context) (Guarded, error) {
	s.record(ctx)
	return s.fakeChecker.State(ctx)
}

func (s *slowServer) End(ctx context.Context, _, _ string, _ time.Time) error {
	s.record(ctx)
	return context.DeadlineExceeded
}

func (s *slowServer) Report(ctx context.Context, _ []Fault) error {
	s.record(ctx)
	return context.DeadlineExceeded
}

func TestAPassOfSeveralCallsSaysItIsAliveBeforeEach(t *testing.T) {
	var alive atomic.Int32
	server := &slowServer{fakeChecker: &fakeChecker{inService: true, session: "session1"}, alive: &alive}
	m := NewMachine(Options{
		Latch: &fakeLatch{}, Log: slog.New(slog.DiscardHandler), Show: func(plugins.Status) {}, Connect: func() (Checker, error) { return server, nil },
		Heartbeat: time.Minute, Misses: 2, RefusedFor: time.Second, RepeatGuard: time.Second, KeyCheck: time.Minute,
		CallTimeout: 5 * time.Second, OpenFor: time.Second, Alive: func() { alive.Add(1) },
	})
	m.Start(time.Unix(1000, 0))
	// The state read, the end of the session it names that the reader does not hold, the health report
	// and the end tried again: calls in one pass, each given 5 seconds, each after a word of its own.
	if len(server.seen) < 3 {
		t.Fatalf("the pass made %d calls", len(server.seen))
	}
	for i, seen := range server.seen {
		if seen != int32(i+1) {
			t.Fatalf("the loop had said it is alive %v times at its calls", server.seen)
		}
	}
	for _, given := range server.given {
		if given != 5*time.Second {
			t.Fatalf("a call was given %v", given)
		}
	}
}

// stuckScreen is an output that takes until it is let go to show the stopped screen.
type stuckScreen struct{ letGo chan struct{} }

func (*stuckScreen) Name() string { return "screen" }

func (s *stuckScreen) Show(status plugins.Status) error {
	if status.Reason == "stopped" {
		<-s.letGo
	}
	return nil
}

func TestTheWatchdogIsToldWhileTheStoppedScreenIsDrawn(t *testing.T) {
	stoppingAlive = 10 * time.Millisecond
	defer func() { stoppingAlive = LongestWait }()
	var alive atomic.Int32
	screen := &stuckScreen{letGo: make(chan struct{})}
	latch := &fakeLatch{}
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	o := Options{
		Latch: latch, Log: slog.New(slog.DiscardHandler), Connect: func() (Checker, error) { return &fakeChecker{inService: true}, nil },
		Heartbeat: time.Hour, Misses: 2, RefusedFor: time.Second, RepeatGuard: time.Second, KeyCheck: time.Hour,
		CallTimeout: time.Second, OpenFor: time.Second, Alive: func() { alive.Add(1) },
	}
	go func() {
		Run(ctx, o, nil, nil, nil, []plugins.Output{screen}, 5*time.Second)
		close(done)
	}()
	for deadline := time.Now().Add(2 * time.Second); alive.Load() == 0 && time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
	}
	cancel()
	before := alive.Load()
	time.Sleep(100 * time.Millisecond)
	if alive.Load() <= before+2 || latch.on {
		t.Fatalf("while the stopped screen was drawn the watchdog was told %d times, latch on %v", alive.Load()-before, latch.on)
	}
	close(screen.letGo)
	<-done
}
