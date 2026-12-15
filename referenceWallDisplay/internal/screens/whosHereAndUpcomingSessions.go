package screens

import (
	"context"
	"time"
)

// whosHereAndUpcomingSessions is who's here and upcoming sessions on one screen, split in half: who's here
// at the top and the sessions below on a screen hung portrait, side by side on one hung landscape. It is
// about people, so what it read is cleared once it is Fresh old, the sessions with it.
type whosHereAndUpcomingSessions struct{}

func init() {
	register("whosHereAndUpcomingSessions", whosHereAndUpcomingSessions{}, "whosHereAndUpcomingSessions.html")
}

// splitData is what its template draws.
type splitData struct {
	People   whosHereData
	Sessions upcomingData
}

// Read reads who is in the building, with their photos, and the calendar.
func (whosHereAndUpcomingSessions) Read(ctx context.Context, from Source, now time.Time, photos *Pictures) (any, error) {
	people, err := whosHere{}.Read(ctx, from, now, photos)
	if err != nil {
		return nil, err
	}
	sessions, err := upcomingSessions{}.Read(ctx, from, now, photos)
	if err != nil {
		return nil, err
	}
	return splitData{People: people.(whosHereData), Sessions: sessions.(upcomingData)}, nil
}

// Clears is true: names are never left on the wall.
func (whosHereAndUpcomingSessions) Clears() bool { return true }
