package standin

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"html/template"
	"net/http"
	"time"

	qrcode "github.com/skip2/go-qrcode"
)

// The stand-in holds one piece of hardware, the bench's reader, as the server holds a hardware record:
// its key, and whether it is revoked. Any key the stand-in has not refused stands for it, as the bench
// reader's key stands for a sample record on the server.
//
// Setting the hardware up at its bench page makes a key of the server's form, as the server's Hardware
// page does, and shows it with the stand-in's address to scan: every key the stand-in knew before is
// refused from then on. A reader checks a key it scanned with the read of who is calling, as it reads
// its state with any key. Revoking the hardware refuses every key until it is set up again.

// keyLetters are what a key's two parts are made of: letters and digits.
const keyLetters = "0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz"

// HardwareName is the name of the stand-in's one piece of hardware.
const HardwareName = "Bench reader"

func digest(key string) [sha256.Size]byte { return sha256.Sum256([]byte(key)) }

// newKey makes a key of the server's form: mhk_, 12 letters and digits, an underscore, and 32 letters
// and digits.
func newKey() string {
	part := func(n int) string {
		random := make([]byte, n)
		_, _ = rand.Read(random)
		for i := range random {
			random[i] = keyLetters[int(random[i])%len(keyLetters)]
		}
		return string(random)
	}
	return "mhk_" + part(12) + "_" + part(32)
}

// SetUp makes a new key for the stand-in's hardware, as setting it up or up again does on the server's
// Hardware page, and answers it. Every key the hardware had before is refused from then on, and a
// revoked hardware works again with the new key.
func (s *Server) SetUp() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	for known := range s.known {
		s.revoked[known] = true
	}
	key := newKey()
	s.known[digest(key)] = true
	s.newest, s.keyRevoked = key, false
	s.o.Log.Info("the stand-in's hardware has a new key, and every earlier key is refused")
	return key
}

// Scanned is a key as the stand-in's set-up page shows it to be scanned: the key, then one space and
// the address a reader reaches the stand-in at, where its options give one, and the key alone where
// they do not. The stand-in never guesses its own address.
func (s *Server) Scanned(key string) string {
	if s.o.Address == "" || key == "" {
		return key
	}
	return key + " " + s.o.Address
}

// Revoke refuses every key the hardware has, as revoking it does on the server, until it is set up
// again.
func (s *Server) Revoke() {
	s.mu.Lock()
	defer s.mu.Unlock()
	s.keyRevoked, s.newest = true, ""
	s.o.Log.Info("the stand-in's hardware is revoked, and every key it had is refused")
}

// HardwareState is the hardware's state as the server derives it: revoked, or working.
func (s *Server) HardwareState() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.hardwareState()
}

func (s *Server) hardwareState() string {
	if s.keyRevoked {
		return "revoked"
	}
	return "working"
}

// keyRefused says whether a key is one the stand-in refuses: every key while the hardware is revoked,
// and every key it knew before it was last set up. It is called with mu held.
func (s *Server) keyRefused(key string) bool {
	return s.keyRevoked || s.revoked[digest(key)]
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
	// kind, and when the key runs out is endsAt.
	NamesExpectedEvery
	// NamesHeartbeatInterval is the real server's: NamesExpectedEvery with the pace as
	// heartbeatIntervalSeconds, the hardware's type under type, and the key's expiresAt. The hardware also carries area, null, and inService and outOfServiceReason always.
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

// pace is the top-level name of the pace, keyEnds of when the key runs out, and hardwareType of the
// hardware's type.
func (n Names) pace() string         { return n.pick("expectedEverySeconds", "heartbeatIntervalSeconds") }
func (n Names) keyEnds() string      { return n.pick("endsAt", "expiresAt") }
func (n Names) hardwareType() string { return n.pick("kind", "type") }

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
	// A device is located at a tool, as the server says of a reader on a machine, and a door in an area.
	var place any
	if name := s.placeName(); name != "" {
		where, id := "area", "area_standIn"
		if s.play.Device {
			where, id = "tool", "tool_standIn"
		}
		place = map[string]string{"kind": where, "id": id, "name": name}
		if !old {
			place = map[string]string{"type": where, "id": id, "name": name}
		}
	}
	every := 30
	if value, ok := shown["expectedEverySeconds"].(int); ok {
		every = value
	}
	record := map[string]any{
		"id": "hw_standIn", "name": HardwareName, "createdAt": s.created.UTC().Format(time.RFC3339), s.o.Names.hardwareType(): "reader",
		"place": place, "state": s.hardwareState(),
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
	// The release the reader is ordered to run, as the server names it, or null.
	var ordered any
	if s.o.Offers != "" {
		ordered = map[string]string{"version": s.o.Offers, "orderedAt": s.orderedAt.UTC().Format(time.RFC3339)}
	}
	record["release"] = ordered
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
<style>body{font:18px/1.4 sans-serif;margin:24px;max-width:28em}code{font-size:18px;overflow-wrap:anywhere}img{width:100%;max-width:320px;image-rendering:pixelated}button{font-size:18px;padding:10px 20px}</style>
</head><body>
<h1>Set up the bench reader</h1>
{{if .Key}}<p>Hold this up to the reader's scanner. It is the reader's key: it works until the hardware is set up again or revoked.</p>
<p><img src="data:image/png;base64,{{.Picture}}" alt="The key as a QR code"></p>
<p><code>{{.Scanned}}</code></p>
{{if .Address}}<p>The key carries this server's address, so a reader that belongs to no server yet takes this server as its own.</p>
{{else}}<p>The key carries no server's address, since the stand-in was not told the address a reader reaches it at: start it with <code>-address</code>. A reader takes it only where its server is set.</p>{{end}}
<p>A reader whose key works does not take it. Set it up again or revoke it first.</p>
{{else}}<p>No key is shown. Set up the hardware on the bench page to make one.</p>{{end}}
<p><a href="/bench">Back to the bench page</a></p>
<p><small>This page is the stand-in server's, for a bench only. Anyone on the network can open it, and the key it shows is a stand-in's.</small></p>
</body></html>
`))

// hardwarePages adds the bench's pages for the hardware: setting it up, which shows its new key as text
// and as a QR code for a phone or a screen to hold up to the scanner, and revoking it.
func (s *Server) hardwarePages(mux *http.ServeMux) {
	mux.HandleFunc("POST /bench/hardware", func(w http.ResponseWriter, r *http.Request) {
		s.SetUp()
		http.Redirect(w, r, "/bench/hardware", http.StatusSeeOther)
	})
	mux.HandleFunc("GET /bench/hardware", func(w http.ResponseWriter, _ *http.Request) {
		s.mu.Lock()
		key := s.newest
		s.mu.Unlock()
		var picture string
		scanned := s.Scanned(key)
		if key != "" {
			png, err := qrcode.Encode(scanned, qrcode.Medium, 320)
			if err == nil {
				picture = base64.StdEncoding.EncodeToString(png)
			}
		}
		w.Header().Set("Content-Type", "text/html; charset=utf-8")
		w.Header().Set("Cache-Control", "no-store")
		_ = hardwarePage.Execute(w, map[string]any{"Key": key, "Scanned": scanned, "Address": s.o.Address, "Picture": picture})
	})
	mux.HandleFunc("POST /bench/revoke", func(w http.ResponseWriter, r *http.Request) {
		s.Revoke()
		http.Redirect(w, r, "/bench", http.StatusSeeOther)
	})
}
