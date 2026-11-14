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
	"strings"
	"time"

	"makerhome/referenceReader/internal/core"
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
// reader guards, and is empty for a reader at a door. The version is the reader's, which every call
// carries as makerhome-reader/<version> and nothing else that names the Pi or a person.
func New(server, key, device, version string, client *http.Client) (*Client, error) {
	address, err := url.Parse(server)
	if err != nil || address.Scheme != "https" || address.Host == "" {
		return nil, fmt.Errorf("the server's address must begin https://, and %q does not", server)
	}
	if key == "" {
		return nil, core.ErrNoKey
	}
	if version == "" {
		version = "dev"
	}
	return &Client{server: strings.TrimRight(server, "/"), key: key, device: device, agent: "makerhome-reader/" + version, http: client}, nil
}

type checkRequest struct {
	Credential string `json:"credential"`
	Action     string `json:"action"`
}

// checkAnswer is ACC-8's flat answer, with one optional field the design does not have yet: layout,
// the name of the layout that shows it. To confirm with the server.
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

// deviceState is the part of the state read the reader uses. The design does not yet give its shape,
// so what is read is a proposal, to confirm with the server: inService, where a missing one counts as
// in service; outOfServiceReason, the server's words for why; and screen, the layout to show while
// the reader waits and its values.
type deviceState struct {
	InService          *bool   `json:"inService"`
	OutOfServiceReason string  `json:"outOfServiceReason"`
	Screen             *screen `json:"screen"`
}

// screen is a waiting screen as the server sends it. A value is text or a list of texts, and anything
// else is dropped. Nothing in it can fail the read: a screen that cannot be read is no screen.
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
		switch text := value.(type) {
		case string:
			values = append(values, plugins.Value{Name: name, Lines: []string{text}})
		case []any:
			var lines []string
			for _, each := range text {
				if line, ok := each.(string); ok {
					lines = append(lines, line)
				}
			}
			values = append(values, plugins.Value{Name: name, Lines: lines})
		}
	}
	return values
}

// State asks for the state of what the reader guards and what to show while it waits, which also
// shows the server the reader is alive (INT-14). A reader with no device asks the API's own address,
// and any answer from the server counts as in reach: the design gives no state to read for an area. Its
// answer is read as a device's is, where it has the same fields, so a door can be sent a waiting screen
// too. To confirm with the server.
func (c *Client) State(ctx context.Context) (core.Guarded, error) {
	var state deviceState
	if c.device == "" {
		err := c.call(ctx, http.MethodGet, "/api/v1", nil, &state)
		var answered *StatusError
		var unread *unreadable
		if errors.As(err, &answered) || errors.As(err, &unread) {
			return core.Guarded{InService: true}, nil
		}
		if err != nil {
			return core.Guarded{}, err
		}
	} else if err := c.call(ctx, http.MethodGet, "/api/v1/devices/"+url.PathEscape(c.device), nil, &state); err != nil {
		return core.Guarded{}, err
	}
	guarded := core.Guarded{InService: state.InService == nil || *state.InService, Why: plugins.Clean(state.OutOfServiceReason)}
	if state.Screen != nil && (state.Screen.Layout != "" || len(state.Screen.Values) > 0) {
		guarded.Screen = plugins.NewScreen(state.Screen.Layout, state.Screen.Values)
	}
	return guarded, nil
}

// unreadable is an answer that came back and could not be read as JSON.
type unreadable struct{ err error }

func (u *unreadable) Error() string { return "reading the server's answer: " + u.err.Error() }
func (u *unreadable) Unwrap() error { return u.err }

// StatusError is an answer from the server that is not a decision: the caller itself has a problem.
// Code is the refusal's code from the server's one catalogue, where the answer carried one.
type StatusError struct {
	Status int
	Code   string
}

func (e *StatusError) Error() string {
	return fmt.Sprintf("the server answered %d %s", e.Status, e.Code)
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
		var invalid x509.CertificateInvalidError
		if errors.As(err, &invalid) && invalid.Reason == x509.Expired && invalid.Cert != nil && time.Now().Before(invalid.Cert.NotBefore) {
			return fmt.Errorf("calling the server: its certificate is valid from %s: %w", invalid.Cert.NotBefore.UTC().Format(time.RFC3339), core.ErrClockNotSet)
		}
		return fmt.Errorf("calling the server: %w", err)
	}
	defer response.Body.Close()
	if response.StatusCode < 200 || response.StatusCode > 299 {
		var refused refusal
		_ = json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(&refused)
		switch {
		case refused.Error.Code == "noCredential" || response.StatusCode == http.StatusUnauthorized:
			return core.ErrKeyRefused
		case refused.Error.Code == "permissionMissing":
			return core.ErrKeyNotAllowed
		}
		return &StatusError{Status: response.StatusCode, Code: refused.Error.Code}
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
