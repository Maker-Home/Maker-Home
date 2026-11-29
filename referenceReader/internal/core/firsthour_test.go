package core

import (
	"bytes"
	"errors"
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
		if !strings.Contains(logged.String(), c.says) || b.last().Line1 == "Ready, or set up by a key" {
			t.Fatalf("uptime %v, %v: logged %s, shown %+v", c.uptime, c.err, logged.String(), b.last())
		}
	}
}

func TestInTheFirstHourAReaderThatIsSetUpShowsItsOwnWaitingScreenAndNothingOfTheHour(t *testing.T) {
	b, _, _, _ := inFirstHour(t)
	if shown := b.last(); shown.State != plugins.Ready || shown.Line1 != "" || shown.Line2 != "" || shown.Reason != "" {
		t.Fatalf("in the first hour, shown %+v", shown)
	}
	if next := b.machine.Next(); next.Sub(b.now) < 10*time.Second {
		t.Fatalf("the screen is woken in %v for nothing", next.Sub(b.now))
	}
	b.after(41 * time.Minute)
	if shown := b.last(); shown.State != plugins.Ready || shown.Line1 != "" || shown.Reason != "" {
		t.Fatalf("after the hour, shown %+v", shown)
	}
}

func TestInTheFirstHourADemonstrationShowsNoLinesOfItsOwnAndATakeLeavesIt(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.hasKey, b.uptime, b.checker.demo = true, 20*time.Minute, "frontDoor"
	b.start()
	if b.last().Demonstration != "frontDoor" || b.last().Line1 == "Ready, or set up by a key" || b.last().Line1 != "" {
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
