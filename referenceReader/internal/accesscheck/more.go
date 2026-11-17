package accesscheck

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/paths"
	"makerhome/referenceReader/plugins"
)

// healthReport is the body of the health report: the version running and every fault it has now, sent
// as PUT /api/v1/hardware/current/health, the key saying which hardware it is. The server names the
// call and builds it later. The body is the reader's, to confirm.
type healthReport struct {
	Version string        `json:"version"`
	Faults  []healthFault `json:"faults"`
}

type healthFault struct {
	Code string `json:"code"`
	Part string `json:"part"`
	Text string `json:"text"`
}

// Report tells the server the reader's health. An empty list says it is well.
func (c *Client) Report(ctx context.Context, faults []core.Fault) error {
	report := healthReport{Version: strings.TrimPrefix(c.agent, "makerhome-reader/"), Faults: []healthFault{}}
	for _, fault := range faults {
		report.Faults = append(report.Faults, healthFault{Code: fault.Code, Part: fault.Part, Text: fault.Text})
	}
	body, err := json.Marshal(report)
	if err != nil {
		return fmt.Errorf("writing the health report: %w", err)
	}
	return c.call(ctx, http.MethodPut, paths.Health, body, nil)
}

// Wanted asks which version the server names for this reader: GET paths.Release, answered
// {"version": "0.3.0"}, or 204 where it names none. A server that does not offer the call answers
// core.ErrNotOffered. To confirm with the server.
func (c *Client) Wanted(ctx context.Context) (string, error) {
	var wanted struct {
		Version string `json:"version"`
	}
	err := c.call(ctx, http.MethodGet, paths.Release, nil, &wanted)
	var unread *unreadable
	switch {
	case errors.As(err, &unread):
		return "", nil
	case err != nil:
		return "", err
	}
	return plugins.Clean(wanted.Version), nil
}

// Statement fetches a version's signed statement: GET paths.ReleaseFiles + {version}/statement. To
// confirm with the server.
func (c *Client) Statement(ctx context.Context, version string) ([]byte, error) {
	body, _, err := c.fetch(ctx, paths.ReleaseFiles+url.PathEscape(version)+"/statement", 0)
	if err != nil {
		return nil, err
	}
	defer body.Close()
	text, err := io.ReadAll(io.LimitReader(body, 4097))
	if err != nil {
		return nil, fmt.Errorf("reading the statement: %w", err)
	}
	return text, nil
}

// Program fetches a version's program from an offset: GET paths.ReleaseFiles + {version}/program, with
// a Range from the offset. A server that sends the whole file says so with 200, and fromStart is
// then set. To confirm with the server.
func (c *Client) Program(ctx context.Context, version string, offset int64) (io.ReadCloser, bool, error) {
	return c.fetch(ctx, paths.ReleaseFiles+url.PathEscape(version)+"/program", offset)
}

// fetch makes a keyed GET for a file, with a client that has no time limit of its own: the context
// sets it, since a program takes longer to fetch on a weak network than any one call.
func (c *Client) fetch(ctx context.Context, path string, offset int64) (io.ReadCloser, bool, error) {
	request, err := http.NewRequestWithContext(ctx, http.MethodGet, c.server+path, nil)
	if err != nil {
		return nil, false, fmt.Errorf("making the request for %s: %w", path, err)
	}
	request.Header.Set("MH-Integration-Key", c.key)
	request.Header.Set("User-Agent", c.agent)
	if offset > 0 {
		request.Header.Set("Range", fmt.Sprintf("bytes=%d-", offset))
	}
	files := *c.http
	files.Timeout = 0
	response, err := files.Do(request)
	if err != nil {
		return nil, false, clockOr(err)
	}
	switch response.StatusCode {
	case http.StatusOK:
		return response.Body, true, nil
	case http.StatusPartialContent:
		return response.Body, false, nil
	}
	defer response.Body.Close()
	return nil, false, refused(response)
}

// Enroler sets up a reader that has no key, with no key of its own, over the same checked HTTPS as
// every other call: by a set-up code the server showed and the reader scanned (TakeCode), and by the
// reader's own one-time code that a steward approves (Begin and Claim).
type Enroler struct {
	server string
	agent  string
	http   *http.Client
}

// NewEnroler makes an Enroler for a server whose address begins https://.
func NewEnroler(server, version string, client *http.Client) (*Enroler, error) {
	checked, err := New(server, "none", "", version, client)
	if err != nil {
		return nil, err
	}
	return &Enroler{server: checked.server, agent: checked.agent, http: client}, nil
}

// Begin tells the server a one-time code and the proof of the reader's secret for it:
// POST paths.SetUpRequests {"code": "K7QM3XWD", "proof": "<sha256 of the secret, in hex>"},
// answered 201 {"link": "https://.../K7QM3XWD", "seconds": 600}. To confirm with the server.
func (e *Enroler) Begin(ctx context.Context, code, proof string) (string, time.Duration, error) {
	body, err := json.Marshal(map[string]string{"code": code, "proof": proof})
	if err != nil {
		return "", 0, fmt.Errorf("writing the code: %w", err)
	}
	var answer struct {
		Link    string `json:"link"`
		Seconds int    `json:"seconds"`
	}
	status, err := e.post(ctx, paths.SetUpRequests, body, &answer)
	if err != nil {
		return "", 0, err
	}
	if status == http.StatusNotFound {
		return "", 0, fmt.Errorf("the server answered 404 to setting up with a code: %w", core.ErrNotOffered)
	}
	if status != http.StatusCreated && status != http.StatusOK {
		return "", 0, &StatusError{Status: status}
	}
	link := plugins.Clean(answer.Link)
	if !strings.HasPrefix(link, "https://") && !strings.HasPrefix(link, "http://") {
		link = ""
	}
	return link, time.Duration(answer.Seconds) * time.Second, nil
}

// Claim asks for the key a steward approved: POST paths.SetUpRequests + /{code}/claim
// {"secret": "<the secret, in hex>"}, answered 202 while it waits, 200 {"key": "..."} once, and 404
// for a code the server does not hold, or a secret that is not the code's. To confirm with the server.
func (e *Enroler) Claim(ctx context.Context, code, secret string) (string, error) {
	body, err := json.Marshal(map[string]string{"secret": secret})
	if err != nil {
		return "", fmt.Errorf("writing the claim: %w", err)
	}
	var answer struct {
		Key string `json:"key"`
	}
	status, err := e.post(ctx, paths.SetUpRequests+"/"+url.PathEscape(code)+"/claim", body, &answer)
	switch {
	case err != nil:
		return "", err
	case status == http.StatusAccepted:
		return "", core.ErrWaiting
	case status == http.StatusNotFound || status == http.StatusGone:
		return "", core.ErrCodeGone
	case status != http.StatusOK:
		return "", &StatusError{Status: status}
	}
	return aKey(answer.Key)
}

// aKey is a key the server sent, checked to be one: one word of plain text, at most 512 characters.
func aKey(sent string) (string, error) {
	key := strings.TrimSpace(sent)
	if key == "" || len(key) > 512 || plugins.Clean(key) != key || strings.Contains(key, " ") {
		return "", errors.New("the server's key cannot be a key")
	}
	return key, nil
}

// TakeCode hands the server a set-up code the reader scanned, as it was scanned, and answers the key it
// gives: POST /api/v1/hardwareKeys {"code": "mhs_..."}, called with no key, answered 201 {"key":
// "...", "hardware": {...}} once. The reader reads its state afresh with the key, so the hardware in
// the answer is not read. A 404 is a code unknown, used or ended, answered core.ErrCodeGone; any other
// refusal is the server's refusal as for any call, and the reader never asks again by itself.
func (e *Enroler) TakeCode(ctx context.Context, code string) (string, error) {
	body, err := json.Marshal(map[string]string{"code": code})
	if err != nil {
		return "", fmt.Errorf("writing the set-up code: %w", err)
	}
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, e.server+paths.HardwareKeys, bytes.NewReader(body))
	if err != nil {
		return "", fmt.Errorf("making the request for %s: %w", paths.HardwareKeys, err)
	}
	request.Header.Set("Accept", "application/json")
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("User-Agent", e.agent)
	response, err := e.http.Do(request)
	if err != nil {
		return "", clockOr(err)
	}
	defer response.Body.Close()
	if response.StatusCode == http.StatusNotFound {
		_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 1<<16))
		return "", fmt.Errorf("the server answered 404 to the set-up code: %w", core.ErrCodeGone)
	}
	if response.StatusCode != http.StatusCreated && response.StatusCode != http.StatusOK {
		return "", refused(response)
	}
	var answer struct {
		Key string `json:"key"`
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(&answer); err != nil {
		return "", &unreadable{err: err}
	}
	return aKey(answer.Key)
}

// Codes hands set-up codes in at whichever server the reader belongs to, or the one a code names at a
// reader that belongs to none, over the same checked HTTPS as every other call. The code goes in the
// body of a request that is sent only once the server's certificate is checked, so a server the reader
// does not trust is never given it.
type Codes struct {
	Version string
	HTTP    *http.Client
}

// TakeCode hands a set-up code to the server at the address given, as Enroler.TakeCode does.
func (c Codes) TakeCode(ctx context.Context, server, code string) (string, error) {
	enroler, err := NewEnroler(server, c.Version, c.HTTP)
	if err != nil {
		return "", err
	}
	return enroler.TakeCode(ctx, code)
}

func (e *Enroler) post(ctx context.Context, path string, body []byte, into any) (int, error) {
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, e.server+path, strings.NewReader(string(body)))
	if err != nil {
		return 0, fmt.Errorf("making the request for %s: %w", path, err)
	}
	request.Header.Set("Accept", "application/json")
	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("User-Agent", e.agent)
	response, err := e.http.Do(request)
	if err != nil {
		return 0, clockOr(err)
	}
	defer response.Body.Close()
	if response.StatusCode == http.StatusOK || response.StatusCode == http.StatusCreated {
		if err := json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(into); err != nil {
			return 0, &unreadable{err: err}
		}
	}
	_, _ = io.Copy(io.Discard, io.LimitReader(response.Body, 1<<16))
	return response.StatusCode, nil
}
