package core

import (
	"cmp"
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"log/slog"
	"slices"
	"strings"
	"time"
	"unicode/utf8"

	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/plugins"
)

// ErrNoKey is what Connect answers while the reader has no key.
var ErrNoKey = errors.New("the reader has no key")

// ErrNoServer is what Connect answers while the reader belongs to no server: none is fixed in its
// settings and it has learned none from a set-up code. It has nobody to ask.
var ErrNoServer = errors.New("the reader belongs to no server yet")

// ErrKeyRefused is what a Checker answers when the server does not know the reader's key.
var ErrKeyRefused = errors.New("the server refused the reader's key")

// The server's refusals of the caller, as distinct from its decisions about a credential. Each is an
// answer, so the server is in reach.
var (
	// ErrMayNotAsk is a key that works and does not hold the permission to make the access check now
	// (403 permissionMissing). The reader asks its state until the permission is back.
	ErrMayNotAsk = errors.New("the reader's key may not make the access check now")
	// ErrAddressBlocked is a call from an address an admin has blocked (403 addressBlocked).
	ErrAddressBlocked = errors.New("the server has blocked the address the reader calls from")
	// ErrAddressNotAllowed is a call from outside the building's own network (403 addressNotAllowed).
	// The key is kept, and the reader asks its state at its own pace until it is answered.
	ErrAddressNotAllowed = errors.New("the server takes the reader's calls only from the building's own network")
	// ErrAlreadySetUp is a set-up code for hardware the server says is set up already (422
	// alreadySetUp).
	ErrAlreadySetUp = errors.New("the server says this hardware is set up already")
	// ErrOverLimit is a caller over a limit (429 overLimit). The reader waits RetryAfter.
	ErrOverLimit = errors.New("the reader is over a limit of the server's")
	// ErrOwnFault is a request the server cannot take (400 malformed, 413 requestTooLarge): the
	// reader's own program is at fault.
	ErrOwnFault = errors.New("the server could not take the reader's request")
	// ErrNotOffered is a call the server answered not found (404, or the code notFound): something
	// this server does not offer, such as the health report or setting up with a code. It is not
	// asked again for NotOfferedFor. A 404 to the access check or the state read stays a fault.
	ErrNotOffered = errors.New("the server does not offer this call")
	// ErrInDemonstration is an access check refused as an error with the code demonstration.RefusalCode.
	// The server answers such a check with a 200 whose reason is that code, which the reader takes the
	// same way: it asks its state at once, and enters the demonstration it finds.
	ErrInDemonstration = errors.New("the server says the reader is in a demonstration")
)

// LeaveDemonstrationAfter is how long a reader in a demonstration goes on playing it while the server
// does not answer, from the first heartbeat that got no answer. Then it leaves the demonstration and
// shows the server as out of reach, so a reader never stays in one because the server went away.
const LeaveDemonstrationAfter = 30 * time.Second

// longestEnd is how far ahead a demonstration's end time may be, an hour past the server's longest of
// a day, before the reader takes it that the Pi's clock and the server's disagree.
const longestEnd = 25 * time.Hour

// NotOfferedFor is how long a call the server does not offer is left before it is tried once more, so
// that a server that gains it later is noticed with no restart.
const NotOfferedFor = time.Hour

// Waiter is an error that says how long to wait before asking again.
type Waiter interface{ RetryAfter() time.Duration }

// retryAfter is how long an error says to wait, and a minute where it does not say, kept between a
// second and an hour.
func retryAfter(err error) time.Duration {
	var waiter Waiter
	wait := time.Minute
	if errors.As(err, &waiter) && waiter.RetryAfter() > 0 {
		wait = waiter.RetryAfter()
	}
	return min(max(wait, time.Second), time.Hour)
}

// callerRefused says whether an error is one of the server's refusals of the caller.
func callerRefused(err error) bool {
	return errors.Is(err, ErrMayNotAsk) || errors.Is(err, ErrAddressBlocked) || errors.Is(err, ErrAddressNotAllowed) || errors.Is(err, ErrOverLimit) || errors.Is(err, ErrOwnFault)
}

// LongestCredential is the most characters a credential may have. A longer scan, or an empty one, is
// no credential, and is never sent.
const LongestCredential = 512

// BadgePrefix is how a member's phone badge begins (docs/design.md 10.3), and BadgeLife how long the
// same badge, scanned again, is ignored. A badge's code is good for 15 seconds from when the phone made
// it, and the server refuses one sent twice, so the reader never sends the same badge twice within
// its life, whatever the first was answered. BadgeLife is the server's rule with a margin, not a
// choice for a reader, so it is not a setting.
const (
	BadgePrefix = "mb.v1."
	BadgeLife   = 20 * time.Second
)

// fewestSeconds is the shortest time between two heartbeats, however often the server asks to hear
// from the reader.
const fewestSeconds = 10 * time.Second

// ErrClockNotSet is what a Checker answers when the server's certificate is not valid yet by the Pi's
// clock. A Pi has no clock battery, so until its clock is set from the network every certificate looks
// so. It is neither a refused key nor a broken server, and it mends by itself.
var ErrClockNotSet = errors.New("the Pi's clock is not set yet")

// ErrNotTrusted is a call whose server's certificate the reader does not trust, by the Pi's own trust
// store. Nothing is sent to it.
var ErrNotTrusted = errors.New("the server's certificate is not one the reader trusts")

// NoNetwork is what Address answers when the Pi has no address on any network.
const NoNetwork = "No network"

// Options are what a Machine is made from. Connect reads the key and makes the Checker, and is tried
// again while the reader is not set up. Address is what a reader that is not set up shows, so that a
// person can find it on the network.
type Options struct {
	Latch   plugins.Latch
	Show    func(plugins.Status)
	Connect func() (Checker, error)
	Address func() string
	Log     *slog.Logger

	// Heartbeat is how often the server is asked for the state of what the reader guards.
	Heartbeat time.Duration
	// Misses is how many heartbeats in a row must fail before the reader says the server is out of
	// reach. A scan that cannot reach the server says so at once.
	Misses int
	// RefusedFor is how long a refusal is shown.
	RefusedFor time.Duration
	// RepeatGuard is how long the same credential, scanned again, is ignored. A badge is ignored for
	// BadgeLife instead.
	RepeatGuard time.Duration
	// KeyCheck is how often a reader that is not set up looks for its key.
	KeyCheck time.Duration
	// CallTimeout is how long one call to the server may take.
	CallTimeout time.Duration
	// OpenFor is how long the latch stays on when an allowed answer gives no time.
	OpenFor time.Duration

	// Server is the address of the server the reader belongs to: the one fixed in its settings, or the
	// one it learned from the first set-up code it took, and empty while it belongs to none. A reader
	// that belongs to none takes the server a scanned set-up code names.
	Server func() string
	// TakeCode hands a set-up code the server showed, scanned at a reader that is not set up, to the
	// server, and is nil where the reader cannot take one. It needs no screen.
	TakeCode CodeTaker
	// Enrol sets up a reader with no key by a one-time code of its own, the second way, and is nil
	// where the reader has no such way. CanShowCode says whether an output can show the code now: a
	// reader with no screen does not offer it. SaveKey saves the key either way brought, where the
	// reader reads it again, with learned, the server a set-up code named at a reader that belonged to
	// none, which is then its server; learned is empty otherwise. SetUpLink is the settings' address
	// for a steward to set a reader up at, used only where the server gives no link of its own.
	Enrol       Enroler
	CanShowCode func() bool
	SaveKey     func(key, learned string) error
	SetUpLink   string
	// KeyRefused is told that the server refused the key Connect last gave, so that it is not given
	// again.
	KeyRefused func()

	// LeaveDemonstrationAfter is LeaveDemonstrationAfter, shortened by a test. Zero is the constant.
	LeaveDemonstrationAfter time.Duration
}

// Machine holds the loop's state. It is driven from one goroutine: Handle for each event and Tick
// whenever the time given by Next arrives. Every call takes the time, so a test drives it with a
// clock of its own.
type Machine struct {
	o       Options
	checker Checker

	lasting plugins.Status // the state when nothing is happening: notSetUp, ready, unreachable or outOfService
	shown   plugins.Status
	started bool

	latchOn    bool
	latchOffAt time.Time
	sessionID  string
	allowed    plugins.Status

	briefUntil time.Time
	brief      plugins.Status

	lastCredential string
	lastScanAt     time.Time
	// lastBadge is the last badge scanned, kept only for BadgeLife from lastBadgeAt, and never logged
	// or shown.
	lastBadge   string
	lastBadgeAt time.Time

	nextHeartbeat time.Time
	nextKeyCheck  time.Time
	misses        int

	// inService, why, waiting and place are what the last heartbeat said: whether what the reader
	// guards is in service, the server's words for why not, the waiting screen it sent, and the name of
	// its place.
	inService bool
	why       string
	waiting   plugins.Screen
	place     string
	// mayCheck is whether the key may make the access check now, and every how often the server
	// expects to hear from the reader. waitUntil is when a reader over a limit may ask again.
	mayCheck  bool
	every     time.Duration
	waitUntil time.Time

	// faults holds each fault that has begun and not cleared, by its code and part.
	faults map[[2]string]Fault
	// lastReport is the last failure to report the reader's health, logged once. reportAfter and
	// enrolAfter are when the health report and setting up with a code, which the server said it does
	// not offer, are tried again.
	lastReport  string
	reportAfter time.Time
	enrolAfter  time.Time
	// restart is set when an update is ready, and the loop stops once nothing is open.
	restart bool

	// keyWhy is why the reader is not set up: "", or refused where its last key was.
	keyWhy string
	// The one-time code being shown, the secret only the reader holds for it, its link, and when it
	// runs out. The secret is never logged or shown.
	code, secret, link string
	codeEnds           time.Time
	lastEnrol          string

	// demo is the name of the demonstration the reader is playing, and empty while it plays none. play
	// is its script, and nil for a name the reader does not have. demoEnds is when it leaves by its own
	// clock, and zero to keep to the server's reads alone. demoMissSince is when a heartbeat in it
	// first got no answer.
	demo          string
	play          *demonstration.Play
	demoEnds      time.Time
	demoMissSince time.Time
	// demoOn is set while the script has an answer open that would have held the latch on: a door's
	// time or a device's session, which plays on the screen alone. demoOffAt is when it ends, and
	// demoSession the script's session.
	demoOn      bool
	demoOffAt   time.Time
	demoSession string

	// startedAt is when the program started, the moment a session it no longer holds is ended at.
	startedAt time.Time
	// unsent are the ends of sessions the server has not been told yet, oldest first, at most
	// UnsentEnds. heard is set when the server has answered since they were last tried. told are the
	// ids of the last sessions this program ended or heard ended, so none is ended twice.
	unsent []sessionEnd
	heard  bool
	told   []string
}

// sessionEnd is one end of a session to tell the server: the session's id, the reason and the moment.
// It holds nothing scanned.
type sessionEnd struct {
	id, reason string
	at         time.Time
}

// UnsentEnds is the most ends of sessions the reader keeps to send later. A restart forgets them: the
// server's own limit on a session, and the session a restarted reader finds in its state, cover that.
const UnsentEnds = 20

// toldKept is how many ids of ended sessions the reader remembers.
const toldKept = 32

// NewMachine makes a Machine. Nothing happens until Start.
func NewMachine(o Options) *Machine {
	return &Machine{o: o, inService: true, mayCheck: true, faults: map[[2]string]Fault{}}
}

// Start puts the latch off, looks for the key and, with one, asks the server for its state, and only
// then shows the first status. The first picture is what the reader is doing, and never a guess: a
// panel that keeps its last picture with no power is drawn once, in full, when the answer is in.
func (m *Machine) Start(now time.Time) {
	m.startedAt = now
	m.latchOff()
	m.lasting = m.notSetUp("")
	m.connect(now)
	m.started = true
	m.sendHeard(now)
	m.publish(now)
}

// Stop puts the latch off and tells the outputs the reader has stopped, or that it is stopping for an
// update. A session open is ended at the server as stopped, the latch off first, with one try of
// CallTimeout at most.
func (m *Machine) Stop(now time.Time) {
	sessionID := m.sessionID
	m.latchOff()
	if sessionID != "" && m.checker != nil {
		m.remember(sessionID)
		if err := m.sendEnd(sessionEnd{id: sessionID, reason: EndStopped, at: now}); err != nil {
			m.o.Log.Error("the server was not told the session ended as the reader stopped", "session", sessionID, "error", err)
		}
	}
	if m.restart {
		m.o.Show(plugins.Status{State: plugins.Unreachable, Reason: "updating", Line1: "Updating", Line2: "Back in a minute"})
		return
	}
	m.o.Show(plugins.Status{State: plugins.Unreachable, Reason: "stopped", Line1: "Out of order", Line2: "The reader has stopped"})
}

// UpdateReady records that an update is ready, so the reader stops once nothing is open.
func (m *Machine) UpdateReady() {
	m.restart = true
	m.o.Log.Info("an update is ready, and the reader stops for it once nothing is open")
}

// StopForUpdate says the reader should stop now for an update: one is ready, the latch is off, no
// session is open, and no answer is on show.
func (m *Machine) StopForUpdate() bool {
	return m.restart && !m.latchOn && m.sessionID == "" && m.briefUntil.IsZero() && m.demo == ""
}

// Next is when Tick is next wanted.
func (m *Machine) Next() time.Time {
	next := m.nextHeartbeat
	if m.checker == nil {
		next = m.nextKeyCheck
	}
	if m.latchOn && m.latchOffAt.Before(next) {
		next = m.latchOffAt
	}
	if !m.briefUntil.IsZero() && m.briefUntil.Before(next) {
		next = m.briefUntil
	}
	if m.demoOn && m.demoOffAt.Before(next) {
		next = m.demoOffAt
	}
	if m.demo != "" && !m.demoEnds.IsZero() && m.demoEnds.Before(next) {
		next = m.demoEnds
	}
	return next
}

// Tick does what has come due: the latch going off, a look for the key, a heartbeat.
func (m *Machine) Tick(now time.Time) {
	m.forgetBadge(now)
	if m.latchOn && !now.Before(m.latchOffAt) {
		m.endSession(now, "timeRanOut", EndTimeUp)
	}
	if m.demoOn && !now.Before(m.demoOffAt) {
		m.endDemoAnswer()
	}
	if m.demo != "" && !m.demoEnds.IsZero() && !now.Before(m.demoEnds) {
		m.leaveDemonstration("its end time has passed by the reader's clock")
		m.nextHeartbeat = now
	}
	if m.checker == nil && !now.Before(m.nextKeyCheck) {
		m.connect(now)
	}
	if m.checker != nil && !now.Before(m.nextHeartbeat) {
		m.heartbeat(now)
	}
	m.sendHeard(now)
	m.publish(now)
}

// SetFault records that a fault has begun or cleared. The server is told at once, and again with
// every heartbeat. While an input is down a reader that is otherwise ready shows the fault, and goes on
// answering every scan its other inputs read.
func (m *Machine) SetFault(now time.Time, change FaultChange) {
	key := [2]string{change.Fault.Code, change.Fault.Part}
	was, had := m.faults[key]
	switch {
	case change.Down && (!had || was != change.Fault):
		m.faults[key] = change.Fault
		m.o.Log.Error("a fault", "code", change.Fault.Code, "part", change.Fault.Part, "text", change.Fault.Text)
	case !change.Down && had:
		delete(m.faults, key)
		m.o.Log.Info("a fault has cleared", "code", change.Fault.Code, "part", change.Fault.Part)
	default:
		return
	}
	if m.checker != nil && m.started {
		m.nextHeartbeat = now
	}
	m.publish(now)
}

// Faults is every fault the reader has now, in order.
func (m *Machine) Faults() []Fault {
	faults := make([]Fault, 0, len(m.faults))
	for _, fault := range m.faults {
		faults = append(faults, fault)
	}
	slices.SortFunc(faults, func(a, b Fault) int { return cmp.Or(cmp.Compare(a.Code, b.Code), cmp.Compare(a.Part, b.Part)) })
	return faults
}

func (m *Machine) inputDown() bool {
	for key := range m.faults {
		if key[0] == FaultInput {
			return true
		}
	}
	return false
}

// Handle acts on one event from an input.
func (m *Machine) Handle(now time.Time, event plugins.Event) {
	if event.Done {
		if m.latchOn && m.sessionID != "" {
			m.endSession(now, "done", EndDone)
		}
		if m.demoOn && m.demoSession != "" {
			m.endDemoAnswer()
		}
		m.publish(now)
		return
	}
	if event.Credential == "" {
		m.o.Log.Info("scan ignored", "why", "empty")
		return
	}
	if utf8.RuneCountInString(event.Credential) > LongestCredential {
		m.o.Log.Info("scan refused by the reader", "why", "tooLong")
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: "tooLong", Line1: "Code too long", Line2: "This is not a code the reader can send"})
		m.publish(now)
		return
	}
	if m.repeated(now, event.Credential) {
		m.o.Log.Info("scan ignored", "why", "repeated")
		return
	}
	if m.setUpScan(now, event.Credential) {
		m.publish(now)
		return
	}
	m.scan(now, event.Credential)
	m.sendHeard(now)
	m.publish(now)
}

// repeated says whether a scan is the same text as one scanned just before, and is to be ignored: a
// badge within BadgeLife of the same badge, whatever came between, and any other credential within
// RepeatGuard of the last scan. A scan that is not ignored is remembered.
func (m *Machine) repeated(now time.Time, credential string) bool {
	m.forgetBadge(now)
	if strings.HasPrefix(credential, BadgePrefix) {
		if credential == m.lastBadge {
			return true
		}
		m.lastBadge, m.lastBadgeAt = credential, now
	} else if credential == m.lastCredential && now.Sub(m.lastScanAt) < m.o.RepeatGuard {
		return true
	}
	m.lastCredential, m.lastScanAt = credential, now
	return false
}

// forgetBadge forgets the last badge once BadgeLife has passed since it was scanned.
func (m *Machine) forgetBadge(now time.Time) {
	if m.lastBadge != "" && now.Sub(m.lastBadgeAt) >= BadgeLife {
		m.lastBadge, m.lastBadgeAt = "", time.Time{}
	}
}

func (m *Machine) scan(now time.Time, credential string) {
	if m.demo != "" {
		m.demoScan(now, credential)
		return
	}
	if m.checker == nil {
		m.lookForKey(now)
	}
	if m.checker == nil {
		m.o.Log.Info("scan ignored", "why", "notSetUp")
		return
	}
	if now.Before(m.waitUntil) {
		m.o.Log.Info("scan refused by the reader", "why", "overLimit")
		m.showBriefly(now, overLimit)
		return
	}
	if !m.mayCheck || m.lasting.State == plugins.Fault {
		m.o.Log.Info("scan refused by the reader", "why", m.lasting.Reason)
		m.showBriefly(now, m.lasting)
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	answer, err := m.checker.Start(ctx, credential)
	cancel()
	// The server answers a check made in a demonstration with the reason demonstration.RefusalCode. It
	// is no refusal to show, whatever else the answer says: the reader asks its state at once and enters
	// the demonstration it finds. The same code as an error is taken the same way.
	if (err == nil && answer.Reason == demonstration.RefusalCode) || errors.Is(err, ErrInDemonstration) {
		m.o.Log.Info("the server says the reader is in a demonstration, so it asks its state at once")
		m.heartbeat(now)
		if m.demo != "" {
			m.demoScan(now, credential)
			return
		}
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: "notChecked", Line1: "Not checked", Line2: "Scan again"})
		return
	}
	if err != nil {
		m.failed(now, err)
		switch {
		case errors.Is(err, ErrOverLimit):
			m.showBriefly(now, overLimit)
		case callerRefused(err) || keyFault(err):
			m.showBriefly(now, m.lasting)
		default:
			m.misses = m.o.Misses
			m.showBriefly(now, m.lasting)
		}
		return
	}
	m.reached()
	if answer.Reason == demonstration.SessionEnded {
		m.sessionEnded(now, answer)
		return
	}
	if !answer.Allowed {
		line1, line2 := refusalWords(answer)
		m.showBriefly(now, m.withClassLink(now, plugins.Status{State: plugins.Refused, Reason: answer.Reason, Line1: line1, Line2: line2, Screen: layoutNamed(answer.Layout)}))
		return
	}
	if m.latchOn && m.sessionID != "" && m.sessionID == answer.SessionID {
		m.sameSession(now, answer)
		return
	}
	if m.latchOn && m.sessionID != "" {
		m.tellServerEnded(now, m.sessionID, EndStopped)
	}
	if err := m.switchOn(); err != nil {
		m.o.Log.Error("the latch did not switch on", "error", err)
		m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch", Text: "The latch did not switch on"}, Down: true})
		m.latchOff()
		if answer.SessionID != "" {
			m.tellServerEnded(now, answer.SessionID, EndStopped)
		}
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: "latchFault", Line1: "Out of order", Line2: "The latch did not switch: tell a volunteer"})
		return
	}
	m.SetFault(now, FaultChange{Fault: Fault{Code: FaultLatch, Part: "latch"}})
	m.latchOn, m.sessionID = true, answer.SessionID
	m.latchOffAt, m.allowed = m.opened(now, answer)
	m.briefUntil = time.Time{}
}

// sameSession acts on an allowed answer that names the session already open, as a device that is on
// only answers its member's scan: the session goes on for its seconds from now, or the reader's own
// time where it gives none.
func (m *Machine) sameSession(now time.Time, answer Answer) {
	m.latchOffAt, m.allowed = m.opened(now, answer)
	m.briefUntil = time.Time{}
}

// sessionEnded acts on a scan off: an answer, never allowed, with the reason
// demonstration.SessionEnded, that says the server has ended the session it names. Where that is the
// session the reader holds, the latch goes off and the session is forgotten. Otherwise the latch is
// left as it is. Either way its two lines are shown, and nothing is sent: the server ended it.
func (m *Machine) sessionEnded(now time.Time, answer Answer) {
	m.remember(answer.SessionID)
	if m.sessionID != "" && m.sessionID == answer.SessionID {
		m.latchOff()
		m.nextHeartbeat = now
		m.o.Log.Info("the latch is off", "why", "scannedOff")
	} else {
		m.o.Log.Info("the server ended a session the reader does not hold, so nothing is switched", "session", answer.SessionID)
	}
	m.showBriefly(now, endedStatus(answer))
}

// endedStatus is what a scan off shows: its two lines, as a session ended, which is neither a yes nor
// a refusal.
func endedStatus(answer Answer) plugins.Status {
	return plugins.Status{State: plugins.SessionEnded, Reason: answer.Reason, Line1: answer.Line1, Line2: answer.Line2}
}

// opened is when an allowed answer ends and what is shown until then.
func (m *Machine) opened(now time.Time, answer Answer) (time.Time, plugins.Status) {
	open := time.Duration(answer.Seconds) * time.Second
	if open <= 0 {
		open = m.o.OpenFor
	}
	ends := now.Add(open)
	line1 := answer.Line1
	if line1 == "" && answer.Line2 == "" {
		line1 = "Allowed"
	}
	allowed := plugins.Status{State: plugins.Allowed, Reason: answer.Reason, Line1: line1, Line2: answer.Line2, Screen: layoutNamed(answer.Layout)}
	if answer.SessionID != "" {
		allowed.Session, allowed.Until = true, ends.Round(0)
	}
	return ends, allowed
}

// switchOn switches the latch on. It never does while the reader is in a demonstration, whatever
// asks it to, so a demonstration can only keep a door shut.
func (m *Machine) switchOn() error {
	if m.demo != "" {
		return errors.New("the reader is in a demonstration, and never switches the latch on in one")
	}
	return m.o.Latch.Set(true)
}

// layoutNamed is a screen that names a layout and has no values, or none for no name.
func layoutNamed(layout string) plugins.Screen {
	if layout == "" {
		return plugins.Screen{}
	}
	return plugins.NewScreen(layout, nil)
}

// connect looks for the key and, with one, asks the server for the state of what the reader guards.
// The reader leaves notSetUp only when the server accepts the key, so a refused key is not tried as
// if it were good. With no key, a reader that can show a code asks the server to set it up with one.
func (m *Machine) connect(now time.Time) {
	if !m.lookForKey(now) {
		m.enrol(now)
	}
}

// lookForKey makes the Checker from the key, if there is one, and asks the server for its state.
func (m *Machine) lookForKey(now time.Time) bool {
	m.nextKeyCheck = now.Add(m.o.KeyCheck)
	checker, err := m.o.Connect()
	if err != nil {
		if !errors.Is(err, ErrNoKey) && !errors.Is(err, ErrNoServer) {
			m.o.Log.Error("the reader could not be set up", "error", err)
		}
		if m.code == "" {
			m.lasting = m.notSetUp(m.keyWords())
		}
		return false
	}
	m.checker = checker
	m.misses = 0
	m.heartbeat(now)
	return true
}

// keyWords are the words for why the reader is not set up, where its last key was refused.
func (m *Machine) keyWords() string {
	switch m.keyWhy {
	case "refused":
		return keyRefusedWords
	}
	return ""
}

// setUpWords say how to set up a reader that is not, the main way: by the code the server shows.
// keyRefusedWords say it where the reader's key was refused.
const (
	setUpWords      = "Add it on the server, then scan the code the server shows"
	keyRefusedWords = "Key refused: set it up on the server and scan the new code"
)

// enrol shows a one-time code and asks the server, at each look for the key, whether a steward has
// approved it. A code that has run out, or that the server no longer holds, is replaced by a new one.
// The key the code brings is saved and is then the reader's key. Where no output can show a code, or
// there is no network, or the reader belongs to no server to ask, the reader keeps to the key in a
// file and the server's code.
func (m *Machine) enrol(now time.Time) {
	if server := m.server(); server == "" || server == ServerUnreadable {
		m.code = ""
		m.lasting = m.notSetUp(m.keyWords())
		return
	}
	if m.o.Enrol == nil || m.o.CanShowCode == nil || !m.o.CanShowCode() || m.o.Address == nil {
		m.code = ""
		m.lasting = m.notSetUp(m.keyWords())
		return
	}
	if address := m.o.Address(); address == "" || address == NoNetwork || now.Before(m.enrolAfter) {
		m.code = ""
		m.lasting = m.notSetUp(m.keyWords())
		return
	}
	if m.code != "" && now.Before(m.codeEnds) {
		key, err := m.call(func(ctx context.Context) (string, error) { return m.o.Enrol.Claim(ctx, m.code, m.secret) })
		switch {
		case err == nil:
			m.saveKey(now, key)
			return
		case errors.Is(err, ErrWaiting):
			m.lasting = m.withCode()
			return
		case !errors.Is(err, ErrCodeGone):
			m.enrolFailed(now, "the server could not be asked whether the code is approved", err)
			if m.lasting.State != plugins.NotSetUp {
				return
			}
			m.lasting = m.withCode()
			return
		}
		m.o.Log.Info("the one-time code is no longer held by the server, so there is a new one")
	}
	code, secret := newCode()
	proof := sha256.Sum256([]byte(secret))
	var life time.Duration
	link, err := m.call(func(ctx context.Context) (string, error) {
		link, gotLife, err := m.o.Enrol.Begin(ctx, code, hex.EncodeToString(proof[:]))
		life = gotLife
		return link, err
	})
	if errors.Is(err, ErrNotOffered) {
		m.code = ""
		m.enrolAfter = now.Add(NotOfferedFor)
		m.o.Log.Info("the server does not set readers up with a code, so the reader keeps to a key loaded by hand and asks again in an hour", "error", err)
		m.lasting = m.notSetUp(m.keyWords())
		return
	}
	if err != nil {
		m.code = ""
		m.enrolFailed(now, "the server could not be given a one-time code", err)
		return
	}
	if link == "" && m.o.SetUpLink != "" {
		link = m.o.SetUpLink + "/" + code
	}
	if life <= 0 {
		life = 10 * time.Minute
	}
	m.code, m.secret, m.link, m.codeEnds = code, secret, link, now.Add(life)
	m.lastEnrol = ""
	m.o.Log.Info("the reader shows a one-time code for a steward to set it up with", "goodFor", life)
	m.lasting = m.withCode()
}

func (m *Machine) call(do func(context.Context) (string, error)) (string, error) {
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	defer cancel()
	return do(ctx)
}

// enrolFailed logs a failed call for a code once, and shows the clock not set where that is why.
func (m *Machine) enrolFailed(now time.Time, what string, err error) {
	if errors.Is(err, ErrClockNotSet) {
		m.failed(now, err)
		return
	}
	if err.Error() != m.lastEnrol {
		m.o.Log.Error(what, "error", err)
		m.lastEnrol = err.Error()
	}
	m.lasting = m.notSetUp(m.keyWords())
}

// saveKey saves the key a code brought, never logging it, and starts the reader with it.
func (m *Machine) saveKey(now time.Time, key string) {
	m.code, m.secret, m.link = "", "", ""
	if m.o.SaveKey == nil {
		return
	}
	if err := m.o.SaveKey(key, ""); err != nil {
		m.o.Log.Error("the key a steward approved could not be saved", "error", err)
		return
	}
	m.o.Log.Info("a steward approved the one-time code, and the reader's key is saved")
	m.keyWhy = ""
	m.lookForKey(now)
}

// withCode is the not set up status that shows the one-time code, its link and the Pi's address: the
// second way, under the first.
func (m *Machine) withCode() plugins.Status {
	status := m.notSetUp(m.keyWords())
	status.Code, status.Link = m.code[:4]+"-"+m.code[4:], m.link
	return status
}

// codeLetters are the letters of a one-time code: digits and capitals with none that is read as
// another, so I, L, O and U are left out.
const codeLetters = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"

// newCode makes a one-time code of 8 letters, 40 random bits, shown as two groups of four, and a
// secret of 256 random bits that only the reader and the server ever hold.
func newCode() (string, string) {
	letters := make([]byte, 8)
	for i := range letters {
		letters[i] = codeLetters[randomByte()%32]
	}
	secret := make([]byte, 32)
	_, _ = rand.Read(secret)
	return string(letters), hex.EncodeToString(secret)
}

func randomByte() byte {
	one := make([]byte, 1)
	_, _ = rand.Read(one)
	return one[0]
}

// heartbeat asks the server for the state of what the reader guards and the waiting screen. One that
// fails is tried again after KeyCheck, so a reader whose server or clock comes back recovers soon.
func (m *Machine) heartbeat(now time.Time) {
	m.nextHeartbeat = now.Add(m.pace())
	if now.Before(m.waitUntil) {
		m.nextHeartbeat = m.waitUntil
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	guarded, err := m.checker.State(ctx)
	cancel()
	if err != nil {
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.pace()))
		if m.demo != "" && m.stillPlaying(now, err) {
			return
		}
		if callerRefused(err) {
			m.failed(now, err)
			return
		}
		m.misses++
		if keyFault(err) || errors.Is(err, ErrClockNotSet) || m.misses >= m.o.Misses || m.lasting.State == plugins.NotSetUp {
			m.failed(now, err)
		}
		return
	}
	m.inService, m.why, m.waiting, m.place = guarded.InService, guarded.Why, guarded.Screen, guarded.Place
	m.mayCheck, m.every = guarded.MayCheck, guarded.Every
	m.reached()
	if !m.inService && m.latchOn && m.sessionID != "" {
		m.endSession(now, "outOfService", EndStopped)
	}
	if guarded.Session != "" && m.sessionID == "" && !m.wasTold(guarded.Session) {
		m.o.Log.Info("the server names a session the reader does not hold, as after a restart, so the reader ends it", "session", guarded.Session)
		m.endAtServer(now, sessionEnd{id: guarded.Session, reason: EndStopped, at: m.startedAt})
	}
	m.demonstrate(now, guarded.Demonstration, guarded.DemonstrationEnds)
	m.nextHeartbeat = now.Add(m.pace())
	if !m.mayCheck {
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.pace()))
	}
	m.report(now)
}

// pace is the time between heartbeats: the settings', or where the server expects to hear from the
// reader more often, half its time, so that it hears twice, and never less than fewestSeconds. While a
// demonstration plays it is at most demonstrationPace, so a change made on the server shows soon.
func (m *Machine) pace() time.Duration {
	pace := m.o.Heartbeat
	if m.every > 0 {
		pace = min(pace, max(m.every/2, fewestSeconds))
	}
	if m.demo != "" {
		pace = min(pace, demonstrationPace)
	}
	return pace
}

// demonstrationPace is the longest time between heartbeats while a demonstration plays: the floor,
// fewestSeconds, so a reader in a demonstration asks six times a minute and no more.
const demonstrationPace = fewestSeconds

// classNeeded is the reason a person is refused for not holding a device's certification.
const classNeeded = "certificationMissing"

// withClassLink adds to a refusal for a missing certification at a device the link to sign up for its
// class, where the device's waiting screen has one, and its note. The access check's answer carries
// no link, so the reader reuses the waiting screen's.
func (m *Machine) withClassLink(now time.Time, status plugins.Status) plugins.Status {
	if status.Reason != classNeeded {
		return status
	}
	waiting := m.waiting
	if m.demo != "" {
		waiting = m.demoWaiting(now).Screen
	}
	link := waiting.Text("link")
	if waiting.Layout != "device" || !(strings.HasPrefix(link, "https://") || strings.HasPrefix(link, "http://")) {
		return status
	}
	status.Link, status.LinkNote = link, waiting.Text("linkNote")
	return status
}

// overLimit is what a scan shows while the reader waits out a limit of the server's.
var overLimit = plugins.Status{State: plugins.Refused, Reason: "overLimit", Line1: "Too busy", Line2: "Try again in a minute"}

// report tells the server the reader's health. A failure is logged once and changes nothing else: the
// heartbeat says whether the server is in reach.
func (m *Machine) report(now time.Time) {
	if now.Before(m.reportAfter) {
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	defer cancel()
	err := m.checker.Report(ctx, m.Faults())
	if err == nil {
		m.lastReport = ""
		return
	}
	if errors.Is(err, ErrNotOffered) {
		m.reportAfter = now.Add(NotOfferedFor)
		m.o.Log.Info("the server does not take health reports, and is asked again in an hour", "error", err)
		return
	}
	if err.Error() != m.lastReport {
		m.o.Log.Error("the server was not told the reader's health", "error", err)
		m.lastReport = err.Error()
	}
}

// failed records that a call did not get an answer. A refused key puts the reader back to notSetUp.
func (m *Machine) failed(now time.Time, err error) {
	if callerRefused(err) {
		m.heard = true
	}
	switch {
	case errors.Is(err, ErrMayNotAsk):
		m.o.Log.Error("the server says the reader may not ask now, and it asks its state until it may", "error", err)
		m.misses, m.mayCheck = 0, false
		m.lasting = mayNotAsk
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.pace()))
		return
	case errors.Is(err, ErrAddressBlocked):
		m.o.Log.Error("the server has blocked the reader's address", "error", err)
		m.misses = 0
		m.lasting = plugins.Status{State: plugins.Fault, Reason: "addressBlocked", Line1: "Out of order", Line2: "The server has blocked this reader: tell a volunteer"}
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.pace()))
		return
	case errors.Is(err, ErrAddressNotAllowed):
		m.o.Log.Error("the server takes calls only from the building's own network, and the reader asks again at its own pace", "error", err)
		m.misses = 0
		m.lasting = notOnNetwork
		m.nextHeartbeat = now.Add(m.pace())
		return
	case errors.Is(err, ErrOverLimit):
		m.misses = 0
		m.waitUntil = now.Add(retryAfter(err))
		m.nextHeartbeat = m.waitUntil
		m.o.Log.Error("the reader is over a limit of the server's, and waits before asking again", "error", err, "waitFor", retryAfter(err))
		return
	case errors.Is(err, ErrOwnFault):
		m.o.Log.Error("the server could not take the reader's request: the reader's program is at fault", "error", err)
		m.misses = 0
		m.lasting = plugins.Status{State: plugins.Fault, Reason: "requestRefused", Line1: "Out of order", Line2: "The reader needs a look: tell a volunteer"}
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.pace()))
		return
	}
	if keyFault(err) {
		m.o.Log.Error("the reader's key does not work", "error", err)
		m.leaveDemonstration("the server refused the reader's key")
		m.checker = nil
		m.nextKeyCheck = now.Add(m.o.KeyCheck)
		m.keyWhy = "refused"
		if m.o.KeyRefused != nil {
			m.o.KeyRefused()
		}
		m.lasting = m.notSetUp(m.keyWords())
		return
	}
	if errors.Is(err, ErrClockNotSet) {
		m.o.Log.Error("the server could not be checked yet", "error", err)
		m.lasting = plugins.Status{State: plugins.Unreachable, Reason: "clockNotSet", Line1: "Starting", Line2: "Waiting for the clock to be set"}
		return
	}
	m.o.Log.Error("the server did not answer", "error", err)
	line2 := "Cannot reach the server"
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		line2 = "No network: check the cable or Wi-Fi"
	}
	m.lasting = plugins.Status{State: plugins.Unreachable, Reason: "unreachable", Line1: "Out of order", Line2: line2}
}

func keyFault(err error) bool {
	return errors.Is(err, ErrKeyRefused)
}

// notOnNetwork is what a reader shows while the server refuses its calls as from outside the building's
// own network.
var notOnNetwork = plugins.Status{State: plugins.Fault, Reason: "addressNotAllowed", Line1: "Out of order", Line2: "Not on the building's network: check its network"}

// mayNotAsk is what a reader shows while its key may not make the access check.
var mayNotAsk = plugins.Status{State: plugins.Fault, Reason: "permissionMissing", Line1: "Out of order", Line2: "This reader may not check codes just now"}

// reached records an answer from the server. What is shown then is what the last heartbeat said.
func (m *Machine) reached() {
	m.misses, m.heard = 0, true
	if !m.mayCheck {
		m.lasting = mayNotAsk
		return
	}
	if !m.inService {
		why := m.why
		if why == "" {
			why = "It is being looked at"
		}
		m.lasting = plugins.Status{State: plugins.OutOfService, Reason: "outOfService", Line1: "Out of service", Line2: why}
		return
	}
	m.lasting = plugins.Status{State: plugins.Ready, Screen: m.waiting, Place: m.place}
}

// notSetUp is the status of a reader with no key that works. It says how to set it up by the code the
// server shows, or why given, and at its foot the address its key can be loaded at by hand. With no
// network it says so.
func (m *Machine) notSetUp(why string) plugins.Status {
	status := plugins.Status{State: plugins.NotSetUp, Reason: "notSetUp", Line1: "Not set up", Line2: why}
	if status.Line2 == "" {
		status.Line2 = setUpWords
	}
	if m.o.Address == nil {
		return status
	}
	switch address := m.o.Address(); address {
	case "", NoNetwork:
		status.Line2 = "No network: check the cable or Wi-Fi"
	default:
		status.Address = "Or load its key at " + address
	}
	return status
}

func (m *Machine) showBriefly(now time.Time, status plugins.Status) {
	m.brief, m.briefUntil = status, now.Add(m.o.RefusedFor)
}

// endSession switches the latch off, tells the server the session ended for the reason given, and
// asks it for the waiting screen at once, so that a device's screen says it is free again without
// waiting for the next heartbeat. why is the log's word for it.
func (m *Machine) endSession(now time.Time, why, reason string) {
	sessionID := m.sessionID
	m.latchOff()
	if sessionID != "" {
		m.nextHeartbeat = now
	}
	m.o.Log.Info("the latch is off", "why", why)
	if sessionID != "" {
		m.tellServerEnded(now, sessionID, reason)
	}
}

// tellServerEnded tells the server a session ended now, for a reason.
func (m *Machine) tellServerEnded(now time.Time, sessionID, reason string) {
	m.endAtServer(now, sessionEnd{id: sessionID, reason: reason, at: now})
}

// endAtServer puts an end on the list of ends to send, after those not sent yet, and sends the list.
// The oldest is dropped where the list would hold more than UnsentEnds.
func (m *Machine) endAtServer(now time.Time, end sessionEnd) {
	m.remember(end.id)
	m.unsent = append(m.unsent, end)
	if len(m.unsent) > UnsentEnds {
		m.o.Log.Error("an end of a session the server was not told is dropped, as the oldest of more than the reader keeps", "session", m.unsent[0].id, "kept", UnsentEnds)
		m.unsent = slices.Delete(m.unsent, 0, 1)
	}
	m.sendEnds(now)
}

// sendHeard sends the ends not sent yet where the server has answered since they were last tried.
func (m *Machine) sendHeard(now time.Time) {
	if m.heard {
		m.heard = false
		if len(m.unsent) > 0 {
			m.sendEnds(now)
		}
	}
}

// sendEnds sends the ends not sent yet, in order, one call at a time. An end the server takes, or will
// never take, leaves the list: the second is logged once with its status, its code and its request
// id. A limit of the server's is waited out before the next try. Any other failure, and no answer,
// keep it and those after it, which are sent again after the server's next answer.
func (m *Machine) sendEnds(now time.Time) {
	for len(m.unsent) > 0 && m.checker != nil && !now.Before(m.waitUntil) {
		end := m.unsent[0]
		err := m.sendEnd(end)
		switch {
		case err == nil:
			m.o.Log.Info("the server was told a session ended", "session", end.id, "reason", end.reason)
		case errors.Is(err, ErrEndNotTaken):
			m.o.Log.Error("the server will not take the end of a session, so it is dropped and not sent again", "session", end.id, "reason", end.reason, "error", err)
		case errors.Is(err, ErrOverLimit):
			m.waitUntil = now.Add(retryAfter(err))
			m.o.Log.Error("the reader is over a limit of the server's, and sends the end of a session once it has waited", "session", end.id, "error", err, "waitFor", retryAfter(err))
			return
		default:
			m.o.Log.Error("the server was not told a session ended, so the end is kept to send later", "session", end.id, "reason", end.reason, "error", err)
			return
		}
		m.unsent = slices.Delete(m.unsent, 0, 1)
	}
}

// sendEnd makes one call to end a session, of CallTimeout at most.
func (m *Machine) sendEnd(end sessionEnd) error {
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	defer cancel()
	return m.checker.End(ctx, end.id, end.reason, end.at)
}

// remember records the id of a session this program ended or heard ended, so it is never ended again.
func (m *Machine) remember(id string) {
	if id == "" || m.wasTold(id) {
		return
	}
	m.told = append(m.told, id)
	if len(m.told) > toldKept {
		m.told = slices.Delete(m.told, 0, 1)
	}
}

// wasTold says whether this program ended, or heard ended, the session with this id.
func (m *Machine) wasTold(id string) bool {
	return slices.Contains(m.told, id)
}

func (m *Machine) latchOff() {
	m.latchOn, m.sessionID = false, ""
	if err := m.o.Latch.Set(false); err != nil {
		m.o.Log.Error("the latch did not switch off", "error", err)
		m.faults[[2]string{FaultLatch, "latch"}] = Fault{Code: FaultLatch, Part: "latch", Text: "The latch did not switch off"}
	}
}

// publish works out what to show and tells the outputs when it has changed. Every status shown in a
// demonstration carries its name, for an output that wants it, such as the log.
func (m *Machine) publish(now time.Time) {
	status := m.lasting
	if m.demo != "" {
		status = m.demoWaiting(now)
	}
	if status.State == plugins.Ready && m.inputDown() {
		status = plugins.Status{State: plugins.Fault, Reason: "inputDown", Line1: "Out of order", Line2: "The scanner or a button is not answering"}
	}
	if m.latchOn || m.demoOn {
		status = m.allowed
	}
	if !m.briefUntil.IsZero() {
		if now.Before(m.briefUntil) {
			status = m.brief
		} else {
			m.briefUntil = time.Time{}
		}
	}
	status.Demonstration = m.demo
	if m.started && status == m.shown {
		return
	}
	m.shown = status
	m.o.Show(status)
}
