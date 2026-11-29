// Package standin is the stand-in server's handler: it answers the reader's calls as the member system
// does, for a bench with no member system and for the reader's tests. For the access check, the read of
// who is calling and ending a tool's session it answers as the server does, field for field and refusal
// for refusal. It does more where the server does not yet: it plays a class, out of service, a
// demonstration, updates and health reports.
// It is a small test double, never part of the reader, and never guards anything.
//
// It holds one piece of hardware, a reader, as the server holds a hardware record (hardware.go): the
// state read carries it whole, with the screen, the demonstration and the pace inside it, and it is
// set up by a new key its bench page shows to scan, and revoked. With BeforeHardware it
// answers the state read as the server did before hardware, with them at the top and no hardware.
//
// It does two different things, and they are kept apart.
//
// A scene (scenes.go) is the stand-in acting as a real server for one place: a door or a device, its
// waiting screen and its service. The reader asks it about every scan and switches its latch on its
// answer. It starts with the scene its options describe, and plays another when told to by its bench
// page or by a scene card scanned at a reader that is not in a demonstration.
//
// A demonstration is the stand-in telling the reader to act: its state read names one, with when it
// ends, and the reader plays it from internal/demonstration and asks nothing about a scan. It is set by
// Demonstrate, the bench page, or Options.Demonstration, ends by itself at its end, and while it is
// named every access check is answered with the reason demonstration.RefusalCode, as the server does.
//
// A device's session is the server's: the state read names it while it is open, a rescan by its holder
// ends it (on and off) or extends it (on only), another person's scan is refused as in use, and it ends
// by itself at its limit. Ending one is POST at paths.ToolSessions, answered as the server answers it.
//
// What a scene answers, by the scanned text, is the demonstration package's script (Play.Answer), and:
//   - "scene:<name>": plays that scene, and is refused with two lines that name it, so the reader's
//     own screen confirms it. A name that is no scene is refused as such and changes nothing. A scene
//     card never switches a latch on, and never starts a demonstration.
//   - "caller-<code>": that one check is refused as the server refuses a caller: permissionMissing,
//     addressBlocked, addressNotAllowed, overLimit, malformed, requestTooLarge or noCredential.
//
// Cards lists what a presenter scans, with what the reader then shows.
package standin

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"slices"
	"strings"
	"sync"
	"time"
	"unicode/utf8"

	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/paths"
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
	// statement, and Offers is the version the stand-in orders every reader to run, in the hardware's
	// release in the state read, as the server does. Empty orders none.
	Releases string
	Offers   string
	// Address is the address a reader reaches the stand-in's API at, such as https://localhost:8443,
	// which its set-up page puts after the key. Empty puts none.
	Address string

	// Name is the key's name in the state read, and ExpectedEvery how often the server expects to
	// hear from the key, in seconds, with 0 sent as null.
	Name          string
	ExpectedEvery int
	// RefuseCaller refuses every keyed call as the server refuses a caller: permissionMissing, where
	// the state read answers with no permission and the check is refused, addressBlocked,
	// addressNotAllowed or overLimit. Empty refuses none.
	RefuseCaller string

	// Place is the name of the place the hardware is at. Left empty, it is the place the scene's
	// waiting screen names, and where that names none the hardware is nowhere.
	Place string
	// BeforeHardware answers the state read as the server did before hardware: no hardware, and the
	// screen, the demonstration and expectedEverySeconds at the top.
	BeforeHardware bool
	// Names is which of the server's names the state read and the hardware are answered in. Left
	// out, it is DefaultNames, the real server's.
	Names Names

	// NoHooks holds back the hook the stand-in otherwise posts to each reader whenever what its state
	// read says changes, to show a change arriving by the heartbeat alone.
	NoHooks bool

	// Demonstration names the demonstration the state read tells the reader to play from the start,
	// for DemonstrationFor, and empty for none. Any name of a demonstration's form is kept, as the
	// server keeps it, so a test can name one the reader does not have.
	Demonstration string
}

// DemonstrationFor is how long a demonstration lasts where nobody says, and LongestDemonstration the
// longest it may be set for, as the server has them.
const (
	DemonstrationFor     = 2 * time.Hour
	LongestDemonstration = 24 * time.Hour
)

// Screen is a waiting screen: a layout's name and its values, in order. A value is one line of text.
type Screen = demonstration.Screen

// Value is one named value of a screen.
type Value = demonstration.Value

// Heading is the heading every stand-in screen carries, so the reader's heading bar does not change
// between them.
const Heading = "Stand-in server"

// Welcome, DeviceScreen and ClassInSession are the stand-in's own screens, which say they are its.
func Welcome() *Screen {
	return &Screen{Layout: "welcome", Values: []Value{
		{Name: "heading", Text: Heading},
		{Name: "place", Text: "Bench"},
		{Name: "link", Text: "https://example.org/stand-in"},
		{Name: "note", Text: "This screen is"},
		{Name: "note2", Text: "from the stand-in"},
		{Name: "note3", Text: "server"},
	}}
}

func DeviceScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{Name: "heading", Text: Heading},
		{Name: "name", Text: "Bench laser"},
		{Name: "state", Text: "Free"},
		{Name: "needs", Text: "Needs Laser Basics"},
		{Name: "note", Text: "From the stand-in server"},
		{Name: "link", Text: "https://example.org/stand-in/laser-basics"},
	}}
}

func ClassInSession() *Screen {
	return &Screen{Layout: "classInSession", Values: []Value{
		{Name: "heading", Text: Heading},
		{Name: "title", Text: "Laser Basics"},
		{Name: "line", Text: "Class in session until 9 pm"},
		{Name: "note", Text: "From the stand-in server"},
	}}
}

// Server answers the reader's calls.
type Server struct {
	o Options
	// started is the scene its options describe.
	started Scene

	mu sync.Mutex
	// play is the scene playing, and script its answers and its session.
	play   Scene
	script *demonstration.Play
	// demonstration is the demonstration the state read names, and empty for none, until ends.
	demonstration string
	ends          time.Time
	// checks counts the access checks it has been sent.
	checks      int
	lastVersion string
	readers     map[string]*heard

	// The hardware: when it was made, every key it has had, those refused, whether it is revoked, and
	// the newest key its bench page made, which the page shows to scan until it is revoked.
	created    time.Time
	known      map[[32]byte]bool
	revoked    map[[32]byte]bool
	keyRevoked bool
	newest     string
	// orderedAt is when the release the stand-in offers was ordered.
	orderedAt time.Time

	// badges are the badges sent before, each refused if it is sent again.
	badges map[string]bool
	// endsHeard are the ends of sessions the stand-in was sent and took, in order.
	endsHeard []EndHeard
	// unlockedUntil is the moment an admin's unlock keeps the hardware unlocked until, whatever scene
	// plays, and zero for none.
	unlockedUntil time.Time
}

// EndHeard is one end of a session the stand-in took: the session's id, the reason and the moment the
// reader gave, or zero where it gave none.
type EndHeard struct {
	Session, Reason string
	EndedAt         time.Time
}

// Ends are the ends of sessions the stand-in took, in order.
func (s *Server) Ends() []EndHeard {
	s.mu.Lock()
	defer s.mu.Unlock()
	return append([]EndHeard(nil), s.endsHeard...)
}

// New makes a Server, playing the scene its options describe, and naming the demonstration they name
// for DemonstrationFor.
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
	if o.Names == NamesDefault {
		o.Names = DefaultNames
	}
	started := o.started()
	s := &Server{o: o, started: started, play: started, script: demonstration.NewPlay(started.Demonstration, "standIn"),
		readers: map[string]*heard{},
		created: o.Now(), known: map[[32]byte]bool{}, revoked: map[[32]byte]bool{}}
	s.orderedAt = s.created
	if o.Demonstration != "" {
		s.demonstration, s.ends = o.Demonstration, o.Now().Add(DemonstrationFor)
	}
	return s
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
	s.play, s.script = scene, demonstration.NewPlay(scene.Demonstration, "standIn")
	s.mu.Unlock()
	s.o.Log.Info("the stand-in plays a scene", "scene", scene.Name, "by", by)
	s.tell("screen", "inService", "unlockedUntil", "demonstration")
	return nil
}

// Playing is the scene it plays now.
func (s *Server) Playing() Scene {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.play.copied()
}

// Demonstrate names a demonstration in the state read for the time given, or for DemonstrationFor
// where it is zero, and at most LongestDemonstration. An empty name ends the one named. A name that is
// no demonstration of the reader's is refused, since an admin is offered only the reader's names.
func (s *Server) Demonstrate(name string, lasts time.Duration) error {
	if name != "" {
		if _, ok := demonstration.Find(name); !ok {
			return fmt.Errorf("there is no demonstration %q: the demonstrations are %s", name, strings.Join(demonstration.Names(), ", "))
		}
	}
	if lasts <= 0 {
		lasts = DemonstrationFor
	}
	lasts = min(lasts, LongestDemonstration)
	defer s.tell("demonstration")
	s.mu.Lock()
	defer s.mu.Unlock()
	s.demonstration, s.ends = name, s.o.Now().Add(lasts)
	if name == "" {
		s.o.Log.Info("the stand-in no longer names a demonstration")
		return nil
	}
	s.o.Log.Info("the stand-in tells the reader to play a demonstration", "demonstration", name, "endsAt", s.ends.UTC().Format(time.RFC3339))
	return nil
}

// Demonstrating is the demonstration the state read names now, and when it ends, or empty for none.
func (s *Server) Demonstrating() (string, time.Time) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.expireDemonstration()
	return s.demonstration, s.ends
}

// expireDemonstration ends a demonstration whose time has passed, as the server does. It is called
// with mu held.
func (s *Server) expireDemonstration() {
	if s.demonstration != "" && !s.o.Now().Before(s.ends) {
		s.o.Log.Info("a demonstration ended by itself at its end", "demonstration", s.demonstration)
		s.demonstration = ""
	}
}

// Checks is how many access checks the stand-in has been sent.
func (s *Server) Checks() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.checks
}

// OpenSession is the id of the session open in the scene playing, and empty for none.
func (s *Server) OpenSession() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.script.Open(s.o.Now())
}

// SetOutOfService marks what the stand-in plays out of service with a reason, or back in service with
// none.
func (s *Server) SetOutOfService(why string) {
	defer s.tell("inService", "outOfServiceReason")
	s.mu.Lock()
	defer s.mu.Unlock()
	s.play.OutOfService, s.script.OutOfService = why, why
	s.o.Log.Info("the stand-in's service changed", "inService", why == "")
}

// Unlock keeps the hardware unlocked until the moment given, as an admin's unlock on the server does,
// whatever scene plays, and a zero moment locks it again. The state read says the moment as it is, so
// the reader's own clock ends the unlock there.
func (s *Server) Unlock(until time.Time) {
	defer s.tell("unlockedUntil")
	s.mu.Lock()
	defer s.mu.Unlock()
	s.unlockedUntil = until
	s.o.Log.Info("the stand-in's unlock changed", "unlocked", !until.IsZero())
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
// permissionMissing, addressBlocked, addressNotAllowed or overLimit, or stops refusing with an empty
// code.
func (s *Server) RefuseCallers(code string) error {
	switch code {
	case "", "permissionMissing", "addressBlocked", "addressNotAllowed", "overLimit":
	default:
		return fmt.Errorf("%q is not permissionMissing, addressBlocked, addressNotAllowed or overLimit", code)
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	s.play.RefuseCaller = code
	s.o.Log.Info("the stand-in's refusal of callers changed", "refuseCaller", code)
	return nil
}

// checkPattern is the access check's route.
const checkPattern = "POST " + paths.Check

// Handler answers the reader's calls.
func (s *Server) Handler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc(checkPattern, s.keyed(s.check))
	mux.HandleFunc("POST "+paths.ToolSessions+"{id}"+paths.ToolSessionEndSuffix, s.keyed(s.end))
	// The server answers a method its path does not take as no such operation: 404 notFound.
	mux.HandleFunc(paths.ToolSessions+"{id}"+paths.ToolSessionEndSuffix, func(w http.ResponseWriter, _ *http.Request) {
		refuseCaller(w, "notFound", nil)
	})
	mux.HandleFunc("GET "+paths.State, s.keyed(s.state))
	mux.HandleFunc("PUT "+paths.Health, s.keyed(s.health))
	mux.HandleFunc("GET "+paths.ReleaseFiles+"{version}"+paths.StatementSuffix, s.keyed(s.releaseFile))
	mux.HandleFunc("GET "+paths.ReleaseFiles+"{version}"+paths.ProgramSuffix, s.keyed(s.releaseFile))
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

// PagesHandler answers only the bench's pages, for a plain port that a phone can open without trusting
// the stand-in's certificate: the presenter's page, the readers heard from, and the page that shows the
// bench reader's key to scan. It never answers the API. The key that page shows is a stand-in's, for a
// bench only.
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

// callerRefusals are the server's refusals of a caller that the stand-in can give.
var callerRefusals = map[string]int{
	"permissionMissing": http.StatusForbidden,
	"addressBlocked":    http.StatusForbidden,
	"addressNotAllowed": http.StatusForbidden,
	"overLimit":         http.StatusTooManyRequests,
	"malformed":         http.StatusBadRequest,
	"requestTooLarge":   http.StatusRequestEntityTooLarge,
	"noCredential":      http.StatusUnauthorized,
}

// refuseCaller answers a refusal of the caller in the server's shape.
func refuseCaller(w http.ResponseWriter, code string, fields map[string]string) {
	status, ok := callerRefusals[code]
	if code == "notFound" {
		status, ok = http.StatusNotFound, true
	}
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
		body["error"].(map[string]any)["permission"] = "access.access.check"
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
	s.mu.Lock()
	s.checks++
	s.expireDemonstration()
	demonstrating := s.demonstration
	s.mu.Unlock()
	if demonstrating != "" {
		s.o.Log.Info("access check answered as one made in a demonstration", "demonstration", demonstrating, "readerVersion", version)
		reply(w, answer{Reason: demonstration.RefusalCode, Line1: demonstration.InDemonstration[0], Line2: demonstration.InDemonstration[1]})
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
	given, isBadge := s.badge(credential)
	if !isBadge {
		given = answer(s.script.Answer(credential, s.o.Now()))
	}
	s.mu.Unlock()
	if given.Reason == "outOfService" && play.OutOfService != "" {
		given.Line2 = OutOfServiceLine(play.OutOfService)
	}
	s.o.Log.Info("access check", "allowed", given.Allowed, "reason", given.Reason, "session", given.SessionID, "readerVersion", version)
	reply(w, given)
}

// OutOfServiceLine is the second line of the access check's outOfService answer, as the server words
// it: the mark's reason cut to 20 characters, or "Ask an admin" where the reason is blank.
func OutOfServiceLine(why string) string {
	why = strings.TrimSpace(why)
	if why == "" {
		return "Ask an admin"
	}
	if runes := []rune(why); len(runes) > 20 {
		return string(runes[:20])
	}
	return why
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

// endReasons are the reasons the server takes for ending a session.
var endReasons = []string{"done", "timeUp", "idle", "stopped"}

// end ends a session as the server does: a body of reason, one of endReasons, and endedAt, an RFC 3339
// moment or left out for now, and nothing else, or 400 malformed. A session the scene opened is 204 with
// no body, whether it is open or past its limit, and a repeat, or an end of one scanned off, changes
// nothing. Any other id is 404 notFound. The reason is logged, and never anything scanned.
func (s *Server) end(w http.ResponseWriter, r *http.Request, version string) {
	var sent map[string]json.RawMessage
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<14)).Decode(&sent); err != nil {
		refuseCaller(w, "malformed", map[string]string{"": "the body is not one JSON object"})
		return
	}
	fields := map[string]string{}
	for name := range sent {
		if name != "reason" && name != "endedAt" {
			fields[name] = "this field is not named by the contract"
		}
	}
	var reason, moment string
	if json.Unmarshal(sent["reason"], &reason) != nil || !slices.Contains(endReasons, reason) {
		fields["reason"] = "done, timeUp, idle or stopped"
	}
	var endedAt time.Time
	if raw, given := sent["endedAt"]; given {
		var err error
		if err = json.Unmarshal(raw, &moment); err == nil {
			endedAt, err = time.Parse(time.RFC3339Nano, moment)
		}
		if err != nil {
			fields["endedAt"] = "an RFC 3339 moment"
		}
	}
	if len(fields) > 0 {
		refuseCaller(w, "malformed", fields)
		return
	}
	id := r.PathValue("id")
	s.mu.Lock()
	had, repeat := s.script.Had(id)
	if had && !repeat {
		s.script.End(id)
		s.endsHeard = append(s.endsHeard, EndHeard{Session: id, Reason: reason, EndedAt: endedAt})
	}
	s.mu.Unlock()
	if !had {
		s.o.Log.Info("an end of a session not found", "readerVersion", version)
		refuseCaller(w, "notFound", nil)
		return
	}
	s.o.Log.Info("session ended", "session", id, "reason", reason, "repeat", repeat, "readerVersion", version)
	w.WriteHeader(http.StatusNoContent)
}

// state answers the read of who is calling as the server does: the key's name and permissions, and the
// hardware the key stands for, whole, with its screen, its demonstration, its service and its place
// inside it, and how often it expects to hear from the reader at the top. The hardware also says until
// when the door is kept unlocked, unlockedUntil, null but in a scene that keeps it unlocked or under an
// unlock not yet ended. With
// BeforeHardware it answers as the server did before hardware, with those at the top and no hardware,
// and never says the door is unlocked.
func (s *Server) state(w http.ResponseWriter, r *http.Request, version string) {
	if r.URL.RawQuery != "" {
		refuseCaller(w, "malformed", map[string]string{"": "this call takes no query"})
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	s.expireDemonstration()
	play := s.play
	held := []string{"access.access.check", "access.toolSession.end"}
	if refusesChecks(r, play) {
		held = []string{}
	}
	shown := map[string]any{"screen": Screen{}, "demonstration": nil}
	every := play.ExpectedEvery
	if s.demonstration != "" {
		shown["demonstration"] = map[string]string{"name": s.demonstration, "endsAt": s.ends.UTC().Format(time.RFC3339)}
		if every == 0 {
			every = demoPace
		}
	}
	if play.OutOfService != "" {
		shown["inService"] = false
		shown["outOfServiceReason"] = play.OutOfService
	}
	if screen := s.script.Waiting(s.o.Now()); screen != nil {
		shown["screen"] = *screen
	}
	state := map[string]any{"name": s.o.Name, "permissionsHeld": held}
	state[s.o.Names.keyEnds()] = nil
	if s.o.BeforeHardware {
		state["expectedEverySeconds"] = nil
		if every > 0 {
			state["expectedEverySeconds"] = every
		}
		for name, value := range shown {
			state[name] = value
		}
		reply(w, state)
		return
	}
	if every > 0 {
		shown["expectedEverySeconds"] = every
	}
	shown["unlockedUntil"] = nil
	switch {
	case play.UnlockedFor > 0:
		shown["unlockedUntil"] = s.o.Now().Add(play.UnlockedFor).UTC().Format(time.RFC3339)
	case s.unlockedUntil.After(s.o.Now()):
		shown["unlockedUntil"] = s.unlockedUntil.UTC().Format(time.RFC3339)
	}
	state["hardware"] = s.hardwareRecord(version, shown)
	state["expectedEverySeconds"] = nil
	if s.o.Names != NamesPlaceAndHeartbeat {
		pace := 30
		if every > 0 {
			pace = every
		}
		delete(state, "expectedEverySeconds")
		state[s.o.Names.pace()] = pace
	}
	reply(w, state)
}

// keyed refuses a call with no key, one whose key is "revoked" or that the hardware no longer has, and
// one that sends an Authorization header, as the server refuses a key it does not know, and every call while the scene refuses callers
// as blocked or over a limit. The key "notReader" holds no permission to make the check. In a silent
// scene it answers nothing but the access check, which answers a scene card. It hands on the version
// the reader names in its User-Agent, and logs it when it changes.
func (s *Server) keyed(next func(http.ResponseWriter, *http.Request, string)) http.HandlerFunc {
	return func(w http.ResponseWriter, r *http.Request) {
		version := s.version(r)
		key := r.Header.Get("MH-Integration-Key")
		play := s.Playing()
		s.mu.Lock()
		refused := key != "" && s.keyRefused(key)
		s.mu.Unlock()
		switch {
		case key == "" || key == "revoked" || refused || r.Header.Get("Authorization") != "":
			refuseCaller(w, "noCredential", nil)
			return
		case play.RefuseCaller == "addressBlocked" || play.RefuseCaller == "addressNotAllowed" || play.RefuseCaller == "overLimit":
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
