package core

import (
	"context"
	"errors"
	"log/slog"
	"time"

	"makerhome/referenceReader/plugins"
)

// ErrNoKey is what Connect answers while the reader has no key.
var ErrNoKey = errors.New("the reader has no key")

// ErrKeyRefused is what a Checker answers when the server does not know the reader's key.
var ErrKeyRefused = errors.New("the server refused the reader's key")

// ErrKeyNotAllowed is what a Checker answers when the server knows the key and the key lacks the
// permission for a reader's work. Waiting does not mend it: the key was made wrongly.
var ErrKeyNotAllowed = errors.New("the reader's key may not do a reader's work")

// ErrClockNotSet is what a Checker answers when the server's certificate is not valid yet by the Pi's
// clock. A Pi has no clock battery, so until its clock is set from the network every certificate looks
// so. It is neither a refused key nor a broken server, and it mends by itself.
var ErrClockNotSet = errors.New("the Pi's clock is not set yet")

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
	// RepeatGuard is how long the same credential, scanned again, is ignored.
	RepeatGuard time.Duration
	// KeyCheck is how often a reader that is not set up looks for its key.
	KeyCheck time.Duration
	// CallTimeout is how long one call to the server may take.
	CallTimeout time.Duration
	// OpenFor is how long the latch stays on when an allowed answer gives no time.
	OpenFor time.Duration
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

	nextHeartbeat time.Time
	nextKeyCheck  time.Time
	misses        int

	// inService, why and waiting are what the last heartbeat said: whether what the reader guards is in
	// service, the server's words for why not, and the waiting screen it sent.
	inService bool
	why       string
	waiting   plugins.Screen

	// inputsDown names each input that has failed and not yet come back.
	inputsDown map[string]bool
}

// NewMachine makes a Machine. Nothing happens until Start.
func NewMachine(o Options) *Machine {
	return &Machine{o: o, inService: true, inputsDown: map[string]bool{}}
}

// Start puts the latch off, looks for the key and, with one, asks the server for its state, and only
// then shows the first status. The first picture is what the reader is doing, and never a guess: a
// panel that keeps its last picture with no power is drawn once, in full, when the answer is in.
func (m *Machine) Start(now time.Time) {
	m.latchOff()
	m.lasting = m.notSetUp("")
	m.connect(now)
	m.started = true
	m.publish(now)
}

// Stop puts the latch off and tells the outputs the reader has stopped.
func (m *Machine) Stop() {
	m.latchOff()
	m.o.Show(plugins.Status{State: plugins.Unreachable, Reason: "stopped", Line1: "Out of order", Line2: "The reader has stopped"})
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
	return next
}

// Tick does what has come due: the latch going off, a look for the key, a heartbeat.
func (m *Machine) Tick(now time.Time) {
	if m.latchOn && !now.Before(m.latchOffAt) {
		m.endSession(now, "timeRanOut")
	}
	if m.checker == nil && !now.Before(m.nextKeyCheck) {
		m.connect(now)
	}
	if m.checker != nil && !now.Before(m.nextHeartbeat) {
		m.heartbeat(now)
	}
	m.publish(now)
}

// InputFault records that an input has failed, or has come back. While one is down a reader that is
// otherwise ready shows the fault, and goes on answering every scan its other inputs read.
func (m *Machine) InputFault(now time.Time, name string, down bool) {
	if down {
		m.inputsDown[name] = true
	} else {
		delete(m.inputsDown, name)
	}
	m.publish(now)
}

// Handle acts on one event from an input.
func (m *Machine) Handle(now time.Time, event plugins.Event) {
	if event.Done {
		if m.latchOn && m.sessionID != "" {
			m.endSession(now, "done")
		}
		m.publish(now)
		return
	}
	if event.Credential == "" {
		return
	}
	if event.Credential == m.lastCredential && now.Sub(m.lastScanAt) < m.o.RepeatGuard {
		m.o.Log.Info("scan ignored", "why", "repeated")
		return
	}
	m.lastCredential, m.lastScanAt = event.Credential, now
	m.scan(now, event.Credential)
	m.publish(now)
}

func (m *Machine) scan(now time.Time, credential string) {
	if m.checker == nil {
		m.connect(now)
	}
	if m.checker == nil {
		m.o.Log.Info("scan ignored", "why", "notSetUp")
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	answer, err := m.checker.Start(ctx, credential)
	cancel()
	if err != nil {
		m.failed(now, err)
		m.misses = m.o.Misses
		m.showBriefly(now, m.lasting)
		return
	}
	m.reached()
	if !answer.Allowed {
		line1, line2 := refusalWords(answer)
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: answer.Reason, Line1: line1, Line2: line2, Screen: layoutNamed(answer.Layout)})
		return
	}
	if m.latchOn && m.sessionID != "" && m.sessionID == answer.SessionID {
		m.sameSession(now, answer)
		return
	}
	if m.latchOn && m.sessionID != "" {
		m.tellServerEnded(m.sessionID)
	}
	if err := m.o.Latch.Set(true); err != nil {
		m.o.Log.Error("the latch did not switch on", "error", err)
		m.latchOff()
		if answer.SessionID != "" {
			m.tellServerEnded(answer.SessionID)
		}
		m.showBriefly(now, plugins.Status{State: plugins.Refused, Reason: "latchFault", Line1: "Out of order", Line2: "The latch did not switch: tell a volunteer"})
		return
	}
	m.latchOn, m.sessionID = true, answer.SessionID
	m.open(now, answer)
}

// sameSession acts on an allowed answer that names the session already open. The server decides what a
// scan during a session means: an answer with seconds keeps the session going for that long from now,
// as a device that is on only does, and one with none says the server has ended it, as a device that
// is on and off does when its member scans off. The server already knows that end, so it is not told.
func (m *Machine) sameSession(now time.Time, answer Answer) {
	if answer.Seconds <= 0 {
		m.latchOff()
		m.briefUntil = time.Time{}
		m.nextHeartbeat = now
		m.o.Log.Info("the latch is off", "why", "scannedOff")
		return
	}
	m.open(now, answer)
}

// open sets when the latch goes off and what is shown while it is on.
func (m *Machine) open(now time.Time, answer Answer) {
	open := time.Duration(answer.Seconds) * time.Second
	if open <= 0 {
		open = m.o.OpenFor
	}
	m.latchOffAt = now.Add(open)
	line1 := answer.Line1
	if line1 == "" && answer.Line2 == "" {
		line1 = "Allowed"
	}
	m.allowed = plugins.Status{State: plugins.Allowed, Reason: answer.Reason, Line1: line1, Line2: answer.Line2, Screen: layoutNamed(answer.Layout)}
	if answer.SessionID != "" {
		m.allowed.Session, m.allowed.Until = true, m.latchOffAt.Round(0)
	}
	m.briefUntil = time.Time{}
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
// if it were good.
func (m *Machine) connect(now time.Time) {
	m.nextKeyCheck = now.Add(m.o.KeyCheck)
	checker, err := m.o.Connect()
	if err != nil {
		if !errors.Is(err, ErrNoKey) {
			m.o.Log.Error("the reader could not be set up", "error", err)
		}
		m.lasting = m.notSetUp("")
		return
	}
	m.checker = checker
	m.misses = 0
	m.heartbeat(now)
}

// heartbeat asks the server for the state of what the reader guards and the waiting screen. One that
// fails is tried again after KeyCheck, so a reader whose server or clock comes back recovers soon.
func (m *Machine) heartbeat(now time.Time) {
	m.nextHeartbeat = now.Add(m.o.Heartbeat)
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	guarded, err := m.checker.State(ctx)
	cancel()
	if err != nil {
		m.nextHeartbeat = now.Add(min(m.o.KeyCheck, m.o.Heartbeat))
		m.misses++
		if keyFault(err) || errors.Is(err, ErrClockNotSet) || m.misses >= m.o.Misses || m.lasting.State == plugins.NotSetUp {
			m.failed(now, err)
		}
		return
	}
	m.inService, m.why, m.waiting = guarded.InService, guarded.Why, guarded.Screen
	m.reached()
}

// failed records that a call did not get an answer. A refused key puts the reader back to notSetUp.
func (m *Machine) failed(now time.Time, err error) {
	if keyFault(err) {
		m.o.Log.Error("the reader's key does not work", "error", err)
		m.checker = nil
		m.nextKeyCheck = now.Add(m.o.KeyCheck)
		m.lasting = m.notSetUp("The key was refused: load a new one")
		if errors.Is(err, ErrKeyNotAllowed) {
			m.lasting = m.notSetUp("The key is not a reader's: make one for a reader")
		}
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
	return errors.Is(err, ErrKeyRefused) || errors.Is(err, ErrKeyNotAllowed)
}

// reached records an answer from the server. What is shown then is what the last heartbeat said.
func (m *Machine) reached() {
	m.misses = 0
	if !m.inService {
		why := m.why
		if why == "" {
			why = "It is being looked at"
		}
		m.lasting = plugins.Status{State: plugins.OutOfService, Reason: "outOfService", Line1: "Out of service", Line2: why}
		return
	}
	m.lasting = plugins.Status{State: plugins.Ready, Screen: m.waiting}
}

// notSetUp is the status of a reader with no key that works. With no reason given it shows the
// address its key is loaded at.
func (m *Machine) notSetUp(why string) plugins.Status {
	line2 := why
	if line2 == "" && m.o.Address != nil {
		switch address := m.o.Address(); address {
		case "", NoNetwork:
			line2 = "No network: check the cable or Wi-Fi"
		default:
			line2 = "Load its key at " + address
		}
	}
	return plugins.Status{State: plugins.NotSetUp, Reason: "notSetUp", Line1: "Not set up", Line2: line2}
}

func (m *Machine) showBriefly(now time.Time, status plugins.Status) {
	m.brief, m.briefUntil = status, now.Add(m.o.RefusedFor)
}

// endSession switches the latch off, tells the server, and asks it for the waiting screen at once, so
// that a device's screen says it is free again without waiting for the next heartbeat.
func (m *Machine) endSession(now time.Time, why string) {
	sessionID := m.sessionID
	m.latchOff()
	if sessionID != "" {
		m.nextHeartbeat = now
	}
	m.o.Log.Info("the latch is off", "why", why)
	if sessionID != "" {
		m.tellServerEnded(sessionID)
	}
}

func (m *Machine) tellServerEnded(sessionID string) {
	if m.checker == nil {
		return
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	defer cancel()
	if err := m.checker.End(ctx, sessionID); err != nil {
		m.o.Log.Error("the server was not told the session ended", "error", err)
	}
}

func (m *Machine) latchOff() {
	m.latchOn, m.sessionID = false, ""
	if err := m.o.Latch.Set(false); err != nil {
		m.o.Log.Error("the latch did not switch off", "error", err)
	}
}

// publish works out what to show and tells the outputs when it has changed.
func (m *Machine) publish(now time.Time) {
	status := m.lasting
	if status.State == plugins.Ready && len(m.inputsDown) > 0 {
		status = plugins.Status{State: plugins.Fault, Reason: "inputDown", Line1: "Out of order", Line2: "The scanner or a button is not answering"}
	}
	if m.latchOn {
		status = m.allowed
	}
	if !m.briefUntil.IsZero() {
		if now.Before(m.briefUntil) {
			status = m.brief
		} else {
			m.briefUntil = time.Time{}
		}
	}
	if m.started && status == m.shown {
		return
	}
	m.shown = status
	m.o.Show(status)
}
