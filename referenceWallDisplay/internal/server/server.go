// Package server is the one caller of the server's API. It reads the key's own state, the heartbeat,
// the reads each screen draws from, and the health report that names the port the display takes the
// server's hook on. The read of the key's own state also checks a key typed at
// set-up before it is kept. Every call goes over HTTPS with the certificate checked against the
// device's trust store, and carries the key in MH-Integration-Key.
package server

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
	"strconv"
	"strings"
	"time"
)

// What a call's failure means for the display. A StatusError unwraps to one of these.
var (
	// ErrNoKey is a display with no key to call with: it is not set up.
	ErrNoKey = errors.New("there is no key")
	// ErrNoServer is a display that belongs to no server yet.
	ErrNoServer = errors.New("the display belongs to no server")
	// ErrKeyRefused is a key the server no longer takes: 401, or hardware revoked or retired.
	ErrKeyRefused = errors.New("the server refused the key")
	// ErrMayNotAsk is 403 permissionMissing: the key may not make this read.
	ErrMayNotAsk = errors.New("the key may not make this read")
	// ErrAddressNotAllowed is 403 addressNotAllowed: a call from outside the building's own network.
	ErrAddressNotAllowed = errors.New("the server does not take calls from this network")
	// ErrOverLimit is 429 overLimit: wait the seconds in Retry-After.
	ErrOverLimit = errors.New("over the server's rate limit")
	// ErrClockNotSet is a certificate not valid yet because the device's clock is not set yet.
	ErrClockNotSet = errors.New("the device's clock is not set yet")
	// ErrNotTrusted is a server whose certificate the device does not trust.
	ErrNotTrusted = errors.New("the server's certificate is not trusted")
	// ErrRedirected is an answer that sends the display to another address, which it never follows.
	ErrRedirected = errors.New("the server answered with a redirect, which the display does not follow")
)

// answerLimit is the most of a short answer that is read, and listLimit the most of one page of a list.
const (
	answerLimit = 1 << 16
	listLimit   = 4 << 20
)

// The addresses the display calls.
const (
	pathCurrent   = "/api/v1/integrationKeys/current"
	pathPresences = "/api/v1/presences"
	pathSessions  = "/api/v1/sessions"
	pathHealth    = "/api/v1/hardware/current/health"
	pathOrg       = "/api/v1/organization"
	pathLogos     = "/api/v1/organization/logos/"
	pathPhotos    = "/api/v1/presencePhotos/"
	pathNotices   = "/api/v1/announcements"
)

// Client calls one server with one key.
type Client struct {
	server string
	key    string
	// pin is the fingerprint of the server's certificate every call pins, and empty where the trust
	// store checks it (Pinned).
	pin   string
	agent string
	http  *http.Client
	hooks *HookPort
}

// New makes a Client. The server's address must begin https://. The version is the program's, which
// every call carries as makerhome-wall-display/<version> and nothing else that names the device.
func New(server, key, version string, client *http.Client) (*Client, error) {
	address, err := url.Parse(server)
	if err != nil || address.Scheme != "https" || address.Host == "" {
		return nil, fmt.Errorf("the server's address must begin https://, and %q does not", server)
	}
	if key == "" {
		return nil, ErrNoKey
	}
	return &Client{server: strings.TrimRight(server, "/"), key: key, agent: Agent(version), http: noRedirects(client)}, nil
}

// noRedirects is a copy of the client that follows no redirect: a 3xx is answered as it came, and is
// a failure, so the key is never sent to an address the server pointed at.
func noRedirects(client *http.Client) *http.Client {
	copied := *client
	copied.CheckRedirect = func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }
	return &copied
}

// Agent is the User-Agent every call carries.
func Agent(version string) string {
	return "makerhome-wall-display/" + AgentVersion(version)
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

// Clean makes a text from the server one line of plain text: a control or formatting character becomes
// a space, and the text is cut at 200 characters.
func Clean(text string) string {
	var b strings.Builder
	count := 0
	for _, r := range text {
		if count == 200 {
			break
		}
		if r < 0x20 || r == 0x7f || r >= 0x80 && r < 0xa0 || r >= 0x200b && r <= 0x200f || r >= 0x2028 && r <= 0x202e || r >= 0x2060 && r <= 0x206f || r == 0xfeff {
			r = ' '
		}
		b.WriteRune(r)
		count++
	}
	return strings.TrimSpace(b.String())
}

// Hardware is the part of the key's own state the display uses: the hardware's name, the layout of
// the screen chosen for it on the Hardware page or the web page chosen in its place, and the pace the
// server expects to hear from it at.
type Hardware struct {
	Name   string
	Layout string
	// URL is the web page chosen as its screen, as the server sent it, and empty for none. WebPage checks
	// it before the browser is started on it.
	URL   string
	Every time.Duration
}

// Current reads who is calling, the heartbeat: GET /api/v1/integrationKeys/current. A hardware whose
// state is revoked or retired is answered as a refused key. A key with no hardware has no screen.
func (c *Client) Current(ctx context.Context) (Hardware, error) {
	var state struct {
		HeartbeatIntervalSeconds *int `json:"heartbeatIntervalSeconds"`
		Hardware                 *struct {
			Name   string `json:"name"`
			State  string `json:"state"`
			Screen *struct {
				Layout string  `json:"layout"`
				URL    *string `json:"url"`
			} `json:"screen"`
		} `json:"hardware"`
	}
	if err := c.get(ctx, pathCurrent, nil, answerLimit, &state); err != nil {
		return Hardware{}, err
	}
	var found Hardware
	if state.HeartbeatIntervalSeconds != nil && *state.HeartbeatIntervalSeconds > 0 {
		found.Every = time.Duration(*state.HeartbeatIntervalSeconds) * time.Second
	}
	if state.Hardware != nil {
		if state.Hardware.State == "revoked" || state.Hardware.State == "retired" {
			return Hardware{}, fmt.Errorf("the server says this display is %s: %w", state.Hardware.State, ErrKeyRefused)
		}
		found.Name = Clean(state.Hardware.Name)
		if state.Hardware.Screen != nil {
			found.Layout = Clean(state.Hardware.Screen.Layout)
			if state.Hardware.Screen.URL != nil {
				found.URL = *state.Hardware.Screen.URL
			}
		}
	}
	return found, nil
}

// StatusError is an answer from the server that is not a success. Code is the refusal's code, where the
// answer carried one, and RequestID the server's id for the call. It unwraps to what the display does
// about it.
type StatusError struct {
	Status    int
	Code      string
	RequestID string
	Wait      time.Duration
	means     error
}

// Error says the status and the code, and never anything the call carried.
func (e *StatusError) Error() string {
	text := fmt.Sprintf("the server answered %d %s", e.Status, e.Code)
	if e.RequestID != "" {
		text += ", request " + e.RequestID
	}
	return text
}

// Unwrap is what the refusal means.
func (e *StatusError) Unwrap() error { return e.means }

// RetryAfter is the wait a 429 asked for, and zero where it asked none.
func RetryAfter(err error) time.Duration {
	var status *StatusError
	if errors.As(err, &status) {
		return status.Wait
	}
	return 0
}

// refused reads a refusal: its status and its code say what the display does.
func refused(response *http.Response) *StatusError {
	var body struct {
		Error struct {
			Code string `json:"code"`
		} `json:"error"`
	}
	_ = json.NewDecoder(io.LimitReader(response.Body, answerLimit)).Decode(&body)
	e := &StatusError{Status: response.StatusCode, Code: Clean(body.Error.Code), RequestID: Clean(response.Header.Get("MH-Request-Id"))}
	if len(e.RequestID) > 100 {
		e.RequestID = e.RequestID[:100]
	}
	switch {
	case e.Status >= 300 && e.Status <= 399:
		e.means = ErrRedirected
	case e.Status == http.StatusUnauthorized || e.Code == "noCredential":
		e.means = ErrKeyRefused
	case e.Code == "permissionMissing":
		e.means = ErrMayNotAsk
	case e.Code == "addressNotAllowed":
		e.means = ErrAddressNotAllowed
	case e.Status == http.StatusTooManyRequests || e.Code == "overLimit":
		e.means = ErrOverLimit
		if seconds, err := strconv.Atoi(strings.TrimSpace(response.Header.Get("Retry-After"))); err == nil && seconds > 0 {
			e.Wait = time.Duration(seconds) * time.Second
		}
	}
	return e
}

// unreachable is a call that failed before any answer, told apart where it failed because the
// device's clock is not set yet, and where the server's certificate is not one the device trusts, or not
// the one it pins.
func unreachable(err error) error {
	var invalid x509.CertificateInvalidError
	if errors.As(err, &invalid) && invalid.Reason == x509.Expired && invalid.Cert != nil && time.Now().Before(invalid.Cert.NotBefore) {
		return fmt.Errorf("calling the server: its certificate is valid from %s: %w", invalid.Cert.NotBefore.UTC().Format(time.RFC3339), ErrClockNotSet)
	}
	var unknown x509.UnknownAuthorityError
	var host x509.HostnameError
	if errors.As(err, &unknown) || errors.As(err, &host) || errors.As(err, &invalid) || errors.Is(err, errNotPinned) {
		return fmt.Errorf("calling the server: %w: %w", ErrNotTrusted, err)
	}
	return fmt.Errorf("calling the server: %w", err)
}

// get makes a keyed GET and reads its answer, of at most limit bytes, into into.
func (c *Client) get(ctx context.Context, path string, query url.Values, limit int64, into any) error {
	address := path
	if len(query) > 0 {
		address += "?" + query.Encode()
	}
	return c.call(ctx, http.MethodGet, address, nil, limit, into)
}

// call makes one keyed call with a JSON body or none, and reads its answer, of at most limit bytes,
// into into, where into is not nil. Any answer in the 200s is a success.
func (c *Client) call(ctx context.Context, method, path string, body []byte, limit int64, into any) error {
	var sent io.Reader
	if body != nil {
		sent = bytes.NewReader(body)
	}
	request, err := http.NewRequestWithContext(withPin(ctx, c.pin), method, c.server+path, sent)
	if err != nil {
		return fmt.Errorf("making the request for %s: %w", path, err)
	}
	// An integration key travels in the API's own header for one, never in Authorization.
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("Accept", "application/json")
	request.Header.Set("User-Agent", c.agent)
	if body != nil {
		request.Header.Set("Content-Type", "application/json")
	}
	response, err := c.http.Do(request)
	if err != nil {
		return unreachable(err)
	}
	if err := c.pinHeld(response); err != nil {
		return err
	}
	defer response.Body.Close()
	if response.StatusCode < 200 || response.StatusCode > 299 {
		return refused(response)
	}
	if into == nil {
		return nil
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, limit)).Decode(into); err != nil {
		return fmt.Errorf("reading the server's answer to %s: %w", path, err)
	}
	return nil
}
