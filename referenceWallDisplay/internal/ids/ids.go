// Package ids holds the shape of an id the API gives a record: exactly Length letters and digits. Every check
// of an id in the wall display reads it here, and no other file writes the length.
package ids

// Length is the length of every id the API gives, in characters.
const Length = 8
