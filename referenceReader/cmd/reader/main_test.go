package main

import (
	"context"
	"crypto/ed25519"
	"errors"
	"io"
	"io/fs"
	"log/slog"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/release"
	"makerhome/referenceReader/internal/settings"
	"makerhome/referenceReader/internal/update"
)

func TestTheKeyLoadedByHandComesFirstAndARefusedKeyIsPassedOver(t *testing.T) {
	folder := t.TempDir()
	byHand, saved := filepath.Join(folder, "etc", "key"), filepath.Join(folder, "state", "key")
	k := &keys{files: []string{byHand, saved}, byHand: byHand, saved: saved}
	if _, err := k.current(false); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with no key: %v", err)
	}
	if err := k.save("from-a-scan", ""); err != nil {
		t.Fatal(err)
	}
	info, err := os.Stat(saved)
	if err != nil || info.Mode().Perm() != 0o400 {
		t.Fatalf("the saved key's mode is %v: %v", info.Mode(), err)
	}
	if key, _ := k.current(false); key != "from-a-scan" {
		t.Fatalf("the saved key was not found: %q", key)
	}
	if err := os.MkdirAll(filepath.Dir(byHand), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(byHand, []byte("by-hand\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(false); key != "by-hand" {
		t.Fatalf("the key loaded by hand did not come first: %q", key)
	}
	k.refused()
	if key, _ := k.current(false); key != "from-a-scan" {
		t.Fatalf("a refused key loaded by hand was given again: %q", key)
	}
	k.refused()
	if _, err := os.Stat(saved); err == nil {
		t.Fatal("a refused saved key was kept")
	}
	if _, err := k.current(false); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with both keys refused: %v", err)
	}
	if err := k.save("a-second-scan", ""); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(false); key != "a-second-scan" {
		t.Fatalf("a new saved key over a refused one: %q", key)
	}
}

func TestALearnedServerIsKeptInTheReadersFolderAndTheSettingsServerWins(t *testing.T) {
	state := t.TempDir()
	learned := home{file: filepath.Join(state, serverFile)}
	if learned.server() != "" {
		t.Fatalf("with nothing learned: %q", learned.server())
	}
	if _, err := learned.connectTo(learned.server()); !errors.Is(err, core.ErrNoServer) {
		t.Fatalf("with no server: %v", err)
	}
	if err := learned.learn("https://192.0.2.5:8443", ""); err != nil {
		t.Fatal(err)
	}
	info, err := os.Stat(learned.file)
	if err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("the server's file: %v, %v", info, err)
	}
	if again := (home{file: filepath.Join(state, serverFile)}); again.server() != "https://192.0.2.5:8443" {
		t.Fatalf("after a restart: %q", again.server())
	}
	if fixed := (home{fixed: "https://members.example.org", file: learned.file}); fixed.server() != "https://members.example.org" {
		t.Fatalf("the settings' server did not win: %q", fixed.server())
	}
	if err := learned.learn("https://192.0.2.5:8443/path", ""); err == nil {
		t.Fatal("a server with a path was kept")
	}
	if err := os.WriteFile(learned.file, []byte("not an address\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if learned.server() != core.ServerUnreadable {
		t.Fatalf("a file that is no address: %q", learned.server())
	}
	if _, err := learned.connectTo(learned.server()); err == nil || errors.Is(err, core.ErrNoServer) {
		t.Fatalf("a file that is no address: %v", err)
	}
}

// installed is a reader's folders as the install leaves them, with a key a scan brought and a server
// it learned, and the settings file's path.
func installed(t *testing.T, settings string) (string, string) {
	t.Helper()
	etc, state := filepath.Join(t.TempDir(), "etc"), filepath.Join(t.TempDir(), "state")
	files := map[string]string{
		filepath.Join(etc, "settings.json"):                settings,
		filepath.Join(etc, "release.pub"):                  "the release key",
		filepath.Join(state, keyFile):                      "mhk_fromTheCode\n",
		filepath.Join(state, serverFile):                   "https://192.0.2.5:8443\n",
		filepath.Join(state, "healthy"):                    "0.8.0\n",
		filepath.Join(state, "update", "0.9.0", "program"): "a program",
	}
	for path, text := range files {
		if err := os.MkdirAll(filepath.Dir(path), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	return filepath.Join(etc, "settings.json"), state
}

func TestAResetClearsTheSavedKeyAndTheLearnedServerAndNothingElse(t *testing.T) {
	path, state := installed(t, `{"keyFile":"KEY","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)
	byHand := filepath.Join(filepath.Dir(path), "key")
	settingsText, _ := os.ReadFile(path)
	if err := os.WriteFile(path, []byte(strings.Replace(string(settingsText), "KEY", byHand, 1)), 0o600); err != nil {
		t.Fatal(err)
	}
	var said strings.Builder
	if err := resetReader(path, state, &said); err != nil {
		t.Fatal(err)
	}
	for _, gone := range []string{keyFile, serverFile} {
		if _, err := os.Stat(filepath.Join(state, gone)); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s is still there: %v", gone, err)
		}
	}
	for _, kept := range []string{path, filepath.Join(filepath.Dir(path), "release.pub"), filepath.Join(state, "healthy"), filepath.Join(state, "update", "0.9.0", "program")} {
		if _, err := os.Stat(kept); err != nil {
			t.Errorf("%s was not kept: %v", kept, err)
		}
	}
	want := "reset: cleared the key it took from a scan, " + filepath.Join(state, keyFile) + "\n" +
		"reset: cleared the server it had learned, https://192.0.2.5:8443\n" +
		"reset: it now takes the server named by the first key it is shown\n" +
		"reset: kept the settings, the release key and what an update fetched\n"
	if said.String() != want {
		t.Fatalf("it said:\n%s\nnot:\n%s", said.String(), want)
	}
	if strings.Contains(said.String(), "mhk_") {
		t.Fatal("it printed a key")
	}

	said.Reset()
	if err := os.WriteFile(byHand, []byte("mhk_byHand\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	if err := resetReader(path, state, &said); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(said.String(), "reset: there was no key from a scan to clear\n") || !strings.Contains(said.String(), "reset: it had learned no server\n") ||
		!strings.Contains(said.String(), "reset: a key loaded by hand is in "+byHand+", and the reader will use it again") || strings.Contains(said.String(), "mhk_") {
		t.Fatalf("a second reset said:\n%s", said.String())
	}
	if _, err := os.Stat(byHand); err != nil {
		t.Fatalf("the key loaded by hand was not kept: %v", err)
	}
}

func TestAResetSaysWhereTheServerIsFixedInTheSettings(t *testing.T) {
	path, state := installed(t, `{"server":"https://members.example.org","keyFile":"/nowhere/key","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)
	var said strings.Builder
	if err := resetReader(path, state, &said); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(said.String(), "reset: its server is fixed in "+path+" as https://members.example.org, and stays") {
		t.Fatalf("it said:\n%s", said.String())
	}
	if _, err := os.Stat(filepath.Join(state, keyFile)); !errors.Is(err, fs.ErrNotExist) {
		t.Fatal("the saved key is still there")
	}
}

func TestTheUptimeIsReadFromTheKernelsCountAndAnythingElseIsAnError(t *testing.T) {
	folder := t.TempDir()
	write := func(text string) string {
		path := filepath.Join(folder, "uptime")
		if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
		return path
	}
	if up, err := uptimeIn(write("1234.56 4321.00\n")); err != nil || up != 1234560*time.Millisecond {
		t.Fatalf("read %v, %v", up, err)
	}
	for _, bad := range []string{"", "\n", "soon 12.0", "-5 1.0", "NaN 1"} {
		if _, err := uptimeIn(write(bad)); err == nil {
			t.Errorf("%q was read", bad)
		}
	}
	if _, err := uptimeIn(filepath.Join(folder, "none")); err == nil {
		t.Fatal("a missing file was read")
	}
}

// takenKey and takenServer are a key and a server a scan brought in a first hour. Neither is real.
const (
	takenKey    = "mhk_TakenKey0000_0000000000aaaaaaaaaaBBBBBBBBBB00"
	takenServer = "https://192.0.2.7:8443"
	fixedServer = "https://members.example.org"
)

// firstHourFolders is a reader's own folder with a key loaded by hand beside it and a server fixed in
// its settings, as its home and its keys.
func firstHourFolders(t *testing.T) (home, *keys, string) {
	t.Helper()
	folder := t.TempDir()
	byHand, saved := filepath.Join(folder, "etc", "key"), filepath.Join(folder, "state", keyFile)
	if err := os.MkdirAll(filepath.Dir(byHand), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(byHand, []byte("mhk_byHand\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	h := home{fixed: fixedServer, file: filepath.Join(folder, "state", serverFile), keyFile: saved}
	return h, &keys{files: []string{byHand, saved}, byHand: byHand, saved: saved}, folder
}

func TestAKeyTakenInAFirstHourStandsOverTheKeyLoadedByHandAndTheSettingsServer(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	discard := slog.New(slog.DiscardHandler)
	if server, from := h.find(); server != fixedServer || from != fromSettings {
		t.Fatalf("before: %q from %q", server, from)
	}
	if err := saveKey(h, k, takenKey, takenServer, "", true, discard); err != nil {
		t.Fatal(err)
	}
	if _, key := pairOf(h, k); key != takenKey {
		t.Fatal("the key loaded by hand came first")
	}
	if server, from := h.find(); server != takenServer || from != fromTaken {
		t.Fatalf("after: %q from %q", server, from)
	}
	text, _ := os.ReadFile(h.file)
	if string(text) != "taken "+takenServer+"\n" {
		t.Fatalf("the server file holds %q", text)
	}
	if strings.Contains(string(text), "mhk_") || strings.Contains(string(text), "BBBBBBBBBB") {
		t.Fatal("the server file holds a key")
	}
	// A later key in a first hour that names no server keeps the taken server.
	if err := saveKey(h, k, otherTakenKey, "", "", true, discard); err != nil {
		t.Fatal(err)
	}
	if _, key := pairOf(h, k); key != otherTakenKey || h.server() != takenServer {
		t.Fatalf("a bare key: server %q", h.server())
	}
	// Refused later, the taken server stays the reader's, and the key loaded by hand, which belongs to
	// the settings' server, is never offered for it.
	k.refused()
	if h.server() != takenServer {
		t.Fatalf("after its key was refused: %q", h.server())
	}
	if _, _, _, err := pair(h, k); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("a key was offered for the taken server: %v", err)
	}
}

// pairOf is the server and key the reader would call with, or empty ones.
func pairOf(h home, k *keys) (string, string) {
	server, key, _, _ := pair(h, k)
	return server, key
}

func TestAtAStartWithATakenServerAndAKeySavedWithNoMarkTheKeyLoadedByHandIsNotTried(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	if err := h.write(kept{taken: takenServer}); err != nil {
		t.Fatal(err)
	}
	if err := k.save(takenKey, ""); err != nil {
		t.Fatal(err)
	}
	again := &keys{files: k.files, byHand: k.byHand, saved: k.saved}
	if server, key := pairOf(h, again); server != takenServer || key != takenKey {
		t.Fatalf("at a start the pair was %q and the key taken: %v", server, key == takenKey)
	}
	if err := os.Remove(k.saved); err != nil {
		t.Fatal(err)
	}
	if _, _, _, err := pair(h, again); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("the key loaded by hand was offered for the taken server: %v", err)
	}
}

func TestSettlingMakesAPendingServerTakenOnlyWhereTheKeyCarriesItsToken(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	if err := h.write(kept{pending: takenServer, token: "0123456789abcdef0123456789abcdef"}); err != nil {
		t.Fatal(err)
	}
	if err := k.save(takenKey, "fedcba9876543210fedcba9876543210"); err != nil {
		t.Fatal(err)
	}
	if err := h.settle(); err != nil {
		t.Fatal(err)
	}
	if server, from := h.find(); server != fixedServer || from != fromSettings {
		t.Fatalf("an orphan pending server became %q from %q", server, from)
	}
	if text, _ := os.ReadFile(h.file); strings.Contains(string(text), "taken") || strings.Contains(string(text), "pending") {
		t.Fatalf("the server file holds %q", text)
	}
}

func TestAServerFileThatCannotBeReadGivesTheSettingsServer(t *testing.T) {
	h, _, _ := firstHourFolders(t)
	for _, text := range []string{"not an address\n", "pending " + takenServer + " NOTATOKEN\n"} {
		if err := os.MkdirAll(filepath.Dir(h.file), 0o700); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(h.file, []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
		if server, from := h.find(); server != fixedServer || from != fromSettings {
			t.Fatalf("%q: %q from %q", text, server, from)
		}
		if unfixed := (home{file: h.file, keyFile: h.keyFile}); unfixed.server() != core.ServerUnreadable {
			t.Fatalf("%q with no settings' server: %q", text, unfixed.server())
		}
	}
}

func TestAResetClearsATakenServerAndAMarkedKey(t *testing.T) {
	path, state := installed(t, `{"server":"https://members.example.org","keyFile":"/nowhere/key","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)
	h := home{file: filepath.Join(state, serverFile), keyFile: filepath.Join(state, keyFile)}
	k := &keys{files: []string{filepath.Join(state, keyFile)}, saved: filepath.Join(state, keyFile)}
	if err := os.Remove(k.saved); err != nil {
		t.Fatal(err)
	}
	if err := saveKey(h, k, takenKey, takenServer, "", true, slog.New(slog.DiscardHandler)); err != nil {
		t.Fatal(err)
	}
	var said strings.Builder
	if err := resetReader(path, state, &said); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(said.String(), "reset: cleared the server a key scanned in a first hour named, "+takenServer+"\n") || strings.Contains(said.String(), "mhk_") {
		t.Fatalf("it said:\n%s", said.String())
	}
	for _, gone := range []string{keyFile, serverFile} {
		if _, err := os.Stat(filepath.Join(state, gone)); !errors.Is(err, fs.ErrNotExist) {
			t.Errorf("%s is still there: %v", gone, err)
		}
	}
}

func TestTheLoopIsGivenTheComputersUptime(t *testing.T) {
	var o core.Options
	h, k, _ := firstHourFolders(t)
	wireStore(&o, h, k, "", http.DefaultClient, &accesscheck.ReleaseOrder{}, &accesscheck.HookPort{}, slog.New(slog.DiscardHandler))
	if o.Uptime == nil || o.Connect == nil || o.SaveKey == nil || o.KeyRefused == nil || o.Server == nil || o.TakeKey == nil {
		t.Fatal("the loop is not given all the reader keeps")
	}
	if _, err := os.Stat(procUptime); err != nil {
		t.Skip("this computer has no " + procUptime)
	}
	if up, err := o.Uptime(); err != nil || up <= 0 {
		t.Fatalf("the uptime read %v, %v", up, err)
	}
}

// otherTakenKey is a second key a scan brought. It is not real.
const otherTakenKey = "mhk_TakenKey1111_1111111111aaaaaaaaaaBBBBBBBBBB11"

func TestACrashBetweenTheTwoWritesLeavesTheOldKeyWithTheOldServerAndAfterThemTheNewWithTheNew(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	discard := slog.New(slog.DiscardHandler)
	if err := saveKey(h, k, takenKey, takenServer, "", true, discard); err != nil {
		t.Fatal(err)
	}
	// The server is written, and the reader stops before the key is: the old key keeps its server.
	if err := h.pend("https://192.0.2.8", "", "0123456789abcdef0123456789abcdef"); err != nil {
		t.Fatal(err)
	}
	if server, key := pairOf(h, k); key != takenKey || server != takenServer {
		t.Fatalf("the server changed without its key: %q", h.server())
	}
	// The key is written with its token, and the reader stops before the server is settled: both are new.
	if err := k.save(otherTakenKey, "0123456789abcdef0123456789abcdef"); err != nil {
		t.Fatal(err)
	}
	if server, key := pairOf(h, k); key != otherTakenKey || server != "https://192.0.2.8" {
		t.Fatalf("the key changed without its server: %q", h.server())
	}
	// The next key taken settles what was left first.
	if err := saveKey(h, k, takenKey, "", "", true, discard); err != nil {
		t.Fatal(err)
	}
	if h.server() != "https://192.0.2.8" {
		t.Fatalf("a settled server was lost: %q", h.server())
	}
}

func TestAfterTheHourAKeyIsSavedAsBeforeAndTheKeyLoadedByHandComesFirst(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	h.fixed = ""
	if err := saveKey(h, k, takenKey, takenServer, "", false, slog.New(slog.DiscardHandler)); err != nil {
		t.Fatal(err)
	}
	if _, key := pairOf(h, k); key != "mhk_byHand" {
		t.Fatal("a key saved after the hour came before the one loaded by hand")
	}
	if server, from := h.find(); server != takenServer || from != fromLearned {
		t.Fatalf("%q from %q", server, from)
	}
	h.fixed = fixedServer
	if h.server() != fixedServer {
		t.Fatalf("a learned server stood over the settings': %q", h.server())
	}
}

func TestAKeyRefusedAfterTheServerIsReadNeverPairsThatServerWithTheKeyLoadedByHand(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	// A server taken in a first hour is pending, its key is saved with its token, and the settle that
	// would make it taken has not happened: the pending server is the reader's while the key carries its
	// token.
	const token = "0123456789abcdef0123456789abcdef"
	if err := h.pend(takenServer, "", token); err != nil {
		t.Fatal(err)
	}
	if err := k.save(takenKey, token); err != nil {
		t.Fatal(err)
	}
	if server, key := pairOf(h, k); server != takenServer || key != takenKey {
		t.Fatalf("before the refusal the pair was %q and the key taken: %v", server, key == takenKey)
	}
	// pair reads the server once. The key is refused right after that read, which removes the saved key
	// and so the pending server's claim: a second read would now find the settings' server.
	found, from := h.find()
	k.refused()
	if again, fromAgain := h.find(); again != fixedServer || fromAgain != fromSettings {
		t.Fatalf("after the refusal the server read is %q from %q", again, fromAgain)
	}
	server, key, err := keyFor(h, k, found, from)
	if server == takenServer && key == "mhk_byHand" {
		t.Fatal("the server taken in a first hour was paired with the key loaded by hand")
	}
	if !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("a key was offered for the server read before the refusal: %v", err)
	}
	// The next call reads afresh, and pairs the settings' server with its own key.
	if server, key := pairOf(h, k); server != fixedServer || key != "mhk_byHand" {
		t.Fatalf("after the refusal the pair was %q and the key loaded by hand: %v", server, key == "mhk_byHand")
	}
}

// recorded is a transport that answers every call with 204 and keeps the address and the key of each.
type recorded struct{ calls []string }

func (r *recorded) RoundTrip(request *http.Request) (*http.Response, error) {
	r.calls = append(r.calls, request.URL.Scheme+"://"+request.URL.Host+" "+request.Header.Get("MH-Integration-Key"))
	return &http.Response{StatusCode: http.StatusNoContent, Body: io.NopCloser(strings.NewReader("")), Request: request}, nil
}

func TestTheUpdateFetchesFromTheServerWithItsOwnKeyAcrossAChangeOver(t *testing.T) {
	h, k, folder := firstHourFolders(t)
	public, _, err := ed25519.GenerateKey(nil)
	if err != nil {
		t.Fatal(err)
	}
	publicKeyPath, swap := filepath.Join(folder, "release.pub"), filepath.Join(folder, "swap")
	if err := os.WriteFile(publicKeyPath, release.EncodePublic(public), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(swap, 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(swap, update.InstalledFile), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	transport := &recorded{}
	discard := slog.New(slog.DiscardHandler)
	f := newFetcher(publicKeyPath, filepath.Join(folder, "state"), swap, settings.Settings{Server: fixedServer, KeyFile: k.byHand}, h, &http.Client{Transport: transport}, k, &accesscheck.ReleaseOrder{}, discard)
	if f == nil {
		t.Fatal("no fetcher was made")
	}
	asks := func() string {
		t.Helper()
		source, err := f.Source()
		if err != nil {
			t.Fatal(err)
		}
		transport.calls = nil
		_, _ = source.Statement(context.Background(), "0.3.0")
		if len(transport.calls) != 1 {
			t.Fatalf("the update made %d calls", len(transport.calls))
		}
		return transport.calls[0]
	}
	if got := asks(); got != fixedServer+" mhk_byHand" {
		t.Fatalf("before a key was taken the update asked %q", got)
	}
	if err := saveKey(h, k, takenKey, takenServer, "", true, discard); err != nil {
		t.Fatal(err)
	}
	if got := asks(); got != takenServer+" "+takenKey {
		t.Fatalf("after a key was taken the update asked %q", got)
	}
	if err := saveKey(h, k, otherTakenKey, "https://192.0.2.8", "", true, discard); err != nil {
		t.Fatal(err)
	}
	if got := asks(); got != "https://192.0.2.8 "+otherTakenKey {
		t.Fatalf("after a second key was taken the update asked %q", got)
	}
	// Its key refused, the taken server has no key, and the key loaded by hand is not sent to it.
	k.refused()
	if _, err := f.Source(); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with the taken key refused the update was given a key: %v", err)
	}
}

// takenPin and learnedPin are fingerprints of the form a key carries. Neither is a real certificate's.
const (
	takenPin   = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	learnedPin = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"
)

func TestTheFingerprintAKeyCarriedIsKeptWithItsServerAndEveryCallPinsIt(t *testing.T) {
	h, k, _ := firstHourFolders(t)
	h.fixedPin = learnedPin
	discard := slog.New(slog.DiscardHandler)
	if _, _, pin, _ := pair(h, k); pin != learnedPin {
		t.Fatalf("the settings' server pins %q", pin)
	}
	if err := saveKey(h, k, takenKey, takenServer, takenPin, true, discard); err != nil {
		t.Fatal(err)
	}
	text, _ := os.ReadFile(h.file)
	if string(text) != "taken "+takenServer+" "+takenPin+"\n" {
		t.Fatalf("the server file holds %q", text)
	}
	if server, key, pin, err := pair(h, k); err != nil || server != takenServer || key != takenKey || pin != takenPin || h.pin() != takenPin {
		t.Fatalf("after a key taken with a fingerprint: %q, the key %v, pin %q, %v", server, key == takenKey, pin, err)
	}
	if err := saveKey(h, k, otherTakenKey, takenServer, "", true, discard); err != nil {
		t.Fatal(err)
	}
	if _, _, pin, _ := pair(h, k); pin != "" {
		t.Fatalf("a server taken with no fingerprint still pins %q", pin)
	}
}

func TestALearnedServerKeepsItsFingerprintAfterARestartAndAFingerprintThatIsNotOneIsUnreadable(t *testing.T) {
	state := t.TempDir()
	learned := home{file: filepath.Join(state, serverFile)}
	if err := learned.learn("https://192.0.2.5:8443", learnedPin); err != nil {
		t.Fatal(err)
	}
	if again := (home{file: learned.file}); again.server() != "https://192.0.2.5:8443" || again.pin() != learnedPin {
		t.Fatalf("after a restart: %q pinning %q", again.server(), again.pin())
	}
	if err := learned.write(kept{pending: "https://192.0.2.8", token: "0123456789abcdef0123456789abcdef", pendingPin: takenPin}); err != nil {
		t.Fatal(err)
	}
	if read, err := readKept(learned.file); err != nil || read.pendingPin != takenPin || read.token != "0123456789abcdef0123456789abcdef" {
		t.Fatalf("a pending server with its fingerprint read %+v, %v", read, err)
	}
	if err := os.WriteFile(learned.file, []byte("https://192.0.2.5:8443 "+learnedPin[1:]+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if learned.server() != core.ServerUnreadable {
		t.Fatalf("a fingerprint that is not one: %q", learned.server())
	}
}
