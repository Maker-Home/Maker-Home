package core

import (
	"errors"
	"slices"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// inDemonstration is a bench whose server names the demonstration from the start.
func inDemonstration(t *testing.T, name string) *bench {
	t.Helper()
	b := newBench(t)
	b.checker.demo = name
	b.start()
	return b
}

// marked fails unless every status shown from the one at from carries the demonstration's name, which
// outputs such as the log read.
func (b *bench) marked(t *testing.T, from int, name string) {
	t.Helper()
	for _, status := range b.shown[from:] {
		if status.Demonstration != name {
			t.Fatalf("%+v was shown without the demonstration's name", status)
		}
	}
}

func TestADemonstrationNeverSwitchesTheLatchOnNorSendsAScan(t *testing.T) {
	b := inDemonstration(t, "laserFree")
	b.checker.answer = Answer{Allowed: true, SessionID: "real", Seconds: 60}
	if b.state() != plugins.Ready || b.last().Screen.Text("name") != "Laser cutter" {
		t.Fatalf("shown %+v", b.last())
	}
	b.scan("member")
	if session := b.last(); session.State != plugins.Allowed || !session.Session || session.Line2 != "Laser cutter ready" {
		t.Fatalf("the script's session showed %+v", session)
	}
	b.after(time.Second)
	b.scan("member2")
	if b.last().Reason != "inUse" {
		t.Fatalf("another person showed %+v", b.last())
	}
	b.after(10 * time.Second)
	b.done()
	b.after(3 * time.Second)
	b.scan(allowCard)
	b.after(31 * time.Minute)
	if slices.Contains(b.latch.changes, true) || len(b.checker.started) != 0 {
		t.Fatalf("latch changes %v, checks sent %q", b.latch.changes, b.checker.started)
	}
	b.marked(t, 0, "laserFree")
}

// allowCard is a credential every demonstration allows.
const allowCard = "allow"

func TestEnteringADemonstrationEndsTheSessionOpenFirstAndSwitchesTheLatchOff(t *testing.T) {
	b := newBench(t)
	b.checker.answer = Answer{Allowed: true, SessionID: "s1", Seconds: 600, Line1: "Sam R."}
	b.start()
	b.scan("member")
	if !b.latch.on {
		t.Fatal("the real session did not open")
	}
	b.checker.demo = "frontDoor"
	b.after(time.Minute)
	if b.latch.on || !slices.Equal(b.checker.ended, []string{"s1"}) || b.last().Demonstration != "frontDoor" || b.state() != plugins.Ready {
		t.Fatalf("latch on %v, ended %v, shown %+v", b.latch.on, b.checker.ended, b.last())
	}
}

func TestTheReaderLeavesADemonstrationByItselfWhenTheServerNamesNone(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	b.scan("member")
	b.checker.demo = ""
	b.after(time.Minute)
	if b.last().Demonstration != "" || b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.answer = Answer{Allowed: true, Line1: "Sam R."}
	b.scan("member-again")
	if !b.latch.on || !slices.Equal(b.checker.started, []string{"member-again"}) {
		t.Fatal("the reader did not go back to asking the server")
	}
}

func TestAServerThatGoesAwayEndsADemonstrationAfterHalfAMinute(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	b.checker.stateErr = errors.New("connection refused")
	b.after(time.Minute)
	for range 2 {
		b.after(10 * time.Second)
		if b.last().Demonstration != "frontDoor" {
			t.Fatalf("the demonstration ended within half a minute: %+v", b.last())
		}
	}
	b.after(10 * time.Second)
	if shown := b.last(); shown.State != plugins.Unreachable || shown.Demonstration != "" {
		t.Fatalf("after half a minute with no answer it showed %+v", shown)
	}
}

func TestADemonstrationTheReaderDoesNotHaveChecksNothing(t *testing.T) {
	b := inDemonstration(t, "backDoor")
	b.checker.answer = Answer{Allowed: true}
	if shown := b.last(); shown.Line1 != "No such demonstration" || shown.Demonstration != "backDoor" {
		t.Fatalf("shown %+v", shown)
	}
	b.scan("member")
	if b.state() != plugins.Refused || b.latch.on || len(b.checker.started) != 0 {
		t.Fatalf("a scan showed %+v, latch on %v, sent %q", b.last(), b.latch.on, b.checker.started)
	}
	b2 := inDemonstration(t, NameUnreadable)
	if b2.last().Line1 != "No such demonstration" {
		t.Fatalf("an unreadable name showed %+v", b2.last())
	}
}

func TestADemonstrationEndsAtItsEndTimeByTheReadersOwnClock(t *testing.T) {
	b := newBench(t)
	b.checker.demo, b.checker.demoEnds = "frontDoor", b.now.Add(90*time.Second)
	b.start()
	b.checker.stateErr = errors.New("connection refused")
	b.after(60 * time.Second)
	if b.last().Demonstration != "frontDoor" {
		t.Fatal("the demonstration ended early")
	}
	calls := b.checker.stateCalls
	b.after(30 * time.Second)
	if b.last().Demonstration != "" || b.checker.stateCalls == calls {
		t.Fatalf("at its end it showed %+v and asked the server %d times", b.last(), b.checker.stateCalls-calls)
	}
}

func TestAnEndTimeThatDoesNotFitTheClockIsLeftToTheServersReads(t *testing.T) {
	for _, ends := range []time.Duration{-time.Minute, 30 * time.Hour} {
		b := newBench(t)
		b.checker.demo, b.checker.demoEnds = "frontDoor", b.now.Add(ends)
		b.start()
		b.after(time.Minute)
		if b.last().Demonstration != "frontDoor" {
			t.Fatalf("an end %v away ended it", ends)
		}
		b.checker.demo = ""
		b.after(time.Minute)
		if b.last().Demonstration != "" {
			t.Fatal("the server's read did not end it")
		}
	}
}

func TestACheckRefusedForADemonstrationAsksTheStateAtOnceAndEntersIt(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.startErr = ErrInDemonstration
	b.checker.demo = "frontDoor"
	b.scan("member")
	if shown := b.last(); shown.Demonstration != "frontDoor" || shown.State != plugins.Allowed || shown.Line2 != "Welcome in" || b.latch.on {
		t.Fatalf("shown %+v, latch on %v", shown, b.latch.on)
	}
	for _, status := range b.shown {
		if status.State == plugins.Fault || status.State == plugins.NotSetUp {
			t.Fatalf("it showed %+v", status)
		}
	}
}

func TestTheReaderDoesNotStopForAnUpdateInADemonstration(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	b.machine.UpdateReady()
	if b.machine.StopForUpdate() {
		t.Fatal("it would stop for an update in a demonstration")
	}
	b.checker.demo = ""
	b.after(time.Minute)
	if !b.machine.StopForUpdate() {
		t.Fatal("it would not stop for the update after the demonstration")
	}
}

func TestAFaultInADemonstrationIsShownWithTheMarkAndReported(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	b.machine.SetFault(b.now, FaultChange{Fault: Fault{Code: FaultInput, Part: "scanner"}, Down: true})
	if shown := b.last(); shown.State != plugins.Fault || shown.Demonstration != "frontDoor" {
		t.Fatalf("shown %+v", shown)
	}
	b.after(time.Millisecond)
	if reports := b.checker.reports; len(reports[len(reports)-1]) != 1 {
		t.Fatalf("reported %v", reports)
	}
}

func TestACheckAnsweredWithTheDemonstrationsReasonAsksTheStateAtOnceAndEntersIt(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.answer = Answer{Reason: "keyInDemonstration", Line1: "Demonstration only", Line2: "Nobody is let in"}
	b.checker.demo = "laserFree"
	b.scan("member")
	if shown := b.last(); shown.Demonstration != "laserFree" || shown.State != plugins.Allowed || !shown.Session || b.latch.on {
		t.Fatalf("shown %+v, latch on %v", shown, b.latch.on)
	}
	for _, status := range b.shown {
		if status.Line1 == "Demonstration only" || status.State == plugins.Fault || status.State == plugins.NotSetUp {
			t.Fatalf("the answer was shown as %+v", status)
		}
	}
}

func TestACheckAnsweredWithTheDemonstrationsReasonWhereTheStateNamesNoneIsNotChecked(t *testing.T) {
	b := newBench(t)
	b.start()
	calls := b.checker.stateCalls
	b.checker.answer = Answer{Allowed: true, Reason: "keyInDemonstration", Line1: "Demonstration only", Line2: "Nobody is let in"}
	b.scan("member")
	if line1, line2 := b.lines(); line1 != "Not checked" || line2 != "Scan again" || b.latch.on || b.checker.stateCalls != calls+1 {
		t.Fatalf("shown %q, %q, latch on %v, state asked %d times", line1, line2, b.latch.on, b.checker.stateCalls-calls)
	}
}

func TestInADemonstrationTheReaderReadsItsStateEveryTenSecondsAndAtItsOwnPaceOtherwise(t *testing.T) {
	b := newBench(t)
	b.start()
	calls := b.checker.stateCalls
	b.after(30 * time.Second)
	if b.checker.stateCalls != calls {
		t.Fatal("with no demonstration the reader read its state sooner than its heartbeat")
	}
	b.checker.demo = "frontDoor"
	b.after(30 * time.Second)
	calls = b.checker.stateCalls
	for range 6 {
		b.after(10 * time.Second)
	}
	if got := b.checker.stateCalls - calls; got != 6 {
		t.Fatalf("in a demonstration it read its state %d times in a minute", got)
	}
	b.checker.demo = "laserFree"
	b.after(10 * time.Second)
	if b.last().Screen.Text("name") != "Laser cutter" {
		t.Fatalf("a change of demonstration did not show within ten seconds: %+v", b.last())
	}
	b.checker.demo = ""
	b.after(10 * time.Second)
	calls = b.checker.stateCalls
	b.after(30 * time.Second)
	if b.checker.stateCalls != calls {
		t.Fatal("after the demonstration the reader kept the faster pace")
	}
}

func TestARefusalForAMissingClassAtADeviceCarriesTheWaitingScreensLink(t *testing.T) {
	b := inDemonstration(t, "laserNeedsClass")
	b.scan("member")
	if shown := b.last(); shown.Reason != "certificationMissing" || shown.Link != "https://example.org/classes/laser-basics" || shown.LinkNote != "Scan to sign up for Laser Basics" {
		t.Fatalf("shown %+v", shown)
	}
	b.after(10 * time.Second)
	b.scan("refuse-suspended")
	if shown := b.last(); shown.Link != "" {
		t.Fatalf("another refusal carried the link: %+v", shown)
	}

	real := newBench(t)
	real.checker.screen = plugins.NewScreen("device", []plugins.Value{{Name: "name", Text: "Laser 1"}, {Name: "link", Text: "https://example.org/laser"}})
	real.checker.answer = Answer{Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"}
	real.start()
	real.scan("member")
	if shown := real.last(); shown.Link != "https://example.org/laser" || shown.LinkNote != "" {
		t.Fatalf("the real refusal showed %+v", shown)
	}

	door := newBench(t)
	door.checker.screen = plugins.NewScreen("welcome", []plugins.Value{{Name: "link", Text: "https://example.org/classes"}})
	door.checker.answer = Answer{Reason: "certificationMissing"}
	door.start()
	door.scan("member")
	if shown := door.last(); shown.Link != "" {
		t.Fatalf("a refusal at a door carried the link: %+v", shown)
	}
}

func TestABadgeInADemonstrationIsAMembersScanAndTheSameBadgeIsIgnoredForItsLife(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	b.scan("mb.v1.one")
	if b.last().State != plugins.Allowed {
		t.Fatalf("a badge in a demonstration showed %+v", b.last())
	}
	b.after(5 * time.Second)
	shown := len(b.shown)
	b.scan("mb.v1.one")
	if len(b.shown) != shown {
		t.Fatalf("the same badge again within its life showed %+v", b.last())
	}
	b.scan("mb.v1.two")
	if b.last().State != plugins.Allowed {
		t.Fatalf("the phone's next badge showed %+v", b.last())
	}
	if len(b.checker.started) != 0 {
		t.Fatalf("a demonstration sent %q", b.checker.started)
	}
}
