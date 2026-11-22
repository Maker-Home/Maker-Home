package core

import (
	"time"

	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/plugins"
)

// A demonstration is the server telling the reader to act: only its state read starts one, by naming
// it. While the reader plays one it sends no access check, answers every scan from the
// demonstration's script, never switches the latch on, and gives every status it shows the
// demonstration's name, which a screen does not draw. It goes on with its heartbeat, at least every
// demonstrationPace, its health report and its updates, and leaves
// the demonstration when the server names none, when the end time the server gave passes, when the
// server refuses the reader's key or call, or LeaveDemonstrationAfter after the server stops answering.

// demonstrate acts on the demonstration a state read names, and when the server says it ends.
func (m *Machine) demonstrate(now time.Time, name string, ends time.Time) {
	m.demoMissSince = time.Time{}
	if name != m.demo {
		if m.demo != "" {
			m.leaveDemonstration("the server no longer names it")
		}
		if name != "" {
			m.enterDemonstration(now, name)
		}
	}
	if m.demo != "" {
		m.demoEnds = m.endsBy(now, ends)
	}
}

// enterDemonstration locks a door kept unlocked, switches the latch off, ends any session open with
// the server as a session ending, and plays the named demonstration. A name the reader does not have plays none: the reader
// shows that it has no such demonstration and refuses every scan, and never checks with the server,
// since an admin believes the reader is not checking.
func (m *Machine) enterDemonstration(now time.Time, name string) {
	m.endUnlock(UnlockDemonstration)
	if m.latchOn {
		m.endSession(now, "demonstration", EndStopped)
	}
	m.latchOff()
	m.briefUntil = time.Time{}
	m.demo, m.demoEnds = name, time.Time{}
	shown := []rune(name)
	if len(shown) > demonstration.LongestName {
		shown = shown[:demonstration.LongestName]
	}
	if found, ok := demonstration.Find(name); ok {
		m.play = demonstration.NewPlay(found, "demonstration")
		m.o.Log.Info("a demonstration begins: the reader answers every scan itself and switches nothing", "demonstration", string(shown))
		return
	}
	m.play = nil
	m.o.Log.Info("the server names a demonstration the reader does not have, so it shows that, refuses every scan and checks nothing", "demonstration", string(shown))
}

// endsBy is when the reader leaves a demonstration by its own clock: the server's end time, or zero
// to keep to the server's reads alone. An end time that has passed when the read arrives, or is more
// than longestEnd ahead, says the Pi's clock and the server's disagree, so it is not used.
func (m *Machine) endsBy(now, ends time.Time) time.Time {
	if ends.IsZero() {
		return time.Time{}
	}
	left := ends.Sub(now)
	if left <= 0 || left > longestEnd {
		if m.demoEnds.IsZero() {
			m.o.Log.Info("the demonstration's end time does not fit the Pi's clock, so the reader keeps to the server's reads to end it")
		}
		return time.Time{}
	}
	return now.Add(left)
}

// leaveDemonstration stops playing the demonstration, and the reader goes back to asking the server
// for every scan. Nothing the demonstration showed is left on show.
func (m *Machine) leaveDemonstration(why string) {
	if m.demo == "" {
		return
	}
	shown := []rune(m.demo)
	if len(shown) > demonstration.LongestName {
		shown = shown[:demonstration.LongestName]
	}
	m.o.Log.Info("a demonstration has ended, and the reader asks the server for every scan again", "demonstration", string(shown), "why", why)
	m.demo, m.play, m.demoEnds, m.demoMissSince = "", nil, time.Time{}, time.Time{}
	m.demoOn, m.demoSession = false, ""
	m.briefUntil = time.Time{}
}

// stillPlaying says whether a heartbeat that failed in a demonstration leaves the reader in it. A
// refused key or call ends it at once. A heartbeat with no answer leaves it playing until
// LeaveDemonstrationAfter has passed since the first, and then it ends and the server is out of reach.
func (m *Machine) stillPlaying(now time.Time, err error) bool {
	if keyFault(err) || callerRefused(err) {
		m.leaveDemonstration("the server refused the reader's call")
		return false
	}
	if m.demoMissSince.IsZero() {
		m.demoMissSince = now
	}
	lapse := m.o.LeaveDemonstrationAfter
	if lapse <= 0 {
		lapse = LeaveDemonstrationAfter
	}
	leaves := m.demoMissSince.Add(lapse)
	if now.Before(leaves) {
		m.misses++
		if leaves.Before(m.nextHeartbeat) {
			m.nextHeartbeat = leaves
		}
		m.o.Log.Error("the server did not answer in a demonstration, which plays on for a while", "error", err, "leavesIn", leaves.Sub(now).Round(time.Second))
		return true
	}
	m.leaveDemonstration("the server has not answered")
	m.misses = m.o.Misses
	return false
}

// demoWaiting is what the reader shows in a demonstration while nothing is happening.
func (m *Machine) demoWaiting(now time.Time) plugins.Status {
	if m.play == nil {
		return plugins.Status{State: plugins.Fault, Reason: "demonstrationUnknown", Line1: "No such demonstration", Line2: "Choose one this reader has"}
	}
	if m.play.OutOfService != "" {
		return plugins.Status{State: plugins.OutOfService, Reason: "outOfService", Line1: "Out of service", Line2: m.play.OutOfService}
	}
	status := plugins.Status{State: plugins.Ready}
	if screen := m.play.Waiting(now); screen != nil {
		values := make([]plugins.Value, len(screen.Values))
		for i, value := range screen.Values {
			values[i] = plugins.Value{Name: value.Name, Text: value.Text}
		}
		status.Screen = plugins.NewScreen(screen.Layout, values)
	}
	return status
}

// demoScan answers a scan in a demonstration from its script. Nothing is sent to the server and the
// latch is never switched on: an allowed answer, and a session, play on the screen alone. The log says
// a demonstration answered, and never that a scan was allowed.
func (m *Machine) demoScan(now time.Time, credential string) {
	if m.play == nil {
		m.o.Log.Info("a scan in a demonstration the reader does not have was refused, and nothing was checked")
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: "demonstrationUnknown", Line1: "No such demonstration", Line2: "Nothing is checked here"})
		return
	}
	scripted := m.play.Answer(credential, now)
	m.o.Log.Info("a demonstration answered a scan from its script, and switched nothing", "demonstration", m.demo, "reason", scripted.Reason)
	answer := Answer{Allowed: scripted.Allowed, Reason: scripted.Reason, Line1: scripted.Line1, Line2: scripted.Line2, SessionID: scripted.SessionID, Seconds: scripted.Seconds}
	if answer.Reason == demonstration.SessionEnded {
		if m.demoOn && m.demoSession == answer.SessionID {
			m.demoOn, m.demoSession = false, ""
		}
		m.showBriefly(now, endedStatus(answer))
		return
	}
	if !answer.Allowed {
		line1, line2 := refusalWords(answer)
		m.showBriefly(now, m.withClassLink(now, plugins.Status{State: plugins.Refused, Reason: answer.Reason, Line1: line1, Line2: line2}))
		return
	}
	if m.demoOn && m.demoSession != "" && answer.SessionID != m.demoSession {
		m.play.End(m.demoSession)
	}
	m.demoOn, m.demoSession = true, answer.SessionID
	m.demoOffAt, m.allowed = m.opened(now, answer)
	m.briefUntil = time.Time{}
}

// endDemoAnswer ends what the script had open: a door's time or a device's session.
func (m *Machine) endDemoAnswer() {
	if m.demoSession != "" && m.play != nil {
		m.play.End(m.demoSession)
	}
	m.demoOn, m.demoSession = false, ""
}
