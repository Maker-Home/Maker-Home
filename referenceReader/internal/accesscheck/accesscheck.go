// Package accesscheck is the one caller of the server. It makes the access check, ends a session and
// asks for the state of what the reader guards (docs/design.md section 10.4). It sends the credential
// as it was given and keeps nothing.
package accesscheck

import (
	"bytes"
	"context"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"slices"
	"strconv"
	"strings"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/plugins"
)

// Client calls one server with one key.
type Client struct {
	server string
	key    string
	device string
	agent  string
	http   *http.Client
}

// New makes a Client. The server's address must be HTTPS. The device is the id of the device the
// reader guards, and is empty for a reader at a door; no call names it until the design gives a request
// a field for it (ACC-20). The version is the reader's, which every call carries as
// makerhome-reader/<version> and nothing else that names the Pi or a person.
func New(server, key, device, version string, client *http.Client) (*Client, error) {
	address, err := url.Parse(server)
	if err != nil || address.Scheme != "https" || address.Host == "" {
		return nil, fmt.Errorf("the server's address must begin https://, and %q does not", server)
	}
	if key == "" {
		return nil, core.ErrNoKey
	}
	return &Client{server: strings.TrimRight(server, "/"), key: key, device: device, agent: "makerhome-reader/" + AgentVersion(version), http: client}, nil
}

// AgentVersion is the version as the User-Agent carries it: letters, digits and the marks
// !#$%&'*+-.^_`|~ only, at most 32 characters. Anything else becomes a dot, what is past 32 is cut, and
// an empty version is dev.
func AgentVersion(version string) string {
	var b strings.Builder
	for _, r := range version {
		switch {
		case b.Len() == 32:
		case r < 128 && (r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || strings.ContainsRune("!#$%&'*+-.^_`|~", r)):
			b.WriteRune(r)
		default:
			b.WriteByte('.')
		}
	}
	if b.Len() == 0 {
		return "dev"
	}
	return b.String()
}

type checkRequest struct {
	Credential string `json:"credential"`
	Action     string `json:"action"`
}

// checkAnswer is ACC-8's flat answer, as the server's first slice gives it, with one optional field it
// does not send yet: layout, the name of the layout that shows it. To confirm with the server.
type checkAnswer struct {
	Allowed   bool   `json:"allowed"`
	Reason    string `json:"reason"`
	Line1     string `json:"line1"`
	Line2     string `json:"line2"`
	SessionID string `json:"sessionId"`
	Seconds   int    `json:"seconds"`
	Layout    string `json:"layout"`
}

// Start makes the access check for a scanned credential (ACC-8).
func (c *Client) Start(ctx context.Context, credential string) (core.Answer, error) {
	body, err := json.Marshal(checkRequest{Credential: credential, Action: "start"})
	if err != nil {
		return core.Answer{}, fmt.Errorf("writing the access check: %w", err)
	}
	var answer checkAnswer
	if err := c.call(ctx, http.MethodPost, "/api/v1/access/check", body, &answer); err != nil {
		return core.Answer{}, err
	}
	answer.Line1, answer.Line2 = plugins.Clean(answer.Line1), plugins.Clean(answer.Line2)
	answer.Reason, answer.SessionID = plugins.Clean(answer.Reason), plugins.Clean(answer.SessionID)
	answer.Layout = plugins.Clean(answer.Layout)
	return core.Answer(answer), nil
}

// End tells the server a session this reader opened has ended (ACC-9).
func (c *Client) End(ctx context.Context, sessionID string) error {
	return c.call(ctx, http.MethodPost, "/api/v1/access/sessions/"+url.PathEscape(sessionID)+"/end", nil, nil)
}

// keyState is the part of the key's own state the reader uses (GET /api/v1/integrationKeys/current):
// the permissions the key holds, how often the server expects to hear from it, the screen to show
// while it waits, and the demonstration it is in. inService and outOfServiceReason are not in the
// server's first slice: a missing inService counts as in service, and both are read where they come,
// as the stand-in sends them for a device out of service.
type keyState struct {
	PermissionsHeld      []string        `json:"permissionsHeld"`
	ExpectedEverySeconds *int            `json:"expectedEverySeconds"`
	InService            *bool           `json:"inService"`
	OutOfServiceReason   string          `json:"outOfServiceReason"`
	Screen               *screen         `json:"screen"`
	Demonstration        json.RawMessage `json:"demonstration"`
}

// demonstrationNamed reads the demonstration the key is in (docs/design.md D240): null or absent for
// none, and otherwise {"name": "...", "endsAt": "<UTC, ISO 8601>"}. Nothing in it can fail the read.
// Anything there that is not null is a demonstration, so a name that is missing, or not of a
// demonstration's form, is NameUnreadable, which the reader plays as one it does not have and never
// as real checking. An end time that cannot be read is none.
func demonstrationNamed(raw json.RawMessage) (string, time.Time) {
	trimmed := bytes.TrimSpace(raw)
	if len(trimmed) == 0 || bytes.Equal(trimmed, []byte("null")) {
		return "", time.Time{}
	}
	var sent struct {
		Name   any `json:"name"`
		EndsAt any `json:"endsAt"`
	}
	if json.Unmarshal(trimmed, &sent) != nil {
		return core.NameUnreadable, time.Time{}
	}
	name, _ := sent.Name.(string)
	if !demonstration.WellFormed(name) {
		name = core.NameUnreadable
	}
	var ends time.Time
	if text, ok := sent.EndsAt.(string); ok {
		if parsed, err := time.Parse(time.RFC3339, text); err == nil {
			ends = parsed
		}
	}
	return name, ends
}

// CheckPermission is the permission a key must hold for the reader to make the access check.
const CheckPermission = "access.check.start"

// screen is a waiting screen as the server sends it. A value is one line of text, and anything else is
// dropped. Nothing in it can fail the read: a screen that cannot be read is no screen.
type screen struct {
	Layout string
	Values []plugins.Value
}

func (s *screen) UnmarshalJSON(raw []byte) error {
	var sent struct {
		Layout string          `json:"layout"`
		Values json.RawMessage `json:"values"`
	}
	if json.Unmarshal(raw, &sent) != nil {
		return nil
	}
	s.Layout = sent.Layout
	s.Values = orderedValues(sent.Values)
	return nil
}

// orderedValues reads a JSON object of values in the order it was written, since the plain layout
// shows values in the server's order.
func orderedValues(raw json.RawMessage) []plugins.Value {
	decoder := json.NewDecoder(bytes.NewReader(raw))
	if token, err := decoder.Token(); err != nil || token != json.Delim('{') {
		return nil
	}
	var values []plugins.Value
	for decoder.More() {
		token, err := decoder.Token()
		if err != nil {
			return values
		}
		name, _ := token.(string)
		var value any
		if err := decoder.Decode(&value); err != nil {
			return values
		}
		if text, ok := value.(string); ok {
			values = append(values, plugins.Value{Name: name, Text: text})
		}
	}
	return values
}

// State asks for the key's own state, the heartbeat (INT-14): GET /api/v1/integrationKeys/current. A 200
// says the server is in reach and the key works. An empty layout says the server set no screen, and the
// reader shows the words in its own settings.
func (c *Client) State(ctx context.Context) (core.Guarded, error) {
	var state keyState
	if err := c.call(ctx, http.MethodGet, "/api/v1/integrationKeys/current", nil, &state); err != nil {
		return core.Guarded{}, err
	}
	guarded := core.Guarded{
		InService: state.InService == nil || *state.InService,
		Why:       plugins.Clean(state.OutOfServiceReason),
		MayCheck:  slices.Contains(state.PermissionsHeld, CheckPermission),
	}
	if state.ExpectedEverySeconds != nil && *state.ExpectedEverySeconds > 0 {
		guarded.Every = time.Duration(*state.ExpectedEverySeconds) * time.Second
	}
	if state.Screen != nil && state.Screen.Layout != "" {
		guarded.Screen = plugins.NewScreen(state.Screen.Layout, state.Screen.Values)
	}
	guarded.Demonstration, guarded.DemonstrationEnds = demonstrationNamed(state.Demonstration)
	return guarded, nil
}

// unreadable is an answer that came back and could not be read as JSON.
type unreadable struct{ err error }

func (u *unreadable) Error() string { return "reading the server's answer: " + u.err.Error() }
func (u *unreadable) Unwrap() error { return u.err }

// StatusError is an answer from the server that is not a decision: a refusal of the caller, or a
// failure of the server's. Code is the refusal's code from the server's one catalogue, where the answer
// carried one, and RequestID the server's id for the call, to quote when reporting a fault. It unwraps
// to the core's error for what the reader does about it.
type StatusError struct {
	Status    int
	Code      string
	RequestID string
	Wait      time.Duration
	kind      error
}

func (e *StatusError) Error() string {
	text := fmt.Sprintf("the server answered %d %s", e.Status, e.Code)
	if e.RequestID != "" {
		text += ", request " + e.RequestID
	}
	return text
}

func (e *StatusError) Unwrap() error { return e.kind }

// RetryAfter is the wait the server asked for.
func (e *StatusError) RetryAfter() time.Duration { return e.Wait }

// refused reads a refusal: its code and status say what the reader does (the server's refusal table).
func refused(response *http.Response) *StatusError {
	var body refusal
	_ = json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(&body)
	e := &StatusError{Status: response.StatusCode, Code: plugins.Clean(body.Error.Code), RequestID: plugins.Clean(response.Header.Get("MH-Request-Id"))}
	if len(e.RequestID) > 100 {
		e.RequestID = e.RequestID[:100]
	}
	switch {
	case e.Status == http.StatusUnauthorized || e.Code == "noCredential":
		e.kind = core.ErrKeyRefused
	case e.Code == demonstration.RefusalCode:
		e.kind = core.ErrInDemonstration
	case e.Code == "permissionMissing":
		e.kind = core.ErrMayNotAsk
	case e.Code == "addressBlocked":
		e.kind = core.ErrAddressBlocked
	case e.Status == http.StatusTooManyRequests || e.Code == "overLimit":
		e.kind = core.ErrOverLimit
		if seconds, err := strconv.Atoi(strings.TrimSpace(response.Header.Get("Retry-After"))); err == nil && seconds > 0 {
			e.Wait = time.Duration(seconds) * time.Second
		}
	case e.Status == http.StatusNotFound || e.Code == "notFound":
		e.kind = core.ErrNotOffered
	case e.Status == http.StatusBadRequest || e.Status == http.StatusRequestEntityTooLarge || e.Code == "malformed" || e.Code == "requestTooLarge":
		e.kind = core.ErrOwnFault
	}
	return e
}

// clockOr is a failed call, told apart where it failed because the Pi's clock is not set yet.
func clockOr(err error) error {
	var invalid x509.CertificateInvalidError
	if errors.As(err, &invalid) && invalid.Reason == x509.Expired && invalid.Cert != nil && time.Now().Before(invalid.Cert.NotBefore) {
		return fmt.Errorf("calling the server: its certificate is valid from %s: %w", invalid.Cert.NotBefore.UTC().Format(time.RFC3339), core.ErrClockNotSet)
	}
	return fmt.Errorf("calling the server: %w", err)
}

type refusal struct {
	Error struct {
		Code string `json:"code"`
	} `json:"error"`
}

func (c *Client) call(ctx context.Context, method, path string, body []byte, into any) error {
	request, err := http.NewRequestWithContext(ctx, method, c.server+path, bytes.NewReader(body))
	if err != nil {
		return fmt.Errorf("making the request for %s: %w", path, err)
	}
	// An integration key travels in the API's own header for one (docs/design.md API-22, R37).
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("Accept", "application/json")
	request.Header.Set("User-Agent", c.agent)
	if body != nil {
		request.Header.Set("Content-Type", "application/json")
	}
	response, err := c.http.Do(request)
	if err != nil {
		return clockOr(err)
	}
	defer response.Body.Close()
	if response.StatusCode < 200 || response.StatusCode > 299 {
		return refused(response)
	}
	if into == nil {
		_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 1<<16))
		return nil
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(into); err != nil {
		return &unreadable{err: err}
	}
	return nil
}
