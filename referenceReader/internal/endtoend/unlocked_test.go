package endtoend

import (
	"log/slog"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// unlockedScene is the stand-in's scene whose state read says the door is kept unlocked.
const unlockedScene = "doorUnlocked"

// unlockedNow waits for the reader to show the door unlocked with its latch on.
func (r *rig) unlockedNow() plugins.Status {
	r.t.Helper()
	shown := r.waitForState(plugins.Unlocked)
	if !r.latch.IsOn() {
		r.t.Fatalf("the reader shows %+v with its latch off", shown)
	}
	return shown
}

func TestTheDoorUnlockedSceneHoldsTheLatchOnAndLeavingItLocks(t *testing.T) {
	r := inScene(t, unlockedScene)
	if shown := r.unlockedNow(); shown.Line1 != "Unlocked" || shown.Line2 != "No scan needed" {
		t.Fatalf("shown %+v", shown)
	}
	if err := r.stand.Play("frontDoor"); err != nil {
		t.Fatal(err)
	}
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	r.waitForState(plugins.Ready)
}

func TestAScanWhileUnlockedIsCheckedAndShownAndTheDoorStaysUnlocked(t *testing.T) {
	r := inScene(t, unlockedScene)
	r.unlockedNow()
	checks := r.stand.Checks()
	r.scan("refuse-suspended")
	refused := r.waitForState(plugins.Refused)
	if r.stand.Checks() != checks+1 || refused.Reason != "suspended" || !r.latch.IsOn() {
		t.Fatalf("checks %d, shown %+v, latch on %v", r.stand.Checks()-checks, refused, r.latch.IsOn())
	}
	r.unlockedNow()
	r.scan("member")
	if allowed := r.waitForState(plugins.Allowed); allowed.Line1 != "Sam R." {
		t.Fatalf("shown %+v", allowed)
	}
	r.unlockedNow()
}

func TestAStandInThatStopsAnsweringLocksTheDoorAtOnce(t *testing.T) {
	r := inScene(t, unlockedScene)
	r.unlockedNow()
	r.cut.Store(true)
	cut := time.Now()
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	// A heartbeat comes every 150 milliseconds here, and the call is cut at once: within one heartbeat
	// and the call's timeout of 300 milliseconds at most.
	if took := time.Since(cut); took > 450*time.Millisecond+100*time.Millisecond {
		t.Fatalf("the door locked %v after the stand-in stopped answering", took)
	}
	r.waitForState(plugins.Unreachable)
}

func TestAStandInClosedLocksTheDoorWithinTheDeadline(t *testing.T) {
	r := inScene(t, unlockedScene)
	r.unlockedNow()
	r.web.CloseClientConnections()
	r.web.Listener.Close()
	closed := time.Now()
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	if took := time.Since(closed); took > 450*time.Millisecond+100*time.Millisecond {
		t.Fatalf("the door locked %v after the stand-in closed", took)
	}
}

func TestOutOfServiceAndADemonstrationKeepTheDoorLockedThoughTheServerSaysUnlocked(t *testing.T) {
	r := inScene(t, unlockedScene)
	r.unlockedNow()
	r.stand.SetOutOfService("Closed for a private event")
	r.waitForState(plugins.OutOfService)
	if r.latchOnWithin(400 * time.Millisecond) {
		t.Fatal("the latch was on out of service")
	}
	r.stand.SetOutOfService("")
	r.unlockedNow()
	if err := r.stand.Demonstrate("frontDoor", 0); err != nil {
		t.Fatal(err)
	}
	r.waitFor("the demonstration", func(s plugins.Status) bool { return s.Demonstration == "frontDoor" })
	on := r.everOn.Load()
	if r.latchOnWithin(400*time.Millisecond) || r.everOn.Load() != on {
		t.Fatal("the latch was on in a demonstration")
	}
}

func TestAServerBeforeHardwareNeverUnlocks(t *testing.T) {
	r := start(t, standin.Options{BeforeHardware: true}, "benchKey", "", playing(unlockedScene))
	r.waitForState(plugins.Ready)
	if r.latchOnWithin(400*time.Millisecond) || r.everOn.Load() != 0 {
		t.Fatal("a reader whose server sends no hardware unlocked the door")
	}
}

func TestARestartedReaderIsLockedUntilItsFirstRead(t *testing.T) {
	r := inScene(t, unlockedScene)
	r.unlockedNow()
	on := r.everOn.Load()
	r.restartWith(func() {
		if r.latch.IsOn() {
			t.Fatal("the latch was on while the reader was stopped")
		}
	})
	r.unlockedNow()
	if r.everOn.Load() != on+1 {
		t.Fatalf("the latch was switched on %d times after the restart", r.everOn.Load()-on)
	}
}

func TestTheDoorUnlockedCardItselfSwitchesNothing(t *testing.T) {
	// With the settings' heartbeat an hour apart the reader reads its state every 10 seconds, the
	// scenes' pace, so for the second watched here only the card's own answer can act.
	slow := func(_ *rig, o *core.Options) { o.Heartbeat = time.Hour }
	r := inScene(t, "frontDoor", slow)
	r.waitForState(plugins.Ready)
	r.scan(standin.SceneCard + unlockedScene)
	if shown := r.waitForState(plugins.Refused); shown.Line2 != standin.SceneChanged || r.stand.Playing().Name != unlockedScene {
		t.Fatalf("shown %+v, playing %s", shown, r.stand.Playing().Name)
	}
	if r.latchOnWithin(time.Second) || r.everOn.Load() != 0 {
		t.Fatal("the scene card's own answer switched the latch on")
	}
}

func TestAReaderAtAToolHoldsItsLatchForAnUnlockFromItsHookUntilTheEndAndThenSwitchesItOff(t *testing.T) {
	logged := &lockedBuffer{}
	r := hooked(t, standin.Options{Device: true, Seconds: 60, Place: "Bench laser"}, func(_ *rig, o *core.Options) {
		o.Log = slog.New(slog.NewTextHandler(logged, nil))
	})
	r.waitForState(plugins.Ready)
	if r.latch.IsOn() {
		t.Fatal("the latch was on before the unlock")
	}
	// The state read says the end to the second, so the end is taken on a whole second.
	until := time.Now().Truncate(time.Second).Add(3 * time.Second)
	unlocked := time.Now()
	r.stand.Unlock(until)
	r.unlockedNow()
	if !strings.Contains(logged.String(), "place=tool") {
		t.Fatalf("the reader did not take itself to be at a tool: %s", logged)
	}
	if took := time.Since(unlocked); took > 2*time.Second {
		t.Fatalf("the unlock took %v, with a heartbeat a minute apart", took)
	}
	on := r.everOn.Load()
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	if off := time.Now(); off.Before(until) || off.After(until.Add(time.Second)) {
		t.Fatalf("the latch went off %v from the unlock's end", off.Sub(until))
	}
	if r.everOn.Load() != on {
		t.Fatalf("the latch was switched on %d more times during the unlock", r.everOn.Load()-on)
	}
	r.waitForState(plugins.Ready)
}
