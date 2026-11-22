// Package plugins is what the reader's plugins are built on. A plugin connects one type of input,
// output or latch to the reader's loop. It implements one of the three interfaces here, reads its own
// block of the settings file, and adds itself to a list under its type, the name the settings file
// calls it by. The loop knows a plugin only through this package.
//
// A plugin decides nothing. The server's answer is the only thing that switches the latch on.
package plugins

import (
	"context"
	"io"
	"log/slog"
	"time"
)

// State is what the reader is doing, as an output shows it.
type State int

const (
	// NotSetUp: the reader has no key, or the server refused the key it has.
	NotSetUp State = iota
	// Ready: waiting for a scan, with the server in reach.
	Ready
	// Allowed: the server said yes and the latch is on.
	Allowed
	// Refused: the server said no to the last scan.
	Refused
	// Unreachable: the server cannot be reached, so every scan is refused.
	Unreachable
	// OutOfService: the server says what the reader guards is out of service.
	OutOfService
	// Fault: the server is in reach, and a part of the reader, such as its scanner, is not answering.
	Fault
	// SessionEnded: the server ended a session at a scan, which is neither a yes nor a refusal. The
	// latch is off, or left as it was where the session was not the reader's.
	SessionEnded
	// Unlocked: the server says the door is kept unlocked by itself, and the latch is on.
	Unlocked
)

// States is every state, in order.
var States = []State{NotSetUp, Ready, Allowed, Unlocked, Refused, SessionEnded, Unreachable, OutOfService, Fault}

// String is the state's name, as the settings and the log use it.
func (s State) String() string {
	switch s {
	case NotSetUp:
		return "notSetUp"
	case Ready:
		return "ready"
	case Allowed:
		return "allowed"
	case Refused:
		return "refused"
	case Unreachable:
		return "unreachable"
	case OutOfService:
		return "outOfService"
	case Fault:
		return "fault"
	case SessionEnded:
		return "sessionEnded"
	case Unlocked:
		return "unlocked"
	}
	return "unknown"
}

// StateNamed finds a state by the name the settings use for it.
func StateNamed(name string) (State, bool) {
	for _, state := range States {
		if state.String() == name {
			return state, true
		}
	}
	return 0, false
}

// Status is what every output is told. It is comparable, so the loop never tells an output the same
// status twice.
//
// Line1, Line2 and Screen are for a person to read and can name them or a class, so an output that keeps
// what it is given, such as a log, leaves them out. Reason is a code and never words for a person.
type Status struct {
	State  State
	Reason string
	Line1  string
	Line2  string
	// Screen is the layout the server named and its values, for an output that draws. For ready it is
	// the waiting screen, and is empty while the server has sent none. Ready has Line1 and Line2 only in
	// the first hour after the computer started, to say a key can be scanned to set the reader up, and
	// a screen then draws the two lines in place of the waiting screen. For allowed and refused it names
	// the answer's layout and has no values: the answer's words are Line1 and Line2. For every other
	// state it is empty, since what the reader shows with no server is its own.
	Screen Screen
	// Session is set while an allowed answer has opened a session on a device, which lasts until Done,
	// a scan that ends it, or Until.
	Session bool
	// SetUp is set on the answer to a scanned key that was not taken, a refusal that a screen draws
	// whether or not it shows answers, since the person holding the key has no other answer.
	SetUp bool
	// Until is when the latch goes off, set only for a session. It is a clock time to show, not a count.
	Until time.Time
	// Place is the name of the place the server says the reader is at, set for ready where it names
	// one. A waiting screen whose values name no place shows it.
	Place string
	// Address is set for notSetUp: where to load a key by hand, for the foot of the screen.
	//
	// Link and LinkNote are set for a refusal at a device for a missing certification, where the
	// device's waiting screen has a link: the waiting screen's link, to sign up for the class, and its
	// note, which is empty where the server sent none.
	Link     string
	LinkNote string
	Address  string
	// Demonstration is set to the name of the demonstration the reader is playing, on every status it
	// shows while it plays one. A screen draws it as it would a real one. The log writes it as a
	// demonstration's and never as a real answer. It is empty otherwise.
	Demonstration string
}

// Event is one thing an input reports: a scanned credential, or a press of Done.
type Event struct {
	Done       bool
	Credential string
}

// Input is where scanned credentials come from. Run blocks until the context ends or the input fails,
// and the loop starts it again after a failure. A credential is passed on as it was scanned, less its
// line ending, and is never kept, logged or shown.
type Input interface {
	Name() string
	Run(ctx context.Context, events chan<- Event) error
}

// Output tells the person what state the reader is in. Show may take as long as it needs: the loop
// never waits for it, and an output that is busy is given only the newest status when it is free.
type Output interface {
	Name() string
	Show(status Status) error
}

// Latch is what the reader switches. Off must leave what it guards locked or disabled. A latch is off
// from the moment it is made, and is switched only by the loop.
type Latch interface {
	Set(on bool) error
}

// Env is what the reader hands a plugin as the plugin is made.
type Env struct {
	// Log is the reader's log.
	Log *slog.Logger
	// Terminal is what is typed at the terminal the reader was started from.
	Terminal io.Reader
}

// MakeInput, MakeOutput and MakeLatch open the hardware a block of settings names. They are called
// once every block has been read and checked.
type (
	MakeInput  func(Env) (Input, error)
	MakeOutput func(Env) (Output, error)
	MakeLatch  func(Env) (Latch, error)
)

// ReadInput, ReadOutput and ReadLatch read a plugin's block of the settings and check it. They open
// nothing. A block that reads well is made later, by the function they return. A block that does not
// is refused with every problem in it.
type (
	ReadInput  func(Block) (MakeInput, error)
	ReadOutput func(Block) (MakeOutput, error)
	ReadLatch  func(Block) (MakeLatch, error)
)

var (
	inputs  = NewRegistry[ReadInput]("input")
	outputs = NewRegistry[ReadOutput]("output")
	latches = NewRegistry[ReadLatch]("latch")
)

// RegisterInput, RegisterOutput and RegisterLatch add a plugin under its type. A plugin calls one from
// its init function.
func RegisterInput(name string, read ReadInput)   { inputs.Register(name, read) }
func RegisterOutput(name string, read ReadOutput) { outputs.Register(name, read) }
func RegisterLatch(name string, read ReadLatch)   { latches.Register(name, read) }

// FindInput, FindOutput and FindLatch find the plugin of a type.
func FindInput(name string) (ReadInput, error)   { return inputs.Find(name) }
func FindOutput(name string) (ReadOutput, error) { return outputs.Find(name) }
func FindLatch(name string) (ReadLatch, error)   { return latches.Find(name) }

// Faults is every mistake made in registering the plugins, such as one type registered twice.
func Faults() []string {
	return append(append(inputs.Faults(), outputs.Faults()...), latches.Faults()...)
}
