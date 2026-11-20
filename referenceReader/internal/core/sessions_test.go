package core

import (
	"errors"
	"fmt"
	"slices"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// noRoute is a call that got no answer: the server out of reach.
var noRoute = errors.New("dial tcp: no route to host")

// overLimitFor is a 429 that says how long to wait.
type overLimitFor time.Duration

func (o overLimitFor) Error() string             { return "the server answered 429 overLimit" }
func (o overLimitFor) Unwrap() error             { return ErrOverLimit }
func (o overLimitFor) RetryAfter() time.Duration { return time.Duration(o) }

// opened is a bench with a device's session s1 open, of an hour.
func opened(t *testing.T) *bench {
	t.Helper()
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam R.", SessionID: "s1", Seconds: 3600}
	b.start()
	b.scan("mb.v1.one")
	if !b.latch.on {
		t.Fatal("the session did not open")
	}
	return b
}

// sent is each end the server took, as id:reason.
func (b *bench) sent() []string {
	var all []string
	for _, end := range b.checker.ends {
		all = append(all, end.id+":"+end.reason)
	}
	return all
}

func TestEachEndIsSentWithItsReasonAndItsMomentAndIdleNever(t *testing.T) {
	b := opened(t)
	b.after(10 * time.Second)
	b.done()
	doneAt := b.now

	b.checker.answer.SessionID = "s2"
	b.after(5 * time.Second)
	b.scan("mb.v1.two")
	b.after(3600 * time.Second)
	timeUpAt := b.now

	b.checker.answer.SessionID = "s3"
	b.scan("mb.v1.three")
	b.checker.inService = false
	b.after(time.Minute)
	outAt := b.now
	if b.latch.on || b.state() != plugins.OutOfService {
		t.Fatalf("out of service mid-session left latch on %v, shown %+v", b.latch.on, b.last())
	}

	b.checker.inService = true
	b.after(time.Minute)
	b.checker.answer.SessionID = "s4"
	b.scan("mb.v1.four")
	b.checker.answer.SessionID = "s5"
	b.after(time.Second)
	b.scan("mb.v1.five")
	b.latch.failOn = true
	b.checker.answer.SessionID = "s6"
	b.after(time.Second)
	b.scan("mb.v1.six")

	want := []string{"s1:done", "s2:timeUp", "s3:stopped", "s4:stopped", "s5:stopped", "s6:stopped"}
	if got := b.sent(); !slices.Equal(got, want) {
		t.Fatalf("sent %q, not %q", got, want)
	}
	for i, at := range []time.Time{doneAt, timeUpAt, outAt} {
		if !b.checker.ends[i].at.Equal(at) {
			t.Fatalf("%s was sent with %v, not %v", b.checker.ends[i].id, b.checker.ends[i].at, at)
		}
	}
	for _, end := range b.checker.ends {
		if end.reason == "idle" {
			t.Fatal("idle was sent")
		}
	}
}

func TestEnteringADemonstrationEndsTheSessionStopped(t *testing.T) {
	b := opened(t)
	b.checker.demo = "frontDoor"
	b.after(time.Minute)
	if b.latch.on || !slices.Equal(b.sent(), []string{"s1:stopped"}) || !b.checker.ends[0].at.Equal(b.now) {
		t.Fatalf("latch on %v, sent %q", b.latch.on, b.sent())
	}
}

func TestAStopEndsTheSessionStoppedOnceWithTheLatchOffFirst(t *testing.T) {
	b := opened(t)
	b.after(time.Minute)
	b.checker.endErrs = []error{noRoute}
	b.machine.Stop(b.now)
	if b.latch.on || !slices.Equal(b.checker.endTries, []string{"s1"}) || b.state() != plugins.Unreachable {
		t.Fatalf("latch on %v, tries %q", b.latch.on, b.checker.endTries)
	}
	b = opened(t)
	b.machine.Stop(b.now)
	if !slices.Equal(b.sent(), []string{"s1:stopped"}) {
		t.Fatalf("sent %q", b.sent())
	}
}

func TestAnEndThatCannotReachTheServerIsKeptAndSentInOrderOnceItAnswers(t *testing.T) {
	b := opened(t)
	b.checker.stateErr, b.checker.startErr, b.checker.endErr = noRoute, noRoute, noRoute
	b.after(10 * time.Second)
	b.done()
	first := b.now
	b.checker.startErr = nil
	b.checker.answer.SessionID = "s2"
	b.after(5 * time.Second)
	b.scan("mb.v1.two")
	b.checker.startErr = noRoute
	b.after(time.Second)
	b.done()
	second := b.now
	if len(b.checker.ends) != 0 {
		t.Fatalf("sent %q while the server was out of reach", b.sent())
	}
	b.checker.stateErr, b.checker.endErr = nil, nil
	b.after(time.Minute)
	if !slices.Equal(b.sent(), []string{"s1:done", "s2:done"}) || !b.checker.ends[0].at.Equal(first) || !b.checker.ends[1].at.Equal(second) {
		t.Fatalf("sent %+v", b.checker.ends)
	}
	tries := len(b.checker.endTries)
	b.after(time.Minute)
	if len(b.checker.endTries) != tries {
		t.Fatal("an end was sent again")
	}
}

func TestTheTwentyFirstEndKeptDropsTheOldest(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr, b.checker.endErr = noRoute, noRoute
	for i := 1; i <= UnsentEnds+1; i++ {
		b.checker.answer = Answer{Allowed: true, SessionID: fmt.Sprintf("s%d", i), Seconds: 3600}
		b.after(3 * time.Second)
		b.scan(fmt.Sprintf("mb.v1.n%d", i))
		b.done()
	}
	b.checker.stateErr, b.checker.endErr = nil, nil
	b.after(time.Minute)
	if len(b.checker.ends) != UnsentEnds || b.checker.ends[0].id != "s2" || b.checker.ends[UnsentEnds-1].id != "s21" {
		t.Fatalf("sent %q", b.sent())
	}
}

func TestAnEndTheServerWillNotTakeIsDroppedAndNotSentAgain(t *testing.T) {
	for _, refusal := range []string{"404 notFound", "400 malformed"} {
		b := opened(t)
		b.checker.endErrs = []error{fmt.Errorf("%w: the server answered %s", ErrEndNotTaken, refusal)}
		b.done()
		b.after(time.Minute)
		b.after(time.Minute)
		if !slices.Equal(b.checker.endTries, []string{"s1"}) || len(b.checker.ends) != 0 {
			t.Fatalf("%s: tries %q", refusal, b.checker.endTries)
		}
	}
}

func TestAnEndRefusedOverALimitWaitsItsTime(t *testing.T) {
	b := opened(t)
	b.checker.endErrs = []error{overLimitFor(30 * time.Second)}
	b.done()
	b.after(10 * time.Second)
	b.scan("mb.v1.other")
	if len(b.checker.endTries) != 1 {
		t.Fatalf("tried %q before the wait was over", b.checker.endTries)
	}
	b.after(20 * time.Second)
	if !slices.Equal(b.sent(), []string{"s1:done"}) {
		t.Fatalf("sent %q after the wait", b.sent())
	}
}

func TestASessionTheStateNamesAndTheReaderDoesNotHoldIsEndedOnceStoppedAtTheStart(t *testing.T) {
	b := newBench(t)
	b.checker.session = "s9"
	startedAt := b.now
	b.start()
	b.after(time.Minute)
	b.after(time.Minute)
	if b.latch.on || !slices.Equal(b.sent(), []string{"s9:stopped"}) || !b.checker.ends[0].at.Equal(startedAt) {
		t.Fatalf("latch on %v, sent %+v", b.latch.on, b.checker.ends)
	}
	b = opened(t)
	b.checker.session = "s1"
	b.after(time.Minute)
	if !b.latch.on || len(b.checker.endTries) != 0 {
		t.Fatalf("the session held was touched: latch on %v, tries %q", b.latch.on, b.checker.endTries)
	}
}

// scannedOff is the server's answer to a scan off of the session with this id.
func scannedOff(id string) Answer {
	return Answer{Reason: "sessionEnded", Line1: "Session ended", Line2: "1 h 12 min", SessionID: id}
}

func TestAScanOffOfTheSessionHeldSwitchesOffAndSendsNothing(t *testing.T) {
	b := opened(t)
	b.checker.answer = scannedOff("s1")
	b.after(5 * time.Second)
	b.scan("mb.v1.one.again")
	if line1, line2 := b.lines(); b.latch.on || b.state() != plugins.SessionEnded || line1 != "Session ended" || line2 != "1 h 12 min" {
		t.Fatalf("latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.after(time.Hour)
	if len(b.checker.endTries) != 0 || b.latch.on || b.state() != plugins.Ready {
		t.Fatalf("tried %q, latch on %v, state %v", b.checker.endTries, b.latch.on, b.state())
	}
}

func TestAScanOffOfASessionNotHeldLeavesTheLatchAsItIs(t *testing.T) {
	b := opened(t)
	b.checker.answer = scannedOff("s7")
	b.after(5 * time.Second)
	b.scan("mb.v1.other")
	if !b.latch.on || b.state() != plugins.SessionEnded || len(b.checker.endTries) != 0 {
		t.Fatalf("latch on %v, shown %+v, tried %q", b.latch.on, b.last(), b.checker.endTries)
	}
	b.after(5 * time.Second)
	if !b.latch.on || !b.last().Session {
		t.Fatalf("the session held did not come back: latch on %v, shown %+v", b.latch.on, b.last())
	}
}

func TestAScanOffWithNoSessionHeldAfterARestartLeavesTheLatchOff(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = scannedOff("s7")
	b.checker.answer.Allowed = true
	b.scan("mb.v1.one")
	if line1, line2 := b.lines(); b.latch.on || slices.Contains(b.latch.changes, true) || b.state() != plugins.SessionEnded || line1 != "Session ended" || line2 != "1 h 12 min" {
		t.Fatalf("latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.checker.session = "s7"
	b.after(time.Minute)
	if len(b.checker.endTries) != 0 || slices.Contains(b.latch.changes, true) {
		t.Fatalf("tried %q, latch changes %v", b.checker.endTries, b.latch.changes)
	}
}

func TestAnAllowedAnswerWithNoSecondsOpensForTheReadersOwnTime(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = Answer{Allowed: true, Line1: "Sam R.", SessionID: "s7", Seconds: 0}
	b.scan("mb.v1.one")
	if !b.latch.on || !b.last().Until.Equal(b.now.Add(5*time.Second)) {
		t.Fatalf("latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.after(5 * time.Second)
	if b.latch.on {
		t.Fatal("the latch stayed on past the reader's own time")
	}
}

func TestTheLatchKeepsToItsTimerWhileTheServerIsOutOfReach(t *testing.T) {
	b := opened(t)
	b.checker.stateErr, b.checker.startErr = noRoute, noRoute
	b.after(time.Minute)
	b.after(time.Minute)
	b.scan("mb.v1.other")
	if !b.latch.on || b.state() != plugins.Unreachable {
		t.Fatalf("latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.after(57 * time.Minute)
	if !b.latch.on {
		t.Fatal("the latch went off before its time")
	}
	b.checker.endErrs = []error{noRoute}
	b.after(time.Minute)
	if b.latch.on {
		t.Fatal("the latch stayed on past its time")
	}
}
