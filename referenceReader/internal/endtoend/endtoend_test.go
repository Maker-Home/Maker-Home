package endtoend

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/paths"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/inputs/typedlines"
	latch "makerhome/referenceReader/plugins/latches/standin"
)

// recording is an output that keeps every status it is shown. It can show a one-time code, as a
// screen does, and can be made to fail.
type recording struct {
	mu    sync.Mutex
	shown []plugins.Status
	fail  bool
}

func (*recording) Name() string { return "recording" }

func (*recording) ShowsCode() bool { return true }

func (r *recording) Show(status plugins.Status) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.shown = append(r.shown, status)
	if r.fail {
		return errors.New("the panel did not answer")
	}
	return nil
}

func (r *recording) failing(fail bool) {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.fail = fail
}

// everything is every status the output was shown.
func (r *recording) everything() []plugins.Status {
	r.mu.Lock()
	defer r.mu.Unlock()
	return append([]plugins.Status(nil), r.shown...)
}

func (r *recording) last() plugins.Status {
	r.mu.Lock()
	defer r.mu.Unlock()
	if len(r.shown) == 0 {
		return plugins.Status{State: -1}
	}
	return r.shown[len(r.shown)-1]
}

// rig is one reader against one stand-in server.
type rig struct {
	t      *testing.T
	stand  *standin.Server
	web    *httptest.Server
	typed  *io.PipeWriter
	latch  *latch.Latch
	output *recording
	stop   context.CancelFunc
	done   chan struct{}
	ctx    context.Context
	faults chan core.FaultChange
	ready  chan struct{}
	// stopsAs is the reason of the last status the reader shows as it stops.
	stopsAs string
	// everOn counts every time the loop switched the latch on.
	everOn atomic.Int32
	// handedIn is the body of every set-up code handed to the stand-in, as it was sent, and calls counts
	// every call the stand-in was made.
	handedIn bodies
	calls    atomic.Int32
	// cut is set while the stand-in is out of reach: every call is cut off unanswered.
	cut atomic.Bool
	// options are what the loop was started with, so that it can be started again.
	options core.Options
}

// bodies keeps the body of every request it is handed.
type bodies struct {
	mu   sync.Mutex
	sent []string
}

func (b *bodies) add(body string) { b.mu.Lock(); b.sent = append(b.sent, body); b.mu.Unlock() }

func (b *bodies) all() []string {
	b.mu.Lock()
	defer b.mu.Unlock()
	return append([]string(nil), b.sent...)
}

// keeping keeps the body of every set-up code handed in, then hands the request on.
func (r *rig) keeping(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, request *http.Request) {
		r.calls.Add(1)
		if r.cut.Load() {
			panic(http.ErrAbortHandler)
		}
		if request.Method == http.MethodPost && request.URL.Path == paths.HardwareKeys {
			body, _ := io.ReadAll(io.LimitReader(request.Body, 1<<16))
			r.handedIn.add(string(body))
			request.Body = io.NopCloser(bytes.NewReader(body))
		}
		next.ServeHTTP(w, request)
	})
}

// watched is the rig's latch, counting every time it is switched on.
type watched struct {
	*latch.Latch
	on *atomic.Int32
}

func (w watched) Set(on bool) error {
	if on {
		w.on.Add(1)
	}
	return w.Latch.Set(on)
}

// start starts a reader against a stand-in with the options given. Where they name no Names, the
// stand-in answers in those STANDIN_NAMES calls (placeAndHeartbeat, expectedEvery or
// heartbeatInterval), so the whole of this test can be run against each form of the server's names,
// and otherwise in its default, the real server's.
func start(t *testing.T, o standin.Options, key, device string, more ...func(*rig, *core.Options)) *rig {
	t.Helper()
	if called := os.Getenv("STANDIN_NAMES"); called != "" && o.Names == standin.NamesDefault {
		names, ok := standin.NamesCalled(called)
		if !ok {
			t.Fatalf("STANDIN_NAMES is %q: it is placeAndHeartbeat, expectedEvery or heartbeatInterval", called)
		}
		o.Names = names
	}
	r := &rig{t: t, stand: standin.New(o), latch: &latch.Latch{}, output: &recording{}, done: make(chan struct{}),
		faults: make(chan core.FaultChange, 16), ready: make(chan struct{}, 1), stopsAs: "stopped"}
	r.web = httptest.NewTLSServer(r.keeping(r.stand.Handler()))
	log := slog.New(slog.DiscardHandler)
	options := core.Options{
		Latch: watched{r.latch, &r.everOn}, Log: log, Address: func() string { return "192.0.2.1" },
		Server:    func() string { return r.web.URL },
		Heartbeat: 150 * time.Millisecond, Misses: 2, RefusedFor: 300 * time.Millisecond, RepeatGuard: 100 * time.Millisecond,
		KeyCheck: 100 * time.Millisecond, CallTimeout: 2 * time.Second, OpenFor: time.Second,
		Connect: func() (core.Checker, error) {
			return accesscheck.New(r.web.URL, key, device, "endToEnd", r.web.Client())
		},
	}
	for _, change := range more {
		change(r, &options)
	}
	r.options = options
	r.run()
	t.Cleanup(func() {
		r.stop()
		_ = r.typed.Close()
		<-r.done
		r.web.Close()
		if r.latch.IsOn() {
			t.Error("the latch was on after the reader stopped")
		}
		if last := r.output.last(); last.Reason != r.stopsAs {
			t.Errorf("the last status was %+v, not the stopped one", last)
		}
	})
	return r
}

// run starts the loop with the rig's options.
func (r *rig) run() {
	reading, typed := io.Pipe()
	r.typed = typed
	ctx, cancel := context.WithCancel(context.Background())
	r.stop, r.ctx = cancel, ctx
	done := make(chan struct{})
	r.done = done
	go func() {
		core.Run(ctx, r.options, r.faults, r.ready, []plugins.Input{typedlines.Input{From: reading}}, []plugins.Output{r.output}, 5*time.Second)
		close(done)
	}()
}

// restart stops the loop and starts it again with the same options, against the same stand-in, as a
// restart of the reader's program does. What the options keep, such as a saved key, is kept.
func (r *rig) restart() {
	r.t.Helper()
	r.restartWith(func() {})
}

// restartWith stops the loop, does what is given while it is stopped, and starts it again.
func (r *rig) restartWith(between func()) {
	r.t.Helper()
	r.stop()
	_ = r.typed.Close()
	<-r.done
	between()
	r.output.mu.Lock()
	r.output.shown = nil
	r.output.mu.Unlock()
	r.run()
}

// scan types one line, as a scanner would hand it over.
func (r *rig) scan(text string) {
	r.t.Helper()
	if _, err := fmt.Fprintln(r.typed, text); err != nil {
		r.t.Fatal(err)
	}
}

// waitFor waits up to three seconds for the newest status to be as wanted.
func (r *rig) waitFor(what string, wanted func(plugins.Status) bool) plugins.Status {
	r.t.Helper()
	for deadline := time.Now().Add(3 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if last := r.output.last(); wanted(last) {
			return last
		}
	}
	r.t.Fatalf("waiting for %s, the reader showed %+v", what, r.output.last())
	return plugins.Status{}
}

func (r *rig) waitForState(state plugins.State) plugins.Status {
	r.t.Helper()
	return r.waitFor(state.String(), func(s plugins.Status) bool { return s.State == state })
}

// latchOnWithin watches the latch for a while and answers whether it was ever on.
func (r *rig) latchOnWithin(d time.Duration) bool {
	for deadline := time.Now().Add(d); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if r.latch.IsOn() {
			return true
		}
	}
	return false
}

func TestADoorOpensForItsSecondsAndCloses(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, Screen: standin.Welcome()}, "benchKey", "")
	ready := r.waitForState(plugins.Ready)
	if ready.Screen.Layout != "welcome" || ready.Screen.Text("heading") != standin.Heading {
		t.Fatalf("the waiting screen was %+v", ready)
	}
	r.scan("member-one")
	allowed := r.waitForState(plugins.Allowed)
	if !r.latch.IsOn() || allowed.Session || allowed.Line1 != "Stand-in M." || allowed.Line2 != "Go ahead" {
		t.Fatalf("latch on %v, shown %+v", r.latch.IsOn(), allowed)
	}
	opened := time.Now()
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	if held := time.Since(opened); held < 800*time.Millisecond {
		t.Fatalf("the door was open for %v", held)
	}
	r.waitForState(plugins.Ready)
}

func TestADoorRefusesWithTheServersWordsOrItsOwnAndNeverOpens(t *testing.T) {
	r := inScene(t, "frontDoor")
	r.waitForState(plugins.Ready)
	for _, card := range standin.Cards() {
		if card.Group != standin.GroupServer && card.Group != standin.GroupReader {
			continue
		}
		r.scan(card.Scan)
		refused := r.waitFor(card.Scan+" refused", func(s plugins.Status) bool { return s.State == plugins.Refused && s.Line1 == card.Line1 })
		if refused.Line2 != card.Line2 || strings.Contains(refused.Line1+refused.Line2, card.Scan) {
			t.Fatalf("%s showed %q, %q", card.Scan, refused.Line1, refused.Line2)
		}
		if r.latch.IsOn() {
			t.Fatalf("%s switched the latch on", card.Scan)
		}
		r.waitForState(plugins.Ready)
	}
}

func TestAServerOutOfReachIsShownAndEveryScanRefused(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "benchKey", "")
	r.waitForState(plugins.Ready)
	r.web.CloseClientConnections()
	r.web.Listener.Close()
	unreachable := r.waitForState(plugins.Unreachable)
	if unreachable.Line1 != "Out of order" || unreachable.Line2 != "Cannot reach the server" {
		t.Fatalf("shown %+v", unreachable)
	}
	r.scan("member-one")
	if r.latchOnWithin(500 * time.Millisecond) {
		t.Fatal("a scan with the server out of reach switched the latch on")
	}
}

func TestARefusedKeyIsNotSetUpAndAsksNothingMore(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "revoked", "")
	shown := r.waitForState(plugins.NotSetUp)
	if shown.Line2 != "Key refused: set it up on the server and scan the new code" {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member-one")
	if r.latchOnWithin(300 * time.Millisecond) {
		t.Fatal("a reader whose key was refused switched the latch on")
	}
}

func TestAKeyWithoutThePermissionIsOutOfOrderAndSendsNoCheck(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "notReader", "")
	shown := r.waitForState(plugins.Fault)
	if shown.Line1 != "Out of order" || shown.Line2 != "This reader may not check codes just now" {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member-one")
	if r.latchOnWithin(300 * time.Millisecond) {
		t.Fatal("a reader without the permission switched the latch on")
	}
}

func device(t *testing.T, onAndOff bool, seconds int) *rig {
	t.Helper()
	r := start(t, standin.Options{Device: true, OnAndOff: onAndOff, Seconds: seconds, Screen: standin.DeviceScreen()}, "benchKey", "laser1")
	ready := r.waitForState(plugins.Ready)
	if ready.Screen.Layout != "device" || ready.Screen.Text("state") != "Free" {
		t.Fatalf("the waiting screen was %+v", ready)
	}
	return r
}

func TestADeviceSessionOpensAndDoneEndsItAndTheServerIsTold(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	session := r.waitForState(plugins.Allowed)
	if !session.Session || session.Until.Before(time.Now().Add(50*time.Second)) || !r.latch.IsOn() {
		t.Fatalf("latch on %v, shown %+v", r.latch.IsOn(), session)
	}
	r.scan("member-two")
	inUse := r.waitForState(plugins.Refused)
	if inUse.Reason != "inUse" || !r.latch.IsOn() {
		t.Fatalf("another person's scan showed %+v, latch on %v", inUse, r.latch.IsOn())
	}
	if back := r.waitForState(plugins.Allowed); back != session {
		t.Fatalf("the session screen did not come back: %+v", back)
	}
	r.scan("/done")
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	r.waitFor("the device free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
	r.scan("member-two")
	if second := r.waitForState(plugins.Allowed); !second.Session {
		t.Fatalf("the device was not free for another person: %+v", second)
	}
}

func TestADeviceSessionEndsWhenItsTimeRunsOut(t *testing.T) {
	r := device(t, true, 1)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	r.waitForState(plugins.Ready)
	r.scan("member-two")
	if next := r.waitFor("another session", func(s plugins.Status) bool { return s.State != plugins.Ready }); next.State != plugins.Allowed {
		t.Fatalf("the server was not told the session ended: %+v", next)
	}
}

func TestOnOnlyAScanExtendsTheSession(t *testing.T) {
	r := device(t, false, 2)
	r.scan("member-one")
	first := r.waitForState(plugins.Allowed)
	time.Sleep(time.Second)
	r.scan("member-one")
	extended := r.waitFor("the session extended", func(s plugins.Status) bool { return s.Until.After(first.Until) })
	if extended.Line2 != "Session extended" {
		t.Fatalf("shown %+v", extended)
	}
	time.Sleep(time.Until(first.Until) + 300*time.Millisecond)
	if !r.latch.IsOn() {
		t.Fatal("the latch went off at the first session's time")
	}
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
}

func TestOnAndOffScanningAgainEndsTheSession(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	time.Sleep(200 * time.Millisecond)
	r.scan("member-one")
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	r.waitFor("the device free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
}

func TestOutOfServiceIsShownWithNobodyScanningAndClears(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	r.stand.SetOutOfService("The lens is cracked")
	shown := r.waitForState(plugins.OutOfService)
	if shown.Line2 != "The lens is cracked" || !shown.Screen.IsZero() {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member-one")
	refused := r.waitForState(plugins.Refused)
	if refused.Reason != "outOfService" || r.latch.IsOn() {
		t.Fatalf("shown %+v", refused)
	}
	r.waitForState(plugins.OutOfService)
	r.stand.SetOutOfService("Mirrors being realigned")
	r.waitFor("the longer reason", func(s plugins.Status) bool { return s.Line2 == "Mirrors being realigned" })
	r.scan("member-two")
	refused = r.waitForState(plugins.Refused)
	if refused.Line1 != "Out of service" || refused.Line2 != "Mirrors being realig" || r.latch.IsOn() {
		t.Fatalf("shown %+v", refused)
	}
	r.waitForState(plugins.OutOfService)
	r.stand.SetOutOfService("")
	r.waitForState(plugins.Ready)
}
