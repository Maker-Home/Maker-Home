// Package accesscheck is the one caller of the server. It makes the access check, ends a session and
// asks for the state of what the reader guards (ACC-8, HW-7). It sends the credential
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
	"makerhome/referenceReader/internal/paths"
	"makerhome/referenceReader/plugins"
)

// Client calls one server with one key.
type Client struct {
	server string
	key    string
	// pin is the fingerprint of the server's certificate every call pins, and empty where the trust
	// store checks it (Pinned).
	pin    string
	device string
	agent  string
	http   *http.Client
	// order keeps the release the state read names, and is shared with the clients the reader makes
	// later where it hands one on (Keeping).
	order *ReleaseOrder
	// wait draws the wait before a program is fetched.
	wait func() time.Duration
	// hooks is the port the reader takes the server's hook on, shared by the clients the reader makes
	// (Hooking); nil names none.
	hooks *HookPort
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
	return &Client{server: strings.TrimRight(server, "/"), key: key, device: device, agent: "makerhome-reader/" + AgentVersion(version), http: noRedirects(client), order: &ReleaseOrder{}, wait: randomWait}, nil
}

// noRedirects is a copy of the client that follows no redirect: a 3xx is answered as it came, and is
// read as core.ErrRedirected, so the key the reader sends in its own header never goes to another
// address.
func noRedirects(client *http.Client) *http.Client {
	copied := *client
	copied.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	return &copied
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

// unlockRequest is the body of an unlock: the action alone, with no credential and no place.
type unlockRequest struct {
	Action string `json:"action"`
}

// unlockAnswer is what the reader reads of the answer to an unlock: whether its place is kept unlocked,
// and until when.
type unlockAnswer struct {
	Allowed       bool            `json:"allowed"`
	UnlockedUntil json.RawMessage `json:"unlockedUntil"`
}

// Unlock asks by the access check whether the place the reader is located at is kept unlocked now, for
// a session or by an admin's unlock (ACC-8, EVT-39, HW-16), and answers until when: zero for locked, and
// zero and unreadable where the moment is not one. The server writes the access record's entry, so the
// reader holds its latch on this answer alone.
func (c *Client) Unlock(ctx context.Context) (time.Time, bool, error) {
	body, err := json.Marshal(unlockRequest{Action: "unlock"})
	if err != nil {
		return time.Time{}, false, fmt.Errorf("writing the unlock: %w", err)
	}
	var answer unlockAnswer
	if err := c.call(ctx, http.MethodPost, paths.Check, body, &answer); err != nil {
		return time.Time{}, false, err
	}
	if !answer.Allowed {
		return time.Time{}, false, nil
	}
	until, unreadable := momentOf(answer.UnlockedUntil)
	return until, unreadable, nil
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
	if err := c.call(ctx, http.MethodPost, paths.Check, body, &answer); err != nil {
		return core.Answer{}, err
	}
	answer.Line1, answer.Line2 = plugins.Clean(answer.Line1), plugins.Clean(answer.Line2)
	answer.Reason, answer.SessionID = plugins.Clean(answer.Reason), plugins.Clean(answer.SessionID)
	answer.Layout = plugins.Clean(answer.Layout)
	return core.Answer(answer), nil
}

// endRequest is the body of ending a session: its reason, and the moment it ended.
type endRequest struct {
	Reason  string `json:"reason"`
	EndedAt string `json:"endedAt"`
}

// EndedAtFormat is how the moment a session ended is written: RFC 3339 in UTC, to the millisecond.
const EndedAtFormat = "2006-01-02T15:04:05.000Z07:00"

// End tells the server a session this reader opened has ended (ACC-9): POST
// /api/v1/toolSessions/{id}/end with the reason and the moment, answered 204. A session that is not
// this key's or not there (404, or the code notFound), and an end the server cannot read (400
// invalidArgument), are answered core.ErrEndNotTaken beside the refusal, since sending it again would
// change nothing.
func (c *Client) End(ctx context.Context, sessionID, reason string, endedAt time.Time) error {
	body, err := json.Marshal(endRequest{Reason: reason, EndedAt: endedAt.UTC().Format(EndedAtFormat)})
	if err != nil {
		return fmt.Errorf("writing the end of a session: %w", err)
	}
	err = c.call(ctx, http.MethodPost, paths.ToolSessions+url.PathEscape(sessionID)+paths.ToolSessionEndSuffix, body, nil)
	var status *StatusError
	if errors.As(err, &status) && (status.Status == http.StatusNotFound || status.Code == "notFound" || status.Status == http.StatusBadRequest || status.Code == "invalidArgument") {
		return fmt.Errorf("%w: %w", core.ErrEndNotTaken, err)
	}
	return err
}

// keyState is the part of the read of who is calling that the reader uses (GET
// /api/v1/integrationKeys/current): the permissions the key holds, and the hardware the key stands for,
// whole, or null, and the pace: how often the server expects to hear from it. The hardware carries the
// screen to show while it waits, its state and its place.
//
// A server from before hardware sends no hardware, and sends the screen at the top.
// The reader reads them inside the hardware first, and at the top where the hardware is absent or
// null, so it works against a server of either age. Every field it does not use is ignored.
//
// inService and outOfServiceReason come inside the hardware, and are read with the screen, at the top
// only where the hardware is absent or null. A missing inService counts as
// in service, and a null reason is none.
type keyState struct {
	PermissionsHeld []string        `json:"permissionsHeld"`
	Hardware        json.RawMessage `json:"hardware"`
	// HeartbeatIntervalSeconds and ExpectedEverySeconds are the pace, under the server's name and an
	// earlier one. Each is read only where it is a number.
	HeartbeatIntervalSeconds json.RawMessage `json:"heartbeatIntervalSeconds"`
	ExpectedEverySeconds     json.RawMessage `json:"expectedEverySeconds"`
	shown
}

// shown is what the server says the reader shows, which is inside the hardware and, from a server
// before hardware, at the top.
type shown struct {
	InService          *bool   `json:"inService"`
	OutOfServiceReason string  `json:"outOfServiceReason"`
	Screen             *screen `json:"screen"`
}

// hardware is the part of the hardware record the reader uses: what it shows, its state, how often
// the server expects to hear from it, the name of its location, and the id of the open session its key
// opened (session, {"id", "startedAt", "endsAt"} or null; only the id is read). Every other field, such as its
// type, its software or what it says it is, and when it was last seen,
// is ignored, under any of their names.
//
// The server is renaming the record's fields, and the reader reads both names, the new one first:
// location before place. The pace is read in State.
//
// A state of online, offline or working is a key that works: the reader is being answered.
//
// UnlockedUntil is the moment until which the server keeps the door unlocked by itself
// (unlockedUntil, a moment in UTC or null), read here and nowhere else in the answer. Absent, null or
// a value that is not a moment is zero, which is locked, and Unreadable is set for the last.
type hardware struct {
	shown
	State         string
	Every         json.RawMessage
	Place         string
	Session       string
	UnlockedUntil time.Time
	Unreadable    bool
	// AtTool is set where the location names a tool: its type, or kind under the earlier name of place,
	// is tool.
	AtTool bool
	// Release is the version of the release the server orders this reader to run (release, null or
	// {"version", "orderedAt"}; only the version is read), exactly as the server gives it, and empty
	// for none. A version that is not text is none.
	Release string
}

// hardwareOf reads the hardware in the state read, and is nil where there is none, it is null, or it
// is not an object. Each field is read by itself, so nothing in it can fail the read: a field that
// cannot be read is none.
func hardwareOf(raw json.RawMessage) *hardware {
	var fields map[string]json.RawMessage
	if json.Unmarshal(raw, &fields) != nil || fields == nil {
		return nil
	}
	found := &hardware{}
	read := func(name string, into any) { _ = json.Unmarshal(fields[name], into) }
	read("state", &found.State)
	read("inService", &found.InService)
	read("outOfServiceReason", &found.OutOfServiceReason)
	read("screen", &found.Screen)
	found.UnlockedUntil, found.Unreadable = momentOf(fields["unlockedUntil"])
	var session struct {
		ID string `json:"id"`
	}
	read("session", &session)
	found.Session = session.ID
	var ordered struct {
		Version string `json:"version"`
	}
	read("release", &ordered)
	found.Release = ordered.Version
	var heartbeat struct {
		ExpectedEverySeconds json.RawMessage `json:"expectedEverySeconds"`
	}
	read("heartbeat", &heartbeat)
	found.Every = heartbeat.ExpectedEverySeconds
	for _, name := range []string{"location", "place"} {
		var where struct {
			Name string `json:"name"`
			Type string `json:"type"`
			Kind string `json:"kind"`
		}
		read(name, &where)
		found.AtTool = found.AtTool || where.Type == "tool" || where.Kind == "tool"
		if found.Place = where.Name; found.Place != "" {
			break
		}
	}
	return found
}

// momentOf reads a moment the server sent: zero where it is absent or null, and zero and unreadable
// where it is anything but text that reads as an RFC 3339 moment.
func momentOf(raw json.RawMessage) (time.Time, bool) {
	trimmed := bytes.TrimSpace(raw)
	if len(trimmed) == 0 || bytes.Equal(trimmed, []byte("null")) {
		return time.Time{}, false
	}
	var text string
	if json.Unmarshal(trimmed, &text) != nil {
		return time.Time{}, true
	}
	moment, err := time.Parse(time.RFC3339, text)
	if err != nil {
		return time.Time{}, true
	}
	return moment, false
}

// Gone are the states of hardware that does not work: its key revoked (revoked, and cutOff, a second
// name the server may give it), or the hardware retired. A state read that names one is taken as a refused key. A key that does not
// work is refused with 401 before any such answer, so this is a guard only.
var Gone = []string{"cutOff", "revoked", "retired"}

// CheckPermission is the permission a key must hold for the reader to make the access check.
const CheckPermission = "access.access.check"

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

// State reads who is calling, the heartbeat (INT-14): GET /api/v1/integrationKeys/current. A 200 says
// the server is in reach and the key works. An empty layout says the server set no screen, and the
// reader shows the words in its own settings. A hardware whose state is one of Gone is answered as a
// refused key.
//
// The release the hardware is ordered to run is kept for Wanted, and a server from before hardware, or
// one that sends no release, orders none.
//
// The door is unlocked only by the hardware's unlockedUntil: a server from before hardware sends none,
// and one at the top of the answer is never read.
//
// The pace is the first of these that is a whole number above zero: the top-level
// heartbeatIntervalSeconds, the server's name for it; the top-level expectedEverySeconds, an earlier
// name; and, from a server that sends neither, the hardware's heartbeat.expectedEverySeconds.
func (c *Client) State(ctx context.Context) (core.Guarded, error) {
	var state keyState
	if err := c.call(ctx, http.MethodGet, paths.State, nil, &state); err != nil {
		return core.Guarded{}, err
	}
	read, every := state.shown, paceOf(state.HeartbeatIntervalSeconds, state.ExpectedEverySeconds)
	guarded := core.Guarded{MayCheck: slices.Contains(state.PermissionsHeld, CheckPermission)}
	ordered := ""
	if found := hardwareOf(state.Hardware); found != nil {
		if slices.Contains(Gone, found.State) {
			return core.Guarded{}, fmt.Errorf("the server says this reader's hardware is %s: %w", found.State, core.ErrKeyRefused)
		}
		ordered = found.Release
		read = found.shown
		if every == nil {
			every = paceOf(found.Every)
		}
		guarded.Place = plugins.Clean(found.Place)
		guarded.Session = plugins.Clean(found.Session)
		guarded.UnlockedUntil, guarded.UnlockedUnreadable, guarded.AtTool = found.UnlockedUntil, found.Unreadable, found.AtTool
	}
	guarded.InService = read.InService == nil || *read.InService
	guarded.Why = plugins.Clean(read.OutOfServiceReason)
	if every != nil {
		guarded.Every = time.Duration(*every) * time.Second
	}
	if read.Screen != nil && read.Screen.Layout != "" {
		guarded.Screen = plugins.NewScreen(read.Screen.Layout, read.Screen.Values)
	}
	c.order.keep(c.server, c.key, ordered)
	return guarded, nil
}

// paceOf is the first of the paces given that is a whole number of seconds above zero, and nil for
// none. One that is absent, null or anything else is passed over.
func paceOf(given ...json.RawMessage) *int {
	for _, raw := range given {
		var seconds int
		if json.Unmarshal(raw, &seconds) == nil && seconds > 0 {
			return &seconds
		}
	}
	return nil
}

// unreadable is an answer that came back and could not be read as JSON.
type unreadable struct{ err error }

func (u *unreadable) Error() string   { return "reading the server's answer: " + u.err.Error() }
func (u *unreadable) Unwrap() []error { return []error{u.err, core.ErrAnswerUnreadable} }

// StatusError is an answer from the server that is not a decision: a refusal of the caller, or a
// failure of the server's. Code is the refusal's code from the server's one catalogue, where the answer
// carried one, and RequestID the server's id for the call, to quote when reporting a fault. It unwraps
// to the core's error for what the reader does about it.
type StatusError struct {
	Status    int
	Code      string
	RequestID string
	Wait      time.Duration
	means     error
}

func (e *StatusError) Error() string {
	text := fmt.Sprintf("the server answered %d %s", e.Status, e.Code)
	if e.RequestID != "" {
		text += ", request " + e.RequestID
	}
	return text
}

func (e *StatusError) Unwrap() error { return e.means }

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
	case e.Status >= 300 && e.Status <= 399:
		e.means = core.ErrRedirected
	case e.Status == http.StatusUnauthorized || e.Code == "noCredential":
		e.means = core.ErrKeyRefused
	case e.Code == "permissionMissing":
		e.means = core.ErrMayNotAsk
	case e.Code == "addressBlocked":
		e.means = core.ErrAddressBlocked
	case e.Code == "addressNotAllowed":
		e.means = core.ErrAddressNotAllowed
	case e.Status == http.StatusTooManyRequests || e.Code == "overLimit":
		e.means = core.ErrOverLimit
		if seconds, err := strconv.Atoi(strings.TrimSpace(response.Header.Get("Retry-After"))); err == nil && seconds > 0 {
			e.Wait = time.Duration(seconds) * time.Second
		}
	case e.Status == http.StatusNotFound || e.Code == "notFound":
		e.means = core.ErrNotOffered
	case e.Status == http.StatusBadRequest || e.Status == http.StatusRequestEntityTooLarge || e.Code == "invalidArgument" || e.Code == "requestTooLarge":
		e.means = core.ErrOwnFault
	}
	return e
}

// clockOr is a failed call, told apart where it failed because the Pi's clock is not set yet, and where
// the server's certificate is not one the reader trusts, or not the one it pins.
func clockOr(err error) error {
	var invalid x509.CertificateInvalidError
	if errors.As(err, &invalid) && invalid.Reason == x509.Expired && invalid.Cert != nil && time.Now().Before(invalid.Cert.NotBefore) {
		return fmt.Errorf("calling the server: its certificate is valid from %s: %w", invalid.Cert.NotBefore.UTC().Format(time.RFC3339), core.ErrClockNotSet)
	}
	var unknown x509.UnknownAuthorityError
	var host x509.HostnameError
	if errors.As(err, &unknown) || errors.As(err, &host) || errors.As(err, &invalid) || errors.Is(err, errNotPinned) {
		return fmt.Errorf("calling the server: %w: %w", core.ErrNotTrusted, err)
	}
	return fmt.Errorf("calling the server: %w", err)
}

type refusal struct {
	Error struct {
		Code string `json:"code"`
	} `json:"error"`
}

func (c *Client) call(ctx context.Context, method, path string, body []byte, into any) error {
	request, err := http.NewRequestWithContext(withPin(ctx, c.pin), method, c.server+path, bytes.NewReader(body))
	if err != nil {
		return fmt.Errorf("making the request for %s: %w", path, err)
	}
	// An integration key travels in the API's own header for one (API-22).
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
	if err := c.pinHeld(response); err != nil {
		return err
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
