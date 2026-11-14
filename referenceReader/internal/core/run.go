package core

import (
	"context"
	"errors"
	"log/slog"
	"sync"
	"time"

	"makerhome/referenceReader/plugins"
)

// newest hands one output the newest status when it is free. A status that arrives while the output
// is busy replaces the one waiting, so states the output missed are never shown.
type newest struct {
	output  plugins.Output
	waiting chan plugins.Status
}

func (n *newest) show(status plugins.Status) {
	for {
		select {
		case n.waiting <- status:
			return
		default:
			select {
			case <-n.waiting:
			default:
			}
		}
	}
}

// Run drives the machine until the context ends: it starts every input, hands every status to every
// output, and wakes the machine when something is due. On the way out it puts the latch off, tells the
// outputs the reader has stopped, and gives them until the deadline to show it.
func Run(ctx context.Context, o Options, inputs []plugins.Input, outputs []plugins.Output, stopWithin time.Duration) {
	var showing sync.WaitGroup
	holders := make([]*newest, 0, len(outputs))
	for _, output := range outputs {
		holder := &newest{output: output, waiting: make(chan plugins.Status, 1)}
		holders = append(holders, holder)
		showing.Add(1)
		go func() {
			defer showing.Done()
			for status := range holder.waiting {
				if err := holder.output.Show(status); err != nil {
					o.Log.Error("an output failed", "output", holder.output.Name(), "error", err)
				}
			}
		}()
	}
	o.Show = func(status plugins.Status) {
		for _, holder := range holders {
			holder.show(status)
		}
	}

	events := make(chan plugins.Event, 16)
	faults := make(chan inputFault, 16)
	for _, input := range inputs {
		go runInput(ctx, input, events, faults, o.Log)
	}

	machine := NewMachine(o)
	machine.Start(time.Now())
	for ctx.Err() == nil {
		wait := time.NewTimer(time.Until(machine.Next()))
		select {
		case <-ctx.Done():
		case event := <-events:
			machine.Handle(time.Now(), event)
		case fault := <-faults:
			machine.InputFault(time.Now(), fault.name, fault.down)
		case <-wait.C:
			machine.Tick(time.Now())
		}
		wait.Stop()
	}

	machine.Stop()
	for _, holder := range holders {
		close(holder.waiting)
	}
	done := make(chan struct{})
	go func() { showing.Wait(); close(done) }()
	select {
	case <-done:
	case <-time.After(stopWithin):
		o.Log.Error("an output was still busy when the reader stopped")
	}
}

// inputFault says an input has failed, or has run long enough since to count as back.
type inputFault struct {
	name string
	down bool
}

// steadyFor is how long an input must run without failing to count as back, and restartAfter how long
// the loop waits before starting a failed input again. A test shortens them.
var (
	steadyFor    = 5 * time.Second
	restartAfter = 3 * time.Second
)

// runInput keeps one input running, starting it again a little after each failure, such as a scanner
// that is not plugged in. It tells the loop when the input fails and when it is back, and logs a
// failure only when it differs from the one before, so a scanner left out does not fill the journal.
func runInput(ctx context.Context, input plugins.Input, events chan<- plugins.Event, faults chan<- inputFault, log *slog.Logger) {
	tell := func(down bool) {
		select {
		case faults <- inputFault{name: input.Name(), down: down}:
		case <-ctx.Done():
		}
	}
	last, steadyFor, restartAfter := "", steadyFor, restartAfter
	for ctx.Err() == nil {
		steady := time.AfterFunc(steadyFor, func() { tell(false) })
		err := input.Run(ctx, events)
		steady.Stop()
		if ctx.Err() != nil {
			return
		}
		if err == nil {
			err = errors.New("it stopped with no error")
		}
		if err.Error() != last {
			log.Error("an input stopped", "input", input.Name(), "error", err)
			last = err.Error()
		}
		tell(true)
		select {
		case <-ctx.Done():
		case <-time.After(restartAfter):
		}
	}
}

// Retry is an output that could not be opened as the reader started, such as a panel that did not
// answer. It tries to open the output again every so often until it opens or the context ends, and
// then shows it the newest status. Until then it shows nothing, and the reader runs without it.
func Retry(ctx context.Context, name string, open func() (plugins.Output, error), every time.Duration, log *slog.Logger) plugins.Output {
	r := &retried{name: name}
	go func() {
		last := ""
		for {
			select {
			case <-ctx.Done():
				return
			case <-time.After(every):
			}
			output, err := open()
			if err != nil {
				if err.Error() != last {
					log.Error("an output still cannot be opened", "output", name, "error", err)
					last = err.Error()
				}
				continue
			}
			log.Info("an output was opened", "output", name)
			r.opened(output, log)
			return
		}
	}()
	return r
}

type retried struct {
	name   string
	mu     sync.Mutex
	output plugins.Output
	newest *plugins.Status
}

func (r *retried) Name() string { return r.name }

func (r *retried) Show(status plugins.Status) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.newest = &status
	if r.output == nil {
		return nil
	}
	return r.output.Show(status)
}

func (r *retried) opened(output plugins.Output, log *slog.Logger) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.output = output
	if r.newest == nil {
		return
	}
	if err := output.Show(*r.newest); err != nil {
		log.Error("an output failed", "output", r.name, "error", err)
	}
}
