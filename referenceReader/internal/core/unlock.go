package core

import (
	"time"

	"makerhome/referenceReader/plugins"
)

// The door or the tool kept unlocked by itself, for a session or by an admin's unlock. The server's state
// read tells the reader its place is unlocked, and writes nothing. The reader then asks by the access
// check's unlock, whose answer is the only thing that unlocks, as the answer to a check is the only thing
// that opens, and whose entry in the access record proves the server told this reader to hold. An answered
// ask whose moment is ahead of the reader's own clock holds the latch on until the first of that moment,
// a state read or an ask that says otherwise (a moment that is zero or past, or out of service), and one
// heartbeat and CallTimeout after the last answered ask. While it holds, every state read asks again, at
// least every unlockedPace. An ask that fails is tried once more, then locks; a state read that fails
// locks at once. No hook moves any of it: only an answered ask does. At a tool the machine is then on
// with nobody signed in, and a scan there is still sent and answered, and a session it opens runs to its
// own end. It is held apart from what a check opens: the latch is on while either holds, so a check's or
// a session's end never locks a place kept unlocked, and the unlock's end never cuts a check's or a
// session's time.

// unlockedPace is the longest time between heartbeats while the door is unlocked, so that a change on
// the server reaches the door within it, and a server that goes away locks it within it and
// CallTimeout.
const unlockedPace = 15 * time.Second

// Why an unlock ends, as the log says it: its moment passed by the reader's own clock, or that clock
// went back past the ask that said it; a state read or an ask that gave no moment ahead; a read that says
// out of service; no answer to a call, of any kind; and the latch switched off for the reader's own cause,
// such as a stop or a latch that did not switch.
const (
	UnlockUntil        = "until"
	UnlockNotSaid      = "notSaid"
	UnlockOutOfService = "outOfService"
	UnlockNoAnswer     = "noAnswer"
	UnlockStopped      = "stopped"
)

// unlockedStatus is what the reader shows while the door is unlocked and nothing else is on show.
var unlockedStatus = plugins.Status{State: plugins.Unlocked, Reason: "unlocked", Line1: "Unlocked", Line2: "No scan needed"}

// unlocked says whether the door is kept unlocked now.
func (m *Machine) unlocked() bool { return !m.unlockEnds.IsZero() }

// unlockDeadline is when the unlock ends where no ask has answered since the last that said it: one
// heartbeat and CallTimeout after it.
func (m *Machine) unlockDeadline() time.Time { return m.unlockHeard.Add(m.pace() + m.o.CallTimeout) }

// unlockTries is how many times an ask is sent before the reader locks for want of an answer: once, and
// once more. A POST is not sent again by Go's transport by itself, and the server writes its entry once
// however often the same ask comes.
const unlockTries = 2

// stateSaysUnlock acts on what an answered state read says of the door or the tool: where the reader is
// in service, may make the check, and is told a moment ahead of its own clock, it asks by the unlock and
// holds on that answer alone; otherwise it locks.
func (m *Machine) stateSaysUnlock(now time.Time, guarded Guarded) {
	m.unreadable(guarded.UnlockedUnreadable)
	switch {
	case !m.inService:
		m.endUnlock(UnlockOutOfService)
		return
	case !m.mayCheck, guarded.UnlockedUntil.IsZero(), !guarded.UnlockedUntil.After(now):
		m.endUnlock(UnlockNotSaid)
		return
	}
	var until time.Time
	var unreadable bool
	var err error
	for range unlockTries {
		ctx, cancel := m.callContext()
		until, unreadable, err = m.checker.Unlock(ctx)
		cancel()
		if err == nil {
			break
		}
	}
	if err != nil {
		m.o.Log.Error("the unlock was not answered, so the door stays locked", "error", err)
		m.endUnlock(UnlockNoAnswer)
		return
	}
	m.unreadable(unreadable)
	m.heardUnlock(now, until, guarded.AtTool)
}

// unreadable logs once that the server sent an unlockedUntil that is not a moment, until one is read again.
func (m *Machine) unreadable(sent bool) {
	if sent && !m.unreadableSaid {
		m.o.Log.Error("the server sent an unlockedUntil that is not a moment, so the door stays locked")
	}
	m.unreadableSaid = sent
}

// heardUnlock acts on an answered ask: unlocked until a moment ahead of the reader's own clock, and
// locked otherwise. The moment is turned into a time left by the reader's own clock, so a clock set later
// does not move it.
func (m *Machine) heardUnlock(now, until time.Time, atTool bool) {
	place := "door"
	if atTool {
		place = "tool"
	}
	if until.IsZero() || !until.After(now) {
		m.endUnlock(UnlockNotSaid)
		return
	}
	if !m.unlocked() {
		if err := m.switchOn(); err != nil {
			m.o.Log.Error("the latch did not switch on for the place to be unlocked", "place", place, "error", err)
			m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch", Text: "The latch did not switch on"}, Down: true})
			m.latchOff()
			return
		}
		m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch"}})
		m.o.Log.Info("unlocked, as the server says", "place", place, "until", until.UTC().Format(time.RFC3339))
	} else if !until.Equal(m.unlockSaid) {
		m.o.Log.Info("it stays unlocked, to the new end the server says", "place", place, "until", until.UTC().Format(time.RFC3339))
	}
	m.unlockEnds, m.unlockSaid, m.unlockHeard = now.Add(until.Sub(now)), until, now
}

// expireUnlock locks the door when its moment has passed by the reader's own clock, when that clock
// has gone back past the ask that said it, or when no ask has answered by the deadline.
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
