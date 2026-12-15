package main

import (
	"bytes"
	"errors"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/settings"
)

// The key the Hardware page shows, and a key the display held before it.
const (
	typedKey = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	heldKey  = "mhk_ZyXwVuTs9876_ZYXWVUTSRQzyxwvutsrq9876543210ab"
)

// noKeyShown fails where a key is in what was printed, or in any file of the folder but the key file.
func noKeyShown(t *testing.T, out string, state string) {
	t.Helper()
	for _, key := range []string{typedKey, heldKey} {
		if strings.Contains(out, key) || strings.Contains(out, key[4:16]) {
			t.Error("a key was printed")
		}
	}
	_ = filepath.Walk(state, func(path string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() || filepath.Base(path) == "key" {
			return nil
		}
		text, _ := os.ReadFile(path)
		if bytes.Contains(text, []byte("mhk_")) {
			t.Errorf("a key was kept in %s", filepath.Base(path))
		}
		return nil
	})
}

// keysSent is how many calls carried each key.
func keysSent(api *apitest.API, key string) int {
	api.Lock()
	defer api.Unlock()
	count := 0
	for _, request := range api.Requests {
		if request.Key == key {
			count++
		}
	}
	return count
}

func setUpWith(t *testing.T, line string, s settings.Settings, state string, client *http.Client) (bool, string) {
	t.Helper()
	var out bytes.Buffer
	ok := setUp(line, s, state, client, &out)
	return ok, out.String()
}

// holding writes a key and, where one is given, a learned server in a new folder of the program's own.
func holding(t *testing.T, key, learned string) string {
	t.Helper()
	state := t.TempDir()
	if learned != "" {
		if err := os.WriteFile(filepath.Join(state, "server"), []byte(learned+"\n"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if key != "" {
		if err := os.WriteFile(filepath.Join(state, "key"), []byte(key+"\n"), 0o400); err != nil {
			t.Fatal(err)
		}
	}
	return state
}

func TestSetUpChecksTheKeyAndSavesItWithTheServerItNamed(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := t.TempDir()
	ok, out := setUpWith(t, typedKey+" "+api.URL+"\n", settings.Settings{}, state, api.Client())
	if !ok || out != "Set up as Lobby display.\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	key, _ := os.ReadFile(filepath.Join(state, "key"))
	server, _ := os.ReadFile(filepath.Join(state, "server"))
	if string(key) != typedKey+"\n" || string(server) != api.URL+"\n" {
		t.Fatalf("kept the server %q and a key of %d bytes", server, len(key))
	}
	if info, _ := os.Stat(filepath.Join(state, "key")); info.Mode().Perm() != 0o400 {
		t.Errorf("the key's mode is %v", info.Mode().Perm())
	}
	if info, _ := os.Stat(filepath.Join(state, "server")); info.Mode().Perm() != 0o600 {
		t.Errorf("the server's mode is %v", info.Mode().Perm())
	}
	if sent := api.Sent("/api/v1/integrationKeys/current"); len(sent) != 1 || len(api.Requests) != 1 || sent[0].Key != typedKey || sent[0].Authorization != "" {
		t.Fatalf("made %d calls", len(api.Requests))
	}
	noKeyShown(t, out, state)
}

func TestSetUpWithAServerFixedTakesTheKeyAlone(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := t.TempDir()
	ok, out := setUpWith(t, typedKey, settings.Settings{Server: api.URL}, state, api.Client())
	if !ok {
		t.Fatalf("answered %q", out)
	}
	if _, err := os.Stat(filepath.Join(state, "server")); err == nil {
		t.Error("a server fixed in the settings was saved as learned")
	}
}

func TestSetUpWithAServerLearnedTakesTheKeyAloneAndRefusesAnother(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := holding(t, "", api.URL)
	if ok, out := setUpWith(t, typedKey+" https://other.example.org", settings.Settings{}, state, api.Client()); ok || out != saidWrongServer+"\n" {
		t.Fatalf("a key for another server answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("a key for another server was sent")
	}
	if ok, out := setUpWith(t, typedKey, settings.Settings{}, state, api.Client()); !ok {
		t.Fatalf("a key naming no server answered %q", out)
	}
	if server, _ := os.ReadFile(filepath.Join(state, "server")); string(server) != api.URL+"\n" {
		t.Fatalf("the server learned became %q", server)
	}
}

func TestSetUpSaysWhyItDidNot(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	for _, each := range []struct {
		name    string
		line    string
		s       settings.Settings
		refusal *apitest.Refusal
		state   string
		says    string
	}{
		{"a key not good", typedKey + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 401, Code: "noCredential"}, "", saidKeyNotGood},
		{"a revoked display", typedKey + " " + api.URL, settings.Settings{}, nil, "revoked", saidKeyNotGood},
		{"over the limit", typedKey + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 429, Code: "overLimit"}, "", saidOverLimit},
		{"off the network", typedKey + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 403, Code: "addressNotAllowed"}, "", saidOffNetwork},
		{"anything else", typedKey + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 500, Code: "unexpected"}, "", saidNotTaken},
		{"a near key", typedKey[:len(typedKey)-1] + " " + api.URL, settings.Settings{}, nil, "", saidNotAKey},
		{"text that is not a key", "abc_7KQM3XWDP2HN " + api.URL, settings.Settings{}, nil, "", saidNotAKey},
		{"no server named", typedKey, settings.Settings{}, nil, "", saidNoServer},
		{"another server", typedKey + " https://other.example.org", settings.Settings{Server: api.URL}, nil, "", saidWrongServer},
	} {
		api.Lock()
		delete(api.Refuse, "/api/v1/integrationKeys/current")
		if each.refusal != nil {
			api.Refuse["/api/v1/integrationKeys/current"] = *each.refusal
		}
		api.State = "online"
		if each.state != "" {
			api.State = each.state
		}
		api.Unlock()
		state := t.TempDir()
		ok, out := setUpWith(t, each.line, each.s, state, api.Client())
		if ok || out != each.says+"\n" {
			t.Errorf("%s: answered %v %q", each.name, ok, out)
		}
		if entries, _ := os.ReadDir(state); len(entries) != 0 {
			t.Errorf("%s: kept %d files", each.name, len(entries))
		}
		noKeyShown(t, out, state)
	}
}

func TestSetUpGivesAServerNotTrustedNothing(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, t.TempDir(), &http.Client{})
	if ok || out != saidNotTrusted+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("a server not trusted was sent the key")
	}
}

func TestSetUpWithAWorkingKeyChangesNothing(t *testing.T) {
	api := apitest.New(heldKey)
	defer api.Close()
	state := holding(t, heldKey, api.URL)
	ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != "Already set up. Reset the display to set it up again.\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if keysSent(api, typedKey) != 0 || keysSent(api, heldKey) != 1 {
		t.Fatal("the key typed was sent, or the key held was not checked once")
	}
	if key, _ := os.ReadFile(filepath.Join(state, "key")); string(key) != heldKey+"\n" {
		t.Fatal("the key held was changed")
	}
}

func TestSetUpTakesAKeyWhereTheKeyHeldIsRefused(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := holding(t, heldKey, api.URL)
	ok, out := setUpWith(t, typedKey, settings.Settings{}, state, api.Client())
	if !ok || out != "Set up as Lobby display.\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if key, _ := os.ReadFile(filepath.Join(state, "key")); string(key) != typedKey+"\n" {
		t.Fatal("the key typed was not saved")
	}
	noKeyShown(t, out, state)
}

func TestSetUpWithAKeyThatCannotReachItsServerChangesNothing(t *testing.T) {
	api := apitest.New(heldKey)
	defer api.Close()
	api.Refuse["/api/v1/integrationKeys/current"] = apitest.Refusal{Status: 503, Code: "unavailable"}
	state := holding(t, heldKey, api.URL)
	ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != saidHeldUnreached+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if keysSent(api, typedKey) != 0 {
		t.Fatal("the key typed was sent")
	}
	if key, _ := os.ReadFile(filepath.Join(state, "key")); string(key) != heldKey+"\n" {
		t.Fatal("the key held was changed")
	}
}

func TestSetUpReadsTheKeyFromItsInput(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	in, typing, err := os.Pipe()
	if err != nil {
		t.Fatal(err)
	}
	defer in.Close()
	if _, err := typing.WriteString(typedKey + " " + api.URL + "\n"); err != nil {
		t.Fatal(err)
	}
	typing.Close()
	state := t.TempDir()
	var out, errs bytes.Buffer
	if !setUpFromInput(in, settings.Settings{}, state, api.Client(), &out, &errs) {
		t.Fatalf("answered %q %q", out.String(), errs.String())
	}
	if out.String() != "Key: \nSet up as Lobby display.\n" || errs.Len() != 0 {
		t.Fatalf("printed %q", out.String())
	}
	noKeyShown(t, out.String(), state)
}

func TestTheCommandLineNeverTakesAKey(t *testing.T) {
	for i, args := range [][]string{{"-setUp", typedKey}, {"-setUp=" + typedKey}, {"-" + typedKey}, {"-setUp", "-state", t.TempDir(), typedKey}} {
		_, err := parseOptions(args, &bytes.Buffer{})
		if !errors.Is(err, errArguments) {
			t.Errorf("arguments %d answered %v", i, err)
		}
		if err != nil && strings.Contains(err.Error(), "mhk_") {
			t.Errorf("arguments %d: the error carries the key", i)
		}
	}
	if o, err := parseOptions([]string{"-setUp", "-state", "state"}, &bytes.Buffer{}); err != nil || !o.setUp || o.state != "state" {
		t.Fatalf("the options were read as %+v, %v", o, err)
	}
}

func TestResetClearsTheKeyAndTheServerAndNothingElse(t *testing.T) {
	state := t.TempDir()
	for name, text := range map[string]string{"key": "mhk_secret0000\n", "server": "https://members.example.org\n", "key.new": "mhk_half\n", "other": "kept\n"} {
		if err := os.WriteFile(filepath.Join(state, name), []byte(text), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	var out bytes.Buffer
	if err := resetDisplay(state, &out); err != nil {
		t.Fatal(err)
	}
	entries, _ := os.ReadDir(state)
	if len(entries) != 1 || entries[0].Name() != "other" {
		t.Fatalf("left %v", entries)
	}
	said := out.String()
	for _, want := range []string{"cleared the key set-up saved", "cleared the server it was set up with, https://members.example.org", "kept the settings"} {
		if !strings.Contains(said, want) {
			t.Errorf("did not say %q: %q", want, said)
		}
	}
	if strings.Contains(said, "mhk_") {
		t.Errorf("printed a key: %q", said)
	}
	out.Reset()
	if err := resetDisplay(state, &out); err != nil || !strings.Contains(out.String(), "there was no key to clear") {
		t.Fatalf("a second reset said %q, %v", out.String(), err)
	}
}

func TestTheKeyFileIsReadAndARefusedOneRemoved(t *testing.T) {
	state := t.TempDir()
	h := home{state: state}
	if _, _, _, err := h.current(); err == nil {
		t.Fatal("a display with no key has one")
	}
	if err := h.save("mhk_saved", "https://members.example.org", ""); err != nil {
		t.Fatal(err)
	}
	server, key, _, err := h.current()
	if err != nil || server != "https://members.example.org" || key != "mhk_saved" {
		t.Fatalf("read %q %q %v", server, key, err)
	}
	if err := h.forgetKey(); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(filepath.Join(state, "key")); err == nil {
		t.Fatal("the refused key was kept")
	}
	if _, err := os.Stat(filepath.Join(state, "server")); err != nil {
		t.Fatal("the server went with the key")
	}
}

func TestSetUpFollowsNoRedirectAndSendsTheKeyOnce(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	api.Refuse["/api/v1/integrationKeys/current"] = apitest.Refusal{Status: 308, Location: "/elsewhere"}
	state := t.TempDir()
	ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != saidRedirected+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Sent("/api/v1/integrationKeys/current")) != 1 || len(api.Sent("/elsewhere")) != 0 {
		t.Fatal("the key was sent again")
	}
	noKeyShown(t, out, state)
}

func TestSetUpWithoutRootSaysToRunItAsRoot(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root reads every folder")
	}
	api := apitest.New(typedKey)
	defer api.Close()
	state := filepath.Join(t.TempDir(), "state")
	if err := os.Mkdir(state, 0o000); err != nil {
		t.Fatal(err)
	}
	defer os.Chmod(state, 0o700)
	ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != saidNotRoot+"\n" || strings.Contains(out, "Already set up") {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("the key was sent")
	}
}
