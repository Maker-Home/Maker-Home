package endtoend

import (
	"bytes"
	"context"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/paths"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// lockedBuffer is a log that can be written from the loop and read from the test.
type lockedBuffer struct {
	mu sync.Mutex
	b  bytes.Buffer
}

func (l *lockedBuffer) Write(p []byte) (int, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.b.Write(p)
}

func (l *lockedBuffer) String() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.b.String()
}

// settingUp is a reader that takes a set-up code the server shows, starting with the key given or none,
// and saves the key a code brings where it reads it again. It has no screen of its own code to show, so
// the scanned code is its one way. Its log is kept.
type settingUp struct {
	mu    sync.Mutex
	key   string
	saved []string
	log   lockedBuffer
}

func (s *settingUp) current() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.key
}

func (s *settingUp) rig(r *rig, o *core.Options) {
	o.Log = slog.New(slog.NewTextHandler(&s.log, nil))
	o.Connect = func() (core.Checker, error) {
		key := s.current()
		if key == "" {
			return nil, core.ErrNoKey
		}
		return accesscheck.New(r.web.URL, key, "", "endToEnd", r.web.Client())
	}
	o.KeyRefused = func() { s.mu.Lock(); s.key = ""; s.mu.Unlock() }
	o.SaveKey = func(key string) error {
		s.mu.Lock()
		defer s.mu.Unlock()
		s.key, s.saved = key, append(s.saved, key)
		return nil
	}
	taker, err := accesscheck.NewEnroler(r.web.URL, "endToEnd", r.web.Client())
	if err != nil {
		r.t.Fatal(err)
	}
	o.TakeCode = taker
}

// neverShown fails if any status shown, or the log, holds a set-up code or a key the stand-in gave.
func (r *rig) neverShown(s *settingUp, secrets ...string) {
	r.t.Helper()
	s.mu.Lock()
	secrets = append(secrets, s.saved...)
	s.mu.Unlock()
	for _, secret := range secrets {
		if strings.Contains(s.log.String(), secret) {
			r.t.Fatalf("the log holds %q", secret)
		}
		for _, status := range r.output.everything() {
			if strings.Contains(status.Line1+status.Line2+status.Code+status.Link+status.Address, secret) {
				r.t.Fatalf("%+v shows %q", status, secret)
			}
		}
	}
}

func TestAReaderNotSetUpIsSetUpByScanningTheCodeTheServerShows(t *testing.T) {
	s := &settingUp{}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	shown := r.waitForState(plugins.NotSetUp)
	if shown.Line2 != "Add it on the server, then scan the code the server shows" || shown.Address != "Or load its key at 192.0.2.1" || shown.Code != "" {
		t.Fatalf("shown %+v", shown)
	}
	code, _ := r.stand.AddHardware()
	r.scan(code)
	r.waitForState(plugins.Ready)
	if r.stand.KeysTaken() != 1 || r.stand.Checks() != 0 || !strings.HasPrefix(s.current(), "mhk_") {
		t.Fatalf("keys taken %d, checks %d, key saved %v", r.stand.KeysTaken(), r.stand.Checks(), s.current() != "")
	}
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	if r.stand.HardwareState() != "working" {
		t.Fatalf("the stand-in's hardware is %s", r.stand.HardwareState())
	}
	r.neverShown(s, code)
}

func TestACodeNotGoodOrUsedSaysSoAndTheReaderGoesOnWaiting(t *testing.T) {
	s := &settingUp{}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	r.scan("mhs_ABCDEFGHJKMN")
	notGood := r.waitFor("code not good", func(st plugins.Status) bool { return st.Reason == "setUpCodeNotGood" })
	if notGood.Line1 != "Code not good" || notGood.Line2 != "Ask for a new set-up code" {
		t.Fatalf("shown %+v", notGood)
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })

	code, _ := r.stand.AddHardware()
	taker, err := accesscheck.NewEnroler(r.web.URL, "someoneElse", r.web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := taker.TakeCode(context.Background(), code); err != nil {
		t.Fatal(err)
	}
	r.scan(code)
	r.waitFor("a used code not good", func(st plugins.Status) bool { return st.Reason == "setUpCodeNotGood" })
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	time.Sleep(400 * time.Millisecond)
	if r.stand.KeysTaken() != 1 || s.current() != "" || r.output.last().State != plugins.NotSetUp {
		t.Fatalf("keys taken %d, shown %+v", r.stand.KeysTaken(), r.output.last())
	}
	r.scan("mhs_ABCD")
	r.waitFor("not read", func(st plugins.Status) bool { return st.Reason == "setUpCodeNotRead" })
	r.neverShown(s, code)
}

func TestAReaderSetUpNeverHandsInACodeNorSendsItToTheAccessCheck(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	code, _ := r.stand.AddHardware()
	r.scan(code)
	already := r.waitFor("already set up", func(st plugins.Status) bool { return st.Reason == "alreadySetUp" })
	if already.Line1 != "Already set up" || r.latch.IsOn() {
		t.Fatalf("shown %+v", already)
	}
	r.waitForState(plugins.Ready)
	if r.stand.KeysTaken() != 0 || r.stand.Checks() != 0 || s.current() != "benchKey" {
		t.Fatalf("keys taken %d, checks %d", r.stand.KeysTaken(), r.stand.Checks())
	}
	r.neverShown(s, code)
}

func TestInADemonstrationASetUpCodeChangesNothing(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := demonstrating(t, "laserFree", s.rig)
	code, _ := r.stand.AddHardware()
	r.scan(code)
	already := r.waitFor("already set up", func(st plugins.Status) bool { return st.Reason == "alreadySetUp" })
	if already.Demonstration != "laserFree" {
		t.Fatalf("shown %+v", already)
	}
	r.waitFor("the laser again", func(st plugins.Status) bool { return st.State == plugins.Ready && st.Demonstration == "laserFree" })
	if r.stand.KeysTaken() != 0 || r.stand.Checks() != 0 || r.everOn.Load() != 0 {
		t.Fatalf("keys taken %d, checks %d, latch on %d times", r.stand.KeysTaken(), r.stand.Checks(), r.everOn.Load())
	}
}

func TestAReaderRevokedIsNotSetUpAndANewCodeSetsItUpAgain(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	r.stand.Revoke()
	cut := r.waitForState(plugins.NotSetUp)
	if cut.Line2 != "Key refused: set it up on the server and scan the new code" {
		t.Fatalf("shown %+v", cut)
	}
	r.scan("member-one")
	if r.latchOnWithin(300*time.Millisecond) || r.stand.Checks() != 0 {
		t.Fatal("a reader revoked checked a scan or switched the latch on")
	}
	first, _ := r.stand.AddHardware()
	second, _ := r.stand.AddHardware()
	r.scan(first)
	r.waitFor("an earlier code not good", func(st plugins.Status) bool { return st.Reason == "setUpCodeNotGood" })
	r.scan(second)
	r.waitForState(plugins.Ready)
	if s.current() == "benchKey" || r.stand.KeysTaken() != 1 {
		t.Fatalf("keys taken %d", r.stand.KeysTaken())
	}
	r.scan("member-two")
	r.waitForState(plugins.Allowed)
	old, err := accesscheck.New(r.web.URL, "benchKey", "", "endToEnd", r.web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := old.State(context.Background()); err == nil {
		t.Fatal("the key from before it was revoked still works")
	}
	r.neverShown(s, first, second)
}

func TestTheStateReadInEitherFormGivesTheSameScreensAndDemonstration(t *testing.T) {
	for _, before := range []bool{false, true} {
		r := start(t, standin.Options{Seconds: 1, Screen: standin.DeviceScreen(), BeforeHardware: before}, "benchKey", "")
		ready := r.waitForState(plugins.Ready)
		if ready.Screen.Layout != "device" || ready.Screen.Text("name") != "Bench laser" {
			t.Fatalf("before hardware %v: shown %+v", before, ready)
		}
		r.stand.SetOutOfService("The lens is cracked")
		if out := r.waitForState(plugins.OutOfService); out.Line2 != "The lens is cracked" {
			t.Fatalf("before hardware %v: shown %+v", before, out)
		}
		r.stand.SetOutOfService("")
		if err := r.stand.Demonstrate("printer", 0); err != nil {
			t.Fatal(err)
		}
		r.waitFor("the printer's demonstration", func(st plugins.Status) bool { return st.Demonstration == "printer" && st.State == plugins.Ready })
		if err := r.stand.Demonstrate("", 0); err != nil {
			t.Fatal(err)
		}
		r.waitFor("checking again", func(st plugins.Status) bool { return st.Demonstration == "" && st.Screen.Layout == "device" })
		r.stop()
	}
}

func TestTheHardwaresPlaceIsShownWhereItsScreenNamesNone(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, Place: "Wood Shop"}, "benchKey", "")
	if ready := r.waitForState(plugins.Ready); ready.Place != "Wood Shop" {
		t.Fatalf("shown %+v", ready)
	}
}

// counting answers not found for the health report and the release question, and counts each.
type counting struct {
	next             http.Handler
	health, releases atomic.Int32
}

func (c *counting) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	switch r.URL.Path {
	case paths.Health:
		c.health.Add(1)
		http.NotFound(w, r)
		return
	case paths.Release:
		c.releases.Add(1)
		http.NotFound(w, r)
		return
	}
	c.next.ServeHTTP(w, r)
}

func TestTheMovedCallsAreAskedAtTheirAddressesAndNotAgainForAnHourOnNotFound(t *testing.T) {
	stand := standin.New(standin.Options{Seconds: 1})
	count := &counting{next: stand.Handler()}
	web := httptest.NewTLSServer(count)
	defer web.Close()
	checker, err := accesscheck.New(web.URL, "benchKey", "", "endToEnd", web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if err := checker.Report(context.Background(), nil); err == nil {
		t.Fatal("a health report answered not found was taken as sent")
	}
	if _, err := checker.Wanted(context.Background()); err == nil {
		t.Fatal("a release question answered not found was taken as answered")
	}
	count.health.Store(0)
	count.releases.Store(0)
	output := &recording{}
	machine := core.NewMachine(core.Options{
		Latch: &watchedLatch{}, Show: func(st plugins.Status) { _ = output.Show(st) }, Log: slog.New(slog.DiscardHandler),
		Address: func() string { return "192.0.2.1" }, Heartbeat: 10 * time.Second, Misses: 2, RefusedFor: time.Second,
		RepeatGuard: time.Second, KeyCheck: 10 * time.Second, CallTimeout: 2 * time.Second, OpenFor: time.Second,
		Connect: func() (core.Checker, error) { return checker, nil },
	})
	now := time.Now()
	machine.Start(now)
	for range 30 {
		now = now.Add(time.Minute)
		machine.Tick(now)
	}
	if count.health.Load() != 1 {
		t.Fatalf("the health report was sent %d times within the hour", count.health.Load())
	}
	now = now.Add(31 * time.Minute)
	machine.Tick(now)
	if count.health.Load() != 2 || output.last().State != plugins.Ready {
		t.Fatalf("the health report was sent %d times after the hour, shown %+v", count.health.Load(), output.last())
	}
}

// watchedLatch is a latch that only records.
type watchedLatch struct{ on bool }

func (l *watchedLatch) Set(on bool) error { l.on = on; return nil }

func TestTheStandInsSetUpCodeIsOfTheServersFormGoodOnceForTenMinutesAndCountedByAddress(t *testing.T) {
	var mu sync.Mutex
	now := time.Now()
	clock := func() time.Time { mu.Lock(); defer mu.Unlock(); return now }
	stand := standin.New(standin.Options{Now: clock})
	web := httptest.NewTLSServer(stand.Handler())
	defer web.Close()
	hand := func(body string) int {
		response, err := web.Client().Post(web.URL+paths.HardwareKeys, "application/json", strings.NewReader(body))
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		return response.StatusCode
	}
	code, ends := stand.AddHardware()
	if len(code) != 16 || !strings.HasPrefix(code, "mhs_") || strings.ContainsAny(code[4:], "01ILOUabcdefghijklmnopqrstuvwxyz") || !ends.Equal(now.Add(10*time.Minute)) {
		t.Fatalf("the code %q ends %v", code, ends)
	}
	page, err := web.Client().Get(web.URL + "/bench/hardware")
	if err != nil {
		t.Fatal(err)
	}
	var text strings.Builder
	_, _ = io.Copy(&text, page.Body)
	page.Body.Close()
	if !strings.Contains(text.String(), code) || !strings.Contains(text.String(), "data:image/png;base64,") {
		t.Fatalf("the hardware page does not show the code and its QR code:\n%s", text.String())
	}
	if status := hand(`{"code":"` + code + `","extra":1}`); status != http.StatusBadRequest {
		t.Fatalf("a field the contract does not name: %d", status)
	}
	if status := hand(`{"code":"` + strings.ToLower(code) + `"}`); status != http.StatusNotFound {
		t.Fatalf("a code in another form: %d", status)
	}
	mu.Lock()
	now = now.Add(10 * time.Minute)
	mu.Unlock()
	if status := hand(`{"code":"` + code + `"}`); status != http.StatusNotFound {
		t.Fatalf("a code that has ended: %d", status)
	}
	code, _ = stand.AddHardware()
	if status := hand(`{"code":"` + code + `"}`); status != http.StatusCreated {
		t.Fatalf("a good code: %d", status)
	}
	if status := hand(`{"code":"` + code + `"}`); status != http.StatusNotFound {
		t.Fatalf("a code used: %d", status)
	}
	for range 10 {
		hand(`{"code":"mhs_ABCDEFGHJKMN"}`)
	}
	if status := hand(`{"code":"mhs_ABCDEFGHJKMN"}`); status != http.StatusTooManyRequests {
		t.Fatalf("the eleventh wrong code in a minute: %d", status)
	}
}

func TestAReaderOutsideTheBuildingsNetworkKeepsItsKeyAndComesBackByItself(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	response, err := r.web.Client().PostForm(r.web.URL+"/bench/refuse", url.Values{"code": {"addressNotAllowed"}})
	if err != nil {
		t.Fatal(err)
	}
	response.Body.Close()
	shown := r.waitForState(plugins.Fault)
	if shown.Reason != "addressNotAllowed" || shown.Line1 != "Out of order" || shown.Line2 != "Not on the building's network: check its network" {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member-one")
	if r.latchOnWithin(300*time.Millisecond) || r.stand.Checks() != 0 || s.current() != "benchKey" {
		t.Fatalf("checks %d, key kept %v", r.stand.Checks(), s.current() == "benchKey")
	}
	if err := r.stand.RefuseCallers(""); err != nil {
		t.Fatal(err)
	}
	r.waitForState(plugins.Ready)
	r.scan("member-two")
	r.waitForState(plugins.Allowed)
}

func TestTheWholeReaderWorksAgainstTheServerInEachOfItsNames(t *testing.T) {
	for _, c := range []struct {
		names        standin.Names
		have, lacked []string
	}{
		{standin.NamesPlaceAndHeartbeat, []string{`"expectedEverySeconds":null`, `"heartbeat":`, `"place":`, `"kind":"reader"`, `"setUpEndsAt":`, `"endsAt":null`}, []string{`"heartbeatIntervalSeconds"`, `"location"`, `"expiresAt"`, `"area":`}},
		{standin.NamesExpectedEvery, []string{`"expectedEverySeconds":40`, `"location":`, `"kind":"reader"`, `"setUpEndsAt":`, `"endsAt":null`}, []string{`"heartbeatIntervalSeconds"`, `"heartbeat":`, `"type":"reader"`, `"setUpExpiresAt"`, `"expiresAt"`, `"area":`}},
		{standin.NamesHeartbeatInterval, []string{`"heartbeatIntervalSeconds":40`, `"location":`, `"type":"reader"`, `"setUpExpiresAt":`, `"expiresAt":null`, `"area":null`, `"inService":true`, `"outOfServiceReason":null`}, []string{`"expectedEverySeconds"`, `"heartbeat":`, `"kind"`, `"setUpEndsAt"`, `"endsAt":null`}},
	} {
		r := start(t, standin.Options{Seconds: 1, Screen: standin.DeviceScreen(), Place: "Wood Shop", ExpectedEvery: 40, Names: c.names}, "benchKey", "")
		ready := r.waitForState(plugins.Ready)
		if ready.Screen.Text("name") != "Bench laser" || ready.Place != "Wood Shop" {
			t.Fatalf("names %d: shown %+v", c.names, ready)
		}
		body := rawState(t, r)
		for _, want := range c.have {
			if !strings.Contains(body, want) {
				t.Fatalf("names %d: the state read lacks %s: %s", c.names, want, body)
			}
		}
		for _, unwanted := range c.lacked {
			if strings.Contains(body, unwanted) {
				t.Fatalf("names %d: the state read has %s: %s", c.names, unwanted, body)
			}
		}
		checker, err := accesscheck.New(r.web.URL, "benchKey", "", "endToEnd", r.web.Client())
		if err != nil {
			t.Fatal(err)
		}
		guarded, err := checker.State(context.Background())
		if err != nil || guarded.Every != 40*time.Second || guarded.Place != "Wood Shop" {
			t.Fatalf("names %d: %+v, %v", c.names, guarded, err)
		}
		r.scan("member-one")
		if allowed := r.waitForState(plugins.Allowed); !r.latch.IsOn() || allowed.Line1 != "Stand-in M." {
			t.Fatalf("names %d: latch on %v, shown %+v", c.names, r.latch.IsOn(), allowed)
		}
		r.waitForState(plugins.Ready)
		if err := r.stand.Demonstrate("printer", 0); err != nil {
			t.Fatal(err)
		}
		r.waitFor("the printer's demonstration", func(st plugins.Status) bool { return st.Demonstration == "printer" && st.State == plugins.Ready })
		if err := r.stand.Demonstrate("", 0); err != nil {
			t.Fatal(err)
		}
		r.waitFor("checking again", func(st plugins.Status) bool { return st.Demonstration == "" && st.State == plugins.Ready })
		r.stand.Revoke()
		r.waitForState(plugins.NotSetUp)
		r.stop()
	}
}

// rawState is the stand-in's state read as it sends it, for the bench key.
func rawState(t *testing.T, r *rig) string {
	t.Helper()
	request, err := http.NewRequest(http.MethodGet, r.web.URL+paths.State, nil)
	if err != nil {
		t.Fatal(err)
	}
	request.Header.Set("MH-Integration-Key", "benchKey")
	response, err := r.web.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	defer response.Body.Close()
	body, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatal(err)
	}
	return string(body)
}
