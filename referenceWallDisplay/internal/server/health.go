package server

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"strings"
	"sync"
	"time"
)

// ErrHookAddressRefused is a health report the server took only without the port the display takes
// hooks on, since it may not call the address the report came from (addressRefused). The display lives
// by its heartbeat while it lasts.
var ErrHookAddressRefused = errors.New("the server may not send hooks to the address the display calls from")

// HookAddressFault is the fault the health report carries while the server refuses the display's hook
// address, so the Hardware page shows it.
var HookAddressFault = Fault{Code: "hookAddressRefused", Part: "hooks", Text: "The server cannot send changes here: check the building network setting"}

// Fault is one fault of the health report: a code, the part it is wrong with and one line of text.
type Fault struct {
	Code string `json:"code"`
	Part string `json:"part"`
	Text string `json:"text"`
}

// Showing is what the display's browser was started on, and since when, for the health report.
type Showing struct {
	URL   string
	Since time.Time
}

// Health is what the display says of itself in its health report beside the hook's fault: the faults of
// its browser and of the page it shows, and what the browser shows.
type Health struct {
	Faults []Fault
	// Showing is what the browser was started on, and nil where nothing is known of it.
	Showing *Showing
}

// showing is Showing as the report's body carries it.
type showing struct {
	URL   string `json:"url"`
	Since string `json:"since"`
}

// healthReport is the body of the health report: the version running, every fault it has now, the port
// it takes the server's hook on and what its browser shows, sent as PUT
// /api/v1/hardware/current/health, the key saying which hardware it is. It never says an address to call:
// the server sends to where the report came from.
type healthReport struct {
	Version  string   `json:"version"`
	Faults   []Fault  `json:"faults"`
	HookPort *int     `json:"hookPort"`
	Showing  *showing `json:"showing,omitempty"`
}

// RefusedFor is how long a port the server refused is not offered again.
const RefusedFor = time.Hour

// HookPort is the port the display takes the server's hook on, shared by the clients the display makes,
// and whether the server refused it. The server refuses it whole, as addressRefused, where it may not
// call the address the report came from: the report is then sent again without it and with the fault
// HookAddressFault, and the port is offered again after RefusedFor.
type HookPort struct {
	// Port is the port; 0 is none, and no report names one.
	Port int
	// Now is the display's clock, and time.Now where it is nil.
	Now func() time.Time

	mu           sync.Mutex
	refusedUntil time.Time
}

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

// refused records that the server refused the port, so it is not offered for an hour.
func (p *HookPort) refused() {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.refusedUntil = p.now().Add(RefusedFor)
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

// Hooking is the client, naming in each report the port the display takes hooks on.
func (c *Client) Hooking(port *HookPort) *Client {
	c.hooks = port
	return c
}

// MostFaults is the most faults one report carries, as the server takes them.
const MostFaults = 16

// Report tells the server the display's health: the faults of its browser and its page, a refused hook
// address, what its browser shows, and the port it takes hooks on. Where the server refuses the port for
// the address the report came from, the report is sent again without it and with HookAddressFault, and it
// answers ErrHookAddressRefused while the port is held back.
func (c *Client) Report(ctx context.Context, health Health) error {
	port := c.hooks.offered()
	faults := append([]Fault{}, health.Faults...)
	if c.hooks.refusing() {
		faults = append(faults, HookAddressFault)
	}
	var shown *showing
	if health.Showing != nil {
		shown = &showing{URL: health.Showing.URL, Since: health.Showing.Since.UTC().Format(time.RFC3339)}
	}
	err := c.report(ctx, faults, port, shown)
	var status *StatusError
	if port != nil && errors.As(err, &status) && status.Code == "addressRefused" {
		c.hooks.refused()
		err = c.report(ctx, append(append([]Fault{}, health.Faults...), HookAddressFault), nil, shown)
	}
	if err == nil && c.hooks.refusing() {
		return ErrHookAddressRefused
	}
	return err
}

// report sends one health report, with at most MostFaults faults.
func (c *Client) report(ctx context.Context, faults []Fault, port *int, shown *showing) error {
	if len(faults) > MostFaults {
		faults = faults[:MostFaults]
	}
	body, err := json.Marshal(healthReport{Version: strings.TrimPrefix(c.agent, "makerhome-wall-display/"), Faults: faults, HookPort: port, Showing: shown})
	if err != nil {
		return fmt.Errorf("writing the health report: %w", err)
	}
	return c.call(ctx, http.MethodPut, pathHealth, body, answerLimit, nil)
}
