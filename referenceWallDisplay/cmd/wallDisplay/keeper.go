package main

import (
	"context"
	"fmt"
	"log/slog"
	"net/http"
	"strconv"
	"sync/atomic"
	"time"

	"makerhome/referenceWallDisplay/internal/screens"
)

// The display's own watchdog acts first, and the service manager's second. The display runs one loop.
// A loop that makes no progress within twice its pace is restarted here: its context ends, it has
// restartWait to end, and a new loop starts. Only a loop that does not end in time, or a listener that
// stops, keeps the display from telling the service manager it is alive, so that the service manager
// restarts the whole display.
const (
	// restartWait is how long a loop that is stopped has to end, before it counts as hung.
	restartWait = 10 * time.Second
	// keepEvery is how often the loop's progress is looked at.
	keepEvery = 10 * time.Second
	// pageWait is the longest the page's own address may take to answer the display's own ask.
	pageWait = 2 * time.Second
)

// keeper runs the display's loop and restarts it where it is stuck.
type keeper struct {
	// start runs one loop with its health until its context ends.
	start  func(ctx context.Context, health *screens.Health)
	within time.Duration
	every  time.Duration
	log    *slog.Logger
	// now is the clock, time.Now where it is nil.
	now func() time.Time
	// hung is set where a loop that was stopped did not end in time. It is left as it is: only the
	// display's restart ends it.
	hung atomic.Bool
}

func (k *keeper) clock() time.Time {
	if k.now != nil {
		return k.now()
	}
	return time.Now()
}

// run runs the loop until the context ends, starting it again where it is stuck or ends by itself. It
// returns at once where a loop hung.
func (k *keeper) run(ctx context.Context) {
	for {
		health := screens.NewHealth()
		loopCtx, cancel := context.WithCancel(ctx)
		ended := make(chan struct{})
		go func() { defer close(ended); k.start(loopCtx, health) }()
		again := k.watch(ctx, health, ended)
		cancel()
		if !again {
			return
		}
		if !k.waitEnd(ended) {
			return
		}
	}
}

// watch looks at a loop's progress until it is to be started again, and answers true then: it made no
// progress in twice its pace, or ended by itself. It answers false where the context ended.
func (k *keeper) watch(ctx context.Context, health *screens.Health, ended chan struct{}) bool {
	ticker := time.NewTicker(k.every)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return false
		case <-ended:
			if ctx.Err() != nil {
				return false
			}
			k.log.Error("the display's loop ended by itself, and is started again")
			return true
		case <-ticker.C:
			if health.Stuck(k.clock()) {
				k.log.Error("the display's loop made no progress in twice its pace, and is restarted")
				return true
			}
		}
	}
}

// waitEnd waits for a loop told to end, and marks it hung where it does not end within the time.
func (k *keeper) waitEnd(ended chan struct{}) bool {
	select {
	case <-ended:
		return true
	case <-time.After(k.within):
		k.hung.Store(true)
		k.log.Error("the display's loop did not end in time, so the display is let restart")
		return false
	}
}

// wellness is whether the display is well, for the service manager's watchdog: the page's listener
// answering, the hook's listener serving on the port it opened, and the loop not hung.
type wellness struct {
	keeper    *keeper
	hooksDown atomic.Bool
	page      func() error
}

// well says whether the display is well, and why not where it is not.
func (w *wellness) well() (bool, string) {
	switch {
	case w.hooksDown.Load():
		return false, "the hook's listener stopped"
	case w.keeper != nil && w.keeper.hung.Load():
		return false, "the display's loop did not end when it was restarted"
	}
	if w.page != nil {
		if err := w.page(); err != nil {
			return false, "the page's listener does not answer: " + err.Error()
		}
	}
	return true, ""
}

// pageAnswers asks the page's own address for /version, as the kiosk browser would, and answers nil
// where it answers 200.
func pageAnswers(port int) error {
	client := &http.Client{Timeout: pageWait}
	response, err := client.Get("http://127.0.0.1:" + strconv.Itoa(port) + "/version")
	if err != nil {
		return err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return fmt.Errorf("it answered %d", response.StatusCode)
	}
	return nil
}

// waitForPage waits until the page answers, or the context ends, trying every tenth of a second.
func waitForPage(ctx context.Context, page func() error) {
	for page() != nil {
		select {
		case <-ctx.Done():
			return
		case <-time.After(100 * time.Millisecond):
		}
	}
}
