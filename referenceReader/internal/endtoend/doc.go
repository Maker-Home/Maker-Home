// Package endtoend holds the reader's test from end to end, with no hardware: the real loop, the real
// caller of the server over TLS, the typed-lines input, the stand-in latch and a recording output,
// against the stand-in server's own handler. It has no code of its own.
package endtoend
