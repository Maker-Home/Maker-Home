// Package core is the reader's loop: scan, ask, act. It reaches the inputs, the outputs and the latch
// through the interfaces of the plugins package, and the server through the Checker below, and knows
// none of their hardware. The server's answer is the only thing that switches the latch on.
package core

import (
	"context"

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
// and is empty where the server sends none.
type Guarded struct {
	InService bool
	Why       string
	Screen    plugins.Screen
}

// Checker is the one caller of the server.
type Checker interface {
	Start(ctx context.Context, credential string) (Answer, error)
	End(ctx context.Context, sessionID string) error
	State(ctx context.Context) (Guarded, error)
}
