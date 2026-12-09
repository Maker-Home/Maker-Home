package main

import (
	"bytes"
	"context"
	"log/slog"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
	"makerhome/referenceRTSPBarcodeReader/internal/settings"
)

// The keys of two cameras, as the Hardware page shows them, and their hardware.
const (
	frontKey = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	backKey  = "mhk_ZyXwVuTs9876_ZYXWVUTSRQzyxwvutsrq9876543210ab"
	newKey   = "mhk_NeWkEyNeWkEy_NEWKEYnewkey0123456789NEWKEYnewk"
	frontID  = "hw0000000000000000000a"
	backID   = "hw0000000000000000000b"
)

// standIn is the stand-in API with the two cameras.
func standIn(t *testing.T) *apitest.API {
	t.Helper()
	api := apitest.New()
	t.Cleanup(api.Close)
	api.Add(frontKey, frontID, "Front door camera", "front-cam")
	api.Add(backKey, backID, "Back door camera", "back-cam")
	return api
}

// noKeyShown fails where a key is in what was printed, or in any file of the folder but a key's file.
func noKeyShown(t *testing.T, out string, state string) {
	t.Helper()
	for _, key := range []string{frontKey, backKey, newKey} {
		if strings.Contains(out, key) || strings.Contains(out, key[4:16]) {
			t.Error("a key was printed")
		}
	}
	_ = filepath.Walk(state, func(path string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() || filepath.Base(filepath.Dir(path)) == keysFolder {
			return nil
		}
		text, _ := os.ReadFile(path)
		if bytes.Contains(text, []byte("mhk_")) {
			t.Errorf("a key was kept in %s", filepath.Base(path))
		}
		return nil
	})
}

func setUpWith(t *testing.T, line string, s settings.Settings, state string, client *http.Client) (bool, string) {
	t.Helper()
	var out bytes.Buffer
	ok := setUp(line, s, state, client, &out)
	return ok, out.String()
}

// keyFile is the key saved for a hardware, empty for none.
func keyFile(state, id string) string {
	text, _ := os.ReadFile(filepath.Join(state, keysFolder, id))
	return strings.TrimSpace(string(text))
}

func TestSetUpChecksEachKeyAndSavesItUnderItsHardwareWithTheServerItNamed(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	ok, out := setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, api.Client())
	if !ok || !strings.Contains(out, "Set up as Front door camera.") {
		t.Fatalf("set up %v: %s", ok, out)
	}
	ok, out = setUpWith(t, backKey, settings.Settings{}, state, api.Client())
	if !ok || !strings.Contains(out, "Back door camera") {
		t.Fatalf("the second camera, with the server learned: %v %s", ok, out)
	}
	learned, _ := os.ReadFile(filepath.Join(state, serverFile))
	if keyFile(state, frontID) != frontKey || keyFile(state, backID) != backKey || strings.TrimSpace(string(learned)) != api.URL {
		t.Fatal("the keys and the server were not saved")
	}
	info, _ := os.Stat(filepath.Join(state, keysFolder, frontID))
	if info.Mode().Perm() != 0o400 {
		t.Fatalf("the key is mode %v", info.Mode().Perm())
	}
	noKeyShown(t, out, state)
}

func TestSetUpSaysWhyItDidNot(t *testing.T) {
	api := standIn(t)
	cases := map[string]struct {
		line  string
		fixed string
		said  string
	}{
		"not a key":                {"pass_7KQ2M9X4TB3W", "", saidNotAKey},
		"no server":                {frontKey, "", saidNoServer},
		"another server":           {frontKey + " https://other.example.org", api.URL, saidWrongServer},
		"a key the server refuses": {newKey + " " + api.URL, "", saidKeyNotGood},
	}
	for name, c := range cases {
		state := t.TempDir()
		ok, out := setUpWith(t, c.line, settings.Settings{Server: c.fixed}, state, api.Client())
		if ok || strings.TrimSpace(out) != c.said {
			t.Errorf("%s: %v %q", name, ok, out)
		}
		noKeyShown(t, out, state)
	}
	if got := len(api.Sent("/api/v1/integrationKeys/current")); got != 1 {
		t.Fatalf("%d keys were sent: only the one that names its server should be", got)
	}
}

func TestSetUpWhereTheCameraHasAKeyThatWorksChangesNothingAndTakesOneThatIsRefused(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	if ok, out := setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, api.Client()); !ok {
		t.Fatal(out)
	}
	// The front camera's key is replaced on the Hardware page: the stand-in takes the new key for it.
	api.Lock()
	api.Cameras[newKey] = api.Cameras[frontKey]
	api.Unlock()
	if ok, out := setUpWith(t, newKey, settings.Settings{}, state, api.Client()); ok || strings.TrimSpace(out) != saidAlreadySetUp || keyFile(state, frontID) != frontKey {
		t.Fatalf("a camera whose key works took another: %v %s", ok, out)
	}
	api.Lock()
	delete(api.Cameras, frontKey)
	api.Unlock()
	if ok, out := setUpWith(t, newKey, settings.Settings{}, state, api.Client()); !ok || keyFile(state, frontID) != newKey {
		t.Fatalf("a camera whose key was refused did not take the new one: %v %s", ok, out)
	}
}

func TestSetUpGivesAServerNotTrustedNothing(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	ok, out := setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, &http.Client{})
	if ok || strings.TrimSpace(out) != saidNotTrusted || len(api.Sent("/api/v1/integrationKeys/current")) != 0 {
		t.Fatalf("%v %s", ok, out)
	}
	if !strings.Contains(out, "/etc/makerhome/certificates/server.crt /usr/local/share/ca-certificates/makerhome-server.crt && sudo update-ca-certificates") {
		t.Fatalf("the refusal does not say how a self-signed certificate is trusted: %s", out)
	}
}

func TestTheFoldersAreTheAccountsOwnAsItsUserServiceManagerNamesThem(t *testing.T) {
	t.Setenv("HOME", "/home/makerhome")
	t.Setenv("XDG_CONFIG_HOME", "")
	t.Setenv("XDG_STATE_HOME", "/run/state")
	o, err := parseOptions(nil, &bytes.Buffer{})
	if err != nil || o.settings != "/home/makerhome/.config/makerhome-rtsp-barcode-reader/settings.json" || o.state != "/run/state/makerhome-rtsp-barcode-reader" {
		t.Fatalf("%+v %v", o, err)
	}
}

func TestTheCommandLineNeverTakesAKey(t *testing.T) {
	for _, args := range [][]string{{frontKey}, {"-setUp", frontKey}, {"-key=" + frontKey}} {
		_, err := parseOptions(args, &bytes.Buffer{})
		if err == nil || strings.Contains(err.Error(), "mhk_") {
			t.Errorf("%d words: %v", len(args), err)
		}
	}
	if o, err := parseOptions([]string{"-setUp", "-state", "/tmp/x"}, &bytes.Buffer{}); err != nil || !o.setUp || o.state != "/tmp/x" {
		t.Fatalf("%+v %v", o, err)
	}
}

func TestResetClearsEveryKeyAndTheServerAndNothingElse(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, api.Client())
	setUpWith(t, backKey, settings.Settings{}, state, api.Client())
	kept := filepath.Join(state, "other")
	if err := os.WriteFile(kept, []byte("kept"), 0o600); err != nil {
		t.Fatal(err)
	}
	var out bytes.Buffer
	if err := reset(state, &out); err != nil {
		t.Fatal(err)
	}
	if keyFile(state, frontID) != "" || keyFile(state, backID) != "" {
		t.Fatal("a key is left")
	}
	if _, err := os.Stat(filepath.Join(state, serverFile)); err == nil {
		t.Fatal("the server is left")
	}
	if _, err := os.Stat(kept); err != nil {
		t.Fatal("reset cleared what it does not own")
	}
	if !strings.Contains(out.String(), frontID) || !strings.Contains(out.String(), api.URL) {
		t.Fatalf("reset said %s", out.String())
	}
	noKeyShown(t, out.String(), state)
}

// freePort is a port of loopback no one holds now.
func freePort(t *testing.T) int {
	t.Helper()
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()
	return listener.Addr().(*net.TCPAddr).Port
}

// waitFor waits up to five seconds for a condition.
func waitFor(t *testing.T, what string, done func() bool) {
	t.Helper()
	for deadline := time.Now().Add(5 * time.Second); !done(); {
		if time.Now().After(deadline) {
			t.Fatalf("waited for %s", what)
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func TestTwoCamerasRunEachByItsKeyAHookForEitherReachesBothAndARefusedKeyStopsOnlyItsCamera(t *testing.T) {
	api := standIn(t)
	apitest.StandIn.Reset()
	api.Answers[apitest.Badge] = apitest.Answer{Allowed: true}
	api.Set(frontKey, map[string]any{"door": "hw0000000000000000000d"})
	state := t.TempDir()
	setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, api.Client())
	setUpWith(t, backKey, settings.Settings{}, state, api.Client())
	port := freePort(t)
	ctx, cancel := context.WithCancel(context.Background())
	var stopped sync.WaitGroup
	stopped.Add(1)
	go func() {
		defer stopped.Done()
		run(ctx, settings.Settings{HookPort: port, SpeechCommand: settings.DefaultSpeechCommand}, state, api.Client(), slog.New(slog.DiscardHandler), 100*time.Millisecond, nil, time.Second)
	}()
	defer func() { cancel(); stopped.Wait() }()
	reads := func(key string) int {
		count := 0
		for _, sent := range api.Sent("/api/v1/integrationKeys/current") {
			if sent.Key == key {
				count++
			}
		}
		return count
	}
	waitFor(t, "both cameras' reports", func() bool {
		_, front := api.HealthOf(frontKey)
		_, back := api.HealthOf(backKey)
		return front && back
	})
	before := reads(backKey)
	if status, err := api.Tell(frontKey, "settings"); err != nil || status != http.StatusNoContent {
		t.Fatalf("the hook was answered %d, %v", status, err)
	}
	waitFor(t, "the back camera to read for the front camera's hook", func() bool { return reads(backKey) > before })

	apitest.StandIn.Show("front-cam", "badge.png")
	waitFor(t, "the front door to open", func() bool { return len(api.Sent("/api/v1/hardware/hw0000000000000000000d/unlock")) == 1 })

	api.Lock()
	api.Cameras[frontKey].State = "revoked"
	api.Unlock()
	if _, err := api.Tell(backKey); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "the revoked key to be removed", func() bool { return keyFile(state, frontID) == "" })
	before = reads(backKey)
	if _, err := api.Tell(backKey); err != nil {
		t.Fatal(err)
	}
	waitFor(t, "the back camera to read on", func() bool { return reads(backKey) > before })
}
