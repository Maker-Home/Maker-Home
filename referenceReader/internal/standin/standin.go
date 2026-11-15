// Package standin is the stand-in server's handler: it answers the reader's calls as the member system
// does, for a bench with no member system and for the reader's tests. For the access check and the
// key's own state it answers as the server's first slice does, field for field and refusal for
// refusal. It does more where the server does not yet: it plays a door or a device with sessions, a
// class, out of service, updates, health reports and setting up with a one-time code. It is a small
// test double, never part of the reader, and never guards anything.
//
// What it plays is a scene (scenes.go): one complete description of a door or a device, its waiting
// screen and its service. It starts with the scene its options describe, and plays another when told
// to by its program's flag, its bench page, or a scene card scanned at the reader.
//
// What it answers, by the scanned text:
//   - "scene:<name>": plays that scene, and is refused with two lines that name it, so the reader's
//     own screen confirms it. A name that is no scene is refused as such and changes nothing. A scene
//     card never switches a latch on.
//   - "refuse" or "refuse-<reason>": refused with that reason, certificationMissing when none is given,
//     and with the server's words for it, or the stand-in's own for a reason the server has not yet.
//   - "bare-<reason>": refused with that reason and no words, so the reader shows its own.
//   - "overdue": allowed at a door, with "Payment overdue".
//   - "caller-<code>": that one check is refused as the server refuses a caller: permissionMissing,
//     addressBlocked, overLimit, malformed, requestTooLarge or noCredential.
//   - "allow": allowed, even in a scene that refuses ordinary scans.
//   - Anything else: allowed, or refused with the scene's reason where it has one. A door opens for the
//     reader's own time. A device opens a session, and a scan by another person while it is open is
//     refused as in use. A scan by the same person extends it where the device is on only, and ends it
//     where it is on and off.
//
// While it is out of service every scan is refused with outOfService. Cards lists what a presenter
// scans, with what the reader then shows.
package standin

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"strings"
	"sync"
	"time"
	"unicode/utf8"
)

// Options say what the stand-in plays as it starts, and how it serves. The fields that say what it
// plays make the scene named started, which Play replaces with a named one.
type Options struct {
	// Device is set to play a device, which opens sessions, and is a door otherwise.
	Device bool
	// OnAndOff is set for a device whose sessions end when the member scans off or presses Done, and
	// is on only otherwise, where a scan extends the session.
	OnAndOff bool
	// Seconds is how long an allowed answer leaves the latch on. A door sends 0 when it is left out,
	// as the server does, and the reader holds its latch for the time in its own settings.
	Seconds int
	// Screen is the waiting screen the state read sends, and nil to send none.
	Screen *Screen
	// OutOfService is the reason, in words, while what it plays is out of service, and empty while in
	// service.
	OutOfService string
	Log          *slog.Logger
	// Now is the clock, which a test can set.
	Now func() time.Time

	// Releases is a folder of releases, one folder for each version holding its program and its
	// statement, and Offers is the version the stand-in names for every reader. Empty names none.
	Releases string
	Offers   string
	// SetUpLink is the start of the link a reader shows with its one-time code, such as
	// http://192.0.2.1:8080, and CodeSeconds how long a code is good for.
	SetUpLink   string
	CodeSeconds int

	// Name is the key's name in the state read, and ExpectedEvery how often the server expects to
	// hear from the key, in seconds, with 0 sent as null.
	Name          string
	ExpectedEvery int
	// RefuseCaller refuses every keyed call as the server refuses a caller: permissionMissing, where
	// the state read answers with no permission and the check is refused, addressBlocked, or
	// overLimit. Empty refuses none.
	RefuseCaller string
}

// Screen is a waiting screen: a layout's name and its values, in order. A value is one line of text.
type Screen struct {
	Layout string
	Values []Value
}

// Value is one named value of a screen.
type Value struct {
	Name string
	Text string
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
		{"note", "This screen is"},
		{"note2", "from the stand-in"},
		{"note3", "server"},
	}}
}

func DeviceScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{"heading", Heading},
		{"name", "Bench laser"},
		{"state", "Free"},
		{"needs", "Needs Laser Basics"},
		{"note", "From the stand-in server"},
	}}
}

func ClassInSession() *Screen {
	return &Screen{Layout: "classInSession", Values: []Value{
		{"heading", Heading},
		{"title", "Laser Basics"},
		{"line", "Class in session until 9 pm"},
		{"note", "From the stand-in server"},
	}}
}

// Server answers the reader's calls.
type Server struct {
	o Options
	// started is the scene its options describe.
	started Scene

	mu          sync.Mutex
	play        Scene
	session     *session
	count       int
	lastVersion string
	readers     map[string]*heard
	enrolments  map[string]*enrolment
}

type session struct {
	id     string
	person string
	ends   time.Time
}

// New makes a Server, playing the scene its options describe.
func New(o Options) *Server {
	if o.Name == "" {
		o.Name = "Stand-in reader"
	}
	if o.Now == nil {
		o.Now = time.Now
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.CodeSeconds <= 0 {
		o.CodeSeconds = 600
	}
	started := o.started()
	return &Server{o: o, started: started, play: started, readers: map[string]*heard{}, enrolments: map[string]*enrolment{}}
}

// Play plays the named scene from now on, from start: any session the last scene had is forgotten.
// The scene started is the one the options describe. A name that is no scene changes nothing, and is
// answered with an error that lists the scenes.
func (s *Server) Play(name string) error { return s.playBy(name, "asked") }

func (s *Server) playBy(name, by string) error {
	scene := s.started.copied()
	if name != scene.Name {
		found, err := FindScene(name)
		if err != nil {
			s.o.Log.Info("no scene by that name, so nothing changed", "scene", name, "by", by)
			return err
		}
		scene = found
	}
	s.mu.Lock()
	s.play, s.session = scene, nil
	s.mu.Unlock()
	s.o.Log.Info("the stand-in plays a scene", "scene", scene.Name, "by", by)
	return nil
}

// Playing is the scene it plays now.
func (s *Server) Playing() Scene {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.play.copied()
}

// SetOutOfService marks what the stand-in plays out of service with a reason, or back in service with
// none.
func (s *Server) SetOutOfService(why string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.play.OutOfService = why
	s.o.Log.Info("the stand-in's service changed", "inService", why == "")
}

// ToggleService marks what the stand-in plays out of service if it is in service, and back otherwise.
func (s *Server) ToggleService() {
	s.mu.Lock()
	why := ""
	if s.play.OutOfService == "" {
		why = "Marked out of service at the stand-in"
	}
	s.mu.Unlock()
	s.SetOutOfService(why)
}

// RefuseCallers refuses every keyed call from now on as the server refuses a caller, with
// permissionMissing, addressBlocked or overLimit, or stops refusing with an empty code.
func (s *Server) RefuseCallers(code string) error {
	switch code {
	case "", "permissionMissing", "addressBlocked", "overLimit":
	default:
		return fmt.Errorf("%q is not permissionMissing, addressBlocked or overLimit", code)
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	s.play.RefuseCaller = code
	s.o.Log.Info("the stand-in's refusal of callers changed", "refuseCaller", code)
	return nil
}

// checkPattern is the access check's route.
const checkPattern = "POST /api/v1/access/check"

// Handler answers the reader's calls.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc(checkPattern, s.keyed(s.check))
	mux.HandleFunc("POST /api/v1/access/sessions/{id}/end", s.keyed(s.end))
	mux.HandleFunc("GET /api/v1/integrationKeys/current", s.keyed(s.state))
	mux.HandleFunc("PUT /api/v1/integrations/self/health", s.keyed(s.health))
	mux.HandleFunc("GET /api/v1/readers/release", s.keyed(s.release))
	mux.HandleFunc("GET /api/v1/readers/releases/{version}/{file}", s.keyed(s.releaseFile))
	mux.HandleFunc("POST /api/v1/readers/enrolments", s.begin)
	mux.HandleFunc("POST /api/v1/readers/enrolments/{code}/claim", s.claim)
	s.pages(mux)
	return stamped(mux)
}

// stamped gives every answer the headers the server gives: no-store, and an id for the call.
func stamped(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		id := make([]byte, 8)
		_, _ = rand.Read(id)
		w.Header().Set("Cache-Control", "no-store")
		w.Header().Set("MH-Request-Id", "standIn-"+hex.EncodeToString(id))
		next.ServeHTTP(w, r)
	})
}

// PagesHandler answers only the bench's two pages, the readers heard from and the page a phone opens
// to approve a one-time code, for a plain port that a phone can open without trusting the stand-in's
// certificate. It never answers the API, so no key travels on it.
func (s *Server) PagesHandler() http.Handler {
	mux := http.NewServeMux()
	s.pages(mux)
	return mux
}

// answer is the access check's answer: every field in every answer.
type answer struct {
	Allowed   bool   `json:"allowed"`
	Reason    string `json:"reason"`
	Line1     string `json:"line1"`
	Line2     string `json:"line2"`
	SessionID string `json:"sessionId"`
	Seconds   int    `json:"seconds"`
}

// words are the server's words for the reasons of its first slice, and the stand-in's own, each line
// at most 20 characters, for the refusals a bench tries that the server has not yet.
var words = map[string][2]string{
	"credentialUnknown":    {"Code not known", "Ask for a new one"},
	"suspended":            {"Access suspended", "Ask an admin"},
	"noMembership":         {"No membership", "Join to use this"},
	"membershipPending":    {"Not a member yet", "Finish joining"},
	"membershipLapsed":     {"Dues not paid", "Pay to use this"},
	"membershipPaused":     {"Membership paused", "Resume to use this"},
	"badgeExpired":         {"Code too old", "Show the badge again"},
	"badgeReplayed":        {"Code already used", "Wait for a new code"},
	"enrollmentRevoked":    {"Phone not enrolled", "Set it up again"},
	"outsideHours":         {"Outside your hours", "Check your plan"},
	"passNotValidNow":      {"Pass not valid now", "Check the class time"},
	"passNotValidHere":     {"Pass not valid here", "Use your class door"},
	"ruleDenied":           {"Not allowed", "Ask a volunteer"},
	"certificationMissing": {"Not certified", "Take Laser Basics"},
	"certificationExpired": {"Certificate expired", "Take Laser Basics"},
	"ageLimit":             {"Age limit", "Members 18 and over"},
	"guardianRequired":     {"Guardian needed", "Come with a guardian"},
	"agreementMissing":     {"Agreement needed", "Sign the waiver"},
	"outOfService":         {"Out of service", "Back soon"},
	"inUse":                {"In use", "Wait till it is free"},
}

func refusal(reason string, bare bool) answer {
	refused := answer{Reason: reason}
	if !bare {
		said, ok := words[reason]
		if !ok {
			said = [2]string{"Not allowed", "Refused at the bench"}
		}
		refused.Line1, refused.Line2 = said[0], said[1]
	}
	return refused
}

// callerRefusals are the server's refusals of a caller that the stand-in can give.
var callerRefusals = map[string]int{
	"permissionMissing": http.StatusForbidden,
	"addressBlocked":    http.StatusForbidden,
	"overLimit":         http.StatusTooManyRequests,
	"malformed":         http.StatusBadRequest,
	"requestTooLarge":   http.StatusRequestEntityTooLarge,
	"noCredential":      http.StatusUnauthorized,
}

// refuseCaller answers a refusal of the caller in the server's shape.
func refuseCaller(w http.ResponseWriter, code string, fields map[string]string) {
	status, ok := callerRefusals[code]
	if !ok {
		status, code = http.StatusInternalServerError, "unexpected"
	}
	if code == "overLimit" {
		w.Header().Set("Retry-After", "30")
	}
	if fields == nil {
		fields = map[string]string{}
	}
	body := map[string]any{"error": map[string]any{"code": code, "message": "Refused by the stand-in server", "devMessage": "the stand-in refused this call as the server would", "fields": fields}}
	if code == "permissionMissing" {
		body["error"].(map[string]any)["permission"] = "access.check.start"
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(body)
}

func (s *Server) check(w http.ResponseWriter, r *http.Request, version string) {
	credential, fields := readCheck(w, r)
	if fields != nil {
		refuseCaller(w, "malformed", fields)
		return
	}
	if name, ok := strings.CutPrefix(credential, SceneCard); ok {
		reply(w, s.sceneCard(name))
		return
	}
	play := s.Playing()
	if play.Silent {
		hold(w, r)
		return
	}
	if code, ok := strings.CutPrefix(credential, "caller-"); ok {
		if _, known := callerRefusals[code]; known {
			s.o.Log.Info("access check refused as a caller", "code", code, "readerVersion", version)
			refuseCaller(w, code, nil)
			return
		}
	}
	if refusesChecks(r, play) {
		refuseCaller(w, "permissionMissing", nil)
		return
	}
	s.mu.Lock()
	given := s.decide(credential)
	s.mu.Unlock()
	s.o.Log.Info("access check", "allowed", given.Allowed, "reason", given.Reason, "session", given.SessionID, "readerVersion", version)
	reply(w, given)
}

// sceneCard plays the scene a scene card names, and answers a refusal whose two lines say so: a scene
// card never switches a latch on. A name that is no scene is refused as such.
func (s *Server) sceneCard(name string) answer {
	if err := s.playBy(name, "a scene card"); err != nil {
		return answer{Reason: "sceneUnknown", Line1: UnknownScene[0], Line2: UnknownScene[1]}
	}
	return answer{Reason: "sceneChanged", Line1: s.Playing().Title, Line2: SceneChanged}
}

// holdFor is the longest a silent scene holds a call before it cuts it off.
const holdFor = 30 * time.Second

// hold answers nothing, as a server that does not answer: it waits until the caller gives up, or
// holdFor, and cuts the call off.
func hold(w http.ResponseWriter, r *http.Request) {
	select {
	case <-r.Context().Done():
	case <-time.After(holdFor):
	}
	panic(http.ErrAbortHandler)
}

// readCheck reads the check's body as the server does: one object with credential, of 1 to 512
// characters, and action, which is start, and nothing else. Where it is not so, it answers the fields
// at fault.
func readCheck(w http.ResponseWriter, r *http.Request) (string, map[string]string) {
	var sent map[string]json.RawMessage
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<14)).Decode(&sent); err != nil {
		return "", map[string]string{"": "the body is not one JSON object"}
	}
	fields := map[string]string{}
	for name := range sent {
		if name != "credential" && name != "action" {
			fields[name] = "this field is not named by the contract"
		}
	}
	var credential, action string
	if json.Unmarshal(sent["credential"], &credential) != nil || credential == "" || utf8.RuneCountInString(credential) > 512 {
		fields["credential"] = "text of 1 to 512 characters"
	}
	if json.Unmarshal(sent["action"], &action) != nil || action != "start" {
		fields["action"] = "start, the one value"
	}
	if len(fields) > 0 {
		return "", fields
	}
	return credential, nil
}

// refusesChecks says whether the key may not make the check: the key notReader, or every key while
// the scene refuses the permission.
func refusesChecks(r *http.Request, play Scene) bool {
	return r.Header.Get("MH-Integration-Key") == "notReader" || play.RefuseCaller == "permissionMissing"
}

// decide answers one scan in the scene playing. The person is the scanned text, which is enough for a
// stand-in.
func (s *Server) decide(credential string) answer {
	now, play := s.o.Now(), s.play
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
	case credential == "overdue" && !play.Device:
		return answer{Allowed: true, Line1: play.Member, Line2: "Payment overdue", Seconds: play.Seconds}
	case play.OutOfService != "":
		refused := refusal("outOfService", false)
		refused.Line2 = play.OutOfService
		return refused
	case play.Refuses != "" && credential != AllowCard:
		return refusal(play.Refuses, false)
	case !play.Device:
		return answer{Allowed: true, Line1: play.Member, Line2: play.Opened, Seconds: play.Seconds}
	case s.session != nil && s.session.person != credential:
		return refusal("inUse", false)
	case s.session != nil && play.OnAndOff:
		id := s.session.id
		s.session = nil
		return answer{Allowed: true, Line1: play.Member, Line2: "Session ended", SessionID: id, Seconds: 0}
	case s.session != nil:
		s.session.ends = now.Add(time.Duration(play.Seconds+60) * time.Second)
		return answer{Allowed: true, Line1: play.Member, Line2: "Session extended", SessionID: s.session.id, Seconds: play.Seconds}
	}
	s.count++
	// The stand-in ends a session itself a minute after its time, since a reader that restarts in the
	// middle of one never says it ended.
	s.session = &session{id: fmt.Sprintf("standIn%d", s.count), person: credential, ends: now.Add(time.Duration(play.Seconds+60) * time.Second)}
	return answer{Allowed: true, Line1: play.Member, Line2: play.Opened, SessionID: s.session.id, Seconds: play.Seconds}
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

// state answers the key's own state as the server does, with inService and its reason added while what
// the stand-in plays is out of service, which the server does not send yet.
func (s *Server) state(w http.ResponseWriter, r *http.Request, _ string) {
	if r.URL.RawQuery != "" {
		refuseCaller(w, "malformed", map[string]string{"": "this call takes no query"})
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.session != nil && s.o.Now().After(s.session.ends) {
		s.session = nil
	}
	play := s.play
	held := []string{"access.check.start"}
	if refusesChecks(r, play) {
		held = []string{}
	}
	var every any
	if play.ExpectedEvery > 0 {
		every = play.ExpectedEvery
	}
	state := map[string]any{"name": s.o.Name, "permissionsHeld": held, "expectedEverySeconds": every, "endsAt": nil,
		"screen": Screen{}}
	if play.OutOfService != "" {
		state["inService"] = false
		state["outOfServiceReason"] = play.OutOfService
	}
	if play.Screen != nil {
		screen := *play.Screen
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

// keyed refuses a call with no key, one whose key is "revoked", and one that sends an Authorization
// header, as the server refuses a key it does not know, and every call while the scene refuses callers
// as blocked or over a limit. The key "notReader" holds no permission to make the check. In a silent
// scene it answers nothing but the access check, which answers a scene card. It hands on the version
// the reader names in its User-Agent, and logs it when it changes.
func (s *Server) keyed(next func(http.ResponseWriter, *http.Request, string)) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		version := s.version(r)
		key := r.Header.Get("MH-Integration-Key")
		play := s.Playing()
		switch {
		case key == "" || key == "revoked" || r.Header.Get("Authorization") != "":
			refuseCaller(w, "noCredential", nil)
			return
		case play.RefuseCaller == "addressBlocked" || play.RefuseCaller == "overLimit":
			refuseCaller(w, play.RefuseCaller, nil)
			return
		case play.Silent && r.Pattern != checkPattern:
			hold(w, r)
			return
		}
		s.heardFrom(r, key, version)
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
