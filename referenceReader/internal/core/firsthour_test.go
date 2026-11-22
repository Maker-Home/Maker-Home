package core

import (
	"bytes"
	"errors"
	"fmt"
	"slices"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// taking is what a bench's reader saved of a key it took: the server it is to belong to, empty where
// its server stays, and whether it was taken in the first hour.
type taking struct {
	server    string
	firstHour bool
}

// inFirstHour is a bench whose reader holds a working key at its fixed server, started 20 minutes
// after the computer, and which records how each key it took was saved.
func inFirstHour(t *testing.T) (*bench, *fakeKeys, *[]taking, *bytes.Buffer) {
	t.Helper()
	b, taker, _, logged := keyBench(t)
	b.hasKey, b.uptime = true, 20*time.Minute
	takings := &[]taking{}
	b.machine.o.SaveKey = func(key, server string, firstHour bool) error {
		*takings = append(*takings, taking{server, firstHour})
		if server != "" {
			b.server = server
		}
		return nil
	}
	b.start()
	return b, taker, takings, logged
}

func TestTheFirstHourIsSaidOnceAtTheStartWithItsEndByUptime(t *testing.T) {
	b, _, _, logged := keyBench(t)
	b.hasKey, b.uptime = true, 20*time.Minute
	b.start()
	if !strings.Contains(logged.String(), "in the first hour since the computer started") || !strings.Contains(logged.String(), "uptime=20m0s") || !strings.Contains(logged.String(), "openUntilUptime=1h0m0s") {
		t.Fatalf("the log did not say the hour is open: %s", logged.String())
	}
	for _, c := range []struct {
		uptime time.Duration
		err    error
		says   string
	}{
		{61 * time.Minute, nil, "the first hour since the computer started has passed"},
		{0, errors.New("no such file"), "the computer's uptime cannot be read"},
	} {
		b, _, _, logged := keyBench(t)
		b.hasKey, b.uptime, b.uptimeErr = true, c.uptime, c.err
		b.start()
		if !strings.Contains(logged.String(), c.says) || b.last().Reason == "setUpOpen" {
			t.Fatalf("uptime %v, %v: logged %s, shown %+v", c.uptime, c.err, logged.String(), b.last())
		}
	}
}

func TestInTheFirstHourTheWaitingScreenSaysAKeyCanBeScannedAndTheMinutesLeft(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	if line1, line2 := b.lines(); b.state() != plugins.Ready || line1 != "Ready, or set up by a key" || line2 != "Scan a key within 40 minutes" {
		t.Fatalf("shown %+v", b.last())
	}
	if next := b.machine.Next(); !next.Equal(b.now.Add(time.Minute)) {
		t.Fatalf("the minutes left change in %v", next.Sub(b.now))
	}
	b.after(time.Minute)
	if _, line2 := b.lines(); line2 != "Scan a key within 39 minutes" {
		t.Fatalf("shown %+v", b.last())
	}
	for range 38 {
		b.after(time.Minute)
	}
	if _, line2 := b.lines(); line2 != "Scan a key within 1 minute" {
		t.Fatalf("shown %+v", b.last())
	}
	b.after(time.Minute)
	if shown := b.last(); shown.State != plugins.Ready || shown.Line1 != "" || shown.Line2 != "" || shown.Reason != "" {
		t.Fatalf("after the hour, shown %+v", shown)
	}
	if !b.machine.hourNext.IsZero() {
		t.Fatal("after the hour the screen is still woken each minute")
	}
}

func TestInTheFirstHourAKeyIsTakenOverAWorkingKeyAndTheStateIsReadAfresh(t *testing.T) {
	b, taker, takings, _ := inFirstHour(t)
	old := b.checker
	b.checker = &fakeChecker{inService: true}
	b.scan(otherKey)
	if len(taker.keys) != 1 || taker.servers[0] != benchServer {
		t.Fatalf("checked %d keys at %q", len(taker.keys), taker.servers)
	}
	if len(*takings) != 1 || (*takings)[0] != (taking{"", true}) {
		t.Fatalf("saved %+v", *takings)
	}
	if b.machine.checker != b.checker || b.checker.stateCalls != 1 || b.state() != plugins.Ready || b.server != benchServer {
		t.Fatalf("the new key's state was not read: read %d times, shown %+v", b.checker.stateCalls, b.last())
	}
	if len(old.started) != 0 || len(b.checker.started) != 0 {
		t.Fatal("a key was sent to the access check")
	}
}

func TestInTheFirstHourAKeyThatNamesAnotherServerIsTakenOverTheServerFixedInTheSettings(t *testing.T) {
	b, taker, takings, _ := inFirstHour(t)
	b.scan(otherKey + " " + otherServer)
	if len(taker.keys) != 1 || taker.servers[0] != otherServer {
		t.Fatalf("checked %d keys at %q", len(taker.keys), taker.servers)
	}
	if len(*takings) != 1 || (*takings)[0] != (taking{otherServer, true}) || b.server != otherServer || b.state() != plugins.Ready {
		t.Fatalf("saved %+v, server %q, shown %+v", *takings, b.server, b.last())
	}
}

func TestAtOneHourAndOneSecondAKeyIsNotTaken(t *testing.T) {
	b, taker, takings, _ := inFirstHour(t)
	b.after(40*time.Minute + time.Second)
	b.scan(otherKey + " " + otherServer)
	if line1, _ := b.lines(); len(taker.keys) != 0 || len(*takings) != 0 || line1 != "Wrong server" || b.server != benchServer {
		t.Fatalf("checked %d, saved %d, shown %+v", len(taker.keys), len(*takings), b.last())
	}
	b.after(10 * time.Second)
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
}

func TestARestartOfTheProgramAfterTheHourDoesNotOpenIt(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.hasKey, b.uptime = true, FirstHour+time.Second
	b.start()
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || len(*saved) != 0 || line1 != "Set-up is closed" || b.machine.hourNext != (time.Time{}) {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
}

func TestTheWallClockSetBackDoesNotOpenTheHourAndOneSetForwardDoesNotCloseIt(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.hasKey, b.uptime = true, 2*time.Hour
	b.start()
	b.now = b.now.Add(-3 * time.Hour)
	b.machine.Tick(b.now)
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("a clock set back opened the hour: shown %+v", b.last())
	}
	open, taker2, takings, _ := inFirstHour(t)
	open.now = open.now.Add(3 * time.Hour)
	open.machine.Tick(open.now)
	open.scan(otherKey)
	if len(taker2.keys) != 1 || len(*takings) != 1 {
		t.Fatalf("a clock set forward closed the hour: shown %+v", open.last())
	}
}

func TestAnUptimeThatCannotBeReadClosesTheHour(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.hasKey, b.uptime, b.uptimeErr = true, time.Minute, errors.New("no such file")
	b.start()
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestInTheFirstHourAKeyNotTakenChangesNothingAndSaysWhy(t *testing.T) {
	for _, c := range []struct {
		err          error
		line1, line2 string
	}{
		{fmt.Errorf("401 noCredential: %w", ErrKeyRefused), "Key not good", "Ask for the key to be shown again on the Hardware page"},
		{fmt.Errorf("403 addressNotAllowed: %w", ErrAddressNotAllowed), "Key not taken", "Not on the building's network: check its network"},
		{errors.New("context deadline exceeded"), "Server not reached", "Scan the key again in a minute"},
		{fmt.Errorf("302: %w", ErrRedirected), "Key not taken", "The server sent it elsewhere: check the address"},
		{fmt.Errorf("x509: unknown authority: %w", ErrNotTrusted), "Server not trusted", "Check the address, or tell an admin"},
		{fmt.Errorf("reading the server's answer: %w", ErrAnswerUnreadable), "Key not taken", "The server's answer could not be read: tell an admin"},
	} {
		b, taker, takings, logged := inFirstHour(t)
		logged.Reset()
		taker.err = c.err
		old, reads := b.machine.checker, b.checker.stateCalls
		scanned := otherKey + " " + otherServer
		b.scan(scanned)
		shown := b.last()
		if shown.Line1 != c.line1 || shown.Line2 != c.line2 || shown.State != plugins.Refused || !shown.SetUp {
			t.Fatalf("%v: shown %+v", c.err, shown)
		}
		if len(taker.keys) != 1 || taker.servers[0] != otherServer || len(*takings) != 0 || b.server != benchServer || b.machine.checker != old || b.checker.stateCalls != reads || b.latch.on {
			t.Fatalf("%v: something changed: saved %+v, server %q", c.err, *takings, b.server)
		}
		if !strings.Contains(logged.String(), "reason="+shown.Reason) || strings.Contains(logged.String(), otherKey) || strings.Contains(logged.String(), "mhk_") {
			t.Fatalf("%v: the log does not hold the reason alone", c.err)
		}
		b.after(5 * time.Second)
		if b.state() != plugins.Ready {
			t.Fatalf("%v: after a refusal's time, shown %+v", c.err, b.last())
		}
	}
}

func TestEveryKeyNotTakenAfterTheHourIsARefusalThatSaysWhyAndLogsNoKey(t *testing.T) {
	for _, c := range []struct {
		name         string
		hasKey       bool
		server       string
		scan         string
		line1, line2 string
	}{
		{"a working key", true, benchServer, otherKey, "Set-up is closed", "Turn the reader off and on, then scan the key within an hour"},
		{"another server", true, benchServer, otherKey + " " + otherServer, "Wrong server", "To move it, turn it off and on, then scan the key within an hour"},
		{"not of a key's form", true, benchServer, "mhk_AbCdEfGh1234_0123", "Key not read", "Scan the key again"},
		{"no server at all", false, "", otherKey, "Key has no server", "Scan the key from the Hardware page"},
	} {
		b, taker, saved, logged := keyBench(t)
		b.hasKey, b.server = c.hasKey, c.server
		b.start()
		b.scan(c.scan)
		shown := b.last()
		if shown.Line1 != c.line1 || shown.Line2 != c.line2 || shown.State != plugins.Refused || !shown.SetUp {
			t.Fatalf("%s: shown %+v", c.name, shown)
		}
		if len(taker.keys) != 0 || len(*saved) != 0 || b.server != c.server || len(b.checker.started) != 0 {
			t.Fatalf("%s: something changed", c.name)
		}
		if !strings.Contains(logged.String(), "reason="+shown.Reason) || strings.Contains(logged.String(), "mhk_") {
			t.Fatalf("%s: the log does not hold the reason alone", c.name)
		}
	}
}

func TestAKeyTakenInTheFirstHourIsSavedWithItsServerOrNotAtAll(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.machine.o.SaveKey = func(string, string, bool) error { return errors.New("read-only file system") }
	old := b.machine.checker
	b.scan(otherKey + " " + otherServer)
	if b.last().Line1 != "Key not saved" || b.server != benchServer || b.machine.checker != old {
		t.Fatalf("server %q, shown %+v", b.server, b.last())
	}
}

func TestTheLatchIsOffThroughAChangeOfServerAndADoorKeptUnlockedLocks(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.checker.unlockedUntil = b.now.Add(time.Hour)
	b.after(60 * time.Second)
	if !b.latch.on {
		t.Fatal("the door was not unlocked")
	}
	old := b.checker
	b.checker = &fakeChecker{inService: true}
	from := len(b.latch.changes)
	b.scan(otherKey + " " + otherServer)
	if b.latch.on || slices.Contains(b.latch.changes[from:], true) || len(b.latch.changes[from:]) == 0 {
		t.Fatalf("the latch through the change: %v", b.latch.changes[from:])
	}
	if b.state() != plugins.Ready || b.checker.stateCalls != 1 || old.stateCalls == 0 {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestASessionOpenAtTheOldServerIsEndedThereWhenAKeyIsTakenInTheFirstHour(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 600}
	b.scan("member")
	if !b.latch.on {
		t.Fatal("the session did not open")
	}
	old := b.checker
	b.checker = &fakeChecker{inService: true}
	b.scan(otherKey + " " + otherServer)
	if b.latch.on || len(old.ends) != 1 || old.ends[0].id != "s1" || old.ends[0].reason != EndStopped || len(b.checker.ends) != 0 {
		t.Fatalf("latch %v, ended at the old server %+v, at the new %+v", b.latch.on, old.ends, b.checker.ends)
	}
}

func TestATakeInTheFirstHourLocksAndEndsTheSessionWhereTheOldKeyWasAlreadyRefused(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.machine.o.KeyRefused = func() { b.hasKey = false }
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 1200}
	b.scan("member")
	b.checker.stateErr = ErrKeyRefused
	b.after(60 * time.Second)
	if !b.latch.on || b.machine.checker != nil || b.machine.sessionID != "s1" {
		t.Fatalf("the probe's start: latch %v, session %q", b.latch.on, b.machine.sessionID)
	}
	b.hasKey = true
	b.checker = &fakeChecker{inService: true}
	b.scan(otherKey + " " + otherServer)
	if b.latch.on || b.machine.sessionID != "" || len(b.machine.unsent) != 0 || b.server != otherServer {
		t.Fatalf("after the take: latch %v, session %q, ends kept %d", b.latch.on, b.machine.sessionID, len(b.machine.unsent))
	}
	if b.checker.stateCalls != 1 || len(b.checker.ends) != 0 || b.state() != plugins.Ready {
		t.Fatalf("the new server: read %d times, ends %+v, shown %+v", b.checker.stateCalls, b.checker.ends, b.last())
	}
}

func TestEndsTheOldServerWasNotToldAreNotSentToANewOne(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 4}
	b.checker.endErr = errors.New("no route to host")
	b.scan("member")
	b.after(5 * time.Second)
	if len(b.machine.unsent) != 1 {
		t.Fatalf("ends kept %d", len(b.machine.unsent))
	}
	b.checker = &fakeChecker{inService: true}
	b.scan(otherKey + " " + otherServer)
	if len(b.machine.unsent) != 0 || len(b.checker.endTries) != 0 {
		t.Fatalf("ends kept %d, sent to the new server %d", len(b.machine.unsent), len(b.checker.endTries))
	}
}

func TestInTheFirstHourADemonstrationShowsNoLinesOfItsOwnAndATakeLeavesIt(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.hasKey, b.uptime, b.checker.demo = true, 20*time.Minute, "frontDoor"
	b.start()
	if b.last().Demonstration != "frontDoor" || b.last().Reason == "setUpOpen" || b.last().Line1 != "" {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker = &fakeChecker{inService: true, stateErr: errors.New("no route to host")}
	b.scan(otherKey)
	if len(taker.keys) != 1 || len(*saved) != 1 || b.machine.demo != "" || b.last().Demonstration != "" || b.latch.on {
		t.Fatalf("checked %d, saved %d, demonstration %q", len(taker.keys), len(*saved), b.machine.demo)
	}
}

func TestInTheFirstHourAKeyWithNoServerAtAReaderWithNoneItCanUseSaysSo(t *testing.T) {
	for _, server := range []string{"", ServerUnreadable} {
		b, taker, saved, _ := keyBench(t)
		b.server, b.uptime = server, 20*time.Minute
		b.start()
		b.scan(otherKey)
		if line1, line2 := b.lines(); len(taker.keys) != 0 || len(*saved) != 0 || line1 != "Key has no server" || line2 != "Scan the key from the Hardware page" {
			t.Fatalf("%q: checked %d, shown %+v", server, len(taker.keys), b.last())
		}
	}
}

func TestAnHourClosedByAnUptimeNotReadStaysClosedWhenItReadsAgain(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.hasKey, b.uptime = true, 20*time.Minute
	b.start()
	b.uptimeErr = errors.New("no such file")
	b.after(time.Minute)
	b.uptimeErr = nil
	b.after(time.Minute)
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
}

func TestAnUptimeBelowZeroClosesTheHour(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.hasKey, b.uptime = true, -time.Minute
	b.start()
	b.scan(otherKey)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
}

func TestAfterAChangeOverTheOldServersWaitingScreenIsNotKept(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	b.checker.screen = plugins.NewScreen("welcome", []plugins.Value{{Name: "note", Text: "Old server"}})
	b.after(60 * time.Second)
	b.checker = &fakeChecker{inService: true, stateErr: errors.New("no route to host")}
	b.scan(otherKey + " " + otherServer)
	if b.machine.lasting.Screen.Text("note") == "Old server" || b.machine.lasting.State == plugins.Ready {
		t.Fatalf("after the change-over the reader holds %+v", b.machine.lasting)
	}
}
