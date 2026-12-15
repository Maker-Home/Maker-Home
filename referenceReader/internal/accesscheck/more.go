package accesscheck

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"time"
	"unicode"
	"unicode/utf8"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/paths"
)

// healthReport is the body of the health report: the version running, every fault it has now and the
// port it takes the server's hook on, sent as PUT /api/v1/hardware/current/health, the key saying which
// hardware it is. The server refuses the whole report with invalidArgument where one fault breaks its limits, so
// each fault is made to fit (fitted). It never says an address: the server sends to where the report
// came from.
type healthReport struct {
	Version  string        `json:"version"`
	Faults   []healthFault `json:"faults"`
	HookPort *int          `json:"hookPort"`
}

// HookPort is the port the reader takes the server's hook on, shared by the clients the reader makes, and
// whether the server refused it. The server refuses it whole, as addressRefused, where it may not call the
// address the report came from: the report is then sent again without it, the reader shows the fault,
// and the port is offered again after RefusedFor.
type HookPort struct {
	// Port is the port; 0 is none, and no report names one.
	Port int
	// Now is the reader's clock, and time.Now where it is nil.
	Now func() time.Time

	mu           sync.Mutex
	refusedUntil time.Time
}

// RefusedFor is how long a refused port is not offered again.
const RefusedFor = time.Hour

// offered is the port to name in a report, and nil where there is none or it was refused within the hour.
func (p *HookPort) offered() *int {
	if p == nil || p.Port == 0 {
		return nil
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.now().Before(p.refusedUntil) {
		return nil
	}
	port := p.Port
	return &port
}

// refused records that the server refused the port, so it is not offered for an hour, and says whether
// it was offered until now, which is when the log says so.
func (p *HookPort) refused() bool {
	p.mu.Lock()
	defer p.mu.Unlock()
	first := !p.now().Before(p.refusedUntil)
	p.refusedUntil = p.now().Add(RefusedFor)
	return first
}

// refusing says whether the port is held back now for a refusal.
func (p *HookPort) refusing() bool {
	if p == nil || p.Port == 0 {
		return false
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.now().Before(p.refusedUntil)
}

func (p *HookPort) now() time.Time {
	if p.Now != nil {
		return p.Now()
	}
	return time.Now()
}

// Hooking is the client, naming in each report the port the reader takes hooks on.
func (c *Client) Hooking(port *HookPort) *Client {
	c.hooks = port
	return c
}

type healthFault struct {
	Code string `json:"code"`
	Part string `json:"part"`
	Text string `json:"text"`
}

// Report tells the server the reader's health, and the port it takes hooks on. An empty list says it is
// well. A port the server refuses for the address the report came from is logged once, and the report is
// sent again without it; it then answers core.ErrHookAddressRefused while the port is held back.
func (c *Client) Report(ctx context.Context, faults []core.Fault) error {
	port := c.hooks.offered()
	err := c.report(ctx, faults, port)
	var status *StatusError
	if port != nil && errors.As(err, &status) && status.Code == "addressRefused" {
		if c.hooks.refused() {
			slog.Error("the server may not send hooks to the address the reader calls from, so the reader lives by its heartbeat and offers its port again in an hour")
		}
		err = c.report(ctx, faults, nil)
	}
	if err == nil && c.hooks.refusing() {
		return core.ErrHookAddressRefused
	}
	return err
}

// report sends one health report.
func (c *Client) report(ctx context.Context, faults []core.Fault, port *int) error {
	body, err := json.Marshal(healthReport{Version: strings.TrimPrefix(c.agent, "makerhome-reader/"), Faults: fitted(faults), HookPort: port})
	if err != nil {
		return fmt.Errorf("writing the health report: %w", err)
	}
	return c.call(ctx, http.MethodPut, paths.Health, body, nil)
}

// The server's limits on a fault in the health report. A report with one fault outside them is refused
// whole, so these follow the server's and change only with it.
const (
	reportFaultsAtMost = 16
	faultCodeAtMost    = 64
	faultPartAtMost    = 64
	faultTextAtMost    = 500
)

// loggedCodes holds the codes already logged as not fitting, so each is logged once.
var loggedCodes sync.Map

// fitted makes each fault fit the server's limits. The text has each run of white space and control
// characters folded to one space, is trimmed, and is cut to faultTextAtMost characters, the last an
// ellipsis where it was cut. The part has each character outside letters, digits and ._- made a dash,
// and is cut to faultPartAtMost. A fault whose code does not fit, which the reader's own codes do not,
// is left out and logged once, without its text. Of more than reportFaultsAtMost faults the first are
// sent, an update's fault always among them.
func fitted(faults []core.Fault) []healthFault {
	out := []healthFault{}
	update := -1
	for _, fault := range faults {
		if !codeFits(fault.Code) {
			if _, logged := loggedCodes.LoadOrStore(fault.Code, true); !logged {
				slog.Warn("a fault is left out of the health report, since its code does not fit the server's limits", "code", fault.Code, "part", fault.Part)
			}
			continue
		}
		if fault.Part == "update" && update < 0 {
			update = len(out)
		}
		out = append(out, healthFault{Code: fault.Code, Part: fitPart(fault.Part), Text: fitText(fault.Text)})
	}
	if len(out) > reportFaultsAtMost {
		if update >= reportFaultsAtMost {
			out[reportFaultsAtMost-1] = out[update]
		}
		out = out[:reportFaultsAtMost]
	}
	return out
}

// codeFits says whether a code is a letter, then letters and digits, faultCodeAtMost characters at most.
func codeFits(code string) bool {
	if code == "" || len(code) > faultCodeAtMost {
		return false
	}
	for i, r := range code {
		if !isASCIILetter(r) && (i == 0 || r < '0' || r > '9') {
			return false
		}
	}
	return true
}

func isASCIILetter(r rune) bool {
	return r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z'
}

// fitPart makes each character outside letters, digits and ._- a dash, and cuts the part to
// faultPartAtMost.
func fitPart(part string) string {
	var b strings.Builder
	n := 0
	for _, r := range part {
		if n == faultPartAtMost {
			break
		}
		if !isASCIILetter(r) && (r < '0' || r > '9') && r != '.' && r != '_' && r != '-' {
			r = '-'
		}
		b.WriteRune(r)
		n++
	}
	return b.String()
}

// fitText folds each run of white space and control characters to one space, trims the ends, and cuts
// the text to faultTextAtMost characters on a character's boundary, the last an ellipsis where it was
// cut. A byte that is not UTF-8 becomes the replacement character, as it would in the JSON.
func fitText(text string) string {
	var b strings.Builder
	space := false
	for _, r := range text {
		if unicode.IsSpace(r) || unicode.IsControl(r) {
			space = true
			continue
		}
		if space && b.Len() > 0 {
			b.WriteByte(' ')
		}
		space = false
		b.WriteRune(r)
	}
	folded := b.String()
	if utf8.RuneCountInString(folded) <= faultTextAtMost {
		return folded
	}
	runes := []rune(folded)[:faultTextAtMost-1]
	return strings.TrimRight(string(runes), " ") + "…"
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
	request, err := http.NewRequestWithContext(withPin(ctx, c.pin), http.MethodGet, c.server+path, nil)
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
	if err := c.pinHeld(response); err != nil {
		return nil, false, err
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
// retired, answers core.ErrKeyRefused; any other refusal is the server's refusal as for any call. pin is
// the fingerprint the call pins, and empty where the trust store checks the certificate.
func (k Keys) CheckKey(ctx context.Context, server, pin, key string) error {
	client, err := New(server, key, k.Device, k.Version, k.HTTP)
	if err != nil {
		return err
	}
	_, err = client.Pinned(pin).State(ctx)
	return err
}
