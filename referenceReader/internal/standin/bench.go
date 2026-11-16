package standin

import (
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"html/template"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/release"
)

// heard is what the stand-in knows of one reader: when it last called, from where, the version it
// names, and the health it last reported. A reader is told apart by a digest of its key, and the key is
// never kept or shown.
type heard struct {
	name      string
	address   string
	version   string
	last      time.Time
	reported  bool
	reportAt  time.Time
	faults    []Fault
	lastFault string
}

// Fault is one fault a reader reported.
type Fault struct {
	Code string `json:"code"`
	Part string `json:"part"`
	Text string `json:"text"`
}

// enrolment is a one-time code a reader is waiting on.
type enrolment struct {
	proof    string
	ends     time.Time
	approved bool
	key      string
}

func (s *Server) heardFrom(r *http.Request, key, version string) {
	sum := sha256.Sum256([]byte(key))
	name := hex.EncodeToString(sum[:3])
	address, _, err := net.SplitHostPort(r.RemoteAddr)
	if err != nil {
		address = r.RemoteAddr
	}
	s.mu.Lock()
	defer s.mu.Unlock()
	reader := s.readers[name]
	if reader == nil {
		reader = &heard{name: name}
		s.readers[name] = reader
	}
	reader.address, reader.version, reader.last = address, version, s.o.Now()
	s.known[sum] = true
}

// health records a reader's report of its own health and logs it.
func (s *Server) health(w http.ResponseWriter, r *http.Request, version string) {
	var report struct {
		Version string  `json:"version"`
		Faults  []Fault `json:"faults"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 1<<16)).Decode(&report); err != nil || report.Faults == nil || len(report.Faults) > 32 {
		http.Error(w, "malformed", http.StatusUnprocessableEntity)
		return
	}
	sum := sha256.Sum256([]byte(r.Header.Get("MH-Integration-Key")))
	name := hex.EncodeToString(sum[:3])
	s.mu.Lock()
	reader := s.readers[name]
	reader.reported, reader.reportAt, reader.faults = true, s.o.Now(), report.Faults
	text := describe(report.Faults)
	changed := text != reader.lastFault
	reader.lastFault = text
	s.mu.Unlock()
	if changed {
		s.o.Log.Info("a reader's health changed", "reader", name, "readerVersion", report.Version, "health", text)
	} else {
		s.o.Log.Info("a reader reported its health", "reader", name, "readerVersion", report.Version, "health", text)
	}
	w.WriteHeader(http.StatusNoContent)
}

func describe(faults []Fault) string {
	if len(faults) == 0 {
		return "well"
	}
	var parts []string
	for _, fault := range faults {
		parts = append(parts, fmt.Sprintf("%s %s: %s", fault.Code, fault.Part, fault.Text))
	}
	return strings.Join(parts, "; ")
}

// Offer names the version every reader is told to run, or none.
func (s *Server) Offer(version string) {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.o.Offers = version
}

// release names the version the stand-in offers, or none.
func (s *Server) release(w http.ResponseWriter, _ *http.Request, _ string) {
	s.mu.Lock()
	offers := s.o.Offers
	s.mu.Unlock()
	if offers == "" {
		w.WriteHeader(http.StatusNoContent)
		return
	}
	reply(w, map[string]string{"version": offers})
}

// releaseFile serves a release's program or statement from the folder, with ranges, so that a reader
// on a weak network can go on from where a download was cut.
func (s *Server) releaseFile(w http.ResponseWriter, r *http.Request, version string) {
	asked, file := r.PathValue("version"), r.PathValue("file")
	if s.o.Releases == "" || !release.Numbered(asked) || (file != "program" && file != "statement") {
		http.NotFound(w, r)
		return
	}
	path := filepath.Join(s.o.Releases, asked, file)
	opened, err := os.Open(path)
	if err != nil {
		s.o.Log.Error("a release's file is not there", "file", path)
		http.NotFound(w, r)
		return
	}
	defer opened.Close()
	info, err := opened.Stat()
	if err != nil || !info.Mode().IsRegular() {
		http.NotFound(w, r)
		return
	}
	s.o.Log.Info("a reader is fetching a release", "version", asked, "file", file, "range", r.Header.Get("Range"), "readerVersion", version)
	w.Header().Set("Content-Type", "application/octet-stream")
	http.ServeContent(w, r, file, info.ModTime(), opened)
}

// codeLetters are the letters a reader's one-time code is made of.
const codeLetters = "0123456789ABCDEFGHJKMNPQRSTVWXYZ"

// normal is a code as the stand-in keeps it: capitals, with no dash, and empty where it is not one.
func normal(code string) string {
	code = strings.ToUpper(strings.ReplaceAll(code, "-", ""))
	if len(code) != 8 || strings.Trim(code, codeLetters) != "" {
		return ""
	}
	return code
}

// begin holds a reader's one-time code with the proof of its secret, and answers the link to show.
func (s *Server) begin(w http.ResponseWriter, r *http.Request) {
	var asked struct {
		Code  string `json:"code"`
		Proof string `json:"proof"`
	}
	err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 4096)).Decode(&asked)
	code := normal(asked.Code)
	if err != nil || code == "" || len(asked.Proof) != 64 {
		http.Error(w, "malformed", http.StatusUnprocessableEntity)
		return
	}
	s.mu.Lock()
	if _, taken := s.enrolments[code]; taken {
		s.mu.Unlock()
		http.Error(w, "taken", http.StatusConflict)
		return
	}
	s.enrolments[code] = &enrolment{proof: strings.ToLower(asked.Proof), ends: s.o.Now().Add(time.Duration(s.o.CodeSeconds) * time.Second)}
	s.mu.Unlock()
	s.o.Log.Info("a reader is waiting to be set up with a one-time code", "goodForSeconds", s.o.CodeSeconds, "readerVersion", s.version(r))
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(http.StatusCreated)
	_ = json.NewEncoder(w).Encode(map[string]any{"link": strings.TrimRight(s.o.SetUpLink, "/") + "/setUp/" + code, "seconds": s.o.CodeSeconds})
}

// claim gives the key of an approved code, once, to the holder of its secret. A code that is unknown,
// run out, or claimed with another secret is answered the same way.
func (s *Server) claim(w http.ResponseWriter, r *http.Request) {
	var asked struct {
		Secret string `json:"secret"`
	}
	if err := json.NewDecoder(http.MaxBytesReader(w, r.Body, 4096)).Decode(&asked); err != nil {
		http.Error(w, "malformed", http.StatusUnprocessableEntity)
		return
	}
	proof := sha256.Sum256([]byte(asked.Secret))
	code := normal(r.PathValue("code"))
	s.mu.Lock()
	defer s.mu.Unlock()
	held := s.enrolments[code]
	if held != nil && !s.o.Now().Before(held.ends) {
		delete(s.enrolments, code)
		held = nil
	}
	if held == nil || subtle.ConstantTimeCompare([]byte(hex.EncodeToString(proof[:])), []byte(held.proof)) != 1 {
		http.Error(w, "unknown", http.StatusNotFound)
		return
	}
	if !held.approved {
		w.WriteHeader(http.StatusAccepted)
		return
	}
	delete(s.enrolments, code)
	s.o.Log.Info("a reader took the key a one-time code brought")
	reply(w, map[string]string{"key": held.key})
}

// Approve approves a one-time code as a steward would, and makes the key it brings. It answers
// whether the code was waiting.
func (s *Server) Approve(code string) bool {
	code = normal(code)
	secret := make([]byte, 24)
	_, _ = rand.Read(secret)
	s.mu.Lock()
	defer s.mu.Unlock()
	held := s.enrolments[code]
	if held == nil || !s.o.Now().Before(held.ends) {
		return false
	}
	if !held.approved {
		held.approved, held.key = true, "standIn-"+hex.EncodeToString(secret)
		s.o.Log.Info("a one-time code was approved at the stand-in's page")
	}
	return true
}

// Readers is the readers the stand-in has heard from, as its page shows them.
func (s *Server) Readers() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	now := s.o.Now()
	var names []string
	for name := range s.readers {
		names = append(names, name)
	}
	slices.Sort(names)
	var b strings.Builder
	b.WriteString("Readers the stand-in server has heard from\n\n")
	if len(names) == 0 {
		b.WriteString("None yet.\n\n")
	}
	for _, name := range names {
		reader := s.readers[name]
		fmt.Fprintf(&b, "Reader %s at %s\n  Version: %s\n  Last heard: %s ago\n", name, reader.address, reader.version, now.Sub(reader.last).Round(time.Second))
		switch {
		case !reader.reported:
			b.WriteString("  Health: not reported yet\n")
		case len(reader.faults) == 0:
			fmt.Fprintf(&b, "  Health: well, reported %s ago\n", now.Sub(reader.reportAt).Round(time.Second))
		default:
			fmt.Fprintf(&b, "  Health: %d fault(s), reported %s ago\n", len(reader.faults), now.Sub(reader.reportAt).Round(time.Second))
			for _, fault := range reader.faults {
				fmt.Fprintf(&b, "    %s, %s: %s\n", fault.Code, fault.Part, fault.Text)
			}
		}
		b.WriteString("\n")
	}
	// The codes waiting to be set up, so a bench can be set up with no one looking at the screen. A
	// real server never lists them: a steward reads the code off the reader in front of them.
	var codes []string
	for code, held := range s.enrolments {
		if now.Before(held.ends) && !held.approved {
			codes = append(codes, code)
		}
	}
	slices.Sort(codes)
	if len(codes) > 0 {
		b.WriteString("Codes waiting to be set up (a bench only)\n")
		for _, code := range codes {
			fmt.Fprintf(&b, "  %s-%s  %s/setUp/%s\n", code[:4], code[4:], strings.TrimRight(s.o.SetUpLink, "/"), code)
		}
	}
	return b.String()
}

// Faults is the faults a reader last reported, by the digest the page names it by.
func (s *Server) Faults(name string) ([]Fault, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	reader := s.readers[name]
	if reader == nil || !reader.reported {
		return nil, false
	}
	return append([]Fault(nil), reader.faults...), true
}

// ReaderNamed is the name the page gives the reader with this key.
func ReaderNamed(key string) string {
	sum := sha256.Sum256([]byte(key))
	return hex.EncodeToString(sum[:3])
}

var setUpPage = template.Must(template.New("setUp").Parse(`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Set up a reader</title>
<style>body{font:18px/1.4 sans-serif;margin:24px;max-width:28em}code{font-size:28px;letter-spacing:2px}button{font-size:20px;padding:12px 24px}</style>
</head><body>
<h1>Set up a reader</h1>
{{if .Approved}}<p>Approved. The reader takes its key within a few seconds and shows its waiting screen.</p>
{{else if .Waiting}}<p>The reader is showing this code:</p><p><code>{{.Code}}</code></p>
<p>Check it matches the reader in front of you, then approve it.</p>
<form method="post"><button type="submit">Approve</button></form>
{{else}}<p>This code is not waiting to be set up. It may have run out: the reader shows a new one by itself.</p>{{end}}
<p><small>This page is the stand-in server's, for a bench only.</small></p>
</body></html>
`))

// benchPage is the presenter's page: the demonstrations, one button each, and one to end it; then,
// for a bench, the scenes the stand-in plays as a real server, the buttons for what a scene does not
// say, and the cards to scan for each answer.
var benchPage = template.Must(template.New("bench").Parse(`<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Stand-in server</title>
<style>
body{font:17px/1.4 sans-serif;margin:16px;max-width:44em}
button{font-size:17px;padding:8px 14px;margin:2px 0}
.scene{border:1px solid #888;border-radius:6px;padding:8px 12px;margin:8px 0}
.playing{border:3px solid #000;background:#eee}
.playing button{font-weight:bold}
table{border-collapse:collapse;width:100%}
td{padding:2px 10px 2px 0;vertical-align:top;overflow-wrap:anywhere}
code{font-size:15px}
input[type=text]{font-size:17px;padding:6px;width:100%;max-width:22em;box-sizing:border-box}
</style>
</head><body>
<h1>Stand-in server</h1>
<p>{{if .Demonstrating}}Demonstration now: <strong>{{.DemonstratingTitle}}</strong>, until {{.Ends}}.{{else}}No demonstration. Playing for real: <strong>{{.Playing.Title}}</strong>{{if .Playing.OutOfService}}, out of service ({{.Playing.OutOfService}}){{end}}{{if .Playing.RefuseCaller}}, refusing the reader as {{.Refusing}}{{end}}.{{end}}</p>
<p>The reader asks about every ten seconds, so a change shows on its screen within about that, and a panel takes a few seconds more to draw it.</p>
<h2>Hardware</h2>
<p>{{.HardwareName}}: <strong>{{.HardwareState}}</strong>.{{if .CodeWaiting}} <a href="/bench/hardware">A set-up code is waiting.</a>{{end}}</p>
<p>Adding hardware shows a set-up code to hold up to the reader's scanner. It works once, for ten minutes, and only at a reader that is not set up. Cutting the hardware off refuses its key at once: the reader then says it is not set up, and takes a new code.</p>
<form method="post" action="/bench/hardware" style="display:inline"><button type="submit">Add hardware</button></form>
<form method="post" action="/bench/cutOff" style="display:inline"><button type="submit">Cut off</button></form>
<h2>Demonstrations</h2>
<p>The reader plays a demonstration itself. It never unlocks anything, its screens look like the real ones, and it answers each card from the demonstration and asks the server nothing. It lasts two hours unless you end it.</p>
{{range .Demonstrations}}<form method="post" action="/bench/demonstration" class="scene{{if eq .Name $.Demonstrating}} playing{{end}}">
<input type="hidden" name="name" value="{{.Name}}">
<button type="submit">{{.Title}}</button>{{if eq .Name $.Demonstrating}} Playing now{{end}}
<div>{{.Shows}}</div>
</form>
{{end}}
<form method="post" action="/bench/demonstration"><input type="hidden" name="name" value=""><button type="submit">End the demonstration</button></form>
<h2>For a bench: what the stand-in plays for real</h2>
<p>Outside a demonstration the reader asks the stand-in about every scan and switches its relay on the answer. A scene card does the same as these buttons.</p>
{{range .Scenes}}<form method="post" action="/bench/scene" class="scene{{if eq .Name $.Playing.Name}} playing{{end}}">
<input type="hidden" name="scene" value="{{.Name}}">
<button type="submit">{{.Title}}</button>{{if eq .Name $.Playing.Name}} Playing now{{end}}
<div>{{.Shows}}</div>
<div><small>Card: <code>scene:{{.Name}}</code></small></div>
</form>
{{end}}
<h2>Out of service</h2>
<form method="post" action="/bench/service">
<p><input type="text" name="why" value="{{if .Playing.OutOfService}}{{.Playing.OutOfService}}{{else}}Being looked at{{end}}" aria-label="Why it is out of service"></p>
<button type="submit" name="out" value="yes">Mark out of service</button>
<button type="submit" name="out" value="no">Back in service</button>
</form>
<h2>Refuse the reader itself</h2>
<p>Every question the reader asks is refused, as the server refuses a reader, until you stop it. Scans are not sent meanwhile, so a scene card cannot stop it.</p>
<form method="post" action="/bench/refuse">
<button type="submit" name="code" value="addressBlocked">As blocked</button>
<button type="submit" name="code" value="addressNotAllowed">As outside the building's network</button>
<button type="submit" name="code" value="overLimit">As asking too often</button>
<button type="submit" name="code" value="permissionMissing">As not allowed to check</button>
<button type="submit" name="code" value="">Stop refusing</button>
</form>
<h2>What to scan</h2>
<table>
{{range .Cards}}<tr><td><code>{{.Scan}}</code></td><td>{{.Label}}</td><td>{{.Line1}}{{if .Line2}}, {{.Line2}}{{end}}</td></tr>
{{end}}</table>
<p><a href="/bench/readers">The readers it has heard from</a></p>
<p><small>This page is the stand-in server's, for a bench only. Anyone on the network can open it.</small></p>
</body></html>
`))

// stateWords names each state of the hardware in plain words, for the bench page.
var stateWords = map[string]string{"working": "working", "notSetUp": "not set up, a code waiting", "cutOff": "cut off"}

// refusing names each refusal of the caller in plain words, for the bench page.
var refusing = map[string]string{
	"addressBlocked":    "blocked",
	"addressNotAllowed": "outside the building's network",
	"overLimit":         "asking too often",
	"permissionMissing": "not allowed to check",
}

func (s *Server) pages(mux *http.ServeMux) {
	s.hardwarePages(mux)
	mux.HandleFunc("GET /{$}", func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
	mux.HandleFunc("GET /bench", func(w http.ResponseWriter, _ *http.Request) {
		var cards []Card
		for _, card := range Cards() {
			if card.Group != GroupScenes {
				cards = append(cards, card)
			}
		}
		playing := s.Playing()
		named, ends := s.Demonstrating()
		found, _ := demonstration.Find(named)
		s.mu.Lock()
		hardwareState, codeWaiting := stateWords[s.hardwareState()], s.waitingCode() != nil
		s.mu.Unlock()
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		_ = benchPage.Execute(w, map[string]any{"Playing": playing, "Refusing": refusing[playing.RefuseCaller], "Scenes": Scenes(), "Cards": cards,
			"Demonstrations": demonstration.All(), "Demonstrating": named, "DemonstratingTitle": found.Title, "Ends": ends.Local().Format("15:04"),
			"HardwareName": HardwareName, "HardwareState": hardwareState, "CodeWaiting": codeWaiting})
	})
	mux.HandleFunc("POST /bench/demonstration", func(w http.ResponseWriter, r *http.Request) {
		if err := s.Demonstrate(r.PostFormValue("name"), 0); err != nil {
			http.Error(w, err.Error(), http.StatusNotFound)
			return
		}
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
	mux.HandleFunc("POST /bench/scene", func(w http.ResponseWriter, r *http.Request) {
		if err := s.playBy(r.PostFormValue("scene"), "the bench page"); err != nil {
			http.Error(w, err.Error(), http.StatusNotFound)
			return
		}
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
	mux.HandleFunc("POST /bench/service", func(w http.ResponseWriter, r *http.Request) {
		why := ""
		if r.PostFormValue("out") == "yes" {
			why = strings.Join(strings.Fields(r.PostFormValue("why")), " ")
			if why == "" {
				why = "Being looked at"
			}
			if runes := []rune(why); len(runes) > 100 {
				why = string(runes[:100])
			}
		}
		s.SetOutOfService(why)
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
	mux.HandleFunc("POST /bench/refuse", func(w http.ResponseWriter, r *http.Request) {
		if err := s.RefuseCallers(r.PostFormValue("code")); err != nil {
			http.Error(w, err.Error(), http.StatusBadRequest)
			return
		}
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
	mux.HandleFunc("GET /bench/readers", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		_, _ = w.Write([]byte(s.Readers()))
	})
	show := func(w http.ResponseWriter, code string, approved bool) {
		s.mu.Lock()
		held := s.enrolments[code]
		waiting := held != nil && s.o.Now().Before(held.ends)
		s.mu.Unlock()
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		shown := code
		if len(code) == 8 {
			shown = code[:4] + "-" + code[4:]
		}
		_ = setUpPage.Execute(w, map[string]any{"Code": shown, "Waiting": waiting, "Approved": approved})
	}
	mux.HandleFunc("GET /setUp/{code}", func(w http.ResponseWriter, r *http.Request) {
		show(w, normal(r.PathValue("code")), false)
	})
	mux.HandleFunc("POST /setUp/{code}", func(w http.ResponseWriter, r *http.Request) {
		code := normal(r.PathValue("code"))
		show(w, code, s.Approve(code))
	})
}
