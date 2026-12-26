package standin

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/paths"
)

// stateRead is the stand-in's state read for the bench key, as it sends it.
func stateRead(t *testing.T, s *Server) map[string]any {
	t.Helper()
	request := httptest.NewRequest(http.MethodGet, paths.State, nil)
	request.Header.Set("MH-Integration-Key", "benchKey")
	answered := httptest.NewRecorder()
	s.Handler().ServeHTTP(answered, request)
	var read map[string]any
	if err := json.Unmarshal(answered.Body.Bytes(), &read); err != nil || answered.Code != http.StatusOK {
		t.Fatalf("%d %s: %v", answered.Code, answered.Body, err)
	}
	return read
}

func TestTheStateReadIsTheRealServersByDefault(t *testing.T) {
	s := New(Options{})
	if err := s.Play("frontDoor"); err != nil {
		t.Fatal(err)
	}
	read := stateRead(t, s)
	for _, gone := range []string{"expectedEverySeconds", "endsAt", "inService", "outOfServiceReason", "area", "screen"} {
		if _, there := read[gone]; there {
			t.Errorf("the top of the state read has %s", gone)
		}
	}
	if read["heartbeatIntervalSeconds"] != float64(scenePace) || read["expiresAt"] != nil || read["name"] == nil || read["permissionsHeld"] == nil {
		t.Fatalf("the top of the state read is %v", read)
	}
	hardware, _ := read["hardware"].(map[string]any)
	for _, field := range []string{"id", "name", "createdAt", "type", "location", "area", "inService", "outOfServiceReason", "state", "lastSeenAt", "software", "screen", "key", "addedBy"} {
		if _, there := hardware[field]; !there {
			t.Errorf("the hardware lacks %s", field)
		}
	}
	location, _ := hardware["location"].(map[string]any)
	if location["name"] != "Front door" || hardware["area"] != nil || hardware["inService"] != true || hardware["outOfServiceReason"] != nil || hardware["type"] != "reader" {
		t.Fatalf("the hardware is %v", hardware)
	}
	s.SetOutOfService("The lens is being cleaned")
	hardware, _ = stateRead(t, s)["hardware"].(map[string]any)
	if hardware["inService"] != false || hardware["outOfServiceReason"] != "The lens is being cleaned" {
		t.Fatalf("out of service, the hardware is %v", hardware)
	}
}

func TestTheStandInEndsASessionByPostAndHoldsTheReadersPermissions(t *testing.T) {
	s := New(Options{})
	if err := s.Play("frontDoor"); err != nil {
		t.Fatal(err)
	}
	held, _ := stateRead(t, s)["permissionsHeld"].([]any)
	if len(held) != 2 || held[0] != "access.access.check" || held[1] != "access.toolSession.end" {
		t.Fatalf("permissionsHeld is %v", held)
	}
	for method, want := range map[string]string{http.MethodPost: "invalidArgument", http.MethodPut: "notFound"} {
		request := httptest.NewRequest(method, paths.ToolSessions+"ts_1"+paths.ToolSessionEndSuffix, nil)
		request.Header.Set("MH-Integration-Key", "benchKey")
		answered := httptest.NewRecorder()
		s.Handler().ServeHTTP(answered, request)
		var refusal struct {
			Error struct {
				Code string `json:"code"`
			} `json:"error"`
		}
		if err := json.Unmarshal(answered.Body.Bytes(), &refusal); err != nil || refusal.Error.Code != want {
			t.Errorf("%s to a session's end was %d %s, not %s", method, answered.Code, answered.Body, want)
		}
	}
}

func TestTheOutOfServiceAnswerIsWordedAsTheServerWordsIt(t *testing.T) {
	for why, want := range map[string]string{
		"":                            "Ask an admin",
		"   ":                         "Ask an admin",
		"The lens is cracked":         "The lens is cracked",
		"Mirrors being realigned":     "Mirrors being realig",
		"Spindle bearing replacement": "Spindle bearing repl",
	} {
		if got := OutOfServiceLine(why); got != want {
			t.Errorf("%q gave %q, not %q", why, got, want)
		}
	}
}

// releaseRead is the stand-in's answer to a read of a release's file for the bench key.
func releaseRead(s *Server, path, rangeAsked string) *httptest.ResponseRecorder {
	request := httptest.NewRequest(http.MethodGet, path, nil)
	request.Header.Set("MH-Integration-Key", "benchKey")
	if rangeAsked != "" {
		request.Header.Set("Range", rangeAsked)
	}
	answered := httptest.NewRecorder()
	s.Handler().ServeHTTP(answered, request)
	return answered
}

func TestTheStandInOrdersAReleaseInTheStateReadAndServesOnlyThatOne(t *testing.T) {
	folder := t.TempDir()
	for _, version := range []string{"0.3.0", "0.4.0"} {
		if err := os.MkdirAll(filepath.Join(folder, version), 0o755); err != nil {
			t.Fatal(err)
		}
		for name, text := range map[string]string{"statement": "statement " + version, "program": "program " + version} {
			if err := os.WriteFile(filepath.Join(folder, version, name), []byte(text), 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
	ordered := time.Date(2030, 1, 2, 15, 4, 5, 0, time.UTC)
	now := ordered
	s := New(Options{Releases: folder, Now: func() time.Time { return now }})
	if hardware, _ := stateRead(t, s)["hardware"].(map[string]any); hardware["release"] != nil {
		t.Fatalf("with no order the hardware's release is %v", hardware["release"])
	}
	statement, program := paths.ReleaseFiles+"0.4.0"+paths.StatementSuffix, paths.ReleaseFiles+"0.4.0"+paths.ProgramSuffix
	if answered := releaseRead(s, statement, ""); answered.Code != http.StatusNotFound || !json.Valid(answered.Body.Bytes()) {
		t.Fatalf("a statement with no order: %d %s", answered.Code, answered.Body)
	}
	s.Offer("0.4.0")
	now = now.Add(time.Minute)
	hardware, _ := stateRead(t, s)["hardware"].(map[string]any)
	if release, _ := hardware["release"].(map[string]any); release["version"] != "0.4.0" || release["orderedAt"] != "2030-01-02T15:04:05Z" {
		t.Fatalf("the hardware's release is %v", hardware["release"])
	}
	for _, c := range []struct {
		path, rangeAsked string
		status           int
		body, kind, part string
	}{
		{statement, "", http.StatusOK, "statement 0.4.0", "text/plain; charset=utf-8", ""},
		{program, "", http.StatusOK, "program 0.4.0", "application/octet-stream", ""},
		{program, "bytes=8-", http.StatusPartialContent, "0.4.0", "application/octet-stream", "bytes 8-12/13"},
		{program, "bytes=13-", http.StatusOK, "program 0.4.0", "application/octet-stream", ""},
		{program, "bytes=0-3", http.StatusOK, "program 0.4.0", "application/octet-stream", ""},
		{paths.ReleaseFiles + "0.3.0" + paths.StatementSuffix, "", http.StatusNotFound, "", "application/json", ""},
		{paths.ReleaseFiles + "0.3.0" + paths.ProgramSuffix, "", http.StatusNotFound, "", "application/json", ""},
	} {
		answered := releaseRead(s, c.path, c.rangeAsked)
		if answered.Code != c.status || answered.Header().Get("Content-Type") != c.kind || answered.Header().Get("Content-Range") != c.part || (c.body != "" && answered.Body.String() != c.body) {
			t.Fatalf("%s %q: %d %v %q", c.path, c.rangeAsked, answered.Code, answered.Header(), answered.Body)
		}
	}
	s.Offer("")
	if hardware, _ := stateRead(t, s)["hardware"].(map[string]any); hardware["release"] != nil {
		t.Fatalf("with the order ended the hardware's release is %v", hardware["release"])
	}
	if answered := releaseRead(s, program, ""); answered.Code != http.StatusNotFound {
		t.Fatalf("a program with the order ended: %d", answered.Code)
	}
}

// unlockAsked is the stand-in's answer to an unlock with a body, as it sends it.
func unlockAsked(s *Server, body string) *httptest.ResponseRecorder {
	request := httptest.NewRequest(http.MethodPost, paths.Check, strings.NewReader(body))
	request.Header.Set("MH-Integration-Key", "benchKey")
	answered := httptest.NewRecorder()
	s.Handler().ServeHTTP(answered, request)
	return answered
}

func TestTheStandInAnswersAnUnlockAsTheStateReadSaysAndTakesNothingElseWithIt(t *testing.T) {
	s := New(Options{})
	if err := s.Play("doorUnlocked"); err != nil {
		t.Fatal(err)
	}
	var asked map[string]any
	answered := unlockAsked(s, `{"action":"unlock"}`)
	if err := json.Unmarshal(answered.Body.Bytes(), &asked); err != nil || answered.Code != http.StatusOK {
		t.Fatalf("%d %s: %v", answered.Code, answered.Body, err)
	}
	hardware, _ := stateRead(t, s)["hardware"].(map[string]any)
	if asked["allowed"] != true || asked["unlockedUntil"] == nil || asked["unlockedUntil"] != hardware["unlockedUntil"] || s.UnlockAsks() != 1 || s.Checks() != 0 {
		t.Fatalf("unlocked: asked %v, the state read says %v, asks %d", asked, hardware["unlockedUntil"], s.UnlockAsks())
	}
	if err := s.Play("frontDoor"); err != nil {
		t.Fatal(err)
	}
	asked = nil
	_ = json.Unmarshal(unlockAsked(s, `{"action":"unlock"}`).Body.Bytes(), &asked)
	if asked["allowed"] != false || asked["unlockedUntil"] != nil {
		t.Fatalf("locked: asked %v", asked)
	}
	if refused := unlockAsked(s, `{"action":"unlock","credential":"c-1"}`); refused.Code != http.StatusBadRequest {
		t.Fatalf("an unlock with a credential is answered %d", refused.Code)
	}
}
