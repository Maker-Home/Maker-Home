package screens

import (
	"context"
	"fmt"
	"sort"
	"time"
)

// upcomingEvents is the calendar of the next 14 days, today included: a line for each meeting, with
// its day, its start time and its event's title, and "Members" beside an event for members. A canceled
// event is left out. The calendar is public, so what it read is not cleared.
type upcomingEvents struct{}

func init() { register("upcomingEvents", upcomingEvents{}, "upcomingEvents.html") }

// spanDays is how many days after today the screen reads.
const spanDays = 13

// eventLine is one meeting as the screen draws it.
type eventLine struct {
	Day     string
	Time    string
	Title   string
	Members bool
	// NewDay is whether the line is the first of its day, which the screen heads with the day.
	NewDay bool
	starts time.Time
}

// upcomingData is what its template draws.
type upcomingData struct {
	Lines []eventLine
}

// Read reads the calendar from today until 13 days on, in the device's time zone, which is the
// organization's.
func (upcomingEvents) Read(ctx context.Context, from Source, now time.Time, _ *Pictures) (any, error) {
	today := now.Format(time.DateOnly)
	tomorrow := now.AddDate(0, 0, 1).Format(time.DateOnly)
	last := now.AddDate(0, 0, spanDays).Format(time.DateOnly)
	events, err := from.Events(ctx, today, last)
	if err != nil {
		return nil, fmt.Errorf("reading the calendar: %w", err)
	}
	var lines []eventLine
	for _, event := range events {
		if event.Canceled {
			continue
		}
		for _, meeting := range event.Meetings {
			if meeting.Day < today || meeting.Day > last {
				continue
			}
			line := eventLine{Title: event.Title, Members: event.Members, starts: meeting.StartsAt, Time: meeting.StartsAt.In(now.Location()).Format("3:04 PM")}
			switch meeting.Day {
			case today:
				line.Day = "Today"
			case tomorrow:
				line.Day = "Tomorrow"
			default:
				day, err := time.ParseInLocation(time.DateOnly, meeting.Day, now.Location())
				if err != nil {
					continue
				}
				line.Day = day.Format("Monday, January 2")
			}
			lines = append(lines, line)
		}
	}
	sort.SliceStable(lines, func(i, j int) bool { return lines[i].starts.Before(lines[j].starts) })
	for i := range lines {
		lines[i].NewDay = i == 0 || lines[i].Day != lines[i-1].Day
	}
	return upcomingData{Lines: lines}, nil
}

// Clears is false: the calendar names nobody.
func (upcomingEvents) Clears() bool { return false }
