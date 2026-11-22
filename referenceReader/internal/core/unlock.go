package core

import (
	"time"

	"makerhome/referenceReader/plugins"
)

// The door kept unlocked by itself. The server's state read is the only thing that unlocks, as its
// answer to a check is the only thing that opens: an answered read whose UnlockedUntil is ahead of the
// reader's own clock holds the latch on until the first of that moment, a read that says otherwise
// (a moment that is zero or past, out of service, or a demonstration), and one heartbeat and
// CallTimeout after the last answered read. A state read or a check that fails locks at once. A
// reader located at a tool is never unlocked: the feature is a door's. It is
// held apart from what a check opens: the latch is on while either holds, so a check's end never
// locks a door kept unlocked, and the unlock's end never cuts a check's time.

// unlockedPace is the longest time between heartbeats while the door is unlocked, so that a change on
// the server reaches the door within it, and a server that goes away locks it within it and
// CallTimeout.
const unlockedPace = 15 * time.Second

// Why an unlock ends, as the log says it: its moment passed by the reader's own clock, or that clock
// went back past the read that said it; a read that gave no moment ahead; a read that says out of
// service; a demonstration; no answer to a call, of any kind; and the latch switched off for the
// reader's own cause, such as a stop or a latch that did not switch.
const (
	UnlockUntil         = "until"
	UnlockNotSaid       = "notSaid"
	UnlockOutOfService  = "outOfService"
	UnlockDemonstration = "demonstration"
	UnlockNoAnswer      = "noAnswer"
	UnlockStopped       = "stopped"
)

// unlockedStatus is what the reader shows while the door is unlocked and nothing else is on show.
var unlockedStatus = plugins.Status{State: plugins.Unlocked, Reason: "unlocked", Line1: "Unlocked", Line2: "No scan needed"}

// unlocked says whether the door is kept unlocked now.
func (m *Machine) unlocked() bool { return !m.unlockEnds.IsZero() }

// unlockDeadline is when the unlock ends where no state read has answered since the last that said
// it: one heartbeat and CallTimeout after it.
func (m *Machine) unlockDeadline() time.Time { return m.unlockHeard.Add(m.pace() + m.o.CallTimeout) }

// heardUnlock acts on what an answered state read says of the door: unlocked until a moment ahead of
// the reader's own clock, where the reader is in service and plays no demonstration, and locked
// otherwise. The moment is turned into a time left by the reader's own clock, so a clock set later
// does not move it.
func (m *Machine) heardUnlock(now time.Time, guarded Guarded) {
	if guarded.UnlockedUnreadable && !m.unreadableSaid {
		m.o.Log.Error("the server sent an unlockedUntil that is not a moment, so the door stays locked")
	}
	m.unreadableSaid = guarded.UnlockedUnreadable
	until := guarded.UnlockedUntil
	atTool := guarded.AtTool && (!until.IsZero() || guarded.UnlockedUnreadable)
	if atTool && !m.atToolSaid {
		m.o.Log.Error("the server says this reader is located at a tool and sent an unlockedUntil, which a tool's reader ignores, so it stays locked")
	}
	m.atToolSaid = atTool
	switch {
	case guarded.AtTool:
		m.endUnlock(UnlockNotSaid)
		return
	case m.demo != "":
		m.endUnlock(UnlockDemonstration)
		return
	case !m.inService:
		m.endUnlock(UnlockOutOfService)
		return
	case until.IsZero() || !until.After(now):
		m.endUnlock(UnlockNotSaid)
		return
	}
	if !m.unlocked() {
		if err := m.switchOn(); err != nil {
			m.o.Log.Error("the latch did not switch on for the door to be unlocked", "error", err)
			m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch", Text: "The latch did not switch on"}, Down: true})
			m.latchOff()
			return
		}
		m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch"}})
		m.o.Log.Info("the door is unlocked, as the server says", "until", until.UTC().Format(time.RFC3339))
	} else if !until.Equal(m.unlockSaid) {
		m.o.Log.Info("the door stays unlocked, to the new end the server says", "until", until.UTC().Format(time.RFC3339))
	}
	m.unlockEnds, m.unlockSaid, m.unlockHeard = now.Add(until.Sub(now)), until, now
}

// expireUnlock locks the door when its moment has passed by the reader's own clock, when that clock
// has gone back past the read that said it, or when no state read has answered by the deadline.
func (m *Machine) expireUnlock(now time.Time) {
	if !m.unlocked() {
		return
	}
	switch {
	case now.Before(m.unlockHeard), !now.Before(m.unlockEnds):
		m.endUnlock(UnlockUntil)
	case !now.Before(m.unlockDeadline()):
		m.endUnlock(UnlockNoAnswer)
	}
}

// endUnlock ends the unlock, if there is one, and switches the latch off unless a check holds it on.
func (m *Machine) endUnlock(why string) {
	if m.clearUnlock(why) && !m.latchOn {
		m.setLatchOff()
	}
}

// clearUnlock forgets the unlock and logs why it ended, and says whether there was one. It switches
// nothing.
func (m *Machine) clearUnlock(why string) bool {
	if !m.unlocked() {
		return false
	}
	m.unlockEnds, m.unlockSaid, m.unlockHeard = time.Time{}, time.Time{}, time.Time{}
	m.o.Log.Info("the door is locked again", "why", why)
	return true
}
