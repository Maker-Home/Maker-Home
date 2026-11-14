// Package standin is the stand-in server's handler: it answers the reader's calls as the member system
// will (docs/design.md ACC-8, ACC-9, ACC-12), for a bench with no member system and for the reader's
// tests. It plays a door or a device. It is a small test double, never part of the reader, and never
// guards anything.
//
// What it answers, by the scanned text:
//   - "refuse" or "refuse-<reason>": refused with that reason, certificationMissing when none is given,
//     and with words of the stand-in's own.
//   - "bare-<reason>": refused with that reason and no words, so the reader shows its own.
//   - Anything else: allowed. A door opens for its seconds. A device opens a session, and a scan by
//     another person while it is open is refused as in use. A scan by the same person extends it where
//     the device is on only, and ends it where it is on and off.
//
// While it is out of service every scan is refused with outOfService.
package standin

import (
	"bytes"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"strings"
	"sync"
	"time"
)

// Options say what the stand-in plays.
type Options struct {
	// Device is set to play a device, which opens sessions, and is a door otherwise.
	Device bool
	// OnAndOff is set for a device whose sessions end when the member scans off or presses Done, and
	// is on only otherwise, where a scan extends the session.
	OnAndOff bool
	// Seconds is how long an allowed answer leaves the latch on.
	Seconds int
	// Screen is the waiting screen the state read sends, and nil to send none.
	Screen *Screen
	// OutOfService is the reason, in words, while what it plays is out of service, and empty while in
	// service.
	OutOfService string
	Log          *slog.Logger
	// Now is the clock, which a test can set.
	Now func() time.Time
}

// Screen is a waiting screen: a layout's name and its values, in order. A value is a string or a list
// of strings.
type Screen struct {
	Layout string
	Values []Value
}

// Value is one named value of a screen.
type Value struct {
	Name string
	Text any
}

// MarshalJSON writes the values as one object, in their order.
func (s Screen) MarshalJSON() ([]byte, error) {
	var values bytes.Buffer
	values.WriteByte('{')
	for i, value := range s.Values {
		if i > 0 {
			values.WriteByte(',')
		}
		name, err := json.Marshal(value.Name)
		if err != nil {
			return nil, err
		}
		text, err := json.Marshal(value.Text)
		if err != nil {
			return nil, err
		}
		values.Write(name)
		values.WriteByte(':')
		values.Write(text)
	}
	values.WriteByte('}')
	return json.Marshal(struct {
		Layout string          `json:"layout"`
		Values json.RawMessage `json:"values"`
	}{s.Layout, values.Bytes()})
}

// Heading is the heading every stand-in screen carries, so the reader's heading bar does not change
// between them.
const Heading = "Stand-in server"

// Welcome, DeviceScreen and ClassInSession are the stand-in's own screens, which say they are its.
func Welcome() *Screen {
	return &Screen{Layout: "welcome", Values: []Value{
		{"heading", Heading},
		{"place", "Bench"},
		{"link", "https://example.org/stand-in"},
		{"note", []string{"This screen is", "from the stand-in", "server"}},
	}}
}

func DeviceScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{"heading", Heading},
		{"name", "Bench laser"},
		{"state", "Free"},
		{"needs", "Needs Laser Basics"},
		{"note", []string{"From the stand-in server"}},
	}}
}

func ClassInSession() *Screen {
	return &Screen{Layout: "classInSession", Values: []Value{
		{"heading", Heading},
		{"title", "Laser Basics"},
		{"line", "Class in session until 9 pm"},
		{"note", []string{"From the stand-in server"}},
	}}
}

// Server answers the reader's calls.
type Server struct {
	o Options

	mu           sync.Mutex
	outOfService string
	session      *session
	count        int
	lastVersion  string
}

type session struct {
	id     string
	person string
	ends   time.Time
}

// New makes a Server.
func New(o Options) *Server {
	if o.Seconds <= 0 {
		o.Seconds = 5
		if o.Device {
			o.Seconds = 300
		}
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	return &Server{o: o, outOfService: o.OutOfService}
}

// SetOutOfService marks what the stand-in plays out of service with a reason, or back in service with
// none.
func (s *Server) SetOutOfService(why string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.outOfService = why
	s.o.Log.Info("the stand-in's service changed", "inService", why == "")
}

// ToggleService marks what the stand-in plays out of service if it is in service, and back otherwise.
func (s *Server) ToggleService() {
	s.mu.Lock()
	why := ""
	if s.outOfService == "" {
		why = "Marked out of service at the stand-in"
	}
	s.mu.Unlock()
	s.SetOutOfService(why)
}

// Handler answers the reader's calls.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("POST /api/v1/access/check", s.keyed(s.check))
	mux.HandleFunc("POST /api/v1/access/sessions/{id}/end", s.keyed(s.end))
	mux.HandleFunc("GET /api/v1/devices/{id}", s.keyed(s.state))
	mux.HandleFunc("GET /api/v1", s.keyed(s.state))
	return mux
}

type answer struct {
	Allowed   bool   `json:"allowed"`
	Reason    string `json:"reason"`
	Line1     string `json:"line1"`
	Line2     string `json:"line2"`
	SessionID string `json:"sessionId"`
	Seconds   int    `json:"seconds"`
	Layout    string `json:"layout"`
}

// words are the stand-in's own words for the refusals a bench tries most.
var words = map[string][2]string{
	"certificationMissing": {"Not certified", "Take Laser Basics"},
	"certificationExpired": {"Certification expired", "Take Laser Basics again"},
	"ageLimit":             {"Age limit", "This is for members 18 and over"},
	"guardianRequired":     {"Guardian needed", "Scan in with your guardian"},
	"membershipLapsed":     {"Membership lapsed", "Renew in the portal"},
	"agreementMissing":     {"Agreement needed", "Sign the waiver in the portal"},
	"outOfService":         {"Out of service", ""},
	"inUse":                {"In use", "Wait until it is free"},
}

func refusal(reason string, bare bool) answer {
	refused := answer{Reason: reason, Layout: "refused"}
	if !bare {
		said, ok := words[reason]
		if !ok {
			said = [2]string{"Not allowed", "The stand-in refused this scan"}
		}
		refused.Line1, refused.Line2 = said[0], said[1]
	}
	return refused
}

func (s *Server) check(w http.ResponseWriter, r *http.Request, version string) {
	var asked struct {
		Credential string `json:"credential"`
		Action     string `json:"action"`
	}
	if err := json.NewDecoder(r.Body).Decode(&asked); err != nil || asked.Action != "start" {
		http.Error(w, "malformed", http.StatusUnprocessableEntity)
		return
	}
	s.mu.Lock()
	given := s.decide(asked.Credential)
	s.mu.Unlock()
	s.o.Log.Info("access check", "allowed", given.Allowed, "reason", given.Reason, "session", given.SessionID, "readerVersion", version)
	reply(w, given)
}

// decide answers one scan. The person is the scanned text, which is enough for a stand-in.
func (s *Server) decide(credential string) answer {
	now := s.o.Now()
	if s.session != nil && now.After(s.session.ends) {
		s.session = nil
	}
	switch {
	case strings.HasPrefix(credential, "bare-"):
		return refusal(strings.TrimPrefix(credential, "bare-"), true)
	case strings.HasPrefix(credential, "refuse-"):
		return refusal(strings.TrimPrefix(credential, "refuse-"), false)
	case strings.HasPrefix(credential, "refuse"):
		return refusal("certificationMissing", false)
	case s.outOfService != "":
		refused := refusal("outOfService", false)
		refused.Line2 = s.outOfService
		return refused
	case !s.o.Device:
		return answer{Allowed: true, Line1: "Access granted", Line2: "Stand-in door", Seconds: s.o.Seconds, Layout: "allowed"}
	case s.session != nil && s.session.person != credential:
		return refusal("inUse", false)
	case s.session != nil && s.o.OnAndOff:
		id := s.session.id
		s.session = nil
		return answer{Allowed: true, Line1: "Stand-in member", Line2: "Session ended", SessionID: id, Seconds: 0, Layout: "allowed"}
	case s.session != nil:
		s.session.ends = now.Add(time.Duration(s.o.Seconds+60) * time.Second)
		return answer{Allowed: true, Line1: "Stand-in member", Line2: "Session extended", SessionID: s.session.id, Seconds: s.o.Seconds, Layout: "allowed"}
	}
	s.count++
	// The stand-in ends a session itself a minute after its time, since a reader that restarts in the
	// middle of one never says it ended.
	s.session = &session{id: fmt.Sprintf("standIn%d", s.count), person: credential, ends: now.Add(time.Duration(s.o.Seconds+60) * time.Second)}
	return answer{Allowed: true, Line1: "Stand-in member", Line2: "Bench laser ready", SessionID: s.session.id, Seconds: s.o.Seconds, Layout: "allowed"}
}

func (s *Server) end(w http.ResponseWriter, r *http.Request, version string) {
	s.mu.Lock()
	if s.session != nil && s.session.id == r.PathValue("id") {
		s.session = nil
	}
	s.mu.Unlock()
	s.o.Log.Info("session ended", "session", r.PathValue("id"), "readerVersion", version)
	w.WriteHeader(http.StatusNoContent)
}

func (s *Server) state(w http.ResponseWriter, r *http.Request, _ string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.session != nil && s.o.Now().After(s.session.ends) {
		s.session = nil
	}
	state := map[string]any{"inService": s.outOfService == ""}
	if s.outOfService != "" {
		state["outOfServiceReason"] = s.outOfService
	}
	if s.o.Screen != nil {
		screen := *s.o.Screen
		screen.Values = append([]Value(nil), screen.Values...)
		for i, value := range screen.Values {
			if value.Name == "state" && s.session != nil {
				screen.Values[i].Text = "In use"
			}
		}
		state["screen"] = screen
	}
	reply(w, state)
}

// keyed refuses a call with no key, and one whose key is "revoked", as the member system refuses a key
// it does not know, and one whose key is "notReader" as a key without a reader's permission. It hands
// on the version the reader names in its User-Agent, and logs it when it changes.
func (s *Server) keyed(next func(http.ResponseWriter, *http.Request, string)) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		version := s.version(r)
		key := r.Header.Get("MH-Integration-Key")
		switch key {
		case "", "revoked":
			http.Error(w, "unauthenticated", http.StatusUnauthorized)
			return
		case "notReader":
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(http.StatusForbidden)
			_ = json.NewEncoder(w).Encode(map[string]any{"error": map[string]string{"code": "permissionMissing", "message": "not a reader's key"}})
			return
		}
		next(w, r, version)
	}
}

func (s *Server) version(r *http.Request) string {
	version, ok := strings.CutPrefix(r.Header.Get("User-Agent"), "makerhome-reader/")
	if !ok {
		version = "not told"
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if version != s.lastVersion {
		s.lastVersion = version
		s.o.Log.Info("a reader called", "readerVersion", version)
	}
	return version
}

func reply(w http.ResponseWriter, body any) {
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(body)
}
