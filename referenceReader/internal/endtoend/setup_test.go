package endtoend

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"fmt"
	"io"
	"log/slog"
	"math/big"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"regexp"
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

// benchKeyForm is a key of the server's form that the stand-in never made. None is a real one.
const benchKeyForm = "mhk_BenchKey0000_0000000000aaaaaaaaaaBBBBBBBBBB00"

// settingUp is a reader that takes a key the server shows, starting with the key given or none, and
// saves a key it takes where it reads it again. Its server is fixed as the stand-in's own, unless
// noServer is set, where it belongs to none until a key names one, and then keeps that one as learned.
// Its log is kept.
type settingUp struct {
	mu       sync.Mutex
	key      string
	saved    []string
	noServer bool
	learned  string
	log      lockedBuffer
}

func (s *settingUp) current() string {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.key
}

// server is the server the reader belongs to.
func (s *settingUp) server(r *rig) string {
	s.mu.Lock()
	defer s.mu.Unlock()
	if !s.noServer {
		return r.web.URL
	}
	return s.learned
}

func (s *settingUp) rig(r *rig, o *core.Options) {
	o.Log = slog.New(slog.NewTextHandler(&s.log, nil))
	o.Server = func() string { return s.server(r) }
	o.Connect = func() (core.Checker, error) {
		server, key := s.server(r), s.current()
		switch {
		case server == "":
			return nil, core.ErrNoServer
		case key == "":
			return nil, core.ErrNoKey
		}
		return accesscheck.New(server, key, "", "endToEnd", r.web.Client())
	}
	o.KeyRefused = func() { s.mu.Lock(); s.key = ""; s.mu.Unlock() }
	o.SaveKey = func(key, server string, _ bool) error {
		s.mu.Lock()
		defer s.mu.Unlock()
		if server != "" {
			s.learned = server
		}
		s.key, s.saved = key, append(s.saved, key)
		return nil
	}
	o.TakeKey = accesscheck.Keys{Version: "endToEnd", HTTP: r.web.Client()}
}

// neverShown fails if any status shown, the log or any access check holds a key scanned or taken. It
// never names the key or prints the log.
func (r *rig) neverShown(s *settingUp, keys ...string) {
	r.t.Helper()
	s.mu.Lock()
	keys = append(keys, s.saved...)
	s.mu.Unlock()
	for _, key := range keys {
		if strings.Contains(s.log.String(), key) {
			r.t.Fatal("the log holds a key")
		}
		for _, status := range r.output.everything() {
			if strings.Contains(fmt.Sprintf("%+v", status), key) {
				r.t.Fatal("a key was shown")
			}
		}
		for _, body := range r.checked.all() {
			if strings.Contains(body, key) {
				r.t.Fatal("a key was sent to the access check")
			}
		}
	}
}

// keyNaming is a key as scanned with a server's address after it.
func keyNaming(key, server string) string { return key + " " + server }

func TestAReaderNotSetUpIsSetUpByScanningTheKeyTheServerShowsAndThenChecksAScan(t *testing.T) {
	s := &settingUp{}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	shown := r.waitForState(plugins.NotSetUp)
	if shown.Line2 != "Scan the key the Hardware page shows" || shown.Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", shown)
	}
	key := r.stand.SetUp()
	r.scan(key)
	r.waitForState(plugins.Ready)
	if r.stand.Checks() != 0 || s.current() != key {
		t.Fatalf("checks %d, the key saved %v", r.stand.Checks(), s.current() == key)
	}
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	if !r.latch.IsOn() || r.stand.HardwareState() != "working" {
		t.Fatalf("latch on %v, the stand-in's hardware is %s", r.latch.IsOn(), r.stand.HardwareState())
	}
	r.neverShown(s, key)
}

func TestAKeyNotGoodOrNotAKeySaysSoAndTheReaderGoesOnWaiting(t *testing.T) {
	s := &settingUp{}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	replaced := r.stand.SetUp()
	key := r.stand.SetUp()
	r.scan(replaced)
	notGood := r.waitFor("key not good", func(st plugins.Status) bool { return st.Reason == "setUpKeyNotGood" })
	if notGood.Line1 != "Key not good" || notGood.Line2 != "Ask for the key to be shown again on the Hardware page" {
		t.Fatalf("shown %+v", notGood)
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	time.Sleep(400 * time.Millisecond)
	if s.current() != "" || r.output.last().State != plugins.NotSetUp {
		t.Fatalf("a key was saved, shown %+v", r.output.last())
	}
	r.scan("mhk_ABCD")
	r.waitFor("not read", func(st plugins.Status) bool { return st.Reason == "setUpKeyNotRead" })
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	r.scan(key)
	r.waitForState(plugins.Ready)
	if r.stand.Checks() != 0 || s.current() != key {
		t.Fatalf("checks %d, the key saved %v", r.stand.Checks(), s.current() == key)
	}
	r.neverShown(s, replaced, key)
}

func TestAKeyRefusedAsOutsideTheBuildingsNetworkOrOverALimitIsDrawnSo(t *testing.T) {
	for code, reason := range map[string]string{"addressNotAllowed": "setUpAddressNotAllowed", "overLimit": "setUpOverLimit"} {
		s := &settingUp{}
		r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
		r.waitForState(plugins.NotSetUp)
		key := r.stand.SetUp()
		if err := r.stand.RefuseCallers(code); err != nil {
			t.Fatal(err)
		}
		r.scan(key)
		r.waitFor(code, func(st plugins.Status) bool { return st.Reason == reason })
		if s.current() != "" {
			t.Fatalf("%s: a key was saved", code)
		}
		r.neverShown(s, key)
		r.stop()
	}
}

func TestAReaderWhoseKeyWorksNeverTakesAKeyNorSendsItToTheAccessCheck(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	r.scan(benchKeyForm)
	already := r.waitFor("set-up closed", func(st plugins.Status) bool { return st.Reason == "setUpClosed" })
	if already.Line1 != "Set-up is closed" || already.State != plugins.Refused || r.latch.IsOn() {
		t.Fatalf("shown %+v", already)
	}
	r.waitForState(plugins.Ready)
	if r.stand.Checks() != 0 || s.current() != "benchKey" || len(s.saved) != 0 {
		t.Fatalf("checks %d, the key kept %v", r.stand.Checks(), s.current() == "benchKey")
	}
	r.neverShown(s, benchKeyForm)
}

func TestInTheFirstHourAReaderWhoseKeyWorksTakesANewKeyAndReadsItsStateWithIt(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig, startedAfter(20*time.Minute))
	open := r.waitFor("the first hour", func(st plugins.Status) bool { return st.Reason == "setUpOpen" })
	if open.State != plugins.Ready || open.Line1 != "Ready, or set up by a key" || open.Line2 != "Scan a key within 40 minutes" {
		t.Fatalf("shown %+v", open)
	}
	key := r.stand.SetUp()
	r.scan(keyNaming(key, r.web.URL))
	r.waitFor("the new key", func(st plugins.Status) bool { return s.current() == key && st.State == plugins.Ready })
	if r.stand.Checks() != 0 || r.everOn.Load() != 0 || r.stand.HardwareState() != "working" {
		t.Fatalf("checks %d, latch on %d times, the stand-in's hardware is %s", r.stand.Checks(), r.everOn.Load(), r.stand.HardwareState())
	}
	r.neverShown(s, key)
}

func TestInADemonstrationAKeyChangesNothing(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := demonstrating(t, "laserFree", s.rig)
	r.scan(benchKeyForm)
	already := r.waitFor("set-up closed", func(st plugins.Status) bool { return st.Reason == "setUpClosed" })
	if already.Demonstration != "laserFree" {
		t.Fatalf("shown %+v", already)
	}
	r.waitFor("the laser again", func(st plugins.Status) bool { return st.State == plugins.Ready && st.Demonstration == "laserFree" })
	if r.stand.Checks() != 0 || r.everOn.Load() != 0 || s.current() != "benchKey" {
		t.Fatalf("checks %d, latch on %d times", r.stand.Checks(), r.everOn.Load())
	}
	r.neverShown(s, benchKeyForm)
}

func TestAReaderWhoseKeyIsReplacedOrRevokedIsNotSetUpAndTakesTheNewKey(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	first := r.stand.SetUp()
	cut := r.waitForState(plugins.NotSetUp)
	if cut.Line2 != "Key refused: scan the new key the Hardware page shows" {
		t.Fatalf("shown %+v", cut)
	}
	r.scan("member-one")
	if r.latchOnWithin(300*time.Millisecond) || r.stand.Checks() != 0 {
		t.Fatal("a reader whose key was replaced checked a scan or switched the latch on")
	}
	r.scan(first)
	r.waitForState(plugins.Ready)
	r.stand.Revoke()
	r.waitForState(plugins.NotSetUp)
	second := r.stand.SetUp()
	r.scan(first)
	r.waitFor("a revoked key not good", func(st plugins.Status) bool { return st.Reason == "setUpKeyNotGood" })
	r.scan(second)
	r.waitForState(plugins.Ready)
	if s.current() != second {
		t.Fatal("the new key was not saved")
	}
	r.scan("member-two")
	r.waitForState(plugins.Allowed)
	old, err := accesscheck.New(r.web.URL, "benchKey", "", "endToEnd", r.web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := old.State(context.Background()); err == nil {
		t.Fatal("the key from before it was replaced still works")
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
		{standin.NamesPlaceAndHeartbeat, []string{`"expectedEverySeconds":null`, `"heartbeat":`, `"place":`, `"kind":"reader"`, `"endsAt":null`}, []string{`"heartbeatIntervalSeconds"`, `"location"`, `"expiresAt"`, `"area":`, `"setUpEndsAt"`}},
		{standin.NamesExpectedEvery, []string{`"expectedEverySeconds":40`, `"location":`, `"kind":"reader"`, `"endsAt":null`}, []string{`"heartbeatIntervalSeconds"`, `"heartbeat":`, `"type":"reader"`, `"setUpExpiresAt"`, `"expiresAt"`, `"area":`, `"setUpEndsAt"`}},
		{standin.NamesHeartbeatInterval, []string{`"heartbeatIntervalSeconds":40`, `"location":`, `"type":"reader"`, `"expiresAt":null`, `"area":null`, `"inService":true`, `"outOfServiceReason":null`}, []string{`"expectedEverySeconds"`, `"heartbeat":`, `"kind"`, `"setUpEndsAt"`, `"setUpExpiresAt"`, `"endsAt":null`}},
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

func TestAReaderWithNoServerIsSetUpByAKeyThatNamesItAndKeepsItAfterARestart(t *testing.T) {
	s := &settingUp{noServer: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	shown := r.waitForState(plugins.NotSetUp)
	if shown.Line1 != "Not set up" || shown.Line2 != "Scan the key the Hardware page shows" {
		t.Fatalf("shown %+v", shown)
	}
	time.Sleep(400 * time.Millisecond)
	r.scan("member-one")
	if r.latchOnWithin(300*time.Millisecond) || r.calls.Load() != 0 {
		t.Fatalf("a reader with no server called the stand-in %d times", r.calls.Load())
	}
	key := r.stand.SetUp()
	r.scan(key)
	bare := r.waitFor("a key with no server", func(st plugins.Status) bool { return st.Reason == "setUpNoServer" })
	if bare.Line1 != "Key has no server" || bare.Line2 != "Scan the key from the Hardware page" || r.calls.Load() != 0 {
		t.Fatalf("shown %+v, calls %d", bare, r.calls.Load())
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	r.scan(keyNaming(key, r.web.URL))
	r.waitForState(plugins.Ready)
	if s.server(r) != r.web.URL || s.current() != key || r.stand.Checks() != 0 {
		t.Fatalf("server %q, the key saved %v, checks %d", s.server(r), s.current() == key, r.stand.Checks())
	}
	r.restart()
	r.waitForState(plugins.Ready)
	r.scan("member-two")
	r.waitForState(plugins.Allowed)
	if len(s.saved) != 1 || s.server(r) != r.web.URL {
		t.Fatalf("after a restart: keys saved %d, server %q", len(s.saved), s.server(r))
	}
	r.neverShown(s, key)
}

func TestAReaderWhoseServerIsFixedIgnoresTheOtherAddressAKeyCarries(t *testing.T) {
	s := &settingUp{}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	key := r.stand.SetUp()
	before := r.calls.Load()
	r.scan(keyNaming(key, "https://192.0.2.1:8443"))
	wrong := r.waitFor("another server's key", func(st plugins.Status) bool { return st.Reason == "setUpAnotherServer" })
	if wrong.Line1 != "Wrong server" || wrong.Line2 != "To move it, turn it off and on, then scan the key within an hour" || r.calls.Load() != before || s.current() != "" {
		t.Fatalf("shown %+v, calls %d", wrong, r.calls.Load()-before)
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	r.scan(keyNaming(key, strings.Replace(r.web.URL, "https://", "HTTPS://", 1)+"/"))
	r.waitForState(plugins.Ready)
	if s.current() != key {
		t.Fatal("the key naming its own server was not saved")
	}
	r.neverShown(s, key)
}

func TestALearnedServerRefusesAnotherServersKeyAndTakesItsOwnAfterAReplace(t *testing.T) {
	s := &settingUp{noServer: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	first := r.stand.SetUp()
	r.scan(keyNaming(first, r.web.URL))
	r.waitForState(plugins.Ready)
	second := r.stand.SetUp()
	r.waitForState(plugins.NotSetUp)
	r.scan(keyNaming(second, "https://members.example.org"))
	r.waitFor("another server's key", func(st plugins.Status) bool { return st.Reason == "setUpAnotherServer" })
	if s.server(r) != r.web.URL {
		t.Fatalf("the server is now %q", s.server(r))
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	r.scan(second)
	r.waitForState(plugins.Ready)
	if s.current() != second || len(s.saved) != 2 {
		t.Fatalf("keys saved %d", len(s.saved))
	}
	r.neverShown(s, first, second)
}

func TestAReaderWhoseKeyCannotReachItsServerSaysToResetItAndKeepsTheKey(t *testing.T) {
	s := &settingUp{key: "benchKey"}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.Ready)
	r.web.CloseClientConnections()
	r.web.Listener.Close()
	r.waitForState(plugins.Unreachable)
	r.scan(benchKeyForm)
	stuck := r.waitFor("the stuck words", func(st plugins.Status) bool { return st.Reason == "setUpCannotReachServer" })
	if stuck.Line1 != "Cannot reach its server" || stuck.Line2 != "Turn the reader off and on, then scan the key within an hour" || stuck.State != plugins.Refused {
		t.Fatalf("shown %+v", stuck)
	}
	r.waitFor("out of reach again", func(st plugins.Status) bool { return st.Reason == "unreachable" })
	if s.current() != "benchKey" || len(s.saved) != 0 {
		t.Fatal("the key was dropped or replaced")
	}
	r.neverShown(s, benchKeyForm)
}

// untrusted is an HTTPS server with a certificate of its own, which no client of the stand-in's
// trusts, counting every request that reaches it.
func untrusted(t *testing.T) (*httptest.Server, *atomic.Int32) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	template := &x509.Certificate{
		SerialNumber: big.NewInt(7), Subject: pkix.Name{CommonName: "untrusted"}, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour),
		IPAddresses: []net.IP{net.ParseIP("127.0.0.1")}, KeyUsage: x509.KeyUsageDigitalSignature, ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
	}
	der, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	reached := &atomic.Int32{}
	server := httptest.NewUnstartedServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		reached.Add(1)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"name":"untrusted","permissionsHeld":["access.check.start"]}`))
	}))
	server.TLS = &tls.Config{Certificates: []tls.Certificate{{Certificate: [][]byte{der}, PrivateKey: key}}}
	server.StartTLS()
	t.Cleanup(server.Close)
	return server, reached
}

func TestAServerTheReaderDoesNotTrustIsNeverSentTheKey(t *testing.T) {
	s := &settingUp{noServer: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	other, reached := untrusted(t)
	r.scan(keyNaming(benchKeyForm, other.URL))
	refused := r.waitFor("not trusted", func(st plugins.Status) bool { return st.Reason == "setUpNotTrusted" })
	if refused.Line1 != "Server not trusted" || refused.State != plugins.Refused {
		t.Fatalf("shown %+v", refused)
	}
	if reached.Load() != 0 || s.server(r) != "" || s.current() != "" {
		t.Fatalf("the untrusted server was reached %d times, server %q", reached.Load(), s.server(r))
	}
	r.neverShown(s, benchKeyForm)
}

func TestTheStandInsKeyIsOfTheServersFormAndReplacesEveryEarlierKey(t *testing.T) {
	stand := standin.New(standin.Options{})
	web := httptest.NewTLSServer(stand.Handler())
	defer web.Close()
	read := func(key string) int {
		request, err := http.NewRequest(http.MethodGet, web.URL+paths.State, nil)
		if err != nil {
			t.Fatal(err)
		}
		request.Header.Set("MH-Integration-Key", key)
		response, err := web.Client().Do(request)
		if err != nil {
			t.Fatal(err)
		}
		response.Body.Close()
		return response.StatusCode
	}
	if read("benchKey") != http.StatusOK {
		t.Fatal("a key the stand-in has not refused was refused")
	}
	first := stand.SetUp()
	if !regexp.MustCompile(`^mhk_[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$`).MatchString(first) {
		t.Fatalf("the stand-in's key is %d characters, not of the server's form", len(first))
	}
	second := stand.SetUp()
	if read(first) != http.StatusUnauthorized || read("benchKey") != http.StatusUnauthorized || read(second) != http.StatusOK {
		t.Fatal("a key from before the hardware was set up again still works, or the new one does not")
	}
	stand.Revoke()
	if read(second) != http.StatusUnauthorized || stand.HardwareState() != "revoked" {
		t.Fatal("a revoked hardware's key still works")
	}
}

func TestTheStandInsSetUpPageShowsTheKeyWithTheAddressItIsGivenAndNeverGuessesOne(t *testing.T) {
	for _, address := range []string{"https://localhost:8443", ""} {
		stand := standin.New(standin.Options{Address: address})
		key := stand.SetUp()
		page := httptest.NewRecorder()
		stand.PagesHandler().ServeHTTP(page, httptest.NewRequest(http.MethodGet, "/bench/hardware", nil))
		text := page.Body.String()
		scanned := stand.Scanned(key)
		switch {
		case address != "" && scanned != key+" "+address:
			t.Fatal("the key to scan does not carry the address")
		case address == "" && scanned != key:
			t.Fatal("with no address the key to scan is not the key alone")
		case !strings.Contains(text, "<code>"+scanned+"</code>") || !strings.Contains(text, "data:image/png;base64,"):
			t.Fatal("the page does not show the key to scan and its QR code")
		case address == "" && strings.Contains(text, "https://"):
			t.Fatalf("with no address the page names one")
		}
	}
}
