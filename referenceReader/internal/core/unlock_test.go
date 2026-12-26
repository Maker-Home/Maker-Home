package core

import (
	"bytes"
	"errors"
	"log/slog"
	"slices"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// unlockedBench is a bench whose state read says the door is kept unlocked for the time given from
// its clock, started, with what it logs.
func unlockedBench(t *testing.T, lasts time.Duration) (*bench, *bytes.Buffer) {
	t.Helper()
	b := newBench(t)
	logged := &bytes.Buffer{}
	b.machine.o.Log = slog.New(slog.NewTextHandler(logged, nil))
	b.checker.unlockedUntil = b.now.Add(lasts)
	b.start()
	if !b.latch.on || b.state() != plugins.Unlocked {
		t.Fatalf("latch on %v, shown %+v", b.latch.on, b.last())
	}
	return b, logged
}

// locked fails unless the latch is off and the reader has stopped showing the door unlocked.
func (b *bench) locked(t *testing.T, what string) {
	t.Helper()
	if b.latch.on || b.state() == plugins.Unlocked {
		t.Fatalf("%s: latch on %v, shown %+v", what, b.latch.on, b.last())
	}
}

func TestAReadWithAMomentAheadUnlocksUntilThatMomentByTheReadersOwnClock(t *testing.T) {
	b, logged := unlockedBench(t, 40*time.Second)
	if shown := b.last(); shown.Line1 != "Unlocked" || shown.Line2 != "No scan needed" || shown.Reason != "unlocked" {
		t.Fatalf("shown %+v", shown)
	}
	b.after(15 * time.Second)
	b.after(15 * time.Second)
	if !b.latch.on {
		t.Fatal("the latch went off before the moment")
	}
	if next := b.machine.Next(); !next.Equal(time.Unix(1040, 0)) {
		t.Fatalf("the loop next wakes at %v, not at the unlock's end", next)
	}
	b.after(10 * time.Second)
	b.locked(t, "at the moment")
	if b.state() != plugins.Ready {
		t.Fatalf("shown %+v after the unlock", b.last())
	}
	if !strings.Contains(logged.String(), "unlocked, as the server says") || !strings.Contains(logged.String(), "until=1970-01-01T00:17:20Z") || !strings.Contains(logged.String(), "why=until") {
		t.Fatalf("logged %s", logged)
	}
}

func TestNoReadUnlocksWithAMomentPassedOrNoneOrOneUnreadable(t *testing.T) {
	for name, given := range map[string]func(*fakeChecker, time.Time){
		"passed":     func(c *fakeChecker, now time.Time) { c.unlockedUntil = now.Add(-time.Second) },
		"now":        func(c *fakeChecker, now time.Time) { c.unlockedUntil = now },
		"none":       func(*fakeChecker, time.Time) {},
		"unreadable": func(c *fakeChecker, _ time.Time) { c.unreadable = true },
	} {
		t.Run(name, func(t *testing.T) {
			b := newBench(t)
			given(b.checker, b.now)
			b.start()
			b.after(time.Minute)
			if slices.Contains(b.latch.changes, true) || b.state() != plugins.Ready {
				t.Fatalf("latch changes %v, shown %+v", b.latch.changes, b.last())
			}
		})
	}
}

func TestAnUnreadableMomentIsLoggedOnce(t *testing.T) {
	b := newBench(t)
	logged := &bytes.Buffer{}
	b.machine.o.Log = slog.New(slog.NewTextHandler(logged, nil))
	b.checker.unreadable = true
	b.start()
	b.after(time.Minute)
	b.after(time.Minute)
	if count := strings.Count(logged.String(), "not a moment"); count != 1 {
		t.Fatalf("logged %d times: %s", count, logged)
	}
}

func TestAReadThatSaysNoneLocks(t *testing.T) {
	b, logged := unlockedBench(t, time.Hour)
	b.checker.unlockedUntil = time.Time{}
	b.after(15 * time.Second)
	b.locked(t, "a read that says none")
	if !strings.Contains(logged.String(), "why=notSaid") {
		t.Fatalf("logged %s", logged)
	}
}

func TestAReadThatSaysOutOfServiceLocks(t *testing.T) {
	b, logged := unlockedBench(t, time.Hour)
	b.checker.inService, b.checker.why = false, "Closed for a private event"
	b.after(15 * time.Second)
	b.locked(t, "out of service")
	if b.state() != plugins.OutOfService || !strings.Contains(logged.String(), "why=outOfService") {
		t.Fatalf("shown %+v, logged %s", b.last(), logged)
	}
}

func TestEveryFailedHeartbeatLocksAtOnce(t *testing.T) {
	for name, err := range map[string]error{
		"noAnswer":     errors.New("no route to the server"),
		"keyRefused":   ErrKeyRefused,
		"mayNotAsk":    ErrMayNotAsk,
		"blocked":      ErrAddressBlocked,
		"notAllowed":   ErrAddressNotAllowed,
		"overLimit":    ErrOverLimit,
		"ownFault":     ErrOwnFault,
		"clockNotSet":  ErrClockNotSet,
		"notTrusted":   ErrNotTrusted,
		"redirected":   ErrRedirected,
		"stateMissing": ErrNotOffered,
	} {
		t.Run(name, func(t *testing.T) {
			b, logged := unlockedBench(t, time.Hour)
			b.checker.stateErr = err
			b.after(15 * time.Second)
			b.locked(t, name)
			if !strings.Contains(logged.String(), "why=noAnswer") {
				t.Fatalf("logged %s", logged)
			}
		})
	}
}

func TestACheckThatFailsLocks(t *testing.T) {
	b, _ := unlockedBench(t, time.Hour)
	b.checker.startErr = ErrKeyRefused
	b.scan("mb.v1.one")
	b.locked(t, "a refused key at a check")
}

func TestTheDeadlineLocksWhenNoReadWasMade(t *testing.T) {
	b, logged := unlockedBench(t, time.Hour)
	b.machine.nextHeartbeat = b.now.Add(time.Hour)
	if next := b.machine.Next(); !next.Equal(b.now.Add(16 * time.Second)) {
		t.Fatalf("the loop next wakes at %v, not at the deadline", next)
	}
	b.after(16*time.Second - time.Millisecond)
	if !b.latch.on {
		t.Fatal("the latch went off before the deadline")
	}
	b.after(time.Millisecond)
	b.locked(t, "the deadline")
	if !strings.Contains(logged.String(), "why=noAnswer") {
		t.Fatalf("logged %s", logged)
	}
}

func TestTheHeartbeatComesEveryFifteenSecondsWhileUnlocked(t *testing.T) {
	b, _ := unlockedBench(t, time.Hour)
	calls := b.checker.stateCalls
	if next := b.machine.Next(); !next.Equal(b.now.Add(unlockedPace)) {
		t.Fatalf("the next heartbeat is at %v", next)
	}
	b.after(unlockedPace)
	if b.checker.stateCalls != calls+1 {
		t.Fatalf("%d state reads in 15 seconds", b.checker.stateCalls-calls)
	}
	b.checker.unlockedUntil = time.Time{}
	b.after(unlockedPace)
	if next := b.machine.Next(); !next.Equal(b.now.Add(60 * time.Second)) {
		t.Fatalf("after the unlock the next heartbeat is at %v, not the settings' pace", next)
	}
}

func TestARestartIsLockedUntilARead(t *testing.T) {
	b := newBench(t)
	b.checker.unlockedUntil = b.now.Add(time.Hour)
	b.checker.stateErr = errors.New("no route to the server")
	b.start()
	if slices.Contains(b.latch.changes, true) || len(b.latch.changes) == 0 {
		t.Fatalf("latch changes %v at a start with no read", b.latch.changes)
	}
	b.checker.stateErr = nil
	b.after(10 * time.Second)
	if !b.latch.on || b.state() != plugins.Unlocked {
		t.Fatalf("latch on %v, shown %+v after the first read", b.latch.on, b.last())
	}
}

func TestTheLatchStaysOnThroughACheckAndASessionWhileUnlocked(t *testing.T) {
	b, _ := unlockedBench(t, time.Hour)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Welcome in", Seconds: 4}
	b.scan("mb.v1.one")
	if b.state() != plugins.Allowed || !b.latch.on {
		t.Fatalf("shown %+v", b.last())
	}
	b.after(4 * time.Second)
	if !b.latch.on || b.state() != plugins.Unlocked {
		t.Fatalf("after the check's time: latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Laser ready", SessionID: "session1", Seconds: 600}
	b.scan("mb.v1.two")
	b.done()
	if !b.latch.on || b.state() != plugins.Unlocked || len(b.checker.ends) != 1 || b.checker.ends[0].reason != EndDone {
		t.Fatalf("after Done: latch on %v, shown %+v, ends %v", b.latch.on, b.last(), b.checker.ends)
	}
	b.checker.answer = Answer{Reason: "sessionEnded", Line1: "Session ended", SessionID: "session2"}
	b.scan("mb.v1.three")
	if !b.latch.on {
		t.Fatal("a scan off locked the door")
	}
	if slices.Contains(b.latch.changes[1:], false) {
		t.Fatalf("the latch went off while unlocked: %v", b.latch.changes)
	}
	b.checker.unlockedUntil = time.Time{}
	b.after(15 * time.Second)
	b.locked(t, "once the unlock ended with nothing else holding the latch")
}

func TestTheUnlocksEndDoesNotCutACheck(t *testing.T) {
	b, _ := unlockedBench(t, 10*time.Second)
	b.after(8 * time.Second)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Welcome in", Seconds: 5}
	b.scan("mb.v1.one")
	b.after(2 * time.Second)
	if !b.latch.on || b.state() != plugins.Allowed {
		t.Fatalf("at the unlock's end: latch on %v, shown %+v", b.latch.on, b.last())
	}
	b.after(3 * time.Second)
	b.locked(t, "at the check's end")
}

func TestARefusedScanLeavesTheDoorUnlocked(t *testing.T) {
	b, _ := unlockedBench(t, time.Hour)
	b.checker.answer = Answer{Reason: "suspended", Line1: "Suspended", Line2: "Ask an admin"}
	b.scan("mb.v1.one")
	if len(b.checker.started) != 1 || b.state() != plugins.Refused || !b.latch.on {
		t.Fatalf("sent %d, shown %+v, latch on %v", len(b.checker.started), b.last(), b.latch.on)
	}
	b.after(5 * time.Second)
	if !b.latch.on || b.state() != plugins.Unlocked {
		t.Fatalf("after the refusal: latch on %v, shown %+v", b.latch.on, b.last())
	}
}

func TestAClockThatJumpsNeverHoldsTheLatchPastWhatTheServerSaid(t *testing.T) {
	t.Run("back", func(t *testing.T) {
		b, logged := unlockedBench(t, time.Minute)
		b.machine.Tick(b.now.Add(-time.Hour))
		b.locked(t, "a clock set back")
		if !strings.Contains(logged.String(), "why=until") {
			t.Fatalf("logged %s", logged)
		}
	})
	t.Run("forward", func(t *testing.T) {
		b, _ := unlockedBench(t, time.Minute)
		b.machine.Tick(b.now.Add(time.Hour))
		b.locked(t, "a clock set forward")
	})
}

func TestAStopLocks(t *testing.T) {
	b, logged := unlockedBench(t, time.Hour)
	b.machine.UpdateReady()
	if b.machine.StopForUpdate() {
		t.Fatal("the reader would stop for an update while the door is unlocked")
	}
	b.machine.Stop(b.now)
	if b.latch.on || !strings.Contains(logged.String(), "why=stopped") {
		t.Fatalf("latch on %v, logged %s", b.latch.on, logged)
	}
}

func TestALatchThatDoesNotSwitchOnLeavesTheDoorLockedAndIsAFault(t *testing.T) {
	b := newBench(t)
	b.latch.failOn = true
	b.checker.unlockedUntil = b.now.Add(time.Hour)
	b.start()
	if b.state() == plugins.Unlocked || b.machine.unlocked() || len(b.machine.Faults()) != 1 {
		t.Fatalf("shown %+v, faults %v", b.last(), b.machine.Faults())
	}
}

func TestTheUnlocksLogLinesHoldNoCredential(t *testing.T) {
	b, logged := unlockedBench(t, time.Hour)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Welcome in"}
	b.scan("mb.v1.secretBadgeText")
	b.checker.unlockedUntil = time.Time{}
	b.after(15 * time.Second)
	if strings.Contains(logged.String(), "secretBadgeText") || strings.Contains(logged.String(), "Sam Rivera") {
		t.Fatal("the log holds a credential or a person")
	}
}

// toolBench is a bench at a tool whose state read says it is kept unlocked for the time given, started.
func toolBench(t *testing.T, lasts time.Duration) *bench {
	t.Helper()
	b := newBench(t)
	b.checker.atTool = true
	b.checker.unlockedUntil = b.now.Add(lasts)
	b.start()
	if !b.latch.on || b.state() != plugins.Unlocked {
		t.Fatalf("a tool kept unlocked: latch on %v, shown %+v", b.latch.on, b.last())
	}
	return b
}

func TestAToolKeptUnlockedOpensASessionForAScanAndTheUnlocksEndLeavesIt(t *testing.T) {
	b := toolBench(t, 20*time.Second)
	b.checker.answer = Answer{Allowed: true, Line1: "Sam Rivera", Line2: "Laser ready", SessionID: "s1", Seconds: 600}
	b.scan("mb.v1.one")
	if b.machine.sessionID != "s1" || !b.latch.on {
		t.Fatalf("a scan inside the unlock opened no session: %+v", b.last())
	}
	b.checker.unlockedUntil = time.Time{}
	b.after(15 * time.Second)
	b.after(10 * time.Second)
	if !b.latch.on || b.machine.unlocked() || b.machine.sessionID != "s1" {
		t.Fatalf("the unlock's end cut the session: latch on %v, unlocked %v", b.latch.on, b.machine.unlocked())
	}
	if slices.Contains(b.latch.changes[1:], false) {
		t.Fatalf("the latch went off under the session: %v", b.latch.changes)
	}
}

func TestASessionEndingUnderAToolsUnlockLeavesTheMachineOn(t *testing.T) {
	b := toolBench(t, time.Hour)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 600}
	b.scan("mb.v1.one")
	b.done()
	if !b.latch.on || b.state() != plugins.Unlocked || len(b.checker.ends) != 1 {
		t.Fatalf("after Done: latch on %v, shown %+v, ends %v", b.latch.on, b.last(), b.checker.ends)
	}
}

func TestOutOfServiceEndsBothAtAToolAndSilenceLocksIt(t *testing.T) {
	b := toolBench(t, time.Hour)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 600}
	b.scan("mb.v1.one")
	b.checker.inService = false
	b.after(15 * time.Second)
	b.locked(t, "out of service")
	if b.machine.sessionID != "" || len(b.checker.ends) != 1 || b.checker.ends[0].reason != EndStopped {
		t.Fatalf("the session was not ended as stopped: %v", b.checker.ends)
	}

	quiet := toolBench(t, time.Hour)
	quiet.checker.stateErr = errors.New("no route to the server")
	quiet.after(15 * time.Second)
	quiet.locked(t, "silence")
}

func TestAFloodOfHooksExtendsNoUnlockAndMakesAReadAtMostEachSecond(t *testing.T) {
	b, _ := unlockedBench(t, time.Hour)
	b.checker.stateErr = errors.New("no route to the server")
	b.machine.nextHeartbeat = b.now.Add(time.Hour)
	calls := b.checker.stateCalls
	for range 50 {
		b.machine.HookHeard(b.now)
	}
	b.after(hookReadGap)
	if b.checker.stateCalls != calls+1 {
		t.Fatalf("%d reads for a flood of hooks at once", b.checker.stateCalls-calls)
	}
	b.locked(t, "the read the hooks asked for found no server")
	b.checker.stateErr = nil
	b.checker.unlockedUntil = b.now.Add(time.Hour)
	for range 50 {
		b.machine.HookHeard(b.now)
	}
	if next := b.machine.Next(); next.Before(b.now.Add(hookReadGap)) {
		t.Fatalf("the next read is %v after the last, sooner than a second", next.Sub(b.now))
	}
	b.after(hookReadGap)
	if !b.latch.on {
		t.Fatal("an answered read did not unlock again")
	}
	b.checker.unlockedUntil = time.Time{}
	b.checker.stateErr = errors.New("no route to the server")
	for range 20 {
		b.machine.HookHeard(b.now)
		b.after(hookReadGap)
	}
	b.locked(t, "hooks with no answered read")
}

func TestAHookPortTheServerRefusesIsShownAsAFaultUntilItIsTaken(t *testing.T) {
	b := newBench(t)
	b.checker.reportErr = ErrHookAddressRefused
	b.start()
	b.after(time.Minute)
	if !slices.Contains(b.machine.Faults(), hookAddressFault) {
		t.Fatalf("faults %v", b.machine.Faults())
	}
	b.checker.reportErr = nil
	b.after(time.Minute)
	if slices.Contains(b.machine.Faults(), hookAddressFault) {
		t.Fatalf("the fault stayed once the port was taken: %v", b.machine.Faults())
	}
}

func TestTheReaderHoldsOnTheUnlocksAnswerAloneAndAsksAtEveryReadWhileItHolds(t *testing.T) {
	b, _ := unlockedBench(t, time.Minute)
	if b.checker.unlockCalls != 1 {
		t.Fatalf("the state read that told it led to %d asks, not one", b.checker.unlockCalls)
	}
	b.after(15 * time.Second)
	if b.checker.unlockCalls != 2 || !b.latch.on {
		t.Fatalf("after one more read: asks %d, latch on %v", b.checker.unlockCalls, b.latch.on)
	}
	b.checker.unlockLocked = true
	b.after(15 * time.Second)
	b.locked(t, "an ask that answers locked, though the state read says unlocked")
}

func TestAStateReadThatSaysUnlockedHoldsNothingWhereTheAskAnswersLocked(t *testing.T) {
	b := newBench(t)
	b.checker.unlockedUntil = b.now.Add(time.Minute)
	b.checker.unlockLocked = true
	b.start()
	b.locked(t, "the state read alone")
	if b.checker.unlockCalls != 1 {
		t.Fatalf("asks %d", b.checker.unlockCalls)
	}
}

func TestAnAskThatFailsIsTriedOnceMoreBeforeTheReaderLocks(t *testing.T) {
	b, logged := unlockedBench(t, time.Minute)
	b.checker.unlockErrs = []error{errors.New("no answer")}
	b.after(15 * time.Second)
	if !b.latch.on || b.checker.unlockCalls != 3 {
		t.Fatalf("one failure, then an answer: latch on %v, asks %d", b.latch.on, b.checker.unlockCalls)
	}
	b.checker.unlockErrs = []error{errors.New("no answer"), errors.New("no answer")}
	b.after(15 * time.Second)
	b.locked(t, "two failures in a row")
	if b.checker.unlockCalls != 5 || !strings.Contains(logged.String(), "the unlock was not answered") || !strings.Contains(logged.String(), "why=noAnswer") {
		t.Fatalf("asks %d, logged %s", b.checker.unlockCalls, logged)
	}
}

func TestNoAskIsMadeWhereTheStateReadSaysLockedOrTheKeyMayNotCheck(t *testing.T) {
	b := newBench(t)
	b.start()
	b.after(time.Minute)
	if b.checker.unlockCalls != 0 {
		t.Fatalf("a locked place led to %d asks", b.checker.unlockCalls)
	}
	m := newBench(t)
	m.checker.unlockedUntil = m.now.Add(time.Minute)
	m.checker.mayNot = true
	m.start()
	m.locked(t, "a key that may not make the check")
	if m.checker.unlockCalls != 0 {
		t.Fatalf("a key that may not check asked %d times", m.checker.unlockCalls)
	}
}
