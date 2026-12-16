// Package apitest is a stand-in for the server's API, for tests alone: an httptest TLS server that
// answers the calls the wall display makes, field for field as the contract has them, and records
// every request it is sent. It sends the server's hook as the server does, to the port the display's
// last health report named at the address that report came from.
package apitest

import (
	"bytes"
	"encoding/json"
	"errors"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"time"

	"makerhome/referenceWallDisplay/internal/hooks"
	"makerhome/referenceWallDisplay/internal/ids"
)

// Refusal is a refusal the stand-in answers a path with.
type Refusal struct {
	Status     int
	Code       string
	RetryAfter int
	// Location, where it is set, is where the refusal points, as a redirect does.
	Location string
}

// Session is a session on the calendar.
type Session struct {
	Title    string
	Members  bool
	Canceled bool
	// StartsAt is its start; it ends an hour later.
	StartsAt time.Time
	// Day is the day it starts on, Y-m-d.
	Day string
}

// Request is a request the stand-in was sent.
type Request struct {
	Method        string
	Path          string
	Query         url.Values
	Key           string
	Authorization string
	Agent         string
	Body          string
}

// API is the stand-in. Set its fields under Lock, or before the first call.
type API struct {
	*httptest.Server

	sync.Mutex
	// Key is the one key it takes.
	Key string
	// Name, Layout, WebPage, Every and State are the hardware the key stands for; WebPage is its
	// screen's url, empty for none.
	Name    string
	Layout  string
	WebPage string
	Every   int
	State   string
	// Names is who is in the building, and Sessions the calendar.
	Names []string
	// Photos is the photo the roster shows of a person, by their name, which the stand-in gives at the
	// address of readPresencePhoto with the id PhotoID makes.
	Photos map[string][]byte
	// OrgName is the organization's name, and Logo its logo, none where it is nil. TimeZone is its
	// time zone's name, none where it is empty.
	OrgName  string
	Logo     []byte
	TimeZone string
	// Announcements are the current announcements shown to everyone, each a title and a body.
	Announcements [][2]string
	Sessions      []Session
	// Refuse answers a path with a refusal in place of its answer.
	Refuse map[string]Refusal
	// Requests is every request it was sent.
	Requests []Request
	// RefuseHookAddress answers a health report that names a port as the server does where it may not
	// call the address the report came from: 422 addressRefused.
	RefuseHookAddress bool

	// Health is the last health report taken, whole, as the server keeps it.
	Health Health

	// hookAddress is where the last health report said hooks are taken, empty for nowhere.
	hookAddress string
}

// Health is a health report as the stand-in took it.
type Health struct {
	Version string `json:"version"`
	Faults  []struct {
		Code string `json:"code"`
		Part string `json:"part"`
		Text string `json:"text"`
	} `json:"faults"`
	HookPort *int `json:"hookPort"`
	Showing  *struct {
		URL   string `json:"url"`
		Since string `json:"since"`
	} `json:"showing"`
}

// New starts a stand-in that takes key.
func New(key string) *API {
	api := &API{Key: key, Name: "Lobby display", Every: 60, State: "online", Refuse: map[string]Refusal{}}
	api.Server = httptest.NewTLSServer(http.HandlerFunc(api.serve))
	return api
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

// serve answers one request.
func (a *API) serve(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(io.LimitReader(r.Body, 1<<16))
	a.Lock()
	defer a.Unlock()
	a.Requests = append(a.Requests, Request{Method: r.Method, Path: r.URL.Path, Query: r.URL.Query(), Key: r.Header.Get("MH-Integration-Key"), Authorization: r.Header.Get("Authorization"), Agent: r.Header.Get("User-Agent"), Body: string(body)})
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
	switch {
	case r.Header.Get("MH-Integration-Key") != a.Key || a.Key == "":
		refuse(w, http.StatusUnauthorized, "noCredential")
	case r.Method == http.MethodPut && r.URL.Path == "/api/v1/hardware/current/health":
		a.health(w, r, body)
	case r.Method != http.MethodGet:
		refuse(w, http.StatusNotFound, "notFound")
	case r.URL.Path == "/api/v1/integrationKeys/current":
		a.current(w)
	case r.URL.Path == "/api/v1/presences":
		a.presences(w, r.URL.Query())
	case r.URL.Path == "/api/v1/sessions":
		a.sessions(w, r.URL.Query())
	case r.URL.Path == "/api/v1/announcements":
		items := []map[string]any{}
		for _, notice := range a.Announcements {
			items = append(items, map[string]any{"title": notice[0], "body": notice[1]})
		}
		answer(w, map[string]any{"items": items, "nextCursor": nil})
	case r.URL.Path == "/api/v1/organization":
		a.organization(w)
	case r.URL.Path == "/api/v1/organization/logos/"+LogoID && a.Logo != nil:
		w.Header().Set("Content-Type", "application/octet-stream")
		_, _ = w.Write(a.Logo)
	case strings.HasPrefix(r.URL.Path, "/api/v1/presencePhotos/"):
		a.photo(w, strings.TrimPrefix(r.URL.Path, "/api/v1/presencePhotos/"))
	default:
		refuse(w, http.StatusNotFound, "notFound")
	}
}

// LogoID is the id the stand-in gives the organization's logo.
const LogoID = "lg00000a"

// PhotoID is the id the stand-in gives the photo of a person by their name: ids.Length letters and digits,
// "ph" and the first letters and digits of the name.
func PhotoID(name string) string {
	id := "ph"
	for _, r := range name {
		if r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' {
			id += string(r)
		}
	}
	for len(id) < ids.Length {
		id += "0"
	}
	return id[:ids.Length]
}

// organization answers readOrganization, with the logo where one is set.
func (a *API) organization(w http.ResponseWriter) {
	body := map[string]any{"name": a.OrgName}
	if a.TimeZone != "" {
		body["timeZone"] = a.TimeZone
	}
	if a.Logo != nil {
		body["logo"] = map[string]any{"id": LogoID, "type": "png", "sizeBytes": len(a.Logo), "width": 1, "height": 1}
	}
	answer(w, body)
}

// photo answers readPresencePhoto.
func (a *API) photo(w http.ResponseWriter, id string) {
	for name, bytes := range a.Photos {
		if PhotoID(name) == id {
			w.Header().Set("Content-Type", "application/octet-stream")
			w.Header().Set("Cache-Control", "no-store")
			_, _ = w.Write(bytes)
			return
		}
	}
	refuse(w, http.StatusNotFound, "notFound")
}

// current answers readCurrentIntegrationKey, with the hardware whole.
func (a *API) current(w http.ResponseWriter) {
	answer(w, map[string]any{
		"name":                     "Hardware key",
		"permissionsHeld":          []string{"access.presence.view"},
		"heartbeatIntervalSeconds": a.Every,
		"expiresAt":                nil,
		"hardware": map[string]any{
			"id": "hw00000a", "name": a.Name, "createdAt": stamp(), "type": "wallDisplay",
			"credentialTypes": []string{}, "location": nil, "area": nil, "inService": true, "outOfServiceReason": nil,
			"state": a.State, "lastSeenAt": nil, "software": nil,
			"screen": map[string]any{"layout": a.Layout, "values": map[string]string{}, "url": a.urlOrNull()},
			"key":    nil, "addedBy": nil,
		},
	})
}

// urlOrNull is the screen's web page as the contract gives it: null for none.
func (a *API) urlOrNull() any {
	if a.WebPage == "" {
		return nil
	}
	return a.WebPage
}

// health takes reportHardwareHealth: the whole report replaces the last, and a port it names is kept at
// the address the call came from, as the server keeps it. A report with no port clears it. What it says
// it shows is kept with it, and a report over the server's limits is refused as the server refuses it.
func (a *API) health(w http.ResponseWriter, r *http.Request, body []byte) {
	var report Health
	decoder := json.NewDecoder(bytes.NewReader(body))
	decoder.DisallowUnknownFields()
	if err := decoder.Decode(&report); err != nil || report.Version == "" || report.Faults == nil || len(report.Faults) > 16 || report.HookPort != nil && (*report.HookPort < 1024 || *report.HookPort > 65535) {
		refuse(w, http.StatusBadRequest, "invalidArgument")
		return
	}
	for _, fault := range report.Faults {
		if fault.Code == "" || fault.Part == "" || fault.Text == "" || len(fault.Text) > 500 || strings.ContainsAny(fault.Text, "\n\r\t") {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return
		}
	}
	if report.Showing != nil {
		if _, err := time.Parse(time.RFC3339, report.Showing.Since); err != nil || len(report.Showing.URL) > 2048 || !strings.HasPrefix(report.Showing.URL, "https://") && !strings.HasPrefix(report.Showing.URL, "http://") {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return
		}
	}
	if report.HookPort != nil && a.RefuseHookAddress {
		refuse(w, http.StatusUnprocessableEntity, "addressRefused")
		return
	}
	a.Health = report
	a.hookAddress = ""
	if report.HookPort != nil {
		host, _, err := net.SplitHostPort(r.RemoteAddr)
		if err != nil {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return
		}
		a.hookAddress = "http://" + net.JoinHostPort(host, strconv.Itoa(*report.HookPort)) + hooks.Path
	}
	w.WriteHeader(http.StatusNoContent)
}

// Tell posts a signed hardware.changed to where the display's last health report said it takes hooks,
// as the server does when what the display's state read says changes (docs/design.md HW-7), signed with
// the secret worked out from the key, and answers the status the display gave. It answers an error where
// the display named no port or did not answer.
func (a *API) Tell(changed ...string) (int, error) {
	a.Lock()
	address, key := a.hookAddress, a.Key
	a.Unlock()
	if address == "" {
		return 0, errors.New("the display named no port to take hooks on")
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
		"id": "hk00000a", "name": "hardware.changed", "version": 1, "happenedAt": now.Format(time.RFC3339Nano),
		"ids": map[string]string{"hardwareId": "hw00000a"}, "changedFields": changed, "facts": nil,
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

// page is one page of a list from offset, of at most limit items: limit is 1 to 200, 50 where it is
// left out, and the cursor is the offset of the next page.
func page(w http.ResponseWriter, query url.Values, total int) (from, to int, ok bool) {
	limit := 50
	if text := query.Get("limit"); text != "" {
		n, err := strconv.Atoi(text)
		if err != nil || n < 1 || n > 200 {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return 0, 0, false
		}
		limit = n
	}
	if text := query.Get("cursor"); text != "" {
		n, err := strconv.Atoi(text)
		if err != nil || n < 0 {
			refuse(w, http.StatusBadRequest, "invalidArgument")
			return 0, 0, false
		}
		from = n
	}
	from = min(from, total)
	return from, min(from+limit, total), true
}

// next is the cursor after a page that ends at to, null on the last page.
func next(to, total int) any {
	if to >= total {
		return nil
	}
	return strconv.Itoa(to)
}

// presences answers listPresences.
func (a *API) presences(w http.ResponseWriter, query url.Values) {
	from, to, ok := page(w, query, len(a.Names))
	if !ok {
		return
	}
	items := []map[string]any{}
	for _, name := range a.Names[from:to] {
		var photo any
		if _, ok := a.Photos[name]; ok {
			photo = a.URL + "/api/v1/presencePhotos/" + PhotoID(name)
		}
		items = append(items, map[string]any{"name": name, "area": map[string]string{"id": "ar00000a", "name": "Building"}, "lastCheckAt": stamp(), "photoUrl": photo})
	}
	w.Header().Set("Cache-Control", "no-store")
	answer(w, map[string]any{"items": items, "nextCursor": next(to, len(a.Names))})
}

// sessions answers listSessions, as a visitor sees it.
func (a *API) sessions(w http.ResponseWriter, query url.Values) {
	if query.Get("from") == "" || query.Get("until") == "" || query.Get("coming") != "true" {
		refuse(w, http.StatusBadRequest, "invalidArgument")
		return
	}
	from, to, ok := page(w, query, len(a.Sessions))
	if !ok {
		return
	}
	items := []map[string]any{}
	for i, session := range a.Sessions[from:to] {
		audience := "everyone"
		if session.Members {
			audience = "members"
		}
		item := map[string]any{"id": "se" + strconv.Itoa(from+i), "etag": `"1"`, "title": session.Title, "type": "class", "program": map[string]any{"id": "pr" + strconv.Itoa(from+i), "etag": `"1"`, "name": session.Title}, "whoCanCome": map[string]any{"audience": audience, "ageLines": []any{}}, "startsAt": session.StartsAt.UTC().Format(time.RFC3339), "endsAt": session.StartsAt.Add(time.Hour).UTC().Format(time.RFC3339), "startsOn": session.Day, "whole": !session.Members}
		if session.Canceled {
			item["cancellation"] = map[string]string{"canceledAt": stamp(), "reason": "Canceled"}
		}
		items = append(items, item)
	}
	answer(w, map[string]any{"items": items, "nextCursor": next(to, len(a.Sessions))})
}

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

// stamp is a moment for a field the display does not read: now.
func stamp() string {
	return time.Now().UTC().Format(time.RFC3339)
}
