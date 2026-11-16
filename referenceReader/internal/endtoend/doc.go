// Package endtoend holds the reader's test from end to end, with no hardware: the real loop, the real
// caller of the server over TLS, the typed-lines input, the stand-in latch and a recording output,
// against the stand-in server's own handler. It has no code of its own.
//
// STANDIN_NAMES=placeAndHeartbeat, expectedEvery or heartbeatInterval runs every test against the
// stand-in in that form of the server's names, where a test names none itself.
package endtoend
