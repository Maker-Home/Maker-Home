package server

import (
	"context"
	"net/url"
	"strconv"
	"strings"
	"time"
)

// The most a screen reads: names on the roster, sessions on the calendar, and the largest page a list
// of the API gives.
const (
	MostNames    = 500
	MostSessions = 100
	largestPage  = 200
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

// Session is the part of a session on the calendar that the upcoming sessions screen uses.
type Session struct {
	Title    string
	Members  bool
	Canceled bool
	// StartsAt and EndsAt are its start and its end, moments.
	StartsAt time.Time
	EndsAt   time.Time
	// Day is the day it starts on in the organization's time zone, Y-m-d.
	Day string
}

// Sessions reads the calendar for the days from and until, Y-m-d, coming only: listSessions (GET
// /api/v1/sessions), following nextCursor, up to MostSessions sessions in all. A session whose start or end
// cannot be read is left out.
func (c *Client) Sessions(ctx context.Context, from, until string) ([]Session, error) {
	var sessions []Session
	cursor := ""
	for len(sessions) < MostSessions {
		query := url.Values{"from": {from}, "until": {until}, "coming": {"true"}, "limit": {strconv.Itoa(MostSessions - len(sessions))}}
		if cursor != "" {
			query.Set("cursor", cursor)
		}
		var page struct {
			Items []struct {
				Title      string `json:"title"`
				WhoCanCome struct {
					Audience string `json:"audience"`
				} `json:"whoCanCome"`
				StartsAt     string    `json:"startsAt"`
				EndsAt       string    `json:"endsAt"`
				StartsOn     string    `json:"startsOn"`
				Cancellation *struct{} `json:"cancellation"`
			} `json:"items"`
			NextCursor *string `json:"nextCursor"`
		}
		if err := c.get(ctx, pathSessions, query, listLimit, &page); err != nil {
			return nil, err
		}
		for _, item := range page.Items {
			if len(sessions) == MostSessions {
				break
			}
			starts, err := time.Parse(time.RFC3339, item.StartsAt)
			if err != nil {
				continue
			}
			ends, err := time.Parse(time.RFC3339, item.EndsAt)
			if err != nil {
				continue
			}
			sessions = append(sessions, Session{Title: Clean(item.Title), Members: item.WhoCanCome.Audience == "members", Canceled: item.Cancellation != nil, StartsAt: starts, EndsAt: ends, Day: Clean(item.StartsOn)})
		}
		if len(page.Items) == 0 || page.NextCursor == nil || *page.NextCursor == "" {
			break
		}
		cursor = *page.NextCursor
	}
	return sessions, nil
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
