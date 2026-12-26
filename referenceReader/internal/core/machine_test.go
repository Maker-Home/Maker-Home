package core

import (
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

type fakeLatch struct {
	on      bool
	failOn  bool
	changes []bool
}

func (l *fakeLatch) Set(on bool) error {
	if on && l.failOn {
		return errors.New("the relay is broken")
	}
	l.on = on
	l.changes = append(l.changes, on)
	return nil
}

type fakeChecker struct {
	answer     Answer
	startErr   error
	stateErr   error
	inService  bool
	why        string
	screen     plugins.Screen
	started    []string
	ended      []string
	stateCalls int
	reports    [][]Fault
	// reportErr is what each health report answers.
	reportErr error
	// mayNot is set for a key that does not hold the permission to make the check, and every is how
	// often the server expects to hear from it.
	mayNot bool
	every  time.Duration
	// place is the name of the place the state read names.
	place string
	// session is the session the state read names. ends is every end the server took, endTries every
	// call to end one, and endErrs what the next calls to end one answer, one each, and endErr once
	// they are used up.
	session  string
	ends     []endSent
	endTries []string
	endErrs  []error
	endErr   error
	// unlockedUntil is the moment the state read says the door is kept unlocked until, and unreadable
	// says it sent one that could not be read.
	unlockedUntil time.Time
	unreadable    bool
	// atTool says the state read places the reader at a tool.
	atTool bool
	// unlockCalls counts the unlock asks, unlockErrs is what the next asks answer, one each, and
	// unlockLocked makes the ask answer locked whatever the state read says. An ask otherwise answers
	// the state read's moment, as the server does.
	unlockCalls  int
	unlockErrs   []error
	unlockLocked bool
}

func (c *fakeChecker) Unlock(context.Context) (time.Time, bool, error) {
	c.unlockCalls++
	if len(c.unlockErrs) > 0 {
		err := c.unlockErrs[0]
		c.unlockErrs = c.unlockErrs[1:]
		if err != nil {
			return time.Time{}, false, err
		}
	}
	if c.unlockLocked {
		return time.Time{}, false, nil
	}
	return c.unlockedUntil, c.unreadable, nil
}

// endSent is one end of a session the server took.
type endSent struct {
	id, reason string
	at         time.Time
}

func (c *fakeChecker) Report(_ context.Context, faults []Fault) error {
	c.reports = append(c.reports, faults)
	return c.reportErr
}

func (c *fakeChecker) Start(_ context.Context, credential string) (Answer, error) {
	c.started = append(c.started, credential)
	return c.answer, c.startErr
}

func (c *fakeChecker) End(_ context.Context, sessionID, reason string, endedAt time.Time) error {
	c.endTries = append(c.endTries, sessionID)
	if len(c.endErrs) > 0 {
		err := c.endErrs[0]
		c.endErrs = c.endErrs[1:]
		if err != nil {
			return err
		}
	} else if c.endErr != nil {
		return c.endErr
	}
	c.ended = append(c.ended, sessionID)
	c.ends = append(c.ends, endSent{id: sessionID, reason: reason, at: endedAt})
	return nil
}

func (c *fakeChecker) State(context.Context) (Guarded, error) {
	c.stateCalls++
	return Guarded{InService: c.inService, Why: c.why, Screen: c.screen, MayCheck: !c.mayNot, Every: c.every, Place: c.place, Session: c.session,
		UnlockedUntil: c.unlockedUntil, UnlockedUnreadable: c.unreadable, AtTool: c.atTool}, c.stateErr
}

type bench struct {
	machine *Machine
	latch   *fakeLatch
	checker *fakeChecker
	hasKey  bool
	address string
	// server is the server the reader belongs to, and empty for none, and pin the fingerprint it pins
	// for it, empty for none.
	server string
	pin    string
	shown  []plugins.Status
	now    time.Time
	// uptime is how long since the computer started, which moves with now, and uptimeErr what reading
	// it answers. A bench starts long after the computer did unless a test says otherwise.
	uptime    time.Duration
	uptimeErr error
}

// benchServer is the server a bench's reader belongs to unless a test says otherwise.
const benchServer = "https://members.example.org"

func newBench(t *testing.T) *bench {
	t.Helper()
	b := &bench{latch: &fakeLatch{}, checker: &fakeChecker{inService: true}, hasKey: true, address: "192.0.2.9", server: benchServer, now: time.Unix(1000, 0), uptime: 5 * time.Hour}
	b.machine = NewMachine(Options{
		Latch: b.latch,
		Show:  func(status plugins.Status) { b.shown = append(b.shown, status) },
		Connect: func() (Checker, error) {
			if !b.hasKey {
				return nil, ErrNoKey
			}
			return b.checker, nil
		},
		Address:     func() string { return b.address },
		Server:      func() string { return b.server },
		ServerPin:   func() string { return b.pin },
		Uptime:      func() (time.Duration, error) { return b.uptime, b.uptimeErr },
		Log:         slog.New(slog.NewTextHandler(io.Discard, nil)),
		Heartbeat:   60 * time.Second,
		Misses:      2,
		RefusedFor:  5 * time.Second,
		RepeatGuard: 2 * time.Second,
		KeyCheck:    10 * time.Second,
		CallTimeout: time.Second,
		OpenFor:     5 * time.Second,
	})
	return b
}

func (b *bench) start() { b.machine.Start(b.now) }
func (b *bench) after(d time.Duration) {
	b.now, b.uptime = b.now.Add(d), b.uptime+d
	b.machine.Tick(b.now)
}
func (b *bench) scan(credential string) {
	b.machine.Handle(b.now, plugins.Event{Credential: credential})
}
func (b *bench) state() plugins.State    { return b.shown[len(b.shown)-1].State }
func (b *bench) last() plugins.Status    { return b.shown[len(b.shown)-1] }
func (b *bench) done()                   { b.machine.Handle(b.now, plugins.Event{Done: true}) }
func (b *bench) lines() (string, string) { return b.last().Line1, b.last().Line2 }

func TestAnAllowedAnswerSwitchesTheLatchOnForItsSeconds(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Front door", Seconds: 4}
	b.start()
	b.scan("mb.v1.one")
	if !b.latch.on || b.state() != plugins.Allowed {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
	b.after(3 * time.Second)
	if !b.latch.on {
		t.Fatal("the latch went off before its time")
	}
	b.after(time.Second)
	if b.latch.on || b.state() != plugins.Ready {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
	if len(b.checker.ended) != 0 {
		t.Fatal("a door has no session to end")
	}
}

func TestARefusedAnswerLeavesTheLatchOffAndIsShownForAWhile(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: false, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"}
	b.start()
	b.scan("mb.v1.one")
	if b.latch.on || b.state() != plugins.Refused {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
	b.after(5 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v", b.state())
	}
}

func TestTheCredentialIsSentAsItWasScanned(t *testing.T) {
	b := newBench(t)
	b.start()
	b.scan("mb.v1.aEs3-b_V.x9==")
	if len(b.checker.started) != 1 || b.checker.started[0] != "mb.v1.aEs3-b_V.x9==" {
		t.Fatalf("sent %q", b.checker.started)
	}
}

func TestAServerThatCannotBeReachedIsARefusal(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.startErr = errors.New("no route")
	b.scan("mb.v1.one")
	if b.latch.on || b.state() != plugins.Unreachable {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
}

func TestALatchThatWillNotSwitchOnIsLeftOffAndTheSessionEnded(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 60}
	b.latch.failOn = true
	b.start()
	b.scan("mb.v1.one")
	if b.latch.on || b.state() != plugins.Refused {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
	if len(b.checker.ended) != 1 || b.checker.ended[0] != "s1" {
		t.Fatalf("ended %q", b.checker.ended)
	}
}

func TestTheLatchIsOffAtTheStartAndAtTheStop(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Seconds: 60}
	b.start()
	if len(b.latch.changes) == 0 || b.latch.changes[0] {
		t.Fatal("the latch was not switched off at the start")
	}
	b.scan("mb.v1.one")
	b.machine.Stop(b.now)
	if b.latch.on || b.state() != plugins.Unreachable {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
}

func TestASessionEndsWhenItsTimeRunsOutOrDoneIsPressed(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 60}
	b.start()
	b.scan("mb.v1.one")
	b.machine.Handle(b.now, plugins.Event{Done: true})
	if b.latch.on || len(b.checker.ended) != 1 {
		t.Fatalf("latch on %v, ended %q", b.latch.on, b.checker.ended)
	}
	b.checker.answer.SessionID = "s2"
	b.after(3 * time.Second)
	b.scan("mb.v1.two")
	b.after(60 * time.Second)
	if b.latch.on || len(b.checker.ended) != 2 || b.checker.ended[1] != "s2" {
		t.Fatalf("latch on %v, ended %q", b.latch.on, b.checker.ended)
	}
}

func TestTheSameCredentialScannedAgainAtOnceIsIgnored(t *testing.T) {
	b := newBench(t)
	b.start()
	b.scan("card-one")
	b.after(time.Second)
	b.scan("card-one")
	if len(b.checker.started) != 1 {
		t.Fatalf("the server was asked %d times", len(b.checker.started))
	}
	b.after(2 * time.Second)
	b.scan("card-one")
	if len(b.checker.started) != 2 {
		t.Fatalf("the server was asked %d times", len(b.checker.started))
	}
}

func TestTheSameBadgeIsNeverSentTwiceInItsLifeWhateverItWasAnswered(t *testing.T) {
	for what, answer := range map[string]struct {
		answer Answer
		err    error
	}{
		"allowed":   {Answer{Allowed: true, Line1: "Sam Rivera", Seconds: 3}, nil},
		"refused":   {Answer{Reason: "membershipLapsed"}, nil},
		"no answer": {Answer{}, context.DeadlineExceeded},
	} {
		b := newBench(t)
		b.checker.answer, b.checker.startErr = answer.answer, answer.err
		b.start()
		b.scan("mb.v1.one")
		for _, wait := range []time.Duration{2 * time.Second, 3 * time.Second, 5 * time.Second, 9 * time.Second} {
			b.after(wait)
			b.scan("card-one")
			b.scan("mb.v1.one")
		}
		if got := strings.Count(strings.Join(b.checker.started, " "), "mb.v1.one"); got != 1 {
			t.Fatalf("%s: the badge was sent %d times in its life: %q", what, got, b.checker.started)
		}
		b.scan("mb.v1.two")
		if b.checker.started[len(b.checker.started)-1] != "mb.v1.two" {
			t.Fatalf("%s: a new badge was not sent at once: %q", what, b.checker.started)
		}
		b.after(BadgeLife)
		sent := len(b.checker.started)
		b.scan("mb.v1.two")
		if len(b.checker.started) != sent+1 {
			t.Fatalf("%s: a badge scanned after its life was not sent", what)
		}
	}
}

func TestABadgeIsForgottenWhenItsLifeHasPassed(t *testing.T) {
	b := newBench(t)
	b.start()
	b.scan("mb.v1.one")
	if b.machine.lastBadge != "mb.v1.one" {
		t.Fatal("the badge was not kept for its life")
	}
	b.after(BadgeLife - time.Second)
	if b.machine.lastBadge == "" {
		t.Fatal("the badge was forgotten before its life had passed")
	}
	b.after(time.Second)
	if b.machine.lastBadge != "" || !b.machine.lastBadgeAt.IsZero() {
		t.Fatal("the badge was kept after its life")
	}
}

func TestAReaderWithNoKeyIsNotSetUpAndAsksNothing(t *testing.T) {
	b := newBench(t)
	b.hasKey = false
	b.start()
	b.scan("mb.v1.one")
	if b.state() != plugins.NotSetUp || b.shown[0].Line2 != setUpWords || b.shown[0].Address != "Or load its key at 192.0.2.9" || len(b.checker.started) != 0 || b.latch.on {
		t.Fatalf("state %v, shown %+v", b.state(), b.shown[0])
	}
	b.hasKey = true
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v after the key arrived", b.state())
	}
}

func TestARefusedKeyPutsTheReaderBackToNotSetUp(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.startErr = ErrKeyRefused
	b.checker.stateErr = ErrKeyRefused
	b.scan("mb.v1.one")
	if b.state() != plugins.NotSetUp || b.latch.on {
		t.Fatalf("state %v", b.state())
	}
	shown := len(b.shown)
	b.after(10 * time.Second)
	b.after(10 * time.Second)
	if len(b.shown) != shown {
		t.Fatal("a key that is still refused changed what is shown")
	}
}

func TestOneMissedHeartbeatChangesNothingAndTwoSayOutOfReach(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr = errors.New("no route")
	b.after(60 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v after one miss", b.state())
	}
	b.after(60 * time.Second)
	if b.state() != plugins.Unreachable {
		t.Fatalf("state %v after two misses", b.state())
	}
	b.checker.stateErr = nil
	b.after(60 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v after the server came back", b.state())
	}
}

func TestWhatIsGuardedBeingOutOfServiceIsShown(t *testing.T) {
	b := newBench(t)
	b.checker.inService = false
	b.start()
	if b.state() != plugins.OutOfService {
		t.Fatalf("state %v", b.state())
	}
}

func TestTheWaitingScreenComesWithTheHeartbeatAndIsShownOnceUntilItChanges(t *testing.T) {
	b := newBench(t)
	welcome := plugins.NewScreen("welcome", []plugins.Value{{Name: "place", Text: "Wood Shop"}})
	b.checker.screen = welcome
	b.start()
	if b.state() != plugins.Ready || b.last().Screen != welcome {
		t.Fatalf("shown %+v", b.last())
	}
	shown := len(b.shown)
	b.after(60 * time.Second)
	if len(b.shown) != shown {
		t.Fatal("the same waiting screen was shown twice")
	}
	class := plugins.NewScreen("classInSession", []plugins.Value{{Name: "title", Text: "Laser Basics"}})
	b.checker.screen = class
	b.after(60 * time.Second)
	if b.last().Screen != class || b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.answer = Answer{Allowed: false, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"}
	b.scan("mb.v1.one")
	b.after(5 * time.Second)
	if b.last().Screen != class {
		t.Fatal("the waiting screen did not come back after an answer")
	}
	b.checker.screen = plugins.Screen{}
	b.after(60 * time.Second)
	if !b.last().Screen.IsZero() {
		t.Fatal("a server that sends no screen left the last one up")
	}
}

func TestAServerThatSendsNoScreenWorksAsBefore(t *testing.T) {
	b := newBench(t)
	b.start()
	if b.last() != (plugins.Status{State: plugins.Ready}) {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestTheReadersOwnScreensCarryNoScreenFromTheServer(t *testing.T) {
	b := newBench(t)
	b.checker.screen = plugins.NewScreen("welcome", []plugins.Value{{Name: "place", Text: "Wood Shop"}})
	b.start()
	b.checker.inService = false
	b.after(60 * time.Second)
	if b.state() != plugins.OutOfService || !b.last().Screen.IsZero() {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.stateErr = errors.New("no route")
	b.after(60 * time.Second)
	b.after(10 * time.Second)
	if b.state() != plugins.Unreachable || !b.last().Screen.IsZero() {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestAnAnswerCarriesTheLayoutItNames(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: false, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics", Layout: "refused"}
	b.start()
	b.scan("mb.v1.one")
	if b.last().Screen.Layout != "refused" || len(b.last().Screen.Values()) != 0 {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestARefusalWithNoWordsShowsTheReadersOwnForItsReasonAndNeverTheCode(t *testing.T) {
	for reason, want := range reasonWords {
		b := newBench(t)
		b.checker.answer = Answer{Allowed: false, Reason: reason}
		b.start()
		b.scan("mb.v1.one")
		line1, line2 := b.lines()
		if line1 != want[0] || line2 != want[1] || line1 == "" || line2 == "" {
			t.Fatalf("%s showed %q, %q", reason, line1, line2)
		}
		// A code of one plain word, such as suspended, can be a word of the lines; a code of two or more
		// run together, such as noMembership, never is.
		if strings.ToLower(reason) != reason && strings.Contains(line1+line2, reason) {
			t.Fatalf("%s showed its code", reason)
		}
	}
	b := newBench(t)
	b.checker.answer = Answer{Allowed: false, Reason: "somethingNew"}
	b.start()
	b.scan("mb.v1.one")
	if line1, line2 := b.lines(); line1 != "Not allowed" || line2 != "" {
		t.Fatalf("an unknown reason showed %q, %q", line1, line2)
	}
	b.checker.answer = Answer{Allowed: false, Reason: "membershipPaused", Line1: "Membership paused", Line2: "Resume to use this"}
	b.after(5 * time.Second)
	b.scan("mb.v1.old")
	if line1, line2 := b.lines(); line1 != "Membership paused" || line2 != "Resume to use this" || b.latch.on {
		t.Fatalf("a reason the reader does not know, sent with its lines by an older server, showed %q, %q", line1, line2)
	}
	b.checker.answer = Answer{Allowed: false, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"}
	b.after(5 * time.Second)
	b.scan("mb.v1.two")
	if line1, line2 := b.lines(); line1 != "Not certified" || line2 != "Take Laser Basics" {
		t.Fatalf("the server's words were replaced: %q, %q", line1, line2)
	}
}

func TestTheReaderNeverShowsTheScannedCredential(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: false, Reason: "credentialUnknown"}
	b.start()
	b.scan("mb.v1.secretcode")
	for _, status := range b.shown {
		if strings.Contains(fmt.Sprintf("%+v", status), "secretcode") {
			t.Fatalf("the credential was shown: %+v", status)
		}
	}
}

func TestASessionShowsWhenItEnds(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Laser 1 ready", SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	if !b.last().Session || !b.last().Until.Equal(b.now.Add(time.Hour)) {
		t.Fatalf("shown %+v", b.last())
	}
	shown := len(b.shown)
	b.after(60 * time.Second)
	b.after(60 * time.Second)
	if len(b.shown) != shown {
		t.Fatal("a session was shown again as time passed")
	}
}

func TestADoorsAllowedAnswerIsNoSession(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Seconds: 5}
	b.start()
	b.scan("mb.v1.one")
	if b.last().Session || !b.last().Until.IsZero() {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestOnOnlyAScanDuringTheSessionExtendsIt(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", SessionID: "s1", Seconds: 60}
	b.start()
	b.scan("mb.v1.one")
	b.after(50 * time.Second)
	b.scan("mb.v1.one")
	b.after(30 * time.Second)
	if !b.latch.on || len(b.checker.ended) != 0 || !b.last().Until.Equal(b.now.Add(30*time.Second)) {
		t.Fatalf("latch on %v, ended %q, shown %+v", b.latch.on, b.checker.ended, b.last())
	}
	b.after(30 * time.Second)
	if b.latch.on || len(b.checker.ended) != 1 || b.state() != plugins.Ready {
		t.Fatalf("latch on %v, ended %q", b.latch.on, b.checker.ended)
	}
}

func TestOnAndOffAScanTheServerEndsTheSessionWithSwitchesOffAndTellsItNothing(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	b.checker.answer = Answer{Reason: "sessionEnded", Line1: "Session ended", Line2: "1 h 12 min", SessionID: "s1"}
	b.after(10 * time.Second)
	b.scan("mb.v1.two")
	if line1, line2 := b.lines(); b.latch.on || len(b.checker.endTries) != 0 || b.state() != plugins.SessionEnded || line1 != "Session ended" || line2 != "1 h 12 min" || b.last().Session {
		t.Fatalf("latch on %v, tried %q, shown %+v", b.latch.on, b.checker.endTries, b.last())
	}
	b.after(5 * time.Second)
	if b.state() != plugins.Ready || len(b.checker.endTries) != 0 {
		t.Fatalf("tried %q, state %v", b.checker.endTries, b.state())
	}
}

func TestTheSameCredentialAtOnceDuringASessionIsIgnored(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("card-1")
	b.after(time.Second)
	b.scan("card-1")
	if len(b.checker.started) != 1 || !b.latch.on {
		t.Fatalf("asked %d times, latch on %v", len(b.checker.started), b.latch.on)
	}
}

func TestAnotherPersonRefusedDuringASessionLeavesItRunning(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	session := b.last()
	b.checker.answer = Answer{Allowed: false, Reason: "inUse"}
	b.scan("mb.v1.two")
	if b.state() != plugins.Refused || !b.latch.on {
		t.Fatalf("state %v, latch on %v", b.state(), b.latch.on)
	}
	b.after(5 * time.Second)
	if b.last() != session || !b.latch.on || len(b.checker.ended) != 0 {
		t.Fatalf("shown %+v, latch on %v", b.last(), b.latch.on)
	}
}

func TestAnotherSessionTakingOverEndsTheFirstAndTellsTheServer(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	b.checker.answer = Answer{Allowed: true, SessionID: "s2", Seconds: 3600}
	b.scan("mb.v1.two")
	if !b.latch.on || len(b.checker.ended) != 1 || b.checker.ended[0] != "s1" {
		t.Fatalf("latch on %v, ended %q", b.latch.on, b.checker.ended)
	}
}

func TestOutOfServiceShowsTheServersWhyAndStaysThroughAScan(t *testing.T) {
	b := newBench(t)
	b.checker.inService, b.checker.why = false, "The lens is cracked"
	b.checker.answer = Answer{Allowed: false, Reason: "outOfService"}
	b.start()
	if line1, line2 := b.lines(); b.state() != plugins.OutOfService || line1 != "Out of service" || line2 != "The lens is cracked" {
		t.Fatalf("shown %+v", b.last())
	}
	b.scan("mb.v1.one")
	b.after(5 * time.Second)
	if b.state() != plugins.OutOfService {
		t.Fatalf("state %v after a scan", b.state())
	}
	b.checker.inService = false
	b.checker.why = ""
	b.after(60 * time.Second)
	if _, line2 := b.lines(); line2 == "" {
		t.Fatal("out of service with no reason says nothing a person can act on")
	}
	b.checker.inService = true
	b.after(60 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v once back in service", b.state())
	}
}

func TestAClockNotYetSetIsNeitherARefusedKeyNorABrokenServerAndMendsByItself(t *testing.T) {
	b := newBench(t)
	b.checker.stateErr = fmt.Errorf("calling the server: %w", ErrClockNotSet)
	b.start()
	if line1, line2 := b.lines(); b.state() != plugins.Unreachable || line1 != "Starting" || line2 != "Waiting for the clock to be set" {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.stateErr = nil
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("state %v ten seconds after the clock was set", b.state())
	}
}

func TestNoNetworkSaysSo(t *testing.T) {
	b := newBench(t)
	b.address = NoNetwork
	b.checker.stateErr = errors.New("no route")
	b.start()
	if _, line2 := b.lines(); b.state() != plugins.Unreachable || line2 != "No network: check the cable or Wi-Fi" {
		t.Fatalf("shown %+v", b.last())
	}
	b.hasKey = false
	b2 := newBench(t)
	b2.hasKey, b2.address = false, NoNetwork
	b2.start()
	if _, line2 := b2.lines(); line2 != "No network: check the cable or Wi-Fi" {
		t.Fatalf("shown %+v", b2.last())
	}
}

func TestEveryFaultTheReaderShowsSaysWhatToDo(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr = ErrMayNotAsk
	b.after(60 * time.Second)
	if _, line2 := b.lines(); line2 != "This reader may not check codes just now" {
		t.Fatalf("shown %+v", b.last())
	}
	b2 := newBench(t)
	b2.checker.stateErr = ErrKeyRefused
	b2.start()
	if _, line2 := b2.lines(); line2 != keyRefusedWords {
		t.Fatalf("shown %+v", b2.last())
	}
	b3 := newBench(t)
	b3.latch.failOn = true
	b3.checker.answer = Answer{Allowed: true, Seconds: 5}
	b3.start()
	b3.scan("mb.v1.one")
	if line1, line2 := b3.lines(); line1 != "Out of order" || line2 != "The latch did not switch: tell a volunteer" {
		t.Fatalf("shown %+v", b3.last())
	}
}

func TestAFailedHeartbeatIsTriedAgainSoon(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr = errors.New("no route")
	b.after(60 * time.Second)
	if next := b.machine.Next(); !next.Equal(b.now.Add(10 * time.Second)) {
		t.Fatalf("the next heartbeat is in %v", next.Sub(b.now))
	}
}

func TestAnInputThatIsDownShowsAFaultAndScansStillWork(t *testing.T) {
	b := newBench(t)
	b.start()
	b.machine.SetFault(b.now, FaultChange{Fault: Fault{Code: FaultInput, Part: "serialScanner"}, Down: true})
	if b.state() != plugins.Fault {
		t.Fatalf("state %v", b.state())
	}
	b.checker.answer = Answer{Allowed: true, Seconds: 5}
	b.scan("mb.v1.one")
	if !b.latch.on || b.state() != plugins.Allowed {
		t.Fatalf("latch on %v, state %v", b.latch.on, b.state())
	}
	b.after(5 * time.Second)
	if b.state() != plugins.Fault {
		t.Fatalf("state %v", b.state())
	}
	b.machine.SetFault(b.now, FaultChange{Fault: Fault{Code: FaultInput, Part: "serialScanner"}})
	if b.state() != plugins.Ready {
		t.Fatalf("state %v", b.state())
	}
}

func TestADonePressWithNoSessionDoesNothing(t *testing.T) {
	b := newBench(t)
	b.start()
	b.done()
	if b.latch.on || len(b.checker.ended) != 0 {
		t.Fatal("Done did something with no session")
	}
}

func TestTheWaitingScreenIsAskedForAtOnceWhenASessionEnds(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	b.after(10 * time.Second)
	calls := b.checker.stateCalls
	b.done()
	if next := b.machine.Next(); !next.Equal(b.now) {
		t.Fatalf("the next heartbeat is in %v", next.Sub(b.now))
	}
	b.after(0)
	if b.checker.stateCalls != calls+1 {
		t.Fatal("the server was not asked for the waiting screen")
	}
}

func TestABadgesRefusalsHaveTheReadersOwnWordsAndANewPhoneIsShownAsSent(t *testing.T) {
	for reason, want := range map[string][2]string{
		"badgeExpired":      {"Code too old", "Show the badge again"},
		"badgeReplayed":     {"Code already used", "Wait for a new code"},
		"enrollmentRevoked": {"Phone not enrolled", "Set up phone again"},
	} {
		b := newBench(t)
		b.checker.answer = Answer{Reason: reason}
		b.start()
		b.scan("mb.v1.one")
		if line1, line2 := b.lines(); line1 != want[0] || line2 != want[1] || b.latch.on {
			t.Fatalf("%s showed %q, %q", reason, line1, line2)
		}
	}
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "New phone enrolled", Seconds: 3}
	b.start()
	b.scan("mb.v1.one")
	if line1, line2 := b.lines(); line1 != "Sam Rivera" || line2 != "New phone enrolled" || !b.latch.on {
		t.Fatalf("a new phone's first badge showed %q, %q", line1, line2)
	}
}
