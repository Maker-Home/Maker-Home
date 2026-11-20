package screens

import (
	"context"
	"fmt"
	"time"
)

// whosHere is who is in the building: the heading, how many, and each name in columns, in the order
// the server answers them. It is about people, so what it read is cleared once it is Fresh old.
type whosHere struct{}

func init() { register("whosHere", whosHere{}, "whosHere.html") }

// whosHereData is what its template draws.
type whosHereData struct {
	Count string
	Names []string
}

// Read reads every page of who is in the building.
func (whosHere) Read(ctx context.Context, from Source, _ time.Time) (any, error) {
	names, err := from.Presences(ctx)
	if err != nil {
		return nil, fmt.Errorf("reading who is in the building: %w", err)
	}
	return whosHereData{Count: count(len(names)), Names: names}, nil
}

// Clears is true: names are never left on the wall.
func (whosHere) Clears() bool { return true }

// count is how many people, in words.
func count(people int) string {
	switch people {
	case 0:
		return "Nobody has scanned in"
	case 1:
		return "1 person"
	}
	return fmt.Sprintf("%d people", people)
}
