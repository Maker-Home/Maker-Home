package screens_test

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"path/filepath"
	"regexp"
	"strings"
	"sync"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/kiosk"
	"makerhome/referenceWallDisplay/internal/screens"
	"makerhome/referenceWallDisplay/internal/server"
)

const key = "mhk_testkey000000000000000"

// clock is a clock a test moves by hand.
type clock struct {
	mu  sync.Mutex
	now time.Time
}

func (c *clock) Now() time.Time {
	c.mu.Lock()
	defer c.mu.Unlock()
	return c.now
}

func (c *clock) Move(by time.Duration) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.now = c.now.Add(by)
}

// bench is a loop against the stand-in, with a key that a refusal removes.
type bench struct {
	api   *apitest.API
	clock *clock
	board *screens.Board
	loop  *screens.Loop
	key   string
}

func newBench(t *testing.T) *bench {
	t.Helper()
	b := &bench{api: apitest.New(key), key: key}
	t.Cleanup(b.api.Close)
	zone := time.FixedZone("organization", -5*3600)
	b.clock = &clock{now: time.Now().In(zone)}
	b.board = &screens.Board{Now: b.clock.Now, Zone: zone}
	b.loop = &screens.Loop{
		Board: b.board,
		Connect: func() (screens.Caller, error) {
			if b.key == "" {
				return nil, server.ErrNoKey
			}
			return server.New(b.api.URL, b.key, "test", b.api.Client())
		},
		KeyRefused: func() { b.key = "" },
		Address:    func() string { return "192.0.2.1" },
	}
	return b
}

// step steps the loop once and answers the page it then draws and the wait it asked for.
func (b *bench) step(t *testing.T) (string, time.Duration) {
	t.Helper()
	wait := b.loop.Step(context.Background())
	return b.draw(t), wait
}

func (b *bench) draw(t *testing.T) string {
	t.Helper()
	page, _, err := b.board.Draw()
	if err != nil {
		t.Fatal(err)
	}
	return string(page)
}

func has(t *testing.T, page string, words ...string) {
	t.Helper()
	for _, word := range words {
		if !strings.Contains(page, word) {
			t.Errorf("the page does not say %q:\n%s", word, page)
		}
	}
}

func hasNot(t *testing.T, page string, words ...string) {
	t.Helper()
	for _, word := range words {
		if strings.Contains(page, word) {
			t.Errorf("the page says %q:\n%s", word, page)
		}
	}
}

func TestWhosHereShowsTheCountAndEachName(t *testing.T) {
	b := newBench(t)
	b.api.Layout, b.api.Every = "whosHere", 30
	b.api.Names = []string{"Member One", "Member Two"}
	page, wait := b.step(t)
	has(t, page, "Who's here", "2 people", `<span class="name">Member One</span>`, `<span class="name">Member Two</span>`, "Lobby display")
	if strings.Index(page, "Member One") > strings.Index(page, "Member Two") {
		t.Error("the names are not in the order answered")
	}
	if wait != 15*time.Second {
		t.Errorf("waited %v, not half the pace", wait)
	}
}

func TestWhosHereWithNobodySaysSo(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	page, _ := b.step(t)
	has(t, page, "Nobody has scanned in")
}

func TestWhosHereReadsEveryPageUpTo500(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	for i := range 520 {
		b.api.Names = append(b.api.Names, fmt.Sprintf("Person %d", i))
	}
	page, _ := b.step(t)
	has(t, page, "500 people", "<li>Person 499</li>")
	hasNot(t, page, "<li>Person 500</li>")
}

func TestTheDisplaysNameHeadsThePageWhereTheOrganizationCannotBeRead(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Refuse = map[string]apitest.Refusal{"/api/v1/organization": {Status: 503, Code: "unavailable"}}
	page, _ := b.step(t)
	has(t, page, `<span class="org">Lobby display</span>`)
}

func TestCurrentAnnouncementsGoAtTheTopWithoutTheirMarks(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "upcomingEvents"
	b.api.Announcements = [][2]string{{"Closed Monday", "The building is **closed** for [repairs](https://example.org)."}}
	page, _ := b.step(t)
	has(t, page, `<strong class="notice-title">Closed Monday</strong>`, `The building is closed for repairs.`)
	if strings.Index(page, "Closed Monday") > strings.Index(page, "Upcoming events</h1>") {
		t.Error("the announcement is not at the top")
	}
	if got := b.api.Sent("/api/v1/announcements"); len(got) != 1 || got[0].Query.Get("status") != "current" {
		t.Errorf("asked %v", got)
	}
}

func TestTheSplitScreenShowsWhosHereAndTheEvents(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHereAndUpcomingEvents"
	b.api.Names = []string{"Member One"}
	page, _ := b.step(t)
	has(t, page, `<div class="split">`, "Who's here", `<span class="name">Member One</span>`, "Upcoming events", "No events in the next two weeks")
}

func TestTheServersNameAndLogoHeadThePageWhereNoNameIsSet(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.OrgName = "Tampa Hackerspace"
	b.api.Logo = pngBytes
	page, _ := b.step(t)
	has(t, page, `<img class="logo" src="/logo/`+apitest.LogoID+`"`, `<span class="org">Tampa Hackerspace</span>`)
	kind, body, held := b.board.Picture("/logo/" + apitest.LogoID)
	if !held || kind != "image/png" || string(body) != string(pngBytes) {
		t.Fatalf("the logo is not held: %v %q", held, kind)
	}
	b.step(t)
	if got := len(b.api.Sent("/api/v1/organization/logos/" + apitest.LogoID)); got != 1 {
		t.Errorf("the logo was read %d times, not once", got)
	}
}

func TestEachPersonIsTheirPhotoOrTheirInitials(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Ada Sample", "Grace O'Hara"}
	b.api.Photos = map[string][]byte{"Ada Sample": pngBytes}
	page, _ := b.step(t)
	address := "/pictures/" + apitest.PhotoID("Ada Sample")
	has(t, page, `<img class="face" src="`+address+`"`, `<span class="face initials">GH</span>`)
	if _, _, held := b.board.Picture(address); !held {
		t.Fatal("the photo is not held")
	}
	b.step(t)
	if got := len(b.api.Sent("/api/v1/presencePhotos/" + apitest.PhotoID("Ada Sample"))); got != 1 {
		t.Errorf("the photo was read %d times, not once", got)
	}
	b.api.Names = []string{"Grace O'Hara"}
	b.step(t)
	if _, _, held := b.board.Picture(address); held {
		t.Error("the photo of a person who left is still held")
	}
}

// pngBytes is the start of a PNG, enough for its type to be sniffed.
var pngBytes = []byte("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR")

func TestUpcomingEventsShowsEachMeetingInTheSpan(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "upcomingEvents"
	now := b.clock.Now()
	at := func(days, hour int) apitest.Meeting {
		day := now.AddDate(0, 0, days)
		starts := time.Date(day.Year(), day.Month(), day.Day(), hour, 30, 0, 0, now.Location())
		return apitest.Meeting{StartsAt: starts, Day: starts.Format(time.DateOnly)}
	}
	b.api.Events = []apitest.Event{
		{Title: "Open shop night", Meetings: []apitest.Meeting{at(0, 19), at(14, 19)}},
		{Title: "Laser basics", Members: true, Meetings: []apitest.Meeting{at(1, 18)}},
		{Title: "Welding", Meetings: []apitest.Meeting{at(5, 10)}},
		{Title: "Called off", Canceled: true, Meetings: []apitest.Meeting{at(2, 10)}},
	}
	page, _ := b.step(t)
	fifth := now.AddDate(0, 0, 5).Format("Monday, January 2")
	has(t, page, "Upcoming events", ">Today<", ">7:30 PM<", ">Open shop night<", ">Tomorrow<", ">6:30 PM<", ">Laser basics<", ">Members<", ">"+fifth+"<", ">10:30 AM<", ">Welding<")
	hasNot(t, page, "Called off")
	if strings.Count(page, "Open shop night") != 1 {
		t.Error("a meeting past the span was drawn")
	}
	if strings.Count(page, ">Members<") != 1 {
		t.Error("Members was drawn beside an event for everyone")
	}
	sent := b.api.Sent("/api/v1/events")[0].Query
	if sent.Get("from") != now.Format(time.DateOnly) || sent.Get("until") != now.AddDate(0, 0, 13).Format(time.DateOnly) || sent.Get("coming") != "true" {
		t.Errorf("asked %v", sent)
	}
	if strings.Index(page, "Laser basics") < strings.Index(page, "Open shop night") || strings.Index(page, "Welding") < strings.Index(page, "Laser basics") {
		t.Error("the meetings are not in the order they start")
	}
}

func TestUpcomingEventsReadsUpTo100Events(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "upcomingEvents"
	now := b.clock.Now()
	for i := range 130 {
		b.api.Events = append(b.api.Events, apitest.Event{Title: fmt.Sprintf("Event %d", i), Meetings: []apitest.Meeting{{StartsAt: now.Add(time.Duration(i) * time.Minute), Day: now.Format(time.DateOnly)}}})
	}
	page, _ := b.step(t)
	has(t, page, ">Event 99<")
	hasNot(t, page, ">Event 100<")
}

func TestAScreenChangedBetweenHeartbeatsIsShownAtTheNext(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	page, _ := b.step(t)
	has(t, page, "Who's here")
	b.api.Lock()
	b.api.Layout = "upcomingEvents"
	b.api.Unlock()
	page, _ = b.step(t)
	has(t, page, "Upcoming events")
	hasNot(t, page, "Member One")
}

func TestNoScreenChosenAndAScreenOfTheSiteWithNoSiteSet(t *testing.T) {
	b := newBench(t)
	page, _ := b.step(t)
	has(t, page, "No screen chosen", "Lobby display")
	b.api.Layout = "signAgreement"
	page, _ = b.step(t)
	has(t, page, "No site set for this display", "Lobby display")
}

// kioskBench is a bench whose loop points a kiosk that writes into a folder of the test's own, with the
// site set and a check of the page the test answers.
func kioskBench(t *testing.T) (*bench, *kiosk.Kiosk, *error) {
	t.Helper()
	b := newBench(t)
	var refused error
	k := &kiosk.Kiosk{
		Own:      "http://127.0.0.1:8480/",
		PageFile: filepath.Join(t.TempDir(), "page"),
		Check:    func(context.Context, string) error { return refused },
		Now:      b.clock.Now,
		Service:  func(context.Context) (kiosk.Service, error) { return kiosk.Service{State: "active"}, nil },
	}
	b.loop.Kiosk = k
	b.loop.Site = "https://members.example.org"
	return b, k, &refused
}

func TestTheScreenResolvesToTheProgramsPageTheSitesHardwarePageOrTheWebPage(t *testing.T) {
	b, k, _ := kioskBench(t)
	for _, c := range []struct {
		layout, url, want string
	}{
		{"", "", "http://127.0.0.1:8480/"},
		{"whosHere", "", "http://127.0.0.1:8480/"},
		{"signAgreement", "", "https://members.example.org/hardware"},
		{"aScreenOfTheSite", "", "https://members.example.org/hardware"},
		{"", "https://example.org/news?day=1", "https://example.org/news?day=1"},
		{"", "http://example.org/news", "http://127.0.0.1:8480/"},
		{"", "https://someone:secret@example.org/", "http://127.0.0.1:8480/"},
	} {
		b.api.Lock()
		b.api.Layout, b.api.WebPage = c.layout, c.url
		b.api.Unlock()
		page, _ := b.step(t)
		if shown := k.Showing(); shown == nil || shown.URL != c.want {
			t.Errorf("%q %q: the browser shows %+v, want %s", c.layout, c.url, shown, c.want)
		}
		if strings.Contains(c.url, "?") {
			hasNot(t, page, "day=1")
		}
		if strings.HasPrefix(c.url, "http://") || strings.Contains(c.url, "@") {
			has(t, page, "Unknown screen", "A web page this display does not take")
		}
	}
}

func TestAPageThatDoesNotAnswerTwiceSendsTheBrowserBackAndItsFirstAnswerSendsItThereAgain(t *testing.T) {
	b, k, refused := kioskBench(t)
	var logged strings.Builder
	b.loop.Log = slog.New(slog.NewTextHandler(&logged, nil))
	b.api.WebPage = "https://example.org/news"
	b.step(t)
	*refused = errors.New("no answer")
	b.clock.Move(30 * time.Second)
	b.step(t)
	if shown := k.Showing(); shown.URL != "https://example.org/news" {
		t.Fatalf("one missed check moved the browser to %s", shown.URL)
	}
	b.clock.Move(31 * time.Second)
	page, _ := b.step(t)
	has(t, page, "Cannot reach the page", "It keeps trying by itself.", "https://example.org/news")
	if shown := k.Showing(); shown.URL != "http://127.0.0.1:8480/" {
		t.Fatalf("the browser stayed on %s", shown.URL)
	}
	b.api.Lock()
	report := b.api.Health
	b.api.Unlock()
	if len(report.Faults) != 1 || report.Faults[0].Code != "pageNotAnswering" || !strings.Contains(report.Faults[0].Text, "https://example.org/news") {
		t.Fatalf("the report's faults are %+v", report.Faults)
	}
	b.clock.Move(30 * time.Second)
	b.step(t)
	*refused = nil
	b.step(t)
	if shown := k.Showing(); shown.URL != "https://example.org/news" {
		t.Fatalf("the first answer left the browser on %s", shown.URL)
	}
	b.step(t)
	for _, line := range []string{"so the browser goes back to the program's page", "the page answers again, so the browser goes to it again"} {
		if n := strings.Count(logged.String(), line); n != 1 {
			t.Errorf("%q was logged %d times:\n%s", line, n, logged.String())
		}
	}
}

func TestAFaultsTimeIsSaidInTheOrganizationsTimeZone(t *testing.T) {
	b, k, refused := kioskBench(t)
	k.Zone = time.UTC
	b.clock.now = time.Date(2030, 1, 7, 14, 0, 0, 0, time.UTC)
	b.api.TimeZone, b.api.WebPage = "Asia/Tokyo", "https://example.org/news"
	b.step(t)
	*refused = errors.New("no answer")
	b.clock.Move(30 * time.Second)
	b.step(t)
	b.clock.Move(31 * time.Second)
	b.step(t)
	b.api.Lock()
	report := b.api.Health
	b.api.Unlock()
	if len(report.Faults) != 1 || report.Faults[0].Text != "Not answering since 11:00 PM: https://example.org/news" {
		t.Fatalf("the report's faults are %+v", report.Faults)
	}
}

func TestTheServerOutOfReachLeavesTheBrowserOnAPageThatAnswers(t *testing.T) {
	b, k, _ := kioskBench(t)
	b.api.WebPage = "https://example.org/news"
	b.step(t)
	b.api.Close()
	b.step(t)
	b.step(t)
	if shown := k.Showing(); shown.URL != "https://example.org/news" {
		t.Fatalf("the server out of reach moved the browser to %s", shown.URL)
	}
}

func TestTheReportSaysWhatTheBrowserShowsAndSinceWhen(t *testing.T) {
	b, _, _ := kioskBench(t)
	b.api.Layout = "signAgreement"
	b.step(t)
	b.api.Lock()
	report := b.api.Health
	b.api.Unlock()
	if report.Showing == nil || report.Showing.URL != "https://members.example.org/hardware" {
		t.Fatalf("the report shows %+v", report.Showing)
	}
	since, err := time.Parse(time.RFC3339, report.Showing.Since)
	if err != nil || since.Sub(b.clock.Now()).Abs() > time.Second {
		t.Fatalf("since %q, %v", report.Showing.Since, err)
	}
	if len(report.Faults) != 0 {
		t.Fatalf("faults %+v", report.Faults)
	}
}

func TestNotSetUpShowsTheAddress(t *testing.T) {
	b := newBench(t)
	b.key = ""
	page, wait := b.step(t)
	has(t, page, "Not set up", "192.0.2.1", "Add it on the Hardware page as a wall display, then run its set-up command with the key")
	if wait != screens.Retry {
		t.Errorf("waited %v", wait)
	}
	if len(b.api.Requests) != 0 {
		t.Error("a display with no key called the server")
	}
}

func TestA401RemovesTheKeyAndClearsTheScreenAtOnce(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	b.api.Lock()
	b.api.Key = "another"
	b.api.Unlock()
	page, _ := b.step(t)
	has(t, page, "Not set up")
	hasNot(t, page, "Member One", "Lobby display")
	if b.key != "" {
		t.Error("the refused key was kept")
	}
}

func TestA403OnTheScreensReadShowsNothingOfAnyone(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	b.api.Lock()
	b.api.Refuse["/api/v1/presences"] = apitest.Refusal{Status: 403, Code: "permissionMissing"}
	b.api.Unlock()
	page, _ := b.step(t)
	has(t, page, "This screen is not allowed for this display")
	hasNot(t, page, "Member One", "people")
}

func TestAddressNotAllowedSaysToCheckTheNetwork(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Refuse["/api/v1/integrationKeys/current"] = apitest.Refusal{Status: 403, Code: "addressNotAllowed"}
	page, _ := b.step(t)
	has(t, page, "Not allowed from this network")
	if b.key == "" {
		t.Error("the key was removed")
	}
}

func TestA429WaitsRetryAfter(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Refuse["/api/v1/presences"] = apitest.Refusal{Status: 429, Code: "overLimit", RetryAfter: 75}
	if _, wait := b.step(t); wait != 75*time.Second {
		t.Fatalf("waited %v", wait)
	}
}

func TestTheServerOutOfReachIsShownAfterTwoMisses(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	b.api.Close()
	page, wait := b.step(t)
	has(t, page, "Member One")
	if wait != screens.Retry {
		t.Errorf("waited %v after a failure", wait)
	}
	page, _ = b.step(t)
	has(t, page, "Cannot reach the server")
	hasNot(t, page, "Member One")
}

func TestNamesAreClearedOnce300SecondsOld(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	read := b.clock.Now()
	b.clock.Move(299 * time.Second)
	has(t, b.draw(t), "Member One", "1 person")
	b.clock.Move(time.Second)
	page := b.draw(t)
	hasNot(t, page, "Member One", "1 person")
	has(t, page, "Not updated since "+read.Format("3:04 PM"))
	b.clock.Move(24 * time.Hour)
	has(t, b.draw(t), "Not updated since "+read.Format("Monday, January 2, 3:04 PM"))
}

func TestTheVersionChangesWithTheScreenAndItsData(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	first := b.board.Version()
	b.step(t)
	if b.board.Version() != first {
		t.Error("the version changed with nothing drawn changed")
	}
	b.api.Lock()
	b.api.Names = []string{"Member One", "Member Two"}
	b.api.Unlock()
	b.step(t)
	second := b.board.Version()
	if second == first {
		t.Error("the version stayed when the names changed")
	}
	b.api.Lock()
	b.api.Layout = "upcomingEvents"
	b.api.Unlock()
	b.step(t)
	if b.board.Version() == second {
		t.Error("the version stayed when the screen changed")
	}
	third := b.board.Version()
	b.clock.Move(301 * time.Second)
	if b.board.Version() != third {
		t.Error("the calendar was cleared")
	}
}

func TestTheVersionChangesWhenTheNamesAreCleared(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{"Member One"}
	b.step(t)
	first := b.board.Version()
	b.clock.Move(300 * time.Second)
	if b.board.Version() == first {
		t.Error("the version stayed when the names were cleared")
	}
}

func TestANameHoldingMarkupIsEscaped(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.api.Names = []string{`<script>alert("x")</script>`}
	b.api.Name = `<b>Lobby</b>`
	page, _ := b.step(t)
	hasNot(t, page, "<script>alert", "<b>Lobby")
	has(t, page, "&lt;script&gt;alert", "&lt;b&gt;Lobby")
}

// inline is a script element with a body, a style element or attribute, or an event handler.
var inline = regexp.MustCompile(`(?i)<script(\s[^>]*)?>[^<]|<style|\sstyle=|\son[a-z]+=`)

func TestNoScreenHasALinkAFormAFieldOrAnInlineScript(t *testing.T) {
	b := newBench(t)
	now := b.clock.Now()
	b.api.Names = []string{"Member One"}
	b.api.Events = []apitest.Event{{Title: "Welding", Meetings: []apitest.Meeting{{StartsAt: now, Day: now.Format(time.DateOnly)}}}}
	var pages []string
	for _, layout := range []string{"whosHere", "upcomingEvents", "", "pictures"} {
		b.api.Layout = layout
		page, _ := b.step(t)
		pages = append(pages, page)
	}
	b.clock.Move(time.Hour)
	pages = append(pages, b.draw(t))
	for _, own := range []screens.Own{screens.Starting, screens.CannotReach, screens.NetworkRefused, screens.ScreenRefused, screens.NotSetUp("192.0.2.1"), screens.NotSetUp("")} {
		b.board.ShowOwn(own, "")
		pages = append(pages, b.draw(t))
	}
	for _, page := range pages {
		hasNot(t, page, "<a", "<form", "<input", "<textarea", "<select", "<button", "<img", "<iframe")
		if inline.MatchString(page) {
			t.Errorf("a page has an inline script or style:\n%s", page)
		}
		has(t, page, `<meta http-equiv="refresh" content="300">`, `<script src="/assets/page.js" defer></script>`, `<link rel="stylesheet" href="/assets/page.css">`)
	}
}

func TestTheProgramsOwnScreensShowTheirWords(t *testing.T) {
	b := newBench(t)
	has(t, b.draw(t), "Starting", "Waiting for the clock to be set")
	for own, words := range map[*screens.Own]string{&screens.CannotReach: "Cannot reach the server", &screens.NetworkRefused: "Not allowed from this network"} {
		b.board.ShowOwn(*own, "")
		has(t, b.draw(t), words)
	}
}

func TestTheFirstVersionIsTheStartTimeSoARestartNeverRepeatsOne(t *testing.T) {
	before := uint64(time.Now().UnixNano())
	first := (&screens.Board{}).Version()
	if first <= before {
		t.Fatalf("the first version %d is not after the start %d", first, before)
	}
	if again := (&screens.Board{}).Version(); again <= first {
		t.Fatalf("a board made later drew at %d, not after %d", again, first)
	}
}

func TestTheLoopsLogNeverHoldsTheKey(t *testing.T) {
	b := newBench(t)
	var logged strings.Builder
	var mu sync.Mutex
	b.loop.Log = slog.New(slog.NewTextHandler(writerFunc(func(p []byte) (int, error) {
		mu.Lock()
		defer mu.Unlock()
		return logged.Write(p)
	}), &slog.HandlerOptions{Level: slog.LevelDebug}))
	b.api.Layout = "whosHere"
	for _, refusal := range []apitest.Refusal{
		{Status: 403, Code: "permissionMissing"},
		{Status: 403, Code: "addressNotAllowed"},
		{Status: 429, Code: "overLimit", RetryAfter: 5},
		{Status: 500, Code: "unexpected"},
		{Status: 307, Location: "/elsewhere"},
	} {
		b.api.Lock()
		b.api.Refuse["/api/v1/presences"] = refusal
		b.api.Unlock()
		b.step(t)
	}
	b.api.Lock()
	b.api.Key = "another"
	b.api.Unlock()
	b.step(t)
	b.key = key
	b.api.Close()
	b.step(t)
	mu.Lock()
	defer mu.Unlock()
	if logged.Len() == 0 {
		t.Fatal("nothing was logged")
	}
	if strings.Contains(logged.String(), key) || strings.Contains(logged.String(), "testkey") {
		t.Fatalf("the log holds the key:\n%s", logged.String())
	}
}

// writerFunc is a function that writes.
type writerFunc func([]byte) (int, error)

func (w writerFunc) Write(p []byte) (int, error) { return w(p) }

func TestAHookReadsAtOnceButNoSoonerThanASecondAfterTheLastReadOrInsideARateLimitsWait(t *testing.T) {
	now := time.Now()
	cases := map[string]struct {
		lastRead, hold time.Time
		want           time.Duration
	}{
		"a read long ago":            {now.Add(-time.Minute), time.Time{}, 0},
		"a read just now":            {now.Add(-300 * time.Millisecond), time.Time{}, 700 * time.Millisecond},
		"inside a rate limit's wait": {now.Add(-time.Minute), now.Add(40 * time.Second), 40 * time.Second},
		"a rate limit's wait ended":  {now.Add(-time.Minute), now.Add(-time.Second), 0},
	}
	for name, c := range cases {
		if got := screens.HookWait(c.lastRead, c.hold, now); got != c.want {
			t.Errorf("%s: waits %v, want %v", name, got, c.want)
		}
	}
}

func TestEachStepReportsTheDisplaysHealth(t *testing.T) {
	b := newBench(t)
	b.api.Layout = "whosHere"
	b.step(t)
	b.step(t)
	if sent := b.api.Sent("/api/v1/hardware/current/health"); len(sent) != 2 {
		t.Fatalf("%d health reports for two steps", len(sent))
	}
}
