// Package apitest is a stand-in for the server's API, for tests alone: an httptest TLS server that
// answers the calls a camera barcode reader makes, field for field as the contract has them, for any number of
// cameras, each its own hardware with its own key, and records every request it is sent. It sends the
// server's hook as the server does, to the port a camera's last health report named at the address that
// report came from. Beside it is a stand-in camera type, whose frames are pictures with codes in them.
package apitest

import (
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"maps"
	"net"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"sync"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/hooks"
)

// Refusal is a refusal the stand-in answers a path with.
type Refusal struct {
	Status     int
	Code       string
	RetryAfter int
	// Location, where it is set, is where the refusal points, as a redirect does.
	Location string
}

// Camera is the hardware a key stands for.
type Camera struct {
	ID        string
	Name      string
	State     string
	InService bool
	// Settings are its settings by name, as the server answers them to its own key.
	Settings map[string]any
}

// Answer is the access check's answer to a credential.
type Answer struct {
	Allowed bool
	Reason  string
}

// Request is a request the stand-in was sent.
type Request struct {
	Method        string
	Path          string
	Key           string
	Authorization string
	Agent         string
	Body          string
}

// Health is a camera's last health report.
type Health struct {
	Faults   []map[string]string
	HookPort *int
}

// API is the stand-in. Set its fields under Lock, or before the first call.
type API struct {
	*httptest.Server

	sync.Mutex
	// Cameras is the hardware each key it takes stands for, by the key.
	Cameras map[string]*Camera
	// Every is the pace it answers.
	Every int
	// Answers is the access check's answer by credential; any other is refused as credentialUnknown.
	Answers map[string]Answer
	// Refuse answers a path with a refusal in place of its answer.
	Refuse map[string]Refusal
	// RefuseHookAddress answers a health report that names a port as the server does where it may not
	// call the address the report came from: 422 addressRefused.
	RefuseHookAddress bool
	// Requests is every request it was sent.
	Requests []Request
	// Health is each camera's last health report, by its key.
	Health map[string]Health

	// hookAddress is where each key's last health report said hooks are taken.
	hookAddress map[string]string
}

// New starts a stand-in with no camera.
func New() *API {
	api := &API{Cameras: map[string]*Camera{}, Every: 120, Answers: map[string]Answer{}, Refuse: map[string]Refusal{}, Health: map[string]Health{}, hookAddress: map[string]string{}}
	api.Server = httptest.NewTLSServer(http.HandlerFunc(api.serve))
	return api
}

// Add adds a camera with its key, in service, of the stand-in camera type at address, saying nothing.
func (a *API) Add(key, id, name, address string) *Camera {
	a.Lock()
	defer a.Unlock()
	camera := &Camera{ID: id, Name: name, State: "online", InService: true, Settings: map[string]any{
		"cameraType": StandInType, "address": address, "user": "admin", "password": "camera-password-1", "streamPath": nil, "framesPerSecond": 4, "decodeFrames": "all",
		"door": nil, "openSeconds": 10,
		"allowedSays": "nothing", "allowedQuickReply": nil, "allowedSpeech": nil,
		"refusedSays": "nothing", "refusedQuickReply": nil, "refusedSpeech": nil,
	}}
	a.Cameras[key] = camera
	return camera
}

// Set changes a camera's settings under the lock.
func (a *API) Set(key string, settings map[string]any) {
	a.Lock()
	defer a.Unlock()
	maps.Copy(a.Cameras[key].Settings, settings)
}

// Sent is a copy of the requests sent to a path.
func (a *API) Sent(path string) []Request {
	a.Lock()
	defer a.Unlock()
	var sent []Request
	for _, request := range a.Requests {
		if request.Path == path {
			sent = append(sent, request)
		}
	}
	return sent
}

// HealthOf is a copy of a camera's last health report, and false where it sent none.
func (a *API) HealthOf(key string) (Health, bool) {
	a.Lock()
	defer a.Unlock()
	health, ok := a.Health[key]
	return health, ok
}

// serve answers one request.
func (a *API) serve(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(io.LimitReader(r.Body, 1<<16))
	a.Lock()
	defer a.Unlock()
	key := r.Header.Get("MH-Integration-Key")
	a.Requests = append(a.Requests, Request{Method: r.Method, Path: r.URL.Path, Key: key, Authorization: r.Header.Get("Authorization"), Agent: r.Header.Get("User-Agent"), Body: string(body)})
	w.Header().Set("MH-Request-Id", "req_test")
	if refusal, ok := a.Refuse[r.URL.Path]; ok {
		if refusal.Location != "" {
			w.Header().Set("Location", refusal.Location)
		}
		if refusal.RetryAfter > 0 {
			w.Header().Set("Retry-After", strconv.Itoa(refusal.RetryAfter))
		}
		refuse(w, refusal.Status, refusal.Code)
		return
	}
	camera, ok := a.Cameras[key]
	switch {
	case !ok || key == "":
		refuse(w, http.StatusUnauthorized, "noCredential")
	case r.Method == http.MethodGet && r.URL.Path == "/api/v1/integrationKeys/current":
		a.current(w, camera)
	case r.Method == http.MethodPost && r.URL.Path == "/api/v1/access/check":
		a.check(w, camera, body)
	case r.Method == http.MethodPost && strings.HasPrefix(r.URL.Path, "/api/v1/hardware/") && strings.HasSuffix(r.URL.Path, "/unlock"):
		a.unlock(w, strings.TrimSuffix(strings.TrimPrefix(r.URL.Path, "/api/v1/hardware/"), "/unlock"), body)
	case r.Method == http.MethodPut && r.URL.Path == "/api/v1/hardware/current/health":
		a.health(w, r, key, body)
	default:
		refuse(w, http.StatusNotFound, "notFound")
	}
}

// current answers readCurrentIntegrationKey, with the hardware whole and its settings.
func (a *API) current(w http.ResponseWriter, camera *Camera) {
	var reason any
	if !camera.InService {
		reason = "Being repaired"
	}
	answer(w, map[string]any{
		"name":                     "Hardware key",
		"permissionsHeld":          []string{"access.access.check", "access.hardware.unlock"},
		"heartbeatIntervalSeconds": a.Every,
		"expiresAt":                nil,
		"hardware": map[string]any{
			"id": camera.ID, "name": camera.Name, "createdAt": stamp(), "type": "cameraBarcodeReader",
			"credentialTypes": []string{"badge", "sessionPass"}, "location": map[string]any{"type": "area", "id": "ar0000000000000000000a", "name": "Front door"},
			"inService": camera.InService, "outOfServiceReason": reason, "state": camera.State, "lastSeenAt": nil, "software": nil,
			"screen": map[string]any{"layout": "", "values": map[string]string{}}, "unlockedUntil": nil,
			"key": nil, "addedBy": nil, "settings": maps.Clone(camera.Settings),
		},
	})
}

// check answers checkAccess: an answer for each credential set, and credentialUnknown for any other.
func (a *API) check(w http.ResponseWriter, camera *Camera, body []byte) {
	var asked struct {
		Credential string `json:"credential"`
		Action     string `json:"action"`
	}
	if err := json.Unmarshal(body, &asked); err != nil || strings.TrimSpace(asked.Credential) == "" || asked.Action != "start" {
		refuse(w, http.StatusBadRequest, "invalidArgument")
		return
	}
	found, ok := a.Answers[asked.Credential]
	if !ok {
		found = Answer{Reason: "credentialUnknown"}
	}
	if !camera.InService {
		found = Answer{Reason: "outOfService"}
	}
	line1, line2 := "Member One", "Welcome"
	if !found.Allowed {
		line1, line2 = "Not allowed", "Ask an admin"
	}
	answer(w, map[string]any{"allowed": found.Allowed, "reason": found.Reason, "line1": line1, "line2": line2, "sessionId": "", "seconds": 0})
}

// unlock answers unlockHardware: seconds from 5 to eight hours, for hardware that is a camera's door.
func (a *API) unlock(w http.ResponseWriter, id string, body []byte) {
	var asked struct {
		Seconds *int `json:"seconds"`
	}
	if err := json.Unmarshal(body, &asked); err != nil || asked.Seconds == nil || *asked.Seconds < 5 || *asked.Seconds > 8*3600 {
		refuse(w, http.StatusUnprocessableEntity, "invalid")
		return
	}
	if !strings.HasPrefix(id, "hw") {
		refuse(w, http.StatusNotFound, "notFound")
		return
	}
	answer(w, map[string]any{"id": id, "unlockedUntil": time.Now().Add(time.Duration(*asked.Seconds) * time.Second).UTC().Format(time.RFC3339)})
}

// health takes reportHardwareHealth: the whole report replaces the last, and a port it names is kept at
// the address the call came from, as the server keeps it. A report with no port clears it.
func (a *API) health(w http.ResponseWriter, r *http.Request, key string, body []byte) {
	var report struct {
		Version  string              `json:"version"`
		Faults   []map[string]string `json:"faults"`
		HookPort *int                `json:"hookPort"`
	}
	if err := json.Unmarshal(body, &report); err != nil || report.Version == "" || report.Faults == nil || report.HookPort != nil && (*report.HookPort < 1024 || *report.HookPort > 65535) {
		refuse(w, http.StatusBadRequest, "invalidArgument")
		return
	}
	if report.HookPort != nil && a.RefuseHookAddress {
		refuse(w, http.StatusUnprocessableEntity, "addressRefused")
		return
	}
	delete(a.hookAddress, key)
	if report.HookPort != nil {
		host, _, err := net.SplitHostPort(r.RemoteAddr)
		if err != nil {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return
		}
		a.hookAddress[key] = "http://" + net.JoinHostPort(host, strconv.Itoa(*report.HookPort)) + hooks.Path
	}
	a.Health[key] = Health{Faults: report.Faults, HookPort: report.HookPort}
	w.WriteHeader(http.StatusNoContent)
}

// Tell posts a signed hardware.changed for the camera of a key, to where its last health report said
// hooks are taken, as the server does when what the camera's state read says changes (docs/design.md
// HW-7), and answers the status the program gave.
func (a *API) Tell(key string, changed ...string) (int, error) {
	a.Lock()
	address := a.hookAddress[key]
	camera := a.Cameras[key]
	a.Unlock()
	if address == "" || camera == nil {
		return 0, errors.New("the camera named no port to take hooks on")
	}
	secret, err := hooks.Secret(key)
	if err != nil {
		return 0, err
	}
	if changed == nil {
		changed = []string{}
	}
	now := time.Now().UTC()
	body, _ := json.Marshal(map[string]any{
		"id": "hk0000000000000000000a", "name": "hardware.changed", "version": 1, "happenedAt": now.Format(time.RFC3339Nano),
		"ids": map[string]string{"hardwareId": camera.ID}, "changedFields": changed, "facts": nil,
	})
	timestamp := now.Format(hooks.TimestampFormat)
	request, err := http.NewRequest(http.MethodPost, address, bytes.NewReader(body))
	if err != nil {
		return 0, err
	}
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set(hooks.TimestampHeader, timestamp)
	request.Header.Set(hooks.SignatureHeader, hooks.Sign(secret, timestamp, body))
	response, err := hookClient.Do(request)
	if err != nil {
		return 0, err
	}
	_ = response.Body.Close()
	return response.StatusCode, nil
}

// hookClient posts the stand-in's hooks: plain HTTP, the server's three seconds, no redirect followed.
var hookClient = &http.Client{Timeout: 3 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}

// answer writes a 200 with a JSON body.
func answer(w http.ResponseWriter, body any) {
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(body)
}

// refuse writes a refusal in the API's one shape.
func refuse(w http.ResponseWriter, status int, code string) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(map[string]any{"error": map[string]any{"code": code, "message": "Refused.", "devMessage": "Refused.", "fields": map[string]string{}}})
}

// stamp is a moment for a field the program does not read: now.
func stamp() string {
	return time.Now().UTC().Format(time.RFC3339)
}
