package standin

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"html/template"
	"net"
	"net/http"
	"regexp"
	"time"

	qrcode "github.com/skip2/go-qrcode"

	"makerhome/referenceReader/internal/paths"
)

// The stand-in holds one piece of hardware, the bench's reader, as the server holds a hardware record:
// its key, a set-up code waiting for it, and whether it is revoked. Any key the stand-in has not
// refused stands for it, as the bench reader's key stands for a sample record on the server.
//
// Adding hardware at its bench page makes a set-up code, good once and for SetUpFor, and any earlier
// code stops working. A reader hands the code to POST /api/v1/hardwareKeys, with no key, and is given a
// new key, once: every key the stand-in knew before is refused from then on. Revoking the hardware
// refuses every key until a new code is handed in. A code is told apart by its form, which is the
// server's: SetUpPrefix and 12 of setUpLetters.

// SetUpFor is how long a set-up code is good for, as the server has it.
const SetUpFor = 10 * time.Minute

// SetUpPrefix is how a set-up code begins, and setUpLetters what its 12 are made of: capitals and
// digits with 0, 1, I, L, O and U left out.
const (
	SetUpPrefix  = "mhs_"
	setUpLetters = "23456789ABCDEFGHJKMNPQRSTVWXYZ"
)

var setUpForm = regexp.MustCompile(`^mhs_[2-9A-HJKMNP-TV-Z]{12}$`)

// HardwareName is the name of the stand-in's one piece of hardware.
const HardwareName = "Bench reader"

// wrongCodesPerMinute is how many codes the stand-in refuses from one address in a minute before it
// answers that address over its limit, as the server counts wrong codes by address.
const wrongCodesPerMinute = 10

// waitingCode is a set-up code the hardware waits on.
type waitingCode struct {
	code string
	ends time.Time
}

// wrongCodes counts the codes refused from one address since a moment.
type wrongCodes struct {
	since time.Time
	count int
}

func digest(key string) [sha256.Size]byte { return sha256.Sum256([]byte(key)) }

// newSetUpCode makes a set-up code of the server's form.
func newSetUpCode() string {
	letters := make([]byte, 12)
	random := make([]byte, 12)
	_, _ = rand.Read(random)
	for i := range letters {
		letters[i] = setUpLetters[int(random[i])%len(setUpLetters)]
	}
	return SetUpPrefix + string(letters)
}

// AddHardware makes a set-up code for the stand-in's hardware, as adding hardware or setting it up
// again does on the server, and answers it and when it ends. An earlier code stops working.
func (s *Server) AddHardware() (string, time.Time) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.waiting = &waitingCode{code: newSetUpCode(), ends: s.o.Now().Add(SetUpFor)}
	s.o.Log.Info("the stand-in's hardware waits for a set-up code", "endsAt", s.waiting.ends.UTC().Format(time.RFC3339))
	return s.waiting.code, s.waiting.ends
}

// Scanned is a set-up code as the stand-in's set-up page shows it to be scanned: the code, then one
// space and the address a reader reaches the stand-in at, where its options give one, and the code
// alone where they do not. The stand-in never guesses its own address.
func (s *Server) Scanned(code string) string {
	if s.o.Address == "" || code == "" {
		return code
	}
	return code + " " + s.o.Address
}

// Revoke refuses every key the hardware has, as revoking it does on the server, until a new set-up
// code is handed in.
func (s *Server) Revoke() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.keyRevoked = true
	s.o.Log.Info("the stand-in's hardware is revoked, and every key it had is refused")
}

// HardwareState is the hardware's state as the server derives it: revoked, notSetUp while it waits on a
// code with no key that works, or working.
func (s *Server) HardwareState() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.hardwareState()
}

func (s *Server) hardwareState() string {
	switch {
	case s.keyRevoked && s.waitingCode() != nil:
		return "notSetUp"
	case s.keyRevoked:
		return "revoked"
	}
	return "working"
}

// waitingCode is the code waiting, and nil for none or one that has ended. It is called with mu held.
func (s *Server) waitingCode() *waitingCode {
	if s.waiting != nil && !s.o.Now().Before(s.waiting.ends) {
		s.waiting = nil
	}
	return s.waiting
}

// KeysTaken is how many times a set-up code has been handed in and a key given for it.
func (s *Server) KeysTaken() int {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.keysTaken
}

// keyRefused says whether a key is one the stand-in refuses: every key while the hardware is revoked,
// and every key it knew before a set-up code was last handed in. It is called with mu held.
func (s *Server) keyRefused(key string) bool {
	return s.keyRevoked || s.revoked[digest(key)]
}

// takeCode is setUpHardware: a set-up code handed in, with no key. A code of the server's form that
// is waiting gives a new key, once, and every earlier key is refused. Any other is answered 404 alike,
// and counted against the address it came from.
func (s *Server) takeCode(w http.ResponseWriter, r *http.Request) {
	version := s.version(r)
	address, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		address = r.RemoteAddr
	}
	var sent map[string]json.RawMessage
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 4096)).Decode(&sent); err != nil {
		refuseCaller(w, "malformed", map[string]string{"": "the body is not one JSON object"})
		return
	}
	fields := map[string]string{}
	for name := range sent {
		if name != "code" {
			fields[name] = "this field is not named by the contract"
		}
	}
	var code string
	if json.Unmarshal(sent["code"], &code) != nil {
		fields["code"] = "text"
	}
	if len(fields) > 0 {
		refuseCaller(w, "malformed", fields)
		return
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.o.Now()
	wrong := s.wrong[address]
	if wrong != nil && now.Sub(wrong.since) >= time.Minute {
		wrong = nil
		delete(s.wrong, address)
	}
	if wrong != nil && wrong.count >= wrongCodesPerMinute {
		refuseCaller(w, "overLimit", nil)
		return
	}
	waiting := s.waitingCode()
	if !setUpForm.MatchString(code) || waiting == nil || code != waiting.code {
		if wrong == nil {
			wrong = &wrongCodes{since: now}
			s.wrong[address] = wrong
		}
		wrong.count++
		s.o.Log.Info("a set-up code was refused: unknown, used or ended", "readerVersion", version)
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusNotFound)
		_ = json.NewEncoder(w).Encode(map[string]any{"error": map[string]any{"code": "notFound", "message": "Not found", "devMessage": "no such set-up code", "fields": map[string]string{}}})
		return
	}
	for known := range s.known {
		s.revoked[known] = true
	}
	secret := make([]byte, 24)
	_, _ = rand.Read(secret)
	key := "mhk_" + hex.EncodeToString(secret)
	s.known[digest(key)] = true
	s.waiting, s.keyRevoked = nil, false
	s.keysTaken++
	s.o.Log.Info("a set-up code was handed in, and the hardware has a new key; every earlier key is refused", "readerVersion", version)
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(http.StatusCreated)
	_ = json.NewEncoder(w).Encode(map[string]any{"key": key, "hardware": s.hardwareRecord(version, nil)})
}

// Names is which form of the server's names the stand-in answers in: the real server's, or one of two
// earlier forms a reader still reads, so the reader's tests run against all three.
type Names int

const (
	// NamesDefault is Names left out, which answers in DefaultNames.
	NamesDefault Names = iota
	// NamesPlaceAndHeartbeat has the hardware's place under place with its kind, its states working
	// and cutOff for revoked, saysItIs, and the pace in its heartbeat, with null at the top.
	NamesPlaceAndHeartbeat
	// NamesExpectedEvery has location with its type, the states online and revoked, software,
	// lastSeenAt, and the pace at the top alone, as expectedEverySeconds. The hardware's type is under
	// kind, when its set-up code runs out is setUpEndsAt, and when the key runs out is endsAt.
	NamesExpectedEvery
	// NamesHeartbeatInterval is the real server's: NamesExpectedEvery with the pace as
	// heartbeatIntervalSeconds, the hardware's type under type, setUpExpiresAt, and the key's
	// expiresAt. The hardware also carries area, null, and inService and outOfServiceReason always.
	NamesHeartbeatInterval
)

// DefaultNames is the names the stand-in answers in where its options name none: the real server's.
const DefaultNames = NamesHeartbeatInterval

// NamesCalled finds the names by what a person calls them: placeAndHeartbeat, expectedEvery or
// heartbeatInterval.
func NamesCalled(called string) (Names, bool) {
	names, ok := map[string]Names{
		"placeAndHeartbeat": NamesPlaceAndHeartbeat, "expectedEvery": NamesExpectedEvery, "heartbeatInterval": NamesHeartbeatInterval,
	}[called]
	return names, ok
}

// pace is the top-level name of the pace, keyEnds of when the key runs out, hardwareType of the
// hardware's type and setUpEnds of when its set-up code runs out.
func (n Names) pace() string         { return n.pick("expectedEverySeconds", "heartbeatIntervalSeconds") }
func (n Names) keyEnds() string      { return n.pick("endsAt", "expiresAt") }
func (n Names) hardwareType() string { return n.pick("kind", "type") }
func (n Names) setUpEnds() string    { return n.pick("setUpEndsAt", "setUpExpiresAt") }

func (n Names) pick(before, real string) string {
	if n == NamesHeartbeatInterval {
		return real
	}
	return before
}

// placeName is the name of the place the hardware is at: the options' place, or else the place the
// scene's waiting screen names, and empty for none. It is called with mu held.
func (s *Server) placeName() string {
	if s.o.Place != "" || s.play.Screen == nil {
		return s.o.Place
	}
	for _, value := range s.play.Screen.Values {
		if value.Name == "place" {
			return value.Text
		}
	}
	return ""
}

// hardwareRecord is the hardware as the server's answers carry it, whole, in the stand-in's Names.
// shown is the screen, the demonstration, the pace and the service, which the state read fills in. It
// is called with mu held.
func (s *Server) hardwareRecord(version string, shown map[string]any) map[string]any {
	old := s.o.Names == NamesPlaceAndHeartbeat
	var place any
	if name := s.placeName(); name != "" {
		place = map[string]string{"kind": "area", "id": "area_standIn", "name": name}
		if !old {
			place = map[string]string{"type": "area", "id": "area_standIn", "name": name}
		}
	}
	var setUpEnds any
	if waiting := s.waitingCode(); waiting != nil {
		setUpEnds = waiting.ends.UTC().Format(time.RFC3339)
	}
	every := 30
	if value, ok := shown["expectedEverySeconds"].(int); ok {
		every = value
	}
	record := map[string]any{
		"id": "hw_standIn", "name": HardwareName, "createdAt": s.created.UTC().Format(time.RFC3339), s.o.Names.hardwareType(): "reader",
		"place": place, "state": s.hardwareState(), s.o.Names.setUpEnds(): setUpEnds,
		"heartbeat": map[string]any{"lastHeardAt": s.o.Now().UTC().Format(time.RFC3339), "connected": false, "expectedEverySeconds": every, "quiet": false},
		"saysItIs":  map[string]string{"name": "makerhome-reader", "version": version},
		"screen":    Screen{}, "demonstration": nil, "key": nil, "addedBy": nil,
	}
	// The open session the key opened, as the server names it, or null.
	var session any
	if id, started, ends, open := s.script.Session(s.o.Now()); open {
		session = map[string]string{"id": id, "startedAt": started.UTC().Format(time.RFC3339), "endsAt": ends.UTC().Format(time.RFC3339)}
	}
	record["session"] = session
	if s.o.Names == NamesHeartbeatInterval {
		var why any
		if s.play.OutOfService != "" {
			why = s.play.OutOfService
		}
		record["area"], record["inService"], record["outOfServiceReason"] = nil, s.play.OutOfService == "", why
	}
	for name, value := range shown {
		if name != "expectedEverySeconds" {
			record[name] = value
		}
	}
	if !old {
		record["location"], record["software"], record["lastSeenAt"] = place, record["saysItIs"], s.o.Now().UTC().Format(time.RFC3339)
		record["state"] = map[string]string{"working": "online"}[s.hardwareState()]
		if record["state"] == "" {
			record["state"] = s.hardwareState()
		}
		for _, old := range []string{"place", "saysItIs", "heartbeat"} {
			delete(record, old)
		}
	} else if record["state"] == "revoked" {
		record["state"] = "cutOff"
	}
	return record
}

var hardwarePage = template.Must(template.New("hardware").Parse(`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Set up the bench reader</title>
<style>body{font:18px/1.4 sans-serif;margin:24px;max-width:28em}code{font-size:26px;letter-spacing:1px;overflow-wrap:anywhere}img{width:100%;max-width:320px;image-rendering:pixelated}button{font-size:18px;padding:10px 20px}</style>
</head><body>
<h1>Set up the bench reader</h1>
{{if .Code}}<p>Hold this up to the reader's scanner. It works once, until {{.Ends}}.</p>
<p><img src="data:image/png;base64,{{.Picture}}" alt="The set-up code as a QR code"></p>
<p><code>{{.Scanned}}</code></p>
{{if .Address}}<p>The code carries this server's address, so a reader that belongs to no server yet takes this server as its own. To type it at a reader instead, the code alone works where the reader's server is set: <code>{{.Code}}</code></p>
{{else}}<p>The code carries no server's address, since the stand-in was not told the address a reader reaches it at: start it with <code>-address</code>. A reader takes it only where its server is set.</p>{{end}}
<p>A reader that is set up already does not take it. Revoke it first to set it up again.</p>
{{else}}<p>No set-up code is waiting. Add hardware on the bench page to make one.</p>{{end}}
<p><a href="/bench">Back to the bench page</a></p>
<p><small>This page is the stand-in server's, for a bench only. Anyone on the network can open it.</small></p>
</body></html>
`))

// hardwarePages adds the bench's pages for the hardware: adding it, which shows a set-up code as text
// and as a QR code for a phone or a screen to hold up to the scanner, and revoking it.
func (s *Server) hardwarePages(mux *http.ServeMux) {
	mux.HandleFunc("POST /bench/hardware", func(w http.ResponseWriter, r *http.Request) {
		s.AddHardware()
		http.Redirect(w, r, "/bench/hardware", http.StatusSeeOther)
	})
	mux.HandleFunc("GET /bench/hardware", func(w http.ResponseWriter, _ *http.Request) {
		s.mu.Lock()
		waiting := s.waitingCode()
		var code, ends string
		if waiting != nil {
			code, ends = waiting.code, waiting.ends.Local().Format("15:04")
		}
		s.mu.Unlock()
		var picture string
		scanned := s.Scanned(code)
		if code != "" {
			png, err := qrcode.Encode(scanned, qrcode.Medium, 320)
			if err == nil {
				picture = base64.StdEncoding.EncodeToString(png)
			}
		}
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		_ = hardwarePage.Execute(w, map[string]any{"Code": code, "Scanned": scanned, "Address": s.o.Address, "Ends": ends, "Picture": picture})
	})
	mux.HandleFunc("POST /bench/revoke", func(w http.ResponseWriter, r *http.Request) {
		s.Revoke()
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
}

// hardwareRoutes are the server's calls for hardware that the stand-in answers.
func (s *Server) hardwareRoutes(mux *http.ServeMux) {
	mux.HandleFunc("POST "+paths.HardwareKeys, s.takeCode)
}
