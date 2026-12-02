package loop

import (
	"bytes"
	"context"
	"errors"
	"log/slog"
	"net/http"
	"strings"
	"sync"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
	"makerhome/referenceRTSPBarcodeReader/internal/server"
)

const (
	key     = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJKL"
	otherID = "hw0000000000000000000d"
)

// safeLog is a log the test reads while the loop writes it.
type safeLog struct {
	mu sync.Mutex
	b  bytes.Buffer
}

func (l *safeLog) Write(p []byte) (int, error) {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.b.Write(p)
}

func (l *safeLog) String() string {
	l.mu.Lock()
	defer l.mu.Unlock()
	return l.b.String()
}

// camera is a camera's loop against the stand-in API, its camera the stand-in at address.
type camera struct {
	api     *apitest.API
	address string
	hooks   chan struct{}
	log     *safeLog
	cancel  context.CancelFunc
	done    chan error
	health  *Health
}

// start runs a camera's loop until the test ends, the camera showing nothing, saying nothing, with no
// door.
func start(t *testing.T, address string, settings map[string]any) *camera {
	t.Helper()
	apitest.StandIn.Reset()
	api := apitest.New()
	t.Cleanup(api.Close)
	api.Add(key, "hw0000000000000000000c", "Front door camera", address)
	api.Set(key, settings)
	api.Answers[apitest.Badge] = apitest.Answer{Allowed: true}
	api.Answers[apitest.Pass] = apitest.Answer{Reason: "passNotValidNow"}
	caller, err := server.New(api.URL, key, "1.0.0", api.Client())
	if err != nil {
		t.Fatal(err)
	}
	caller.Hooking(&server.HookPort{Port: 8437})
	c := &camera{api: api, address: address, hooks: make(chan struct{}, 1), log: &safeLog{}, done: make(chan error, 1), health: NewHealth()}
	ctx, cancel := context.WithCancel(context.Background())
	c.cancel = cancel
	speech := func(ctx context.Context, words string) ([]int16, error) {
		if words == "Broken" {
			return nil, errors.New("the speech command failed")
		}
		return make([]int16, 8*len(words)), nil
	}
	go func() {
		c.done <- Run(ctx, Options{Caller: caller, Hooks: c.hooks, Speech: speech, Log: slog.New(slog.NewTextHandler(c.log, nil)), CallTimeout: 2 * time.Second, Retry: 50 * time.Millisecond, RetryMost: 100 * time.Millisecond, FrameWait: time.Second, Health: c.health})
	}()
	t.Cleanup(func() {
		cancel()
		<-c.done
		if strings.Contains(c.log.String(), apitest.Badge) || strings.Contains(c.log.String(), apitest.Pass) || strings.Contains(c.log.String(), "camera-password-1") {
			t.Errorf("the log holds a code or the password:\n%s", c.log.String())
		}
	})
	return c
}

// eventually waits up to three seconds for a condition.
func eventually(t *testing.T, what string, done func() bool) {
	t.Helper()
	deadline := time.Now().Add(3 * time.Second)
	for !done() {
		if time.Now().After(deadline) {
			t.Fatalf("waited for %s", what)
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func (c *camera) unlocks() []apitest.Request {
	return c.api.Sent("/api/v1/hardware/" + otherID + "/unlock")
}

func (c *camera) checks() []apitest.Request {
	return c.api.Sent("/api/v1/access/check")
}

func (c *camera) faults() string {
	health, _ := c.api.HealthOf(key)
	var codes []string
	for _, fault := range health.Faults {
		codes = append(codes, fault["code"])
	}
	return strings.Join(codes, ",")
}

func TestAnAllowedBadgeOpensTheDoorForItsSecondsOnceAndSpeaksTheWords(t *testing.T) {
	c := start(t, "cam-allowed", map[string]any{"door": otherID, "openSeconds": 7, "allowedSays": "speech", "allowedSpeech": "Welcome"})
	eventually(t, "the stream", func() bool { _, ok := apitest.StandIn.Opened(c.address); return ok })
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the door to open", func() bool { return len(c.unlocks()) == 1 })
	eventually(t, "the words", func() bool { return len(apitest.StandIn.Said()) == 1 })
	time.Sleep(500 * time.Millisecond)
	checks := c.checks()
	if len(checks) != 1 || checks[0].Body != `{"credential":"`+apitest.Badge+`","action":"start"}` || checks[0].Key != key || checks[0].Authorization != "" {
		t.Fatalf("checks %+v: want the badge sent once, byte for byte, with the key", checks)
	}
	if unlocks := c.unlocks(); len(unlocks) != 1 || unlocks[0].Body != `{"seconds":7}` {
		t.Fatalf("unlocks %+v", unlocks)
	}
	said := apitest.StandIn.Said()[0]
	if said.Address != c.address || said.QuickReply != -1 || said.Samples != 8*len("Welcome") || said.Rate != 8000 {
		t.Fatalf("said %+v", said)
	}
	opened, _ := apitest.StandIn.Opened(c.address)
	if opened.User != "admin" || opened.Password != "camera-password-1" {
		t.Fatalf("the camera was opened with %+v", opened)
	}
}

func TestARefusedPassOpensNothingAndPlaysTheQuickReply(t *testing.T) {
	c := start(t, "cam-refused", map[string]any{"door": otherID, "refusedSays": "quickReply", "refusedQuickReply": 4})
	apitest.StandIn.Show(c.address, "pass.png")
	eventually(t, "the quick reply", func() bool { return len(apitest.StandIn.Said()) == 1 })
	if len(c.unlocks()) != 0 || len(c.checks()) != 1 {
		t.Fatalf("%d unlocks and %d checks for a refusal", len(c.unlocks()), len(c.checks()))
	}
	if said := apitest.StandIn.Said()[0]; said.QuickReply != 4 {
		t.Fatalf("said %+v", said)
	}
	if !strings.Contains(c.log.String(), "reason=passNotValidNow") {
		t.Fatalf("the log does not give the reason:\n%s", c.log.String())
	}
}

func TestAnAllowedCodeWithNoDoorOpensNothing(t *testing.T) {
	c := start(t, "cam-nodoor", map[string]any{})
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the check", func() bool { return len(c.checks()) == 1 })
	time.Sleep(200 * time.Millisecond)
	if sent := c.api.Sent("/api/v1/hardware//unlock"); len(sent) != 0 || len(c.unlocks()) != 0 {
		t.Fatal("a camera with no door unlocked something")
	}
}

func TestACameraOutOfServiceIsWatchedAndChecksNothing(t *testing.T) {
	c := start(t, "cam-out", map[string]any{"door": otherID})
	c.api.Lock()
	c.api.Cameras[key].InService = false
	c.api.Unlock()
	c.hooks <- struct{}{}
	eventually(t, "the out of service read", func() bool { return strings.Contains(c.log.String(), "inService=false") })
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the code to be ignored", func() bool { return strings.Contains(c.log.String(), "why=outOfService") })
	if len(c.checks()) != 0 || len(c.unlocks()) != 0 {
		t.Fatal("a camera out of service checked or opened")
	}
}

func TestAServerOutOfReachOpensNothingAndTheRefusalIsSpoken(t *testing.T) {
	c := start(t, "cam-reach", map[string]any{"door": otherID, "allowedSays": "speech", "allowedSpeech": "Welcome", "refusedSays": "speech", "refusedSpeech": "Sorry"})
	eventually(t, "the stream", func() bool { _, ok := apitest.StandIn.Opened(c.address); return ok })
	c.api.Lock()
	c.api.Refuse["/api/v1/access/check"] = apitest.Refusal{Status: http.StatusServiceUnavailable, Code: "unavailable"}
	c.api.Unlock()
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the refusal spoken", func() bool { return len(apitest.StandIn.Said()) == 1 })
	if len(c.unlocks()) != 0 || len(c.checks()) != 1 || apitest.StandIn.Said()[0].Samples != 8*len("Sorry") {
		t.Fatalf("a check not answered opened the door, or spoke %+v", apitest.StandIn.Said())
	}
}

func TestTheSameBadgeIsNotSentAgainWithinItsLifeThoughAnotherCodeCameBetween(t *testing.T) {
	c := start(t, "cam-badge", map[string]any{})
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the badge's check", func() bool { return len(c.checks()) == 1 })
	apitest.StandIn.Show(c.address, "pass.png")
	eventually(t, "the pass's check", func() bool { return len(c.checks()) == 2 })
	apitest.StandIn.Show(c.address, "badge.png")
	time.Sleep(500 * time.Millisecond)
	if got := len(c.checks()); got != 2 {
		t.Fatalf("%d checks: the badge was sent again within its 20 seconds", got)
	}
}

func TestARefusedUnlockIsReportedAsTheDoorsFaultWithTheCode(t *testing.T) {
	c := start(t, "cam-door", map[string]any{"door": otherID})
	c.api.Lock()
	c.api.Refuse["/api/v1/hardware/"+otherID+"/unlock"] = apitest.Refusal{Status: http.StatusForbidden, Code: "permissionMissing"}
	c.api.Unlock()
	apitest.StandIn.Show(c.address, "badge.png")
	eventually(t, "the door's fault", func() bool { return c.faults() == "doorNotOpened" })
	health, _ := c.api.HealthOf(key)
	if !strings.Contains(health.Faults[0]["text"], "permissionMissing") || health.Faults[0]["part"] != "door" || health.HookPort == nil || *health.HookPort != 8437 {
		t.Fatalf("the report %+v", health)
	}
}

func TestAStreamThatCannotBeOpenedIsAFaultThatClearsWhenItIsRead(t *testing.T) {
	apitest.StandIn.Reset()
	apitest.StandIn.Fail("cam-fail", true)
	c := start(t, "cam-fail", map[string]any{})
	apitest.StandIn.Fail("cam-fail", true)
	eventually(t, "the stream's fault", func() bool { return c.faults() == "streamLost" })
	// A stream that is down is a fault the loop is handling: each try to open it is progress.
	c.health.mu.Lock()
	c.health.last = time.Now().Add(-time.Hour)
	c.health.mu.Unlock()
	eventually(t, "progress while the stream is down", func() bool { return !c.health.Stuck(time.Now()) })
	apitest.StandIn.Fail("cam-fail", false)
	eventually(t, "the fault to clear", func() bool { return c.faults() == "" && len(c.api.Sent("/api/v1/hardware/current/health")) > 1 })
}

func TestAChangedCameraSettingReopensTheStreamAndAChangedWordAppliesAtOnce(t *testing.T) {
	c := start(t, "cam-change", map[string]any{"refusedSays": "speech", "refusedSpeech": "Sorry"})
	eventually(t, "the stream", func() bool { _, ok := apitest.StandIn.Opened("cam-change"); return ok })
	c.api.Set(key, map[string]any{"address": "cam-moved", "refusedSpeech": "Not today"})
	c.hooks <- struct{}{}
	eventually(t, "the stream at the new address", func() bool { _, ok := apitest.StandIn.Opened("cam-moved"); return ok })
	apitest.StandIn.Show("cam-moved", "pass.png")
	eventually(t, "the new words", func() bool {
		said := apitest.StandIn.Said()
		return len(said) == 1 && said[0].Samples == 8*len("Not today") && said[0].Address == "cam-moved"
	})
}

func TestTheWordsThatCannotBeMadeAreTheSpeechFault(t *testing.T) {
	c := start(t, "cam-speech", map[string]any{"refusedSays": "speech", "refusedSpeech": "Broken"})
	apitest.StandIn.Show(c.address, "pass.png")
	eventually(t, "the speech fault", func() bool { return c.faults() == "speechFailed" })
}

func TestAnUnknownCameraTypeOrNoAddressIsTheStreamsFault(t *testing.T) {
	c := start(t, "cam-type", map[string]any{"cameraType": "noSuchCamera"})
	eventually(t, "the type's fault", func() bool { return c.faults() == "cameraTypeUnknown" })
	c.hooks <- struct{}{}
	eventually(t, "a second read", func() bool { return len(c.api.Sent("/api/v1/integrationKeys/current")) >= 2 })
	time.Sleep(200 * time.Millisecond)
	if got := strings.Count(c.log.String(), "the camera type is not one this program knows"); got != 1 {
		t.Fatalf("the unknown type was logged %d times, want once while its fault stands", got)
	}
	c.api.Set(key, map[string]any{"cameraType": apitest.StandInType, "address": nil})
	c.hooks <- struct{}{}
	eventually(t, "the address's fault", func() bool { return c.faults() == "noAddress" })
}

func TestAKeyTheServerRefusesEndsTheLoop(t *testing.T) {
	c := start(t, "cam-revoked", map[string]any{})
	eventually(t, "the first read", func() bool { return len(c.api.Sent("/api/v1/integrationKeys/current")) >= 1 })
	c.api.Lock()
	c.api.Cameras[key].State = "revoked"
	c.api.Unlock()
	c.hooks <- struct{}{}
	select {
	case err := <-c.done:
		c.done <- err
		if !errors.Is(err, ErrKeyRefused) {
			t.Fatalf("the loop ended with %v", err)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("the loop went on with a revoked key")
	}
}

func TestOpenSecondsAreHeldToTheirBounds(t *testing.T) {
	for given, want := range map[int]int{server.NoNumber: 10, 1: 5, 5: 5, 30: 30, 600: 60} {
		if got := openSeconds(given); got != want {
			t.Errorf("%d: %d, want %d", given, got, want)
		}
	}
}

func TestALoopThatMakesNoProgressInTwiceItsPaceIsStuck(t *testing.T) {
	h := NewHealth()
	h.pace(30 * time.Second)
	if h.Stuck(time.Now().Add(59 * time.Second)) {
		t.Fatal("stuck within twice its pace")
	}
	if !h.Stuck(time.Now().Add(61 * time.Second)) {
		t.Fatal("not stuck after twice its pace")
	}
	h.tick()
	if h.Stuck(time.Now().Add(59 * time.Second)) {
		t.Fatal("progress did not count")
	}
}

func TestARestartedLoopReportsItOnceAndThenClearsIt(t *testing.T) {
	apitest.StandIn.Reset()
	api := apitest.New()
	t.Cleanup(api.Close)
	api.Add(key, "hw0000000000000000000c", "Front door camera", "cam-restarted")
	caller, err := server.New(api.URL, key, "1.0.0", api.Client())
	if err != nil {
		t.Fatal(err)
	}
	caller.Hooking(&server.HookPort{})
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan error, 1)
	go func() { done <- Run(ctx, Options{Caller: caller, Restarted: true, Retry: 50 * time.Millisecond}) }()
	defer func() { cancel(); <-done }()
	eventually(t, "the restart reported and then cleared", func() bool {
		sent := api.Sent("/api/v1/hardware/current/health")
		carried, cleared := false, false
		for _, report := range sent {
			if strings.Contains(report.Body, `"code":"loopRestarted","part":"loop"`) {
				carried = true
			} else if carried {
				cleared = true
			}
		}
		return carried && cleared
	})
}

func TestAChangeOfTheDecodingSettingsReopensTheStreamWithThem(t *testing.T) {
	c := start(t, "cam-decode", map[string]any{})
	eventually(t, "the stream", func() bool {
		opened, ok := apitest.StandIn.Opened(c.address)
		return ok && opened.FramesPerSecond == 4 && !opened.KeyFramesOnly
	})
	c.api.Set(key, map[string]any{"framesPerSecond": 2})
	c.hooks <- struct{}{}
	eventually(t, "the stream at two a second", func() bool { opened, _ := apitest.StandIn.Opened(c.address); return opened.FramesPerSecond == 2 })
	c.api.Set(key, map[string]any{"decodeFrames": "keyFramesOnly"})
	c.hooks <- struct{}{}
	eventually(t, "the stream with key frames alone", func() bool {
		opened, _ := apitest.StandIn.Opened(c.address)
		return opened.KeyFramesOnly && opened.FramesPerSecond == 2
	})
}
