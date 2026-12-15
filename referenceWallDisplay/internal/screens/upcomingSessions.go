package screens

import (
	"context"
	"fmt"
	"sort"
	"time"
)

// upcomingSessions is the calendar of the next 14 days, today included: a line for each session, with
// its day, its start time and its title, and "Members" beside a session for members. A canceled
// session is left out. The calendar is public, so what it read is not cleared.
type upcomingSessions struct{}

func init() { register("upcomingSessions", upcomingSessions{}, "upcomingSessions.html") }

// spanDays is how many days after today the screen reads.
const spanDays = 13

// sessionLine is one session as the screen draws it.
type sessionLine struct {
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
	Lines []sessionLine
}

// Read reads the calendar from today until 13 days on, in the device's time zone, which is the
// organization's.
func (upcomingSessions) Read(ctx context.Context, from Source, now time.Time, _ *Pictures) (any, error) {
	today := now.Format(time.DateOnly)
	tomorrow := now.AddDate(0, 0, 1).Format(time.DateOnly)
	last := now.AddDate(0, 0, spanDays).Format(time.DateOnly)
	sessions, err := from.Sessions(ctx, today, last)
	if err != nil {
		return nil, fmt.Errorf("reading the calendar: %w", err)
	}
	var lines []sessionLine
	for _, session := range sessions {
		if session.Canceled {
			continue
		}
		if session.Day < today || session.Day > last {
			continue
		}
		line := sessionLine{Title: session.Title, Members: session.Members, starts: session.StartsAt, Time: session.StartsAt.In(now.Location()).Format("3:04 PM")}
		switch session.Day {
		case today:
			line.Day = "Today"
		case tomorrow:
			line.Day = "Tomorrow"
		default:
			day, err := time.ParseInLocation(time.DateOnly, session.Day, now.Location())
			if err != nil {
				continue
			}
			line.Day = day.Format("Monday, January 2")
		}
		lines = append(lines, line)
	}
	sort.SliceStable(lines, func(i, j int) bool { return lines[i].starts.Before(lines[j].starts) })
	for i := range lines {
		lines[i].NewDay = i == 0 || lines[i].Day != lines[i-1].Day
	}
	return upcomingData{Lines: lines}, nil
}

// Clears is false: the calendar names nobody.
func (upcomingSessions) Clears() bool { return false }
