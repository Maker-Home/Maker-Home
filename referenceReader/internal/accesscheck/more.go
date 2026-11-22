package accesscheck

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"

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

// Keys checks a key scanned at a reader that is not set up, at whichever server the reader belongs
// to, or the one the key names at a reader that belongs to none, over the same checked HTTPS as every
// other call. The key goes in MH-Integration-Key on a request that is sent only once the server's
// certificate is checked, so a server the reader does not trust is never given it, and a redirect is
// never followed.
type Keys struct {
	Device  string
	Version string
	HTTP    *http.Client
}

// CheckKey reads who is calling at the server given with the key, as the heartbeat does, and answers
// nil on a 200 that says the key works. The answer is not kept: the reader reads its state afresh once
// the key is saved. A key the server refuses as no credential, or whose hardware is revoked or
// retired, answers core.ErrKeyRefused; any other refusal is the server's refusal as for any call.
func (k Keys) CheckKey(ctx context.Context, server, key string) error {
	client, err := New(server, key, k.Device, k.Version, k.HTTP)
	if err != nil {
		return err
	}
	_, err = client.State(ctx)
	return err
}
