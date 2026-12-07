// Package kiosk points the kiosk browser at one address (docs/design.md HW-14): the program's own page, the
// site's hardware page or a web page. It writes the address to a run file, which the kiosk service starts
// the browser on, and the browser's allow-list to the managed policy file the program owns, so that a path
// unit restarts the browser on a change and the browser reads both together. It checks that an address
// other than the program's own page answers, and reads the kiosk service's state from the service manager,
// for the health report. It never holds the key, and writes nothing that is a secret.
package kiosk

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"log/slog"
	"net"
	"net/http"
	"net/url"
	"os"
	"os/exec"
	"strconv"
	"strings"
	"sync"
	"time"

	"makerhome/referenceWallDisplay/internal/server"
)

// Misses is how many checks in a row an address goes unanswered before the browser is sent back to the
// program's own page. One missed check changes nothing, so a blip never restarts the browser under a
// person using it.
const Misses = 2

// CheckTimeout is the longest one check of an address may take.
const CheckTimeout = 10 * time.Second

// Unit is the kiosk browser's service.
const Unit = "makerhome-kiosk.service"

// The kiosk's faults, as the health report names them.
const (
	CodePageNotAnswering  = "pageNotAnswering"
	CodeBrowserNotRunning = "browserNotRunning"
	CodeBrowserRestarted  = "browserRestarted"
	PartPage              = "page"
	PartBrowser           = "browser"
)

// Service is the kiosk service as the service manager says it is: its state, active while the browser
// runs, and how often it restarted on its own since it was last started.
type Service struct {
	State    string
	Restarts int
}

// Kiosk is the browser beside the program. Set its fields before its first use.
type Kiosk struct {
	// Own is the program's own page, http://127.0.0.1:<port>/.
	Own string
	// PageFile is the run file the kiosk service reads the start address from, and empty for none, as in
	// a test that writes nothing.
	PageFile string
	// PolicyFile is the browser's managed policy file the program owns, and empty for none.
	PolicyFile string
	// Check asks an address once, answering nil for any HTTP answer, a redirect included. Nil checks with
	// HEAD over the device's checked HTTPS.
	Check func(ctx context.Context, address string) error
	// Service reads the kiosk service's state. Nil reads none, and the report names no fault of the
	// browser.
	Service func(ctx context.Context) (Service, error)
	// Now is the clock, time.Now where it is nil.
	Now func() time.Time
	// Zone is the time zone a fault's line says a time in, time.Local where it is nil. SetZone sets it
	// once the organization's is read.
	Zone *time.Location
	// Log is where a failed read of the kiosk service and a missing policy file are logged, each once
	// until it is well again; nil logs nothing.
	Log *slog.Logger

	mu       sync.Mutex
	loaded   bool
	shown    string
	since    time.Time
	checking string
	answered time.Time
	misses   int
	// serviceErr is the last failed read of the kiosk service, empty while it works.
	serviceErr string
	// policyMissing is whether the policy file was missing at the last write.
	policyMissing bool
}

// errPolicyMissing is a policy file that is not there to be written.
var errPolicyMissing = errors.New("the browser's policy file is missing")

// Show points the browser at address, or at the program's own page where address is empty. The files
// are written only where the address changes: the policy first and then the address, in one step, since a
// change of the address restarts the browser. A policy file that is missing is logged, once until it is
// there again, and the address is written all the same: the program cannot make the file in root's
// folder, and the install script puts it back.
func (k *Kiosk) Show(address string) error {
	if address == "" {
		address = k.Own
	}
	k.mu.Lock()
	defer k.mu.Unlock()
	k.load()
	if address == k.shown {
		return nil
	}
	err := k.writePolicy(address)
	k.notePolicy(errors.Is(err, errPolicyMissing))
	if err != nil && !errors.Is(err, errPolicyMissing) {
		return err
	}
	if err := k.writePage(address); err != nil {
		return err
	}
	k.shown, k.since = address, k.now()
	return nil
}

// SetZone sets the time zone a fault's line says a time in, the organization's, so the line reads as the
// Hardware page beside it does.
func (k *Kiosk) SetZone(zone *time.Location) {
	k.mu.Lock()
	defer k.mu.Unlock()
	k.Zone = zone
}

// Answers checks address now, and answers whether the browser may show it: false once Misses checks in a
// row went unanswered, and true again at the first answer. The program's own page always may.
func (k *Kiosk) Answers(ctx context.Context, address string) bool {
	if address == "" || address == k.Own {
		k.mu.Lock()
		k.checking, k.misses = "", 0
		k.mu.Unlock()
		return true
	}
	k.mu.Lock()
	if address != k.checking {
		// The clock of a new address starts when it is first asked.
		k.checking, k.answered, k.misses = address, k.now(), 0
	}
	k.mu.Unlock()
	checkCtx, cancel := context.WithTimeout(ctx, CheckTimeout)
	defer cancel()
	err := k.check(checkCtx, address)
	k.mu.Lock()
	defer k.mu.Unlock()
	if err == nil {
		k.answered, k.misses = k.now(), 0
		return true
	}
	k.misses++
	return k.misses < Misses
}

// Showing is what the browser was started on and since when, and nil before anything is known of it.
func (k *Kiosk) Showing() *server.Showing {
	k.mu.Lock()
	defer k.mu.Unlock()
	k.load()
	if k.shown == "" {
		return nil
	}
	return &server.Showing{URL: k.shown, Since: k.since}
}

// Faults are the kiosk's faults now, for the health report: the address checked not answering for longer
// than pace, the key's own, and the browser not running or restarted on its own.
func (k *Kiosk) Faults(ctx context.Context, pace time.Duration) []server.Fault {
	faults := []server.Fault{}
	k.mu.Lock()
	if k.checking != "" && k.misses > 0 && k.now().Sub(k.answered) > pace {
		faults = append(faults, server.Fault{Code: CodePageNotAnswering, Part: PartPage, Text: "Not answering since " + k.clock(k.answered) + ": " + server.Shown(k.checking)})
	}
	k.mu.Unlock()
	if k.Service == nil {
		return faults
	}
	service, err := k.Service(ctx)
	k.noteService(err)
	if err != nil {
		return faults
	}
	switch service.State {
	case "active", "activating", "reloading":
	default:
		faults = append(faults, server.Fault{Code: CodeBrowserNotRunning, Part: PartBrowser, Text: "The kiosk browser is not running: its service is " + server.Clean(service.State)})
	}
	if service.Restarts > 0 {
		times := "once"
		if service.Restarts > 1 {
			times = strconv.Itoa(service.Restarts) + " times"
		}
		faults = append(faults, server.Fault{Code: CodeBrowserRestarted, Part: PartBrowser, Text: "The kiosk browser restarted on its own " + times + " since it was last started"})
	}
	return faults
}

// notePolicy logs a policy file that is missing once, and that it is there again. The caller holds mu.
func (k *Kiosk) notePolicy(missing bool) {
	changed := missing != k.policyMissing
	k.policyMissing = missing
	if !changed || k.Log == nil {
		return
	}
	if missing {
		k.Log.Error("the browser's policy file is missing, so the browser opens no page until the install script puts it back", "file", k.PolicyFile)
	} else {
		k.Log.Info("the browser's policy file is there again", "file", k.PolicyFile)
	}
}

// noteService logs a failed read of the kiosk service once, and that it works again, so the browser's
// faults never go missing with nothing said.
func (k *Kiosk) noteService(err error) {
	text := ""
	if err != nil {
		text = err.Error()
	}
	k.mu.Lock()
	changed := text != k.serviceErr
	k.serviceErr = text
	k.mu.Unlock()
	if !changed || k.Log == nil {
		return
	}
	if err != nil {
		k.Log.Error("the kiosk browser's state cannot be read, so the health report names no fault of the browser", "error", err)
	} else {
		k.Log.Info("the kiosk browser's state can be read again")
	}
}

// load reads the run file once, so a program that restarts knows what the browser was started on and
// since when. The caller holds mu.
func (k *Kiosk) load() {
	if k.loaded {
		return
	}
	k.loaded = true
	if k.PageFile == "" {
		return
	}
	text, err := os.ReadFile(k.PageFile)
	if err != nil {
		return
	}
	info, err := os.Stat(k.PageFile)
	if err != nil {
		return
	}
	k.shown, k.since = strings.TrimSpace(string(text)), info.ModTime()
}

// policy is the part of the browser's managed policy the program writes: the addresses the browser may
// open, and the origins it gives the camera to without asking. What the browser blocks, its developer
// tools and its file dialogs stay in root's own policy file.
type policy struct {
	URLAllowlist            []string `json:"URLAllowlist"`
	VideoCaptureAllowedUrls []string `json:"VideoCaptureAllowedUrls"`
}

// Policy is the policy for a browser started on address: the program's own page and the address's
// origin, and the camera for that origin. For the program's own page it is that page alone.
func Policy(own, address string) ([]byte, error) {
	p := policy{URLAllowlist: []string{allowed(own)}, VideoCaptureAllowedUrls: []string{}}
	if address != own {
		if origin := server.Origin(address); origin != "" {
			p.URLAllowlist = append(p.URLAllowlist, allowed(address))
			p.VideoCaptureAllowedUrls = append(p.VideoCaptureAllowedUrls, origin)
		}
	}
	text, err := json.MarshalIndent(p, "", "  ")
	if err != nil {
		return nil, fmt.Errorf("writing the browser's policy: %w", err)
	}
	return append(text, '\n'), nil
}

// allowed is an address's origin as the browser's allow-list writes it. A host name is written with a dot
// before it, which holds the list to that host and none under it; an IP address has none under it.
func allowed(address string) string {
	parsed, err := url.Parse(address)
	if err != nil || parsed.Host == "" {
		return ""
	}
	if net.ParseIP(parsed.Hostname()) != nil {
		return parsed.Scheme + "://" + parsed.Host
	}
	return parsed.Scheme + "://." + parsed.Host
}

// writePolicy writes the browser's policy for address in place, since the file is the program's in a
// folder that is root's. The caller holds mu.
func (k *Kiosk) writePolicy(address string) error {
	if k.PolicyFile == "" {
		return nil
	}
	text, err := Policy(k.Own, address)
	if err != nil {
		return err
	}
	file, err := os.OpenFile(k.PolicyFile, os.O_WRONLY|os.O_TRUNC, 0)
	if errors.Is(err, fs.ErrNotExist) {
		return errPolicyMissing
	}
	if err != nil {
		return fmt.Errorf("opening the browser's policy: %w", err)
	}
	if _, err := file.Write(text); err != nil {
		file.Close()
		return fmt.Errorf("writing the browser's policy: %w", err)
	}
	if err := file.Close(); err != nil {
		return fmt.Errorf("writing the browser's policy: %w", err)
	}
	return nil
}

// writePage writes the start address to the run file in one step, readable by the browser's user. The
// caller holds mu.
func (k *Kiosk) writePage(address string) error {
	if k.PageFile == "" {
		return nil
	}
	next := k.PageFile + ".new"
	_ = os.Remove(next)
	file, err := os.OpenFile(next, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o644)
	if err != nil {
		return fmt.Errorf("writing the browser's start address: %w", err)
	}
	_, err = file.WriteString(address + "\n")
	if err == nil {
		// The program's umask keeps its files its own; this one the browser's user reads.
		err = file.Chmod(0o644)
	}
	if err == nil {
		err = file.Sync()
	}
	if closeErr := file.Close(); err == nil {
		err = closeErr
	}
	if err != nil {
		_ = os.Remove(next)
		return fmt.Errorf("writing the browser's start address: %w", err)
	}
	if err := os.Rename(next, k.PageFile); err != nil {
		return fmt.Errorf("writing the browser's start address: %w", err)
	}
	return nil
}

// check asks an address once.
func (k *Kiosk) check(ctx context.Context, address string) error {
	if k.Check != nil {
		return k.Check(ctx, address)
	}
	return Head(ctx, address)
}

// Head asks an address with HEAD over the device's checked HTTPS, and answers nil for any HTTP answer,
// a redirect included, which it never follows: the site's hardware page answers a browser with no
// session by one.
func Head(ctx context.Context, address string) error {
	request, err := http.NewRequestWithContext(ctx, http.MethodHead, address, nil)
	if err != nil {
		return fmt.Errorf("asking the page: %w", err)
	}
	request.Header.Set("User-Agent", "makerhome-wall-display")
	client := &http.Client{Timeout: CheckTimeout, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
	response, err := client.Do(request)
	if err != nil {
		return fmt.Errorf("asking the page: %w", err)
	}
	return response.Body.Close()
}

// ReadService asks the service manager for the kiosk service's state and its restarts on its own, as any
// user may.
func ReadService(ctx context.Context) (Service, error) {
	out, err := exec.CommandContext(ctx, "systemctl", "show", "--property=ActiveState,NRestarts", Unit).Output()
	if err != nil {
		return Service{}, fmt.Errorf("asking the service manager for the kiosk browser: %w", err)
	}
	return ParseService(string(out))
}

// ParseService reads what systemctl show prints of ActiveState and NRestarts.
func ParseService(text string) (Service, error) {
	var s Service
	found := false
	for line := range strings.Lines(text) {
		name, value, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok {
			continue
		}
		switch name {
		case "ActiveState":
			s.State, found = value, true
		case "NRestarts":
			if n, err := strconv.Atoi(value); err == nil {
				s.Restarts = n
			}
		}
	}
	if !found {
		return Service{}, errors.New("the service manager did not say the kiosk browser's state")
	}
	return s, nil
}

// now is the kiosk's clock.
func (k *Kiosk) now() time.Time {
	if k.Now == nil {
		return time.Now()
	}
	return k.Now()
}

// clock is a moment as a fault's line says it: its time, with its day before it where it is not today.
// The caller holds mu.
func (k *Kiosk) clock(at time.Time) string {
	zone := k.Zone
	if zone == nil {
		zone = time.Local
	}
	at, now := at.In(zone), k.now().In(zone)
	if at.Format(time.DateOnly) == now.Format(time.DateOnly) {
		return at.Format("3:04 PM")
	}
	return at.Format("Jan 2, 3:04 PM")
}
