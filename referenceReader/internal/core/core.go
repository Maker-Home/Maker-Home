// Package core is the reader's loop: scan, ask, act. It reaches the inputs, the outputs and the latch
// through the interfaces of the plugins package, and the server through the Checker below, and knows
// none of their hardware. The server's answer is the only thing that switches the latch on.
package core

import (
	"context"
	"errors"
	"time"

	"makerhome/referenceReader/plugins"
)

// Answer is the access check's answer (docs/design.md ACC-8). Layout names how a screen shows it, and
// is empty where the server names none. Its words are Line1 and Line2.
type Answer struct {
	Allowed   bool
	Reason    string
	Line1     string
	Line2     string
	SessionID string
	Seconds   int
	Layout    string
}

// Guarded is the state of what the reader guards, as the server reports it. Why is the server's words
// for why it is out of service, where it gives them. Screen is what the reader shows while it waits,
// and is empty where the server sends none. MayCheck says the key holds the permission to make the
// access check now. Every is how often the server expects to hear from the reader, and zero where it
// does not say. Place is the name of the place the server says the reader is at, and empty where it
// names none, which a waiting screen whose values name no place shows.
//
// Demonstration is the name of the demonstration the server tells the reader to play, and empty for
// none. A demonstration whose name could not be read is NameUnreadable, which no demonstration has, so
// the reader plays none and checks nothing. DemonstrationEnds is when the server says it ends, and
// zero where it did not say or could not be read.
type Guarded struct {
	InService bool
	Why       string
	Screen    plugins.Screen
	MayCheck  bool
	Every     time.Duration
	Place     string

	Demonstration     string
	DemonstrationEnds time.Time

	// Session is the id of the open session the server says this key opened, and empty for none.
	Session string

	// UnlockedUntil is the moment until which the server says the door or the tool the reader guards is
	// kept unlocked by itself, and zero for locked. UnlockedUnreadable is set where the server sent a value
	// for it that is not a moment, which is locked too.
	UnlockedUntil      time.Time
	UnlockedUnreadable bool
	// AtTool is set where the server says the hardware is located at a tool, where an unlock keeps the
	// machine on for anyone, as one at a door keeps it open.
	AtTool bool
}

// NameUnreadable is the name of a demonstration the server named in a form the reader cannot read. A
// name is letters and digits only, so no demonstration is called this.
const NameUnreadable = "(unreadable)"

// Checker is the one caller of the server, with the reader's key.
type Checker interface {
	Start(ctx context.Context, credential string) (Answer, error)
	// End tells the server a session this reader opened has ended, for a reason, at a moment. It
	// answers ErrEndNotTaken where the server will never take that end.
	End(ctx context.Context, sessionID, reason string, endedAt time.Time) error
	State(ctx context.Context) (Guarded, error)
	// Report tells the server the reader's health: every fault it has now, and none when it is well, and
	// the port it takes hooks on. It answers ErrHookAddressRefused where the server took it only without
	// the port.
	Report(ctx context.Context, faults []Fault) error
}

// The reasons a session is ended at the server for. EndDone is Done pressed, EndTimeUp the session's
// own time running out, and EndStopped the reader switching off for its own cause: out of service, a
// demonstration, a latch that would not switch, another session, a session it no longer holds, or the
// program stopping. The server also takes idle, a tool reported idle, which the reference reader never
// sends: it has no input that says a tool is idle.
const (
	EndDone    = "done"
	EndTimeUp  = "timeUp"
	EndStopped = "stopped"
)

// ErrEndNotTaken is an end of a session the server will never take: a session that is not this key's
// or not there (404, or the code notFound), or an end it cannot read (400 malformed). It is dropped and
// never sent again.
var ErrEndNotTaken = errors.New("the server will not take this end of a session")

// Fault is one thing wrong with the reader that the server cannot see for itself: a short code, the
// part it is in, and a short text in plain words. It never holds a credential or anything about a
// person.
type Fault struct {
	Code string
	// Part names the input, output or other part, such as serialScanner, light or update.
	Part string
	Text string
}

// FaultChange is a fault that has begun, with Down set, or has cleared.
type FaultChange struct {
	Fault Fault
	Down  bool
}

// The codes of the faults the loop itself reports. An update reports its own.
const (
	FaultLatch  = "latchFault"
	FaultInput  = "inputDown"
	FaultOutput = "outputDown"
	// FaultHookAddress is the server refusing to send hooks to where the reader calls from.
	FaultHookAddress = "hookAddressRefused"
)

// ErrHookAddressRefused is a health report the server took only without the port the reader takes
// hooks on, since it may not call the address the report came from (addressRefused). The reader lives by
// its heartbeat meanwhile, and offers the port again after an hour.
var ErrHookAddressRefused = errors.New("the server may not send hooks to the address the reader calls from")

// hookAddressFault is the fault shown while the server refuses the reader's hook address.
var hookAddressFault = Fault{Code: FaultHookAddress, Part: "hooks", Text: "The server cannot send changes here: check the building network setting"}

// KeyChecker checks a key scanned at a reader that is not set up: it reads who is calling at the
// server given with that key, over the same checked HTTPS as every call, and answers nil only on a
// 200, where the key works. A key the server refuses as no credential answers ErrKeyRefused. The key
// travels in MH-Integration-Key alone, and is never put in an error.
type KeyChecker interface {
	CheckKey(ctx context.Context, server, key string) error
}
