package endtoend

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/release"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/internal/update"
	"makerhome/referenceReader/plugins"
)

// releases is a stand-in's folder of releases, with the release key that signed them.
type releases struct {
	folder  string
	public  ed25519.PublicKey
	private ed25519.PrivateKey
}

func newReleases(t *testing.T) *releases {
	t.Helper()
	public, private, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return &releases{folder: t.TempDir(), public: public, private: private}
}

// add signs a program as a version with the key given and puts both files in the folder.
func (rs *releases) add(t *testing.T, version string, program []byte, key ed25519.PrivateKey) {
	t.Helper()
	statement, err := release.Sign(bytes.NewReader(program), version, "", key)
	if err != nil {
		t.Fatal(err)
	}
	folder := filepath.Join(rs.folder, version)
	if err := os.MkdirAll(folder, 0o755); err != nil {
		t.Fatal(err)
	}
	for name, text := range map[string][]byte{"program": program, "statement": statement} {
		if err := os.WriteFile(filepath.Join(folder, name), text, 0o644); err != nil {
			t.Fatal(err)
		}
	}
}

// aPi is the swap's half of a Pi in a temporary folder, with a program of the version given in place.
func aPi(t *testing.T, rs *releases, running string) *update.Swap {
	t.Helper()
	root := t.TempDir()
	swap := &update.Swap{
		Program: filepath.Join(root, "makerhome-reader"), Fetched: filepath.Join(root, "reader", "update"),
		Healthy: filepath.Join(root, "reader", "healthy"), Own: filepath.Join(root, "swap"), PublicKey: rs.public,
		TrialFor: time.Minute, TrialStarts: 3, Now: time.Now, Restart: func() error { return nil }, Log: slog.New(slog.DiscardHandler),
	}
	if err := os.WriteFile(swap.Program, []byte("program "+running), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := swap.Record(running); err != nil {
		t.Fatal(err)
	}
	return swap
}

// withUpdates runs the reader's half of an update beside the loop, as the reader's program does.
func withUpdates(swap *update.Swap, rs *releases, running, key string) func(*rig, *core.Options) {
	return func(r *rig, _ *core.Options) {
		fetcher := &update.Fetcher{
			Running: running, Folder: swap.Fetched, Own: swap.Own, PublicKey: rs.public, DownloadFor: 5 * time.Second,
			Log: slog.New(slog.DiscardHandler),
			Source: func() (update.Source, error) {
				return accesscheck.New(r.web.URL, key, "", running, r.web.Client())
			},
		}
		go fetcher.Run(r.t.Context(), 100*time.Millisecond, r.faults, r.ready)
	}
}

func TestAnUpdateIsFetchedCheckedAndSwappedInOnlyOnceTheLatchIsOff(t *testing.T) {
	rs := newReleases(t)
	program := bytes.Repeat([]byte("the new program "), 4096)
	rs.add(t, "0.3.0", program, rs.private)
	swap := aPi(t, rs, "0.2.0")
	r := start(t, standin.Options{Seconds: 2, Releases: rs.folder}, "benchKey", "", withUpdates(swap, rs, "0.2.0", "benchKey"))
	r.stopsAs = "updating"
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	r.stand.Offer("0.3.0")
	select {
	case <-r.done:
		t.Fatal("the reader stopped for the update with the latch on")
	case <-time.After(1200 * time.Millisecond):
	}
	if !r.latch.IsOn() {
		t.Fatal("the latch went off before its time")
	}
	select {
	case <-r.done:
	case <-time.After(5 * time.Second):
		t.Fatal("the reader did not stop for the update once the latch was off")
	}
	if last := r.output.last(); last.Reason != "updating" || last.Line1 != "Updating" {
		t.Fatalf("the reader showed %+v as it stopped", last)
	}
	if err := swap.Apply(); err != nil {
		t.Fatal(err)
	}
	if installed, _ := os.ReadFile(swap.Program); !bytes.Equal(installed, program) {
		t.Fatal("the new program is not in place")
	}
	if err := os.WriteFile(swap.Healthy, []byte("0.3.0\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := swap.Apply(); err != nil {
		t.Fatal(err)
	}
	if outcome := update.ReadOutcome(swap.Own); outcome.What != "installed" || outcome.Version != "0.3.0" {
		t.Fatalf("outcome %+v", outcome)
	}
}

// cutting cuts the first download of a program part way, as a weak network does.
type cutting struct {
	next   http.Handler
	cuts   atomic.Int32
	ranges []string
	mu     sync.Mutex
}

func (c *cutting) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if !strings.HasSuffix(r.URL.Path, "/program") {
		c.next.ServeHTTP(w, r)
		return
	}
	c.mu.Lock()
	c.ranges = append(c.ranges, r.Header.Get("Range"))
	c.mu.Unlock()
	if c.cuts.Add(-1) < 0 {
		c.next.ServeHTTP(w, r)
		return
	}
	w.Header().Set("Content-Length", "65536")
	w.WriteHeader(http.StatusOK)
	_, _ = w.Write(bytes.Repeat([]byte("the new program "), 1024))
	panic(http.ErrAbortHandler)
}

func TestADownloadCutShortIsNotInstalledAndGoesOnFromWhereItWasCut(t *testing.T) {
	rs := newReleases(t)
	program := bytes.Repeat([]byte("the new program "), 4096)
	rs.add(t, "0.3.0", program, rs.private)
	cut := &cutting{next: standin.New(standin.Options{Releases: rs.folder, Offers: "0.3.0"}).Handler()}
	cut.cuts.Store(1)
	web := httptest.NewTLSServer(cut)
	defer web.Close()
	swap := aPi(t, rs, "0.2.0")
	fetcher := &update.Fetcher{
		Running: "0.2.0", Folder: swap.Fetched, Own: swap.Own, PublicKey: rs.public, DownloadFor: 5 * time.Second, Log: slog.New(slog.DiscardHandler),
		Source: func() (update.Source, error) { return accesscheck.New(web.URL, "benchKey", "", "0.2.0", web.Client()) },
	}
	fetcher.Start()
	ready, fault := fetcher.Check(context.Background())
	if ready || fault == nil || fault.Code != update.FaultFailed || !strings.Contains(fault.Text, "cut short") {
		t.Fatalf("a cut download: ready %v, fault %+v", ready, fault)
	}
	if _, err := os.Stat(filepath.Join(swap.Fetched, update.FetchedProgram)); err == nil {
		t.Fatal("a program cut short was left for the swap")
	}
	ready, fault = fetcher.Check(context.Background())
	if !ready || fault != nil {
		t.Fatalf("the second try: ready %v, fault %+v", ready, fault)
	}
	if cut.ranges[1] != "bytes=16384-" {
		t.Fatalf("the second try asked for %q, not from where the first was cut", cut.ranges[1])
	}
	if err := swap.Apply(); err != nil {
		t.Fatal(err)
	}
	if installed, _ := os.ReadFile(swap.Program); !bytes.Equal(installed, program) {
		t.Fatal("the program put in place is not the whole release")
	}
}

func TestAReleaseAnotherKeySignedIsRefusedReportedAndNotFetchedAgain(t *testing.T) {
	rs := newReleases(t)
	_, other, _ := ed25519.GenerateKey(rand.Reader)
	rs.add(t, "0.4.0", []byte("a program someone else signed"), other)
	swap := aPi(t, rs, "0.2.0")
	r := start(t, standin.Options{Releases: rs.folder, Offers: "0.4.0"}, "benchKey", "", withUpdates(swap, rs, "0.2.0", "benchKey"))
	r.waitForState(plugins.Ready)
	faults := r.reported(func(faults []standin.Fault) bool { return len(faults) == 1 })
	if faults[0].Code != update.FaultFailed || !strings.Contains(faults[0].Text, "0.4.0") || !strings.Contains(faults[0].Text, "signature") {
		t.Fatalf("reported %+v", faults)
	}
	if _, err := os.Stat(filepath.Join(swap.Fetched, update.FetchedProgram)); err == nil {
		t.Fatal("a release with a bad signature was fetched")
	}
	select {
	case <-r.done:
		t.Fatal("the reader stopped for a release with a bad signature")
	case <-time.After(300 * time.Millisecond):
	}
}

// reported waits for the stand-in to hold a health report from the rig's reader that is as wanted.
func (r *rig) reported(wanted func([]standin.Fault) bool) []standin.Fault {
	r.t.Helper()
	for deadline := time.Now().Add(3 * time.Second); time.Now().Before(deadline); time.Sleep(10 * time.Millisecond) {
		if faults, ok := r.stand.Faults(standin.ReaderNamed("benchKey")); ok && wanted(faults) {
			return faults
		}
	}
	faults, _ := r.stand.Faults(standin.ReaderNamed("benchKey"))
	r.t.Fatalf("the stand-in was told %+v", faults)
	return nil
}

func TestAFaultIsReportedAtOnceAndAgainWhenItClears(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "benchKey", "", func(_ *rig, o *core.Options) { o.Heartbeat = time.Hour })
	r.waitForState(plugins.Ready)
	r.reported(func(faults []standin.Fault) bool { return len(faults) == 0 })
	r.output.failing(true)
	r.scan("refuse")
	faults := r.reported(func(faults []standin.Fault) bool { return len(faults) == 1 })
	if faults[0].Code != core.FaultOutput || faults[0].Part != "recording" {
		t.Fatalf("reported %+v", faults)
	}
	r.output.failing(false)
	r.scan("refuse-ageLimit")
	r.reported(func(faults []standin.Fault) bool { return len(faults) == 0 })
	if page := r.stand.Readers(); !strings.Contains(page, "Version: endToEnd") || !strings.Contains(page, "Health: well") || strings.Contains(page, "benchKey") {
		t.Fatalf("the stand-in's page says:\n%s", page)
	}
}

func TestAReportHoldsNoCredential(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1}, "benchKey", "", func(_ *rig, o *core.Options) { o.Heartbeat = time.Hour })
	r.waitForState(plugins.Ready)
	r.output.failing(true)
	r.scan("member-secret-badge")
	faults := r.reported(func(faults []standin.Fault) bool { return len(faults) == 1 })
	if strings.Contains(r.stand.Readers()+faults[0].Text+faults[0].Part, "member-secret-badge") {
		t.Fatal("a report carried the credential")
	}
}

// enrolling is a reader with no key and a screen, which saves the key a one-time code brings.
func enrolling(firstKey string) func(*rig, *core.Options) {
	return func(r *rig, o *core.Options) {
		var mu sync.Mutex
		key := firstKey
		o.Connect = func() (core.Checker, error) {
			mu.Lock()
			defer mu.Unlock()
			if key == "" {
				return nil, core.ErrNoKey
			}
			return accesscheck.New(r.web.URL, key, "", "endToEnd", r.web.Client())
		}
		o.KeyRefused = func() { mu.Lock(); key = ""; mu.Unlock() }
		o.SaveKey = func(saved, _ string) error { mu.Lock(); key = saved; mu.Unlock(); return nil }
		o.CanShowCode = func() bool { return true }
		enroler, err := accesscheck.NewEnroler(r.web.URL, "endToEnd", r.web.Client())
		if err != nil {
			r.t.Fatal(err)
		}
		o.Enrol = enroler
	}
}

// approve opens the link the reader shows and presses Approve, as a steward's phone would.
func (r *rig) approve(link string) {
	r.t.Helper()
	address, err := url.Parse(link)
	if err != nil {
		r.t.Fatal(err)
	}
	page, err := r.web.Client().Get(r.web.URL + address.Path)
	if err != nil {
		r.t.Fatal(err)
	}
	page.Body.Close()
	approved, err := r.web.Client().PostForm(r.web.URL+address.Path, url.Values{})
	if err != nil {
		r.t.Fatal(err)
	}
	approved.Body.Close()
}

func TestAReaderWithNoKeyShowsACodeAndAStewardsApprovalSetsItUp(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, SetUpLink: "http://192.0.2.1:8080"}, "", "", enrolling(""))
	shown := r.waitFor("a code", func(s plugins.Status) bool { return s.State == plugins.NotSetUp && s.Code != "" })
	if len(shown.Code) != 9 || shown.Code[4] != '-' || !strings.HasPrefix(shown.Link, "http://192.0.2.1:8080/setUp/") || shown.Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", shown)
	}
	if !strings.HasSuffix(shown.Link, strings.ReplaceAll(shown.Code, "-", "")) {
		t.Fatalf("the link %s is not the code's", shown.Link)
	}
	time.Sleep(300 * time.Millisecond)
	if r.output.last().State != plugins.NotSetUp {
		t.Fatal("the reader left not set up with no approval")
	}
	r.approve(shown.Link)
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	for _, status := range r.output.everything() {
		if strings.Contains(status.Line1+status.Line2+status.Code+status.Link+status.Address, "standIn-") {
			t.Fatal("the key was shown")
		}
	}
}

func TestACodeThatRunsOutIsReplacedByANewOne(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, CodeSeconds: 1, SetUpLink: "https://localhost"}, "", "", enrolling(""))
	first := r.waitFor("a code", func(s plugins.Status) bool { return s.Code != "" })
	second := r.waitFor("a new code", func(s plugins.Status) bool { return s.Code != "" && s.Code != first.Code })
	r.approve(first.Link)
	time.Sleep(300 * time.Millisecond)
	if r.output.last().State != plugins.NotSetUp {
		t.Fatal("a code that had run out set the reader up")
	}
	r.approve(second.Link)
	r.waitForState(plugins.Ready)
}

func TestAReaderWhoseKeyIsRefusedOffersACodeAgain(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, SetUpLink: "https://localhost"}, "", "", enrolling("revoked"))
	shown := r.waitFor("a code", func(s plugins.Status) bool { return s.State == plugins.NotSetUp && s.Code != "" })
	if shown.Line2 != "Key refused: set it up on the server and scan the new code" {
		t.Fatalf("shown %+v", shown)
	}
	r.approve(shown.Link)
	r.waitForState(plugins.Ready)
}

func TestAClaimWithAnotherSecretGetsNoKey(t *testing.T) {
	stand := standin.New(standin.Options{SetUpLink: "https://localhost"})
	web := httptest.NewTLSServer(stand.Handler())
	defer web.Close()
	enroler, err := accesscheck.NewEnroler(web.URL, "endToEnd", web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if _, _, err := enroler.Begin(context.Background(), "K7QM3XWD", strings.Repeat("ab", 32)); err != nil {
		t.Fatal(err)
	}
	if !stand.Approve("K7QM-3XWD") {
		t.Fatal("the code was not waiting")
	}
	if _, err := enroler.Claim(context.Background(), "K7QM3XWD", "not the secret"); err != core.ErrCodeGone {
		t.Fatalf("a claim with another secret answered %v", err)
	}
}

func TestOverdueIsAllowedWithTheServersWords(t *testing.T) {
	r := start(t, standin.Options{}, "benchKey", "")
	r.waitForState(plugins.Ready)
	r.scan("overdue")
	allowed := r.waitForState(plugins.Allowed)
	if allowed.Line2 != "Payment overdue" || !r.latch.IsOn() {
		t.Fatalf("shown %+v", allowed)
	}
}

func TestADoorWithNoSecondsHoldsTheLatchForTheReadersOwnTime(t *testing.T) {
	r := start(t, standin.Options{}, "benchKey", "")
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	opened := time.Now()
	r.waitFor("the latch off", func(plugins.Status) bool { return !r.latch.IsOn() })
	if held := time.Since(opened); held < 800*time.Millisecond || held > 2*time.Second {
		t.Fatalf("the latch was held %v, not the settings' second", held)
	}
}

func TestAPermissionTakenAwayForOneCheckComesBackByItself(t *testing.T) {
	r := start(t, standin.Options{}, "benchKey", "", func(_ *rig, o *core.Options) { o.KeyCheck = 100 * time.Millisecond })
	r.waitForState(plugins.Ready)
	r.scan("caller-permissionMissing")
	r.waitFor("may not ask", func(s plugins.Status) bool { return s.Reason == "permissionMissing" })
	r.waitForState(plugins.Ready)
}

func TestTheCallersRefusalsAreEachShownAndNeverSwitchTheLatch(t *testing.T) {
	for code, want := range map[string]string{
		"caller-addressBlocked":  "The server has blocked this reader: tell a volunteer",
		"caller-malformed":       "The reader needs a look: tell a volunteer",
		"caller-requestTooLarge": "The reader needs a look: tell a volunteer",
		"caller-overLimit":       "Try again in a minute",
	} {
		r := start(t, standin.Options{}, "benchKey", "", func(_ *rig, o *core.Options) { o.Heartbeat = time.Hour })
		r.waitForState(plugins.Ready)
		r.scan(code)
		r.waitFor(code, func(s plugins.Status) bool { return s.Line2 == want })
		if r.latch.IsOn() {
			t.Fatalf("%s switched the latch on", code)
		}
		r.stop()
	}
}

func TestEveryKeyedCallIsRefusedWhileTheStandInRefusesCallers(t *testing.T) {
	r := start(t, standin.Options{RefuseCaller: "addressBlocked"}, "benchKey", "")
	if shown := r.waitForState(plugins.Fault); shown.Reason != "addressBlocked" {
		t.Fatalf("shown %+v", shown)
	}
	r2 := start(t, standin.Options{RefuseCaller: "permissionMissing"}, "benchKey", "")
	if shown := r2.waitForState(plugins.Fault); shown.Reason != "permissionMissing" {
		t.Fatalf("shown %+v", shown)
	}
}

func TestTheStandInRefusesAFieldTheContractDoesNotNameAndAnAuthorizationHeader(t *testing.T) {
	web := httptest.NewTLSServer(standin.New(standin.Options{}).Handler())
	defer web.Close()
	for body, status := range map[string]int{
		`{"credential":"x","action":"start"}`:              http.StatusOK,
		`{"credential":"x","action":"start","device":"a"}`: http.StatusBadRequest,
		`{"credential":"","action":"start"}`:               http.StatusBadRequest,
		`{"credential":"x","action":"end"}`:                http.StatusBadRequest,
		`["x"]`:                                            http.StatusBadRequest,
	} {
		request, _ := http.NewRequest(http.MethodPost, web.URL+"/api/v1/access/check", strings.NewReader(body))
		request.Header.Set("MH-Integration-Key", "benchKey")
		response, err := web.Client().Do(request)
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		if response.StatusCode != status || response.Header.Get("MH-Request-Id") == "" || response.Header.Get("Cache-Control") != "no-store" {
			t.Fatalf("%s: %d %v", body, response.StatusCode, response.Header)
		}
	}
	request, _ := http.NewRequest(http.MethodGet, web.URL+"/api/v1/integrationKeys/current", nil)
	request.Header.Set("MH-Integration-Key", "benchKey")
	request.Header.Set("Authorization", "Bearer benchKey")
	response, err := web.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	response.Body.Close()
	if response.StatusCode != http.StatusUnauthorized {
		t.Fatalf("a call with an Authorization header was answered %d", response.StatusCode)
	}
}
