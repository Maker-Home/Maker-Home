package server

import (
	"context"
	"net/url"
	"strconv"
	"time"
)

// The most a screen reads: names on the roster, events on the calendar, and the largest page a list
// of the API gives.
const (
	MostNames   = 500
	MostEvents  = 100
	largestPage = 200
)

// Presences reads every page of who is in the building, listPresences (GET /api/v1/presences),
// following nextCursor, up to MostNames names in all, in the order the server answers them. A page with
// no names ends the read, whatever its cursor says.
func (c *Client) Presences(ctx context.Context) ([]string, error) {
	var names []string
	cursor := ""
	for len(names) < MostNames {
		query := url.Values{"limit": {strconv.Itoa(min(largestPage, MostNames-len(names)))}}
		if cursor != "" {
			query.Set("cursor", cursor)
		}
		var page struct {
			Items []struct {
				Name string `json:"name"`
			} `json:"items"`
			NextCursor *string `json:"nextCursor"`
		}
		if err := c.get(ctx, pathPresences, query, listLimit, &page); err != nil {
			return nil, err
		}
		for _, item := range page.Items {
			if len(names) == MostNames {
				break
			}
			names = append(names, Clean(item.Name))
		}
		if len(page.Items) == 0 || page.NextCursor == nil || *page.NextCursor == "" {
			break
		}
		cursor = *page.NextCursor
	}
	return names, nil
}

// Event is the part of an event on the calendar that the upcoming events screen uses.
type Event struct {
	Title    string
	Members  bool
	Canceled bool
	Meetings []Meeting
}

// Meeting is one meeting of an event: its start, a moment, and the day it starts on in the
// organization's time zone, Y-m-d.
type Meeting struct {
	StartsAt time.Time
	Day      string
}

// Events reads the calendar for the days from and until, Y-m-d, coming only: listEvents (GET
// /api/v1/events), following nextCursor, up to MostEvents events in all. A meeting whose start cannot
// be read is left out.
func (c *Client) Events(ctx context.Context, from, until string) ([]Event, error) {
	var events []Event
	cursor := ""
	for len(events) < MostEvents {
		query := url.Values{"from": {from}, "until": {until}, "coming": {"true"}, "limit": {strconv.Itoa(MostEvents - len(events))}}
		if cursor != "" {
			query.Set("cursor", cursor)
		}
		var page struct {
			Items []struct {
				Title      string `json:"title"`
				WhoCanCome struct {
					Audience string `json:"audience"`
				} `json:"whoCanCome"`
				Meetings []struct {
					StartsAt string `json:"startsAt"`
					Day      string `json:"day"`
				} `json:"meetings"`
				Cancellation *struct{} `json:"cancellation"`
			} `json:"items"`
			NextCursor *string `json:"nextCursor"`
		}
		if err := c.get(ctx, pathEvents, query, listLimit, &page); err != nil {
			return nil, err
		}
		for _, item := range page.Items {
			if len(events) == MostEvents {
				break
			}
			event := Event{Title: Clean(item.Title), Members: item.WhoCanCome.Audience == "members", Canceled: item.Cancellation != nil}
			for _, meeting := range item.Meetings {
				starts, err := time.Parse(time.RFC3339, meeting.StartsAt)
				if err != nil {
					continue
				}
				event.Meetings = append(event.Meetings, Meeting{StartsAt: starts, Day: Clean(meeting.Day)})
			}
			events = append(events, event)
		}
		if len(page.Items) == 0 || page.NextCursor == nil || *page.NextCursor == "" {
			break
		}
		cursor = *page.NextCursor
	}
	return events, nil
}
