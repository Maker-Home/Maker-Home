package core

import (
	"context"
	"errors"
	"fmt"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

func TestAFaultIsReportedAtOnceAndWithEveryHeartbeatUntilItClears(t *testing.T) {
	b := newBench(t)
	b.start()
	if len(b.checker.reports) != 1 || len(b.checker.reports[0]) != 0 {
		t.Fatalf("the first heartbeat reported %+v", b.checker.reports)
	}
	light := Fault{Code: FaultOutput, Part: "light", Text: "It failed"}
	b.machine.SetFault(b.now, FaultChange{Fault: light, Down: true})
	b.after(0)
	if len(b.checker.reports) != 2 || len(b.checker.reports[1]) != 1 || b.checker.reports[1][0] != light {
		t.Fatalf("a new fault was not reported at once: %+v", b.checker.reports)
	}
	if b.state() != plugins.Ready {
		t.Fatalf("a light that failed showed %v", b.state())
	}
	b.after(60 * time.Second)
	if len(b.checker.reports) != 3 || len(b.checker.reports[2]) != 1 {
		t.Fatalf("the heartbeat did not report the fault again: %+v", b.checker.reports)
	}
	b.machine.SetFault(b.now, FaultChange{Fault: light})
	b.after(0)
	if last := b.checker.reports[len(b.checker.reports)-1]; len(last) != 0 {
		t.Fatalf("a cleared fault was still reported: %+v", last)
	}
}

func TestALatchThatWillNotSwitchIsAFaultUntilItSwitches(t *testing.T) {
	b := newBench(t)
	b.start()
	b.latch.failOn = true
	b.checker.answer = Answer{Allowed: true, Seconds: 5}
	b.scan("member-one")
	if faults := b.machine.Faults(); len(faults) != 1 || faults[0].Code != FaultLatch {
		t.Fatalf("faults %+v", faults)
	}
	b.latch.failOn = false
	b.after(10 * time.Second)
	b.scan("member-two")
	if faults := b.machine.Faults(); len(faults) != 0 {
		t.Fatalf("faults %+v", faults)
	}
}

func TestAnInputThatIsDownIsReportedWithItsName(t *testing.T) {
	b := newBench(t)
	b.start()
	b.machine.SetFault(b.now, FaultChange{Fault: Fault{Code: FaultInput, Part: "serialScanner", Text: "It is not answering"}, Down: true})
	b.after(0)
	last := b.checker.reports[len(b.checker.reports)-1]
	if len(last) != 1 || last[0].Part != "serialScanner" || b.state() != plugins.Fault {
		t.Fatalf("reported %+v, shown %v", last, b.state())
	}
}

func TestTheReaderStopsForAnUpdateOnlyWhenNothingIsOpen(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 60}
	b.scan("member-one")
	b.machine.UpdateReady()
	if b.machine.StopForUpdate() {
		t.Fatal("the reader would stop with a session open")
	}
	b.done()
	if !b.machine.StopForUpdate() {
		t.Fatal("the reader would not stop once the session ended")
	}
	b.machine.Stop(b.now)
	if b.latch.on || b.last().Reason != "updating" {
		t.Fatalf("latch on %v, last %+v", b.latch.on, b.last())
	}
}

func TestTheReaderDoesNotStopForAnUpdateWhileAnAnswerIsShown(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = Answer{Allowed: false, Reason: "ageLimit"}
	b.scan("member-one")
	b.machine.UpdateReady()
	if b.machine.StopForUpdate() {
		t.Fatal("the reader would stop with a refusal on show")
	}
	b.after(6 * time.Second)
	if !b.machine.StopForUpdate() {
		t.Fatal("the reader would not stop once the refusal was over")
	}
}

type fakeEnroler struct {
	begun    []string
	proofs   []string
	approved string
	gone     bool
	beginErr error
}

func (e *fakeEnroler) Begin(_ context.Context, code, proof string) (string, time.Duration, error) {
	e.begun, e.proofs = append(e.begun, code), append(e.proofs, proof)
	return "https://example.org/setUp/" + code, 10 * time.Minute, e.beginErr
}

func (e *fakeEnroler) Claim(_ context.Context, code, secret string) (string, error) {
	switch {
	case e.gone:
		return "", ErrCodeGone
	case e.approved == code:
		return "the-new-key", nil
	}
	return "", ErrWaiting
}

func enrolBench(t *testing.T) (*bench, *fakeEnroler, *string) {
	b := newBench(t)
	b.hasKey = false
	enroler := &fakeEnroler{}
	saved := new(string)
	b.machine.o.Enrol = enroler
	b.machine.o.CanShowCode = func() bool { return true }
	b.machine.o.SaveKey = func(key, _ string) error { *saved = key; b.hasKey = true; return nil }
	return b, enroler, saved
}

func TestAReaderWithNoKeyShowsACodeAndIsSetUpOnceItIsApproved(t *testing.T) {
	b, enroler, saved := enrolBench(t)
	b.start()
	shown := b.last()
	if shown.State != plugins.NotSetUp || shown.Code == "" || shown.Link != "https://example.org/setUp/"+enroler.begun[0] || shown.Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", shown)
	}
	for _, letter := range enroler.begun[0] {
		if !containsRune(codeLetters, letter) {
			t.Fatalf("the code %q has a letter that can be misread", enroler.begun[0])
		}
	}
	if len(enroler.proofs[0]) != 64 {
		t.Fatalf("the proof %q is not a digest", enroler.proofs[0])
	}
	b.after(10 * time.Second)
	if len(enroler.begun) != 1 || b.last() != shown {
		t.Fatal("a waiting code was replaced or redrawn")
	}
	enroler.approved = enroler.begun[0]
	b.after(10 * time.Second)
	if *saved != "the-new-key" || b.state() != plugins.Ready {
		t.Fatalf("saved %q, shown %v", *saved, b.state())
	}
}

func containsRune(s string, r rune) bool {
	for _, each := range s {
		if each == r {
			return true
		}
	}
	return false
}

func TestACodeTheServerNoLongerHoldsOrThatRunsOutIsReplaced(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	b.start()
	enroler.gone = true
	b.after(10 * time.Second)
	if len(enroler.begun) != 2 || b.last().Code == "" {
		t.Fatalf("begun %v, shown %+v", enroler.begun, b.last())
	}
	enroler.gone = false
	b.after(11 * time.Minute)
	if len(enroler.begun) != 3 {
		t.Fatalf("a code that ran out was not replaced: %v", enroler.begun)
	}
}

func TestAReaderWithNoScreenOrNoNetworkShowsNoCode(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	b.machine.o.CanShowCode = func() bool { return false }
	b.start()
	if len(enroler.begun) != 0 || b.last().Code != "" || b.last().Line2 != setUpWords || b.last().Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("with no screen: begun %v, shown %+v", enroler.begun, b.last())
	}
	b, enroler, _ = enrolBench(t)
	b.address = NoNetwork
	b.start()
	if len(enroler.begun) != 0 || b.last().Code != "" {
		t.Fatalf("with no network: begun %v, shown %+v", enroler.begun, b.last())
	}
}

func TestAServerThatCannotTakeACodeLeavesTheFileWay(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	enroler.beginErr = errors.New("connection refused")
	b.start()
	if b.last().Code != "" || b.last().Line2 != setUpWords || b.last().Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", b.last())
	}
	enroler.beginErr = nil
	b.after(10 * time.Second)
	if b.last().Code == "" {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestARefusedKeyIsForgottenAndACodeOffered(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	b.hasKey = true
	forgotten := 0
	b.machine.o.KeyRefused = func() { forgotten++; b.hasKey = false }
	b.checker.stateErr = ErrKeyRefused
	b.start()
	if forgotten != 1 || b.state() != plugins.NotSetUp {
		t.Fatalf("forgotten %d, shown %+v", forgotten, b.last())
	}
	b.checker.stateErr = nil
	b.after(10 * time.Second)
	if len(enroler.begun) != 1 || b.last().Line2 != keyRefusedWords {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestAScanTooLongIsRefusedByTheReaderAndNeverSent(t *testing.T) {
	b := newBench(t)
	b.start()
	b.scan(strings.Repeat("é", LongestCredential+1))
	b.scan("")
	if len(b.checker.started) != 0 || b.last().Reason != "tooLong" {
		t.Fatalf("sent %d, shown %+v", len(b.checker.started), b.last())
	}
	b.after(6 * time.Second)
	b.scan(strings.Repeat("é", LongestCredential))
	if len(b.checker.started) != 1 {
		t.Fatal("a scan of 512 characters was not sent")
	}
}

func TestNoSecondsHoldsTheLatchForTheSettingsTimeAndNoSessionIsEnded(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = Answer{Allowed: true, Line1: "Sam R.", Line2: "Go ahead", Seconds: 0, SessionID: ""}
	b.scan("member-one")
	b.after(4 * time.Second)
	if !b.latch.on {
		t.Fatal("the latch went off before the settings' five seconds")
	}
	b.after(2 * time.Second)
	if b.latch.on || len(b.checker.ended) != 0 {
		t.Fatalf("latch on %v, ended %v", b.latch.on, b.checker.ended)
	}
}

func TestWithoutThePermissionTheReaderSendsNoCheckAndAsksUntilItIsBack(t *testing.T) {
	b := newBench(t)
	b.checker.mayNot = true
	b.start()
	if b.last().Reason != "permissionMissing" || b.last().Line1 != "Out of order" {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.answer = Answer{Allowed: true}
	b.scan("member-one")
	if len(b.checker.started) != 0 || b.latch.on {
		t.Fatal("a check was sent without the permission")
	}
	b.checker.mayNot = false
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("the reader did not come back within ten seconds: %+v", b.last())
	}
}

func TestAPermissionRefusedOnACheckIsOutOfOrderAndNotNotSetUp(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.startErr = ErrMayNotAsk
	b.scan("member-one")
	b.after(6 * time.Second)
	if b.last().Reason != "permissionMissing" || b.latch.on {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.startErr = nil
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
}

type waiting struct{ error }

func (waiting) RetryAfter() time.Duration { return 30 * time.Second }
func (w waiting) Unwrap() error           { return w.error }

func TestOverALimitTheReaderRefusesScansAndWaitsTheTimeAskedBeforeAskingAgain(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr = waiting{ErrOverLimit}
	b.after(60 * time.Second)
	calls := b.checker.stateCalls
	if next := b.machine.Next().Sub(b.now); next != 30*time.Second {
		t.Fatalf("the next call is in %v", next)
	}
	b.checker.stateErr = nil
	b.scan("member-one")
	if len(b.checker.started) != 0 || b.last().Reason != "overLimit" {
		t.Fatalf("a scan was sent while over a limit: %+v", b.last())
	}
	b.after(20 * time.Second)
	if b.checker.stateCalls != calls {
		t.Fatal("the reader asked again before the time it was given")
	}
	b.after(10 * time.Second)
	if b.checker.stateCalls != calls+1 || b.state() != plugins.Ready {
		t.Fatalf("calls %d, shown %+v", b.checker.stateCalls, b.last())
	}
}

func TestABlockedAddressOrTheReadersOwnFaultIsOutOfOrderAndNotOutOfReach(t *testing.T) {
	for err, line2 := range map[error]string{
		ErrAddressBlocked: "The server has blocked this reader: tell a volunteer",
		ErrOwnFault:       "The reader needs a look: tell a volunteer",
	} {
		b := newBench(t)
		b.checker.stateErr = err
		b.start()
		if b.last().Line1 != "Out of order" || b.last().Line2 != line2 {
			t.Fatalf("%v showed %+v", err, b.last())
		}
	}
}

func TestTheReaderAsksTwiceInTheTimeTheServerExpectsButNeverTooOften(t *testing.T) {
	for every, want := range map[time.Duration]time.Duration{0: 60 * time.Second, 50 * time.Second: 25 * time.Second, 2 * time.Second: 10 * time.Second, 10 * time.Minute: 60 * time.Second} {
		b := newBench(t)
		b.checker.every = every
		b.start()
		if next := b.machine.Next().Sub(b.now); next != want {
			t.Errorf("expected every %v: the next heartbeat is in %v, not %v", every, next, want)
		}
	}
}

// notOffered is a checker whose server does not offer the health report.
type notOffered struct {
	*fakeChecker
	asked int
}

func (n *notOffered) Report(context.Context, []Fault) error {
	n.asked++
	return fmt.Errorf("the server answered 404 notFound: %w", ErrNotOffered)
}

func TestAHealthReportTheServerDoesNotOfferIsNotSentAgainForAnHour(t *testing.T) {
	b := newBench(t)
	checker := &notOffered{fakeChecker: b.checker}
	b.machine.o.Connect = func() (Checker, error) { return checker, nil }
	b.start()
	if checker.asked != 1 {
		t.Fatalf("asked %d times at the start", checker.asked)
	}
	b.machine.SetFault(b.now, FaultChange{Fault: Fault{Code: FaultOutput, Part: "light"}, Down: true})
	for range 59 {
		b.after(time.Minute)
	}
	if checker.asked != 1 || b.checker.stateCalls < 59 || b.state() != plugins.Ready {
		t.Fatalf("asked %d times, %d heartbeats, shown %v", checker.asked, b.checker.stateCalls, b.state())
	}
	b.after(2 * time.Minute)
	if checker.asked != 2 {
		t.Fatalf("not asked once more after an hour: %d", checker.asked)
	}
}

func TestSettingUpWithACodeTheServerDoesNotOfferIsNotAskedAgainForAnHour(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	enroler.beginErr = fmt.Errorf("404: %w", ErrNotOffered)
	b.start()
	if len(enroler.begun) != 1 || b.last().Code != "" || b.last().Line2 != setUpWords || b.last().Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("begun %v, shown %+v", enroler.begun, b.last())
	}
	for range 50 {
		b.after(time.Minute)
	}
	if len(enroler.begun) != 1 {
		t.Fatalf("asked again within the hour: %d", len(enroler.begun))
	}
	enroler.beginErr = nil
	b.after(11 * time.Minute)
	if len(enroler.begun) != 2 || b.last().Code == "" {
		t.Fatalf("a server that gained the call was not noticed: %v, %+v", enroler.begun, b.last())
	}
}

func TestANotFoundOnTheStateReadIsStillOutOfReach(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.stateErr = fmt.Errorf("the server answered 404 notFound: %w", ErrNotOffered)
	b.after(60 * time.Second)
	b.after(10 * time.Second)
	if b.state() != plugins.Unreachable {
		t.Fatalf("shown %+v", b.last())
	}
}
