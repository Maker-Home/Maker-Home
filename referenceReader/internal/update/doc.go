// Package update is how a reader is updated from the server, in two halves that trust each other in
// nothing.
//
// The reader's half, Fetcher, runs inside the reader as its own user. It asks the server which version
// it should run, fetches that version's statement and program into a folder of the reader's own, checks
// them against the release key, and tells the loop an update is ready. The loop stops the reader when
// nothing is open, and the service manager starts it again.
//
// The root half, Swap, runs before each start, as root, and is a program of its own that an update
// never replaces. It copies what the reader fetched, checks the copy against the release key itself,
// keeps the previous program, puts the new one in place and puts it on trial. A program on trial that
// does not have an answer from the server within its time or its starts is replaced by the previous
// one, with no person needed.
package update
