package endtoend

import (
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// inEachForm runs a test against the stand-in in each of the three forms of its state read.
func inEachForm(t *testing.T, test func(t *testing.T, names standin.Names)) {
	for name, names := range map[string]standin.Names{
		"heartbeatInterval": standin.NamesHeartbeatInterval,
		"expectedEvery":     standin.NamesExpectedEvery,
		"placeAndHeartbeat": standin.NamesPlaceAndHeartbeat,
	} {
		t.Run(name, func(t *testing.T) { test(t, names) })
	}
}

// deviceIn is a reader at a device against a stand-in answering in the names given, ready.
func deviceIn(t *testing.T, names standin.Names, onAndOff bool, seconds int) *rig {
	t.Helper()
	r := start(t, standin.Options{Device: true, OnAndOff: onAndOff, Seconds: seconds, Screen: standin.DeviceScreen(), Names: names}, "benchKey", "laser1")
	r.waitForState(plugins.Ready)
	return r
}

// endHeard waits up to three seconds for the stand-in to have taken an end of a session, and answers
// the first.
func (r *rig) endHeard() standin.EndHeard {
	r.t.Helper()
	for deadline := time.Now().Add(3 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if ends := r.stand.Ends(); len(ends) > 0 {
			return ends[0]
		}
	}
	r.t.Fatal("the stand-in was never told a session ended")
	return standin.EndHeard{}
}

// between says whether a moment the reader sent, to the millisecond, is within two moments.
func between(at, from, to time.Time) bool {
	return !at.Before(from.Truncate(time.Millisecond)) && !at.After(to)
}

func TestASessionOpensIsRefusedToAnotherAndIsScannedOffAtTheServer(t *testing.T) {
	inEachForm(t, func(t *testing.T, names standin.Names) {
		r := deviceIn(t, names, true, 60)
		r.scan("member-one")
		session := r.waitForState(plugins.Allowed)
		id := r.stand.OpenSession()
		if !session.Session || !r.latch.IsOn() || id == "" {
			t.Fatalf("latch on %v, shown %+v, open %q", r.latch.IsOn(), session, id)
		}
		r.scan("member-two")
		inUse := r.waitForState(plugins.Refused)
		if inUse.Reason != "inUse" || inUse.Line1 != "In use" || inUse.Line2 != "Try again later" || !r.latch.IsOn() {
			t.Fatalf("another person's scan showed %+v, latch on %v", inUse, r.latch.IsOn())
		}
		r.waitForState(plugins.Allowed)
		r.scan("member-one")
		ended := r.waitFor("the session ended", func(s plugins.Status) bool { return s.Line1 == "Session ended" })
		if ended.State != plugins.SessionEnded || ended.Line2 != "Under a minute" || ended.Session || r.latch.IsOn() {
			t.Fatalf("scanning off showed %+v, latch on %v", ended, r.latch.IsOn())
		}
		r.waitFor("the device free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
		if r.stand.OpenSession() != "" || len(r.stand.Ends()) != 0 {
			t.Fatalf("open %q, ends %+v", r.stand.OpenSession(), r.stand.Ends())
		}
	})
}

func TestOnOnlyARescanExtendsAndDoneEndsTheSessionAtTheServer(t *testing.T) {
	inEachForm(t, func(t *testing.T, names standin.Names) {
		r := deviceIn(t, names, false, 60)
		r.scan("member-one")
		first := r.waitForState(plugins.Allowed)
		id := r.stand.OpenSession()
		time.Sleep(1100 * time.Millisecond)
		r.scan("member-one")
		extended := r.waitFor("the session extended", func(s plugins.Status) bool { return s.Until.After(first.Until) })
		if extended.Line2 != "Session extended" || r.stand.OpenSession() != id {
			t.Fatalf("shown %+v, open %q", extended, r.stand.OpenSession())
		}
		pressed := time.Now()
		r.scan("/done")
		r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
		end := r.endHeard()
		if end.Session != id || end.Reason != core.EndDone || !between(end.EndedAt, pressed, time.Now()) || r.stand.OpenSession() != "" {
			t.Fatalf("the end heard was %+v", end)
		}
	})
}

func TestASessionsTimeUpIsEndedAtTheServer(t *testing.T) {
	inEachForm(t, func(t *testing.T, names standin.Names) {
		r := deviceIn(t, names, true, 1)
		r.scan("member-one")
		r.waitForState(plugins.Allowed)
		id := r.stand.OpenSession()
		r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
		if end := r.endHeard(); end.Session != id || end.Reason != core.EndTimeUp {
			t.Fatalf("the end heard was %+v", end)
		}
	})
}

func TestAnEndMadeWhileTheServerIsOutOfReachIsSentWhenItAnswers(t *testing.T) {
	inEachForm(t, func(t *testing.T, names standin.Names) {
		r := deviceIn(t, names, true, 60)
		r.scan("member-one")
		r.waitForState(plugins.Allowed)
		id := r.stand.OpenSession()
		r.cut.Store(true)
		time.Sleep(500 * time.Millisecond)
		if !r.latch.IsOn() {
			t.Fatal("the latch went off with the server out of reach")
		}
		pressed := time.Now()
		r.scan("/done")
		r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
		time.Sleep(300 * time.Millisecond)
		back := time.Now()
		if len(r.stand.Ends()) != 0 {
			t.Fatal("the stand-in heard an end while it was out of reach")
		}
		r.cut.Store(false)
		end := r.endHeard()
		if end.Session != id || end.Reason != core.EndDone || !between(end.EndedAt, pressed, back) {
			t.Fatalf("the end heard was %+v, pressed %v, back %v", end, pressed, back)
		}
	})
}

func TestARestartedReaderEndsTheSessionItsStateNames(t *testing.T) {
	inEachForm(t, func(t *testing.T, names standin.Names) {
		r := deviceIn(t, names, true, 60)
		r.scan("member-one")
		r.waitForState(plugins.Allowed)
		id := r.stand.OpenSession()
		// The stop's own end is cut off, as a power cut would leave it.
		r.cut.Store(true)
		var started time.Time
		r.restartWith(func() {
			r.cut.Store(false)
			started = time.Now()
		})
		end := r.endHeard()
		if end.Session != id || end.Reason != core.EndStopped || !between(end.EndedAt, started, time.Now()) || r.latch.IsOn() {
			t.Fatalf("the end heard was %+v, latch on %v", end, r.latch.IsOn())
		}
		r.waitFor("the device free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
	})
}
