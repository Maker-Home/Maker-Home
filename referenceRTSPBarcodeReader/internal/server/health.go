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

// ErrHookAddressRefused is a health report the server took only without the port the program takes
// hooks on, since it may not call the address the report came from (addressRefused). The camera lives
// by its heartbeat while it lasts.
var ErrHookAddressRefused = errors.New("the server may not send hooks to the address the camera barcode reader calls from")

// HookAddressFault is the fault the health report carries while the server refuses the camera's hook
// address, so the Hardware page shows it.
var HookAddressFault = Fault{Code: "hookAddressRefused", Part: "hooks", Text: "The server cannot send changes here: check the building network setting"}

// Fault is one fault of the health report: a code, the part it is wrong with and one line of text.
type Fault struct {
	Code string `json:"code"`
	Part string `json:"part"`
	Text string `json:"text"`
}

// healthReport is the body of the health report: the version running, every fault it has now and the
// port it takes the server's hook on, sent as PUT /api/v1/hardware/current/health, the key saying which
// hardware it is. It never says an address: the server sends to where the report came from.
type healthReport struct {
	Version  string  `json:"version"`
	Faults   []Fault `json:"faults"`
	HookPort *int    `json:"hookPort"`
}

// RefusedFor is how long a port the server refused is not offered again.
const RefusedFor = time.Hour

// HookPort is the port the program takes the server's hook on, one for each camera, and whether the
// server refused it for that camera. The server refuses it whole, as addressRefused, where it may not
// call the address the report came from: the report is then sent again without it and with the fault
// HookAddressFault, and the port is offered again after RefusedFor.
type HookPort struct {
	// Port is the port; 0 is none, and no report names one.
	Port int
	// Now is the program's clock, and time.Now where it is nil.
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

// Hooking is the client, naming in each report the port the program takes hooks on.
func (c *Client) Hooking(port *HookPort) *Client {
	c.hooks = port
	return c
}

// Report tells the server the camera's health: every fault it has now, and the port the program takes
// hooks on. Where the server refuses the port for the address the report came from, the report is sent
// again without it and with HookAddressFault, and it answers ErrHookAddressRefused while the port is held
// back.
func (c *Client) Report(ctx context.Context, faults []Fault) error {
	port := c.hooks.offered()
	sent := append([]Fault{}, faults...)
	if c.hooks.refusing() {
		sent = append(sent, HookAddressFault)
	}
	err := c.report(ctx, sent, port)
	var status *StatusError
	if port != nil && errors.As(err, &status) && status.Code == "addressRefused" {
		c.hooks.refused()
		err = c.report(ctx, append(append([]Fault{}, faults...), HookAddressFault), nil)
	}
	if err == nil && c.hooks.refusing() {
		return ErrHookAddressRefused
	}
	return err
}

// report sends one health report.
func (c *Client) report(ctx context.Context, faults []Fault, port *int) error {
	body, err := json.Marshal(healthReport{Version: strings.TrimPrefix(c.agent, "makerhome-rtsp-barcode-reader/"), Faults: faults, HookPort: port})
	if err != nil {
		return fmt.Errorf("writing the health report: %w", err)
	}
	return c.call(ctx, http.MethodPut, pathHealth, body, answerLimit, nil)
}
