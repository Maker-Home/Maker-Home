package screens

import (
	"context"
	"time"
)

// whosHereAndUpcomingEvents is who's here and upcoming events on one screen, split in half: who's here
// at the top and the events below on a screen hung portrait, side by side on one hung landscape. It is
// about people, so what it read is cleared once it is Fresh old, the events with it.
type whosHereAndUpcomingEvents struct{}

func init() {
	register("whosHereAndUpcomingEvents", whosHereAndUpcomingEvents{}, "whosHereAndUpcomingEvents.html")
}

// splitData is what its template draws.
type splitData struct {
	People whosHereData
	Events upcomingData
}

// Read reads who is in the building, with their photos, and the calendar.
func (whosHereAndUpcomingEvents) Read(ctx context.Context, from Source, now time.Time, photos *Pictures) (any, error) {
	people, err := whosHere{}.Read(ctx, from, now, photos)
	if err != nil {
		return nil, err
	}
	events, err := upcomingEvents{}.Read(ctx, from, now, photos)
	if err != nil {
		return nil, err
	}
	return splitData{People: people.(whosHereData), Events: events.(upcomingData)}, nil
}

// Clears is true: names are never left on the wall.
func (whosHereAndUpcomingEvents) Clears() bool { return true }
