package server

import (
	"context"
	"net/url"
	"strconv"
	"strings"
	"time"
)

// The most a screen reads: names on the roster, events on the calendar, and the largest page a list
// of the API gives.
const (
	MostNames   = 500
	MostEvents  = 100
	largestPage = 200
)

// Presence is one person on the roster, as the who's here screen draws them: their name, and the address
// of the photo the roster shows of them, readPresencePhoto on this display's server, with the id of its file,
// both empty where it shows none or the address is not one of the server's photos.
type Presence struct {
	Name     string
	PhotoURL string
	PhotoID  string
}

// Presences reads every page of who is in the building, listPresences (GET /api/v1/presences),
// following nextCursor, up to MostNames people in all, in the order the server answers them. A page with
// no people ends the read, whatever its cursor says.
func (c *Client) Presences(ctx context.Context) ([]Presence, error) {
	var people []Presence
	cursor := ""
	for len(people) < MostNames {
		query := url.Values{"limit": {strconv.Itoa(min(largestPage, MostNames-len(people)))}}
		if cursor != "" {
			query.Set("cursor", cursor)
		}
		var page struct {
			Items []struct {
				Name     string  `json:"name"`
				PhotoURL *string `json:"photoUrl"`
			} `json:"items"`
			NextCursor *string `json:"nextCursor"`
		}
		if err := c.get(ctx, pathPresences, query, listLimit, &page); err != nil {
			return nil, err
		}
		for _, item := range page.Items {
			if len(people) == MostNames {
				break
			}
			person := Presence{Name: Clean(item.Name)}
			if item.PhotoURL != nil {
				if id, ok := c.photoID(*item.PhotoURL); ok {
					person.PhotoURL, person.PhotoID = *item.PhotoURL, id
				}
			}
			people = append(people, person)
		}
		if len(page.Items) == 0 || page.NextCursor == nil || *page.NextCursor == "" {
			break
		}
		cursor = *page.NextCursor
	}
	return people, nil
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

// MostAnnouncements is the most announcements the screen shows at once.
const MostAnnouncements = 3

// Announcement is a current announcement as the screen draws it: its title and its body, its marks
// taken out.
type Announcement struct {
	Title string
	Body  string
}

// Announcements reads the current announcements, listAnnouncements (GET /api/v1/announcements) with
// status current, which a key, as a visitor, is answered with those shown to everyone. It reads the
// first MostAnnouncements alone.
func (c *Client) Announcements(ctx context.Context) ([]Announcement, error) {
	var page struct {
		Items []struct {
			Title string `json:"title"`
			Body  string `json:"body"`
		} `json:"items"`
	}
	query := url.Values{"status": {"current"}, "limit": {strconv.Itoa(MostAnnouncements)}}
	if err := c.get(ctx, pathNotices, query, listLimit, &page); err != nil {
		return nil, err
	}
	var notices []Announcement
	for _, item := range page.Items {
		if len(notices) == MostAnnouncements {
			break
		}
		notices = append(notices, Announcement{Title: Clean(item.Title), Body: Clean(Unmarked(item.Body))})
	}
	return notices, nil
}

// Unmarked is a body written with the documents' marks as the words alone: a link as its text, and the
// marks for headings, emphasis, code and lists taken out, each line run on into one.
func Unmarked(body string) string {
	var out strings.Builder
	for _, line := range strings.Split(body, "\n") {
		line = strings.TrimSpace(line)
		line = strings.TrimLeft(line, "#>-*+ ")
		if line == "" {
			continue
		}
		if out.Len() > 0 {
			out.WriteByte(' ')
		}
		out.WriteString(line)
	}
	text := out.String()
	var plain strings.Builder
	for i := 0; i < len(text); i++ {
		switch text[i] {
		case '*', '_', '`':
			continue
		case '[':
			if end := strings.Index(text[i:], "]("); end > 0 {
				if close := strings.IndexByte(text[i+end:], ')'); close > 0 {
					plain.WriteString(text[i+1 : i+end])
					i += end + close
					continue
				}
			}
		}
		plain.WriteByte(text[i])
	}
	return plain.String()
}
