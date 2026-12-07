package screens

import (
	"context"
	"errors"
	"log/slog"
	"sync"
	"time"

	"makerhome/referenceWallDisplay/internal/kiosk"
	"makerhome/referenceWallDisplay/internal/server"
)

// The loop's waits, as the reader's are: the pace until a heartbeat names one, the wait after a
// failure, the fewest seconds between two reads, and how many heartbeats in a row fail before the
// server is shown as out of reach.
const (
	FirstPace = 60 * time.Second
	Retry     = 10 * time.Second
	Shortest  = 10 * time.Second
	Misses    = 2
	// HookGap is the least time between the start of one read and a read a hook asks for.
	HookGap = time.Second
)

// Caller is the server, read with the display's key.
type Caller interface {
	Source
	Current(ctx context.Context) (server.Hardware, error)
	Organization(ctx context.Context) (server.Organization, error)
	Logo(ctx context.Context, id string) (server.Picture, error)
	Announcements(ctx context.Context) ([]server.Announcement, error)
	// Report tells the server the display's health, what its browser shows and the port it takes hooks on.
	Report(ctx context.Context, health server.Health) error
}

// Loop reads the server and sets the board: every half of the heartbeat's pace, and at once when the
// server's hook is heard, the key's own state, then the read of the screen it names, then where the
// browser is pointed, then the health report.
//
// The screen is resolved to one address, the browser's start address (docs/design.md HW-14): a layout the
// program registers to its own page, drawn from the board; any other layout, Sign an agreement among them,
// to the site's hardware page, where the site draws the page the record names; a web page to itself; and
// none, or a state of the program's own, to its own page. An address other than its own page is checked
// at each step, and the browser goes back to the program's page, which says it cannot reach the page, after
// kiosk.Misses checks in a row go unanswered, and to the address again at its first answer. Where the
// server does not answer, the browser stays where it is while its page answers.
type Loop struct {
	Board *Board
	// Connect is the server with the display's key, or server.ErrNoKey or server.ErrNoServer where it
	// is not set up.
	Connect func() (Caller, error)
	// KeyRefused removes the saved key, which the server no longer takes.
	KeyRefused func()
	// Address is the device's own address on the network, empty where it has none.
	Address func() string
	Log     *slog.Logger
	// Hooks carries a word each time the server's hook passes its check (docs/design.md HW-7), and is
	// nil where the display takes no hooks. It holds one at most, so hooks that come while one waits are
	// one, and the loop makes one read for them.
	Hooks <-chan struct{}
	// Health is told of the loop's progress, and is nil where nothing watches it.
	Health *Health
	// Site is the website's address from the settings, with no slash at its end, and empty for none.
	Site string
	// Kiosk is the browser beside the program, and nil where none is pointed, as in a test of the board
	// alone.
	Kiosk *kiosk.Kiosk

	// target is the address the record resolves to other than the program's own page, empty for it.
	target   string
	pointErr string
	// sentBack is the target the browser was sent back to the program's page from, since it did not
	// answer, and empty for none, so each way is logged once.
	sentBack  string
	every     time.Duration
	misses    int
	holdUntil time.Time
	reported  string
	orgReadAt time.Time
}

// OrgEvery is how often the organization's name and logo are read again.
const OrgEvery = time.Hour

// Run steps until ctx ends, waiting between steps as each step says. A hook cuts the wait short: the
// next step starts at once, but no sooner than HookGap after the last one began, and never inside a
// wait the server's rate limit asked for. A step made for a hook is the heartbeat, and the next wait is
// counted from it.
func (l *Loop) Run(ctx context.Context) {
	for {
		began := time.Now()
		l.Health.tick()
		wait := l.Step(ctx)
		l.Health.tick()
		// A wait the server's rate limit asked for, longer than the pace, is no stall.
		l.Health.pace(max(l.heartbeat(), wait))
		timer := time.NewTimer(wait)
		select {
		case <-ctx.Done():
			timer.Stop()
			return
		case <-timer.C:
		case <-l.Hooks:
			timer.Stop()
			if !pause(ctx, HookWait(began, l.holdUntil, time.Now())) {
				return
			}
		}
	}
}

// HookWait is how long a hook heard at now waits before its read: until HookGap after the last read
// began, and until hold, the end of a wait the server's rate limit asked for, whichever is later.
func HookWait(lastRead, hold, now time.Time) time.Duration {
	at := lastRead.Add(HookGap)
	if hold.After(at) {
		at = hold
	}
	if at.Before(now) {
		return 0
	}
	return at.Sub(now)
}

// pause waits for d, and answers false where ctx ended first.
func pause(ctx context.Context, d time.Duration) bool {
	if d <= 0 {
		return ctx.Err() == nil
	}
	timer := time.NewTimer(d)
	defer timer.Stop()
	select {
	case <-ctx.Done():
		return false
	case <-timer.C:
		return true
	}
}

// Step reads the server once, sets the board, points the browser, reports the display's health, and
// answers how long to wait before the next step.
func (l *Loop) Step(ctx context.Context) time.Duration {
	wait, caller, name := l.step(ctx)
	l.point(ctx, name, caller != nil)
	if caller != nil {
		l.report(ctx, caller)
	}
	return wait
}

// step reads the server once and sets the board and the address the record resolves to. It answers the
// wait, the caller where the key's own state was read, and the hardware's name.
func (l *Loop) step(ctx context.Context) (time.Duration, Caller, string) {
	caller, err := l.Connect()
	if err != nil {
		if !errors.Is(err, server.ErrNoKey) && !errors.Is(err, server.ErrNoServer) {
			l.log().Error("the display's key or server cannot be read", "error", err)
		}
		l.misses = 0
		l.target = ""
		l.Board.ShowOwn(NotSetUp(l.address()), "")
		return Retry, nil, ""
	}
	hardware, err := caller.Current(ctx)
	if err != nil {
		return l.failed(err, ""), nil, ""
	}
	if hardware.Every > 0 {
		l.every = hardware.Every
	}
	l.target = ""
	// The organization is read for every screen, its time zone among the rest, which the faults of a
	// page the browser shows say their times in.
	l.readOrganization(ctx, caller)
	switch entry, known := layouts[hardware.Layout]; {
	case hardware.URL != "":
		if _, err := server.WebPage(hardware.URL); err != nil {
			l.log().Error("the screen is a web page the display does not take", "error", err)
			l.Board.ShowOwn(Unknown("A web page this display does not take"), hardware.Name)
			break
		}
		l.target = hardware.URL
		l.Board.ShowOwn(Opening(hardware.URL), hardware.Name)
	case hardware.Layout == "":
		l.Board.ShowOwn(NoScreen(hardware.Name), hardware.Name)
	case !known && l.Site == "":
		l.Board.ShowOwn(NoSite(hardware.Name), hardware.Name)
	case !known:
		l.target = l.Site + "/hardware"
		l.Board.ShowOwn(Opening(l.target), hardware.Name)
	default:
		l.readAnnouncements(ctx, caller)
		data, err := entry.layout.Read(ctx, caller, l.Board.now().In(l.Board.timeZone()), &l.Board.Photos)
		if err != nil {
			return l.failed(err, hardware.Name), caller, hardware.Name
		}
		l.Board.ShowLayout(hardware.Layout, data, hardware.Name)
	}
	l.misses = 0
	return l.pace(), caller, hardware.Name
}

// point sends the browser to the address the record resolves to while it answers, and to the program's
// own page otherwise. Where the server answered and the address did not, the program's page says it
// cannot reach the page. A failure to point it is logged once, until it works again.
func (l *Loop) point(ctx context.Context, name string, answered bool) {
	if l.Kiosk == nil {
		return
	}
	target := l.target
	switch {
	case target == "":
		// A screen of the program's own: no address is checked, and none is said not to answer.
		l.Kiosk.Answers(ctx, "")
		l.sentBack = ""
	case !l.Kiosk.Answers(ctx, target):
		if answered {
			l.Board.ShowOwn(CannotReachPage(target), name)
		}
		if l.sentBack != target {
			l.log().Warn("the page did not answer twice in a row, so the browser goes back to the program's page", "page", server.Shown(target))
			l.sentBack = target
		}
		target = ""
	case l.sentBack == target:
		l.log().Info("the page answers again, so the browser goes to it again", "page", server.Shown(target))
		l.sentBack = ""
	default:
		l.sentBack = ""
	}
	err := l.Kiosk.Show(target)
	text := ""
	if err != nil {
		text = err.Error()
	}
	if text == l.pointErr {
		return
	}
	l.pointErr = text
	if err != nil {
		l.log().Error("the browser could not be pointed at the screen", "error", err)
	} else {
		l.log().Info("the browser is pointed at the screen again")
	}
}

// readOrganization reads the organization's name, logo and time zone at the first step the server
// answers, and again once OrgEvery has passed. The logo is read again only where its id changed. A
// failure leaves the heading as it was, and the read is tried at the next step.
func (l *Loop) readOrganization(ctx context.Context, caller Caller) {
	if !l.orgReadAt.IsZero() && time.Since(l.orgReadAt) < OrgEvery {
		return
	}
	org, err := caller.Organization(ctx)
	if err != nil {
		l.log().Info("the organization's name and logo could not be read", "error", err)
		return
	}
	l.orgReadAt = time.Now()
	if l.Kiosk != nil && org.Zone != nil {
		l.Kiosk.SetZone(org.Zone)
	}
	if org.LogoID == "" {
		l.Board.SetOrganization(org, nil)
		return
	}
	if held := l.Board.HeldLogo(org.LogoID); held != nil {
		l.Board.SetOrganization(org, held)
		return
	}
	logo, err := caller.Logo(ctx, org.LogoID)
	if err != nil {
		l.log().Info("the organization's logo could not be read", "error", err)
		l.orgReadAt = time.Time{}
		l.Board.SetOrganization(org, nil)
		return
	}
	l.Board.SetOrganization(org, &logo)
}

// readAnnouncements reads the current announcements shown to everyone at each step. A failure leaves
// the ones shown as they were.
func (l *Loop) readAnnouncements(ctx context.Context, caller Caller) {
	notices, err := caller.Announcements(ctx)
	if err != nil {
		l.log().Info("the announcements could not be read", "error", err)
		return
	}
	l.Board.SetAnnouncements(notices)
}

// pace is half the heartbeat's pace, and never under Shortest.
func (l *Loop) pace() time.Duration {
	return max(l.heartbeat()/2, Shortest)
}

// heartbeat is the pace the server named, and FirstPace until it names one.
func (l *Loop) heartbeat() time.Duration {
	if l.every <= 0 {
		return FirstPace
	}
	return l.every
}

// failed is what a call that failed shows, and how long to wait before the next step. name is the
// hardware's, where the heartbeat answered.
func (l *Loop) failed(err error, name string) time.Duration {
	l.log().Info("a call to the server failed", "error", err)
	switch {
	case errors.Is(err, server.ErrKeyRefused):
		l.KeyRefused()
		l.misses = 0
		l.target = ""
		l.Board.ShowOwn(NotSetUp(l.address()), "")
		return Retry
	case errors.Is(err, server.ErrAddressNotAllowed):
		l.Board.ShowOwn(NetworkRefused, name)
		return l.pace()
	case errors.Is(err, server.ErrMayNotAsk):
		l.Board.ShowOwn(ScreenRefused, name)
		return l.pace()
	case errors.Is(err, server.ErrOverLimit):
		wait := l.pace()
		if asked := server.RetryAfter(err); asked > 0 {
			wait = asked
		}
		l.holdUntil = time.Now().Add(wait)
		return wait
	case errors.Is(err, server.ErrClockNotSet):
		l.Board.ShowOwn(Starting, name)
		return Retry
	}
	l.misses++
	if l.misses >= Misses {
		l.Board.ShowOwn(CannotReach, name)
	}
	return Retry
}

// report tells the server the display's health once its state is read: the kiosk's faults and what its
// browser shows, beside the hook's fault. A failure changes nothing on
// the screen: the state read says whether the server is in reach. Each failure is logged once, until
// the report is taken again.
func (l *Loop) report(ctx context.Context, caller Caller) {
	health := server.Health{}
	if l.Kiosk != nil {
		health = server.Health{Faults: l.Kiosk.Faults(ctx, l.heartbeat()), Showing: l.Kiosk.Showing()}
	}
	err := caller.Report(ctx, health)
	text := ""
	if err != nil {
		text = err.Error()
	}
	if text == l.reported {
		return
	}
	l.reported = text
	switch {
	case err == nil:
		l.log().Info("the server takes the display's health report again")
	case errors.Is(err, server.ErrHookAddressRefused):
		l.log().Error("the server may not send hooks to the address the display calls from, so the display lives by its heartbeat and offers its port again in an hour")
	default:
		l.log().Error("the server was not told the display's health", "error", err)
	}
}

// address is the device's own address.
func (l *Loop) address() string {
	if l.Address == nil {
		return ""
	}
	return l.Address()
}

// log is the loop's logger.
func (l *Loop) log() *slog.Logger {
	if l.Log == nil {
		return slog.New(slog.DiscardHandler)
	}
	return l.Log
}

// Health is the loop's progress, for the watchdog: when it last made any, and the pace it is to make it
// at. The loop makes progress as each step begins and ends, a step being the state read, the screen's
// read and the health report, whether or not they are answered, and a step is made at least every half
// of the pace, so only a loop that is stuck stops.
type Health struct {
	mu    sync.Mutex
	last  time.Time
	every time.Duration
}

// NewHealth is the health of a loop that starts now, at the first pace.
func NewHealth() *Health {
	return &Health{last: time.Now(), every: FirstPace}
}

func (h *Health) tick() {
	if h == nil {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.last = time.Now()
}

func (h *Health) pace(every time.Duration) {
	if h == nil || every <= 0 {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.every = every
}

// Stuck says whether the loop has made no progress in twice its pace, as of now.
func (h *Health) Stuck(now time.Time) bool {
	h.mu.Lock()
	defer h.mu.Unlock()
	return now.Sub(h.last) > 2*h.every
}
