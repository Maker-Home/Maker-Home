package endtoend

import (
	"context"
	"fmt"
	"io"
	"log/slog"
	"net/http/httptest"
	"strings"
	"sync"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/inputs/typedlines"
	latch "makerhome/referenceReader/plugins/latches/standin"
)

// recording is an output that keeps every status it is shown.
type recording struct {
	mu    sync.Mutex
	shown []plugins.Status
}

func (*recording) Name() string { return "recording" }

func (r *recording) Show(status plugins.Status) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	r.shown = append(r.shown, status)
	return nil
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
}

func start(t *testing.T, o standin.Options, key, device string) *rig {
	t.Helper()
	r := &rig{t: t, stand: standin.New(o), latch: &latch.Latch{}, output: &recording{}, done: make(chan struct{})}
	r.web = httptest.NewTLSServer(r.stand.Handler())
	reading, typed := io.Pipe()
	r.typed = typed
	log := slog.New(slog.DiscardHandler)
	options := core.Options{
		Latch: r.latch, Log: log, Address: func() string { return "192.0.2.1" },
		Heartbeat: 150 * time.Millisecond, Misses: 2, RefusedFor: 300 * time.Millisecond, RepeatGuard: 100 * time.Millisecond,
		KeyCheck: 100 * time.Millisecond, CallTimeout: 2 * time.Second, OpenFor: time.Second,
		Connect: func() (core.Checker, error) {
			return accesscheck.New(r.web.URL, key, device, "endToEnd", r.web.Client())
		},
	}
	ctx, cancel := context.WithCancel(context.Background())
	r.stop = cancel
	go func() {
		core.Run(ctx, options, []plugins.Input{typedlines.Input{From: reading}}, []plugins.Output{r.output}, 5*time.Second)
		close(r.done)
	}()
	t.Cleanup(func() {
		r.stop()
		_ = typed.Close()
		<-r.done
		r.web.Close()
		if r.latch.IsOn() {
			t.Error("the latch was on after the reader stopped")
		}
		if last := r.output.last(); last.Reason != "stopped" {
			t.Errorf("the last status was %+v, not the stopped one", last)
		}
	})
	return r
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
	if !r.latch.IsOn() || allowed.Session || allowed.Screen.Layout != "allowed" {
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
	r := start(t, standin.Options{Seconds: 1}, "benchKey", "")
	r.waitForState(plugins.Ready)
	for scanned, want := range map[string][2]string{
		"refuse":                    {"Not certified", "Take Laser Basics"},
		"refuse-ageLimit":           {"Age limit", "This is for members 18 and over"},
		"refuse-membershipLapsed":   {"Membership lapsed", "Renew in the portal"},
		"bare-guardianRequired":     {"Guardian needed", "Come with your guardian"},
		"bare-certificationMissing": {"Not certified", "Take the class for it first"},
		"bare-somethingNew":         {"Not allowed", ""},
	} {
		r.scan(scanned)
		refused := r.waitFor(scanned+" refused", func(s plugins.Status) bool { return s.State == plugins.Refused && s.Line1 == want[0] })
		if refused.Line2 != want[1] || strings.Contains(refused.Line1+refused.Line2, scanned) {
			t.Fatalf("%s showed %q, %q", scanned, refused.Line1, refused.Line2)
		}
		if r.latch.IsOn() {
			t.Fatalf("%s switched the latch on", scanned)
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
	if shown.Line2 != "The key was refused: load a new one" {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member-one")
	if r.latchOnWithin(300 * time.Millisecond) {
		t.Fatal("a reader whose key was refused switched the latch on")
	}
}

func TestAKeyThatIsNotAReadersSaysSo(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "notReader", "")
	shown := r.waitForState(plugins.NotSetUp)
	if shown.Line2 != "The key is not a reader's: make one for a reader" {
		t.Fatalf("shown %+v", shown)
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
	r := device(t, true, 60)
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
	r := device(t, true, 60)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	time.Sleep(200 * time.Millisecond)
	r.scan("member-one")
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	r.waitFor("the device free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
}

func TestOutOfServiceIsShownWithNobodyScanningAndClears(t *testing.T) {
	r := device(t, true, 60)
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
	r.stand.SetOutOfService("")
	r.waitForState(plugins.Ready)
}
