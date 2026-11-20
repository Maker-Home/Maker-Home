// Package server is the one caller of the server's API. It reads the key's own state, the heartbeat,
// the reads each screen draws from, and hands a set-up code in. Every call goes over HTTPS with the
// certificate checked against the device's trust store, and carries the key in MH-Integration-Key.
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
	// ErrAlreadySetUp is 422 alreadySetUp to a set-up code.
	ErrAlreadySetUp = errors.New("the hardware is already set up")
	// ErrOverLimit is 429 overLimit: wait the seconds in Retry-After.
	ErrOverLimit = errors.New("over the server's rate limit")
	// ErrCodeGone is a set-up code the server answers with 404: unknown, used or ended.
	ErrCodeGone = errors.New("the set-up code is not good")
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
	pathCurrent      = "/api/v1/integrationKeys/current"
	pathHardwareKeys = "/api/v1/hardwareKeys"
	pathPresences    = "/api/v1/presences"
	pathEvents       = "/api/v1/events"
)

// Client calls one server with one key.
type Client struct {
	server string
	key    string
	agent  string
	http   *http.Client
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
// a failure, so the key and a set-up code are never sent to an address the server pointed at.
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
// the screen chosen for it on the Hardware page, and the pace the server expects to hear from it at.
type Hardware struct {
	Name   string
	Layout string
	Every  time.Duration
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
				Layout string `json:"layout"`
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
	case e.Code == "alreadySetUp":
		e.means = ErrAlreadySetUp
	case e.Status == http.StatusTooManyRequests || e.Code == "overLimit":
		e.means = ErrOverLimit
		if seconds, err := strconv.Atoi(strings.TrimSpace(response.Header.Get("Retry-After"))); err == nil && seconds > 0 {
			e.Wait = time.Duration(seconds) * time.Second
		}
	}
	return e
}

// unreachable is a call that failed before any answer, told apart where it failed because the
// device's clock is not set yet, and where the server's certificate is not one the device trusts.
func unreachable(err error) error {
	var invalid x509.CertificateInvalidError
	if errors.As(err, &invalid) && invalid.Reason == x509.Expired && invalid.Cert != nil && time.Now().Before(invalid.Cert.NotBefore) {
		return fmt.Errorf("calling the server: its certificate is valid from %s: %w", invalid.Cert.NotBefore.UTC().Format(time.RFC3339), ErrClockNotSet)
	}
	var unknown x509.UnknownAuthorityError
	var host x509.HostnameError
	if errors.As(err, &unknown) || errors.As(err, &host) || errors.As(err, &invalid) {
		return fmt.Errorf("calling the server: %w: %w", ErrNotTrusted, err)
	}
	return fmt.Errorf("calling the server: %w", err)
}

// get makes a keyed GET and reads its answer, of at most limit bytes, into into.
func (c *Client) get(ctx context.Context, path string, query url.Values, limit int64, into any) error {
	address := c.server + path
	if len(query) > 0 {
		address += "?" + query.Encode()
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, address, nil)
	if err != nil {
		return fmt.Errorf("making the request for %s: %w", path, err)
	}
	// An integration key travels in the API's own header for one, never in Authorization.
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("Accept", "application/json")
	request.Header.Set("User-Agent", c.agent)
	response, err := c.http.Do(request)
	if err != nil {
		return unreachable(err)
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return refused(response)
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, limit)).Decode(into); err != nil {
		return fmt.Errorf("reading the server's answer to %s: %w", path, err)
	}
	return nil
}

// TakeCode hands a set-up code to the server at the address given, with no key: POST
// /api/v1/hardwareKeys {"code": "mhs_..."}, answered 201 {"key": "...", "hardware": {...}} once. It
// hands in the code alone. The code is sent only once the server's certificate is checked, so a server
// the device does not trust is given nothing. It answers the key and the hardware's name. A 404 is a
// code unknown, used or ended.
func TakeCode(ctx context.Context, server, code, version string, client *http.Client) (key, name string, err error) {
	address, err := url.Parse(server)
	if err != nil || address.Scheme != "https" || address.Host == "" {
		return "", "", fmt.Errorf("the server's address must begin https://, and %q does not", server)
	}
	body, err := json.Marshal(map[string]string{"code": code})
	if err != nil {
		return "", "", fmt.Errorf("writing the set-up code: %w", err)
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, strings.TrimRight(server, "/")+pathHardwareKeys, bytes.NewReader(body))
	if err != nil {
		return "", "", fmt.Errorf("making the request for %s: %w", pathHardwareKeys, err)
	}
	request.Header.Set("Accept", "application/json")
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("User-Agent", Agent(version))
	response, err := noRedirects(client).Do(request)
	if err != nil {
		return "", "", unreachable(err)
	}
	defer response.Body.Close()
	if response.StatusCode == http.StatusNotFound {
		return "", "", fmt.Errorf("the server answered 404 to the set-up code: %w", ErrCodeGone)
	}
	if response.StatusCode != http.StatusCreated && response.StatusCode != http.StatusOK {
		return "", "", refused(response)
	}
	var answer struct {
		Key      string `json:"key"`
		Hardware struct {
			Name string `json:"name"`
		} `json:"hardware"`
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, answerLimit)).Decode(&answer); err != nil {
		return "", "", fmt.Errorf("reading the server's answer to the set-up code: %w", err)
	}
	key = strings.TrimSpace(answer.Key)
	if key == "" || len(key) > 512 || Clean(key) != key || strings.Contains(key, " ") {
		return "", "", errors.New("the server's answer to the set-up code holds no key")
	}
	return key, Clean(answer.Hardware.Name), nil
}
