package endtoend

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"log/slog"
	"net/http"
	"net/http/httptest"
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

// noWait is the wait before a program in a test that does not time it.
func noWait() time.Duration { return 0 }

// withUpdates runs the reader's half of an update beside the loop, as the reader's program does: the
// loop's state reads keep the release the stand-in orders, and the update reads it from there.
func withUpdates(swap *update.Swap, rs *releases, running, key string) func(*rig, *core.Options) {
	return func(r *rig, o *core.Options) {
		order := &accesscheck.ReleaseOrder{}
		o.Connect = func() (core.Checker, error) {
			checker, err := accesscheck.New(r.web.URL, key, "", "endToEnd", r.web.Client())
			if err != nil {
				return nil, err
			}
			return checker.Keeping(order), nil
		}
		fetcher := &update.Fetcher{
			Running: running, Folder: swap.Fetched, Own: swap.Own, PublicKey: rs.public, DownloadFor: 5 * time.Second,
			Log: slog.New(slog.DiscardHandler),
			Source: func() (update.Source, error) {
				source, err := accesscheck.New(r.web.URL, key, "", running, r.web.Client())
				if err != nil {
					return nil, err
				}
				return source.Keeping(order).WaitingBeforePrograms(noWait), nil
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
		Source: func() (update.Source, error) {
			source, err := accesscheck.New(web.URL, "benchKey", "", "0.2.0", web.Client())
			if err != nil {
				return nil, err
			}
			return source.WaitingBeforePrograms(noWait), nil
		},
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

// serverFixture is the server's own signed release, which the server's tests hold it to byte for
// byte: a program, a statement of it as 0.4.0, one as 0.3.0 that goes back from 0.4.0, and the public
// key a reader installs.
const serverFixture = "../../../server/tests/Fixtures/hardwareRelease"

// fixtureReleases is a stand-in's folder of the server's fixture: 0.4.0 with the statement that moves
// forward and 0.3.0 with the one that goes back, each with the program, and the fixture's public key.
func fixtureReleases(t *testing.T) (*releases, []byte) {
	t.Helper()
	read := func(name string) []byte {
		text, err := os.ReadFile(filepath.Join(serverFixture, name))
		if err != nil {
			t.Fatal(err)
		}
		return text
	}
	public, err := release.PublicKey(read("release.pub"))
	if err != nil {
		t.Fatal(err)
	}
	rs := &releases{folder: t.TempDir(), public: public}
	program := read("program")
	for version, statement := range map[string]string{"0.4.0": "forward.statement", "0.3.0": "back.statement"} {
		if err := os.MkdirAll(filepath.Join(rs.folder, version), 0o755); err != nil {
			t.Fatal(err)
		}
		for name, text := range map[string][]byte{"program": program, "statement": read(statement)} {
			if err := os.WriteFile(filepath.Join(rs.folder, version, name), text, 0o644); err != nil {
				t.Fatal(err)
			}
		}
	}
	return rs, program
}

// updatedTo runs a reader on the version given against a stand-in that orders it to run another, waits
// for it to stop for the update, and puts the update in place on the Pi as the swap does, and once the
// new program reaches the server, keeps it.
func updatedTo(t *testing.T, rs *releases, swap *update.Swap, running, ordered string, program []byte) {
	t.Helper()
	r := start(t, standin.Options{Seconds: 1, Releases: rs.folder, Offers: ordered}, "benchKey", "", withUpdates(swap, rs, running, "benchKey"))
	r.stopsAs = "updating"
	select {
	case <-r.done:
	case <-time.After(5 * time.Second):
		t.Fatalf("a reader on %s did not stop for the update to %s", running, ordered)
	}
	if err := swap.Apply(); err != nil {
		t.Fatal(err)
	}
	if installed, _ := os.ReadFile(swap.Program); !bytes.Equal(installed, program) {
		t.Fatalf("the program of %s is not in place", ordered)
	}
	if err := os.WriteFile(swap.Healthy, []byte(ordered+"\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := swap.Apply(); err != nil {
		t.Fatal(err)
	}
	if outcome := update.ReadOutcome(swap.Own); outcome.What != "installed" || outcome.Version != ordered || outcome.From != running {
		t.Fatalf("after the update to %s the swap says %+v", ordered, outcome)
	}
}

func TestAReaderOrderedToRunAReleaseTakesTheServersSignedFilesForwardAndBackFromItsOwnVersion(t *testing.T) {
	rs, program := fixtureReleases(t)
	swap := aPi(t, rs, "0.3.0")
	updatedTo(t, rs, swap, "0.3.0", "0.4.0", program)
	updatedTo(t, rs, swap, "0.4.0", "0.3.0", program)

	other := aPi(t, rs, "0.5.0")
	r := start(t, standin.Options{Seconds: 1, Releases: rs.folder, Offers: "0.3.0"}, "benchKey", "", withUpdates(other, rs, "0.5.0", "benchKey"))
	r.waitForState(plugins.Ready)
	faults := r.reported(func(faults []standin.Fault) bool { return len(faults) == 1 })
	if faults[0].Code != update.FaultFailed || !strings.Contains(faults[0].Text, "The update to 0.3.0 is refused: 0.3.0 is older than 0.5.0") {
		t.Fatalf("a statement going back from 0.4.0 at a reader on 0.5.0 was reported as %+v", faults)
	}
	if _, err := os.Stat(filepath.Join(other.Fetched, update.FetchedProgram+".part")); err == nil {
		t.Fatal("the program of a release refused by its statement was fetched")
	}
	select {
	case <-r.done:
		t.Fatal("the reader stopped for a release that does not go back from its version")
	case <-time.After(300 * time.Millisecond):
	}
}
