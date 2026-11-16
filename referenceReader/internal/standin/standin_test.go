package standin

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"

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
	for _, gone := range []string{"expectedEverySeconds", "endsAt", "inService", "outOfServiceReason", "shop", "screen", "demonstration"} {
		if _, there := read[gone]; there {
			t.Errorf("the top of the state read has %s", gone)
		}
	}
	if read["heartbeatIntervalSeconds"] != float64(demoPace) || read["expiresAt"] != nil || read["name"] == nil || read["permissionsHeld"] == nil {
		t.Fatalf("the top of the state read is %v", read)
	}
	hardware, _ := read["hardware"].(map[string]any)
	for _, field := range []string{"id", "name", "createdAt", "type", "location", "shop", "inService", "outOfServiceReason", "state", "setUpExpiresAt", "lastSeenAt", "software", "screen", "demonstration", "key", "addedBy"} {
		if _, there := hardware[field]; !there {
			t.Errorf("the hardware lacks %s", field)
		}
	}
	location, _ := hardware["location"].(map[string]any)
	if location["name"] != "Front door" || hardware["shop"] != nil || hardware["inService"] != true || hardware["outOfServiceReason"] != nil || hardware["type"] != "reader" {
		t.Fatalf("the hardware is %v", hardware)
	}
	s.SetOutOfService("The lens is being cleaned")
	hardware, _ = stateRead(t, s)["hardware"].(map[string]any)
	if hardware["inService"] != false || hardware["outOfServiceReason"] != "The lens is being cleaned" {
		t.Fatalf("out of service, the hardware is %v", hardware)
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
