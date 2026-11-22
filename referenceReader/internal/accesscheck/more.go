package accesscheck

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/paths"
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

// ReleaseOrder keeps the release the server last named for this reader in a state read, with the server
// and key it was read with. The reader's loop and its update share one, so the update learns its order
// from the state read the loop already makes, and makes no call of its own for it. It is safe to use
// from both at once.
type ReleaseOrder struct {
	mu      sync.Mutex
	read    bool
	from    string
	version string
}

// keep records what a state read at a server with a key said of the release: its version, or empty for
// none.
func (o *ReleaseOrder) keep(server, key, version string) {
	o.mu.Lock()
	defer o.mu.Unlock()
	o.read, o.from, o.version = true, server+" "+key, version
}

// last is the version the last state read at that server with that key named, and whether there was
// one.
func (o *ReleaseOrder) last(server, key string) (string, bool) {
	o.mu.Lock()
	defer o.mu.Unlock()
	if !o.read || o.from != server+" "+key {
		return "", false
	}
	return o.version, true
}

// Keeping has the client keep the release its state reads name in the order given, which other
// clients share, and answers the client.
func (c *Client) Keeping(order *ReleaseOrder) *Client {
	c.order = order
	return c
}

// Wanted is the version of the release the server orders this reader to run: hardware.release.version
// in the state read, GET paths.State, exactly as the server gives it, and empty where release is null
// or absent. It is the last state read's at this server with this key, which the reader's loop makes;
// only where none has been made yet does it read the state itself.
func (c *Client) Wanted(ctx context.Context) (string, error) {
	if version, ok := c.order.last(c.server, c.key); ok {
		return version, nil
	}
	if _, err := c.State(ctx); err != nil {
		return "", err
	}
	version, _ := c.order.last(c.server, c.key)
	return version, nil
}

// Statement fetches a version's signed statement: GET paths.ReleaseFiles + {version}/statement, as
// text. A version the server does not order this reader to run is not found.
func (c *Client) Statement(ctx context.Context, version string) ([]byte, error) {
	body, _, err := c.fetch(ctx, paths.ReleaseFiles+url.PathEscape(version)+paths.StatementSuffix, 0)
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

// ProgramWaitAtMost is the longest the reader waits, at random, before it fetches a program. Each read
// of a program holds one of the server's few workers for its whole transfer, and readers started
// together, or ordered together, would ask in step and could hold every worker while doors wait. A
// wait drawn afresh for each fetch spreads them apart. A minute is short beside an update, and the door
// is never held up by it: the update is fetched beside the loop, which goes on answering scans.
const ProgramWaitAtMost = time.Minute

// randomWait draws a wait from none to ProgramWaitAtMost. It spreads readers apart and guards nothing,
// so the plain random source serves.
func randomWait() time.Duration {
	return time.Duration(rand.Int64N(int64(ProgramWaitAtMost) + 1))
}

// WaitingBeforePrograms has the client draw its wait before each program from the function given, as a
// test does to fix it, and answers the client. A wait drawn outside none to ProgramWaitAtMost is held to
// it.
func (c *Client) WaitingBeforePrograms(draw func() time.Duration) *Client {
	c.wait = draw
	return c
}

// Program fetches a version's program from an offset: GET paths.ReleaseFiles + {version}/program, with
// Range: bytes={offset}- after a cut download, answered 206 with the rest, or 200 with the whole, and
// fromStart is then set. It first waits a time drawn afresh, up to ProgramWaitAtMost, and a context
// that ends meanwhile ends the wait.
func (c *Client) Program(ctx context.Context, version string, offset int64) (io.ReadCloser, bool, error) {
	wait := min(max(c.wait(), 0), ProgramWaitAtMost)
	timer := time.NewTimer(wait)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return nil, false, fmt.Errorf("waiting %s before fetching the program: %w", wait.Round(time.Second), ctx.Err())
	case <-timer.C:
	}
	return c.fetch(ctx, paths.ReleaseFiles+url.PathEscape(version)+paths.ProgramSuffix, offset)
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
