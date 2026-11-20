package main

import (
	"bytes"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/settings"
)

const code = "mhs_7KQM3XWDP2HN"

// noCodeKept fails where the code is in what was printed or in any file of the folder.
func noCodeKept(t *testing.T, out string, state string) {
	t.Helper()
	if strings.Contains(out, code) || strings.Contains(out, "7KQM3XWDP2HN") {
		t.Errorf("the code was printed: %q", out)
	}
	_ = filepath.Walk(state, func(path string, info os.FileInfo, err error) error {
		if err != nil || info.IsDir() {
			return nil
		}
		text, _ := os.ReadFile(path)
		if bytes.Contains(text, []byte("7KQM3XWDP2HN")) {
			t.Errorf("the code was kept in %s", path)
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

func TestSetUpSavesTheKeyAndTheServerTheCodeNamed(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes[code] = true
	state := t.TempDir()
	ok, out := setUpWith(t, code+" "+api.URL+"\n", settings.Settings{}, state, api.Client())
	if !ok || out != "Set up as Lobby display.\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	key, _ := os.ReadFile(filepath.Join(state, "key"))
	server, _ := os.ReadFile(filepath.Join(state, "server"))
	if string(key) != api.NewKey+"\n" || string(server) != api.URL+"\n" {
		t.Fatalf("kept the key %q and the server %q", key, server)
	}
	if info, _ := os.Stat(filepath.Join(state, "key")); info.Mode().Perm() != 0o400 {
		t.Errorf("the key's mode is %v", info.Mode().Perm())
	}
	if info, _ := os.Stat(filepath.Join(state, "server")); info.Mode().Perm() != 0o600 {
		t.Errorf("the server's mode is %v", info.Mode().Perm())
	}
	sent := api.Sent("/api/v1/hardwareKeys")
	if len(sent) != 1 || sent[0].Body != `{"code":"`+code+`"}` || strings.Contains(sent[0].Body, "https") {
		t.Fatalf("sent %v", sent)
	}
	noCodeKept(t, out, state)
}

func TestSetUpWithAServerFixedTakesTheCodeAlone(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes[code] = true
	state := t.TempDir()
	ok, out := setUpWith(t, code, settings.Settings{Server: api.URL}, state, api.Client())
	if !ok {
		t.Fatalf("answered %q", out)
	}
	if _, err := os.Stat(filepath.Join(state, "server")); err == nil {
		t.Error("a server fixed in the settings was saved as learned")
	}
}

func TestSetUpSaysWhyItDidNot(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	for _, each := range []struct {
		name    string
		line    string
		s       settings.Settings
		refusal *apitest.Refusal
		says    string
	}{
		{"a code not good", code + " " + api.URL, settings.Settings{}, nil, saidCodeNotGood},
		{"already set up at the server", code + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 422, Code: "alreadySetUp"}, saidAlreadySetUp},
		{"over the limit", code + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 429, Code: "overLimit"}, saidOverLimit},
		{"off the network", code + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 403, Code: "addressNotAllowed"}, saidOffNetwork},
		{"anything else", code + " " + api.URL, settings.Settings{}, &apitest.Refusal{Status: 500, Code: "unexpected"}, saidNotTaken},
		{"not a code", "mhs_short", settings.Settings{}, nil, saidNotACode},
		{"no server named", code, settings.Settings{}, nil, saidNoServer},
		{"another server", code + " https://other.example.org", settings.Settings{Server: api.URL}, nil, saidWrongServer},
	} {
		api.Lock()
		delete(api.Refuse, "/api/v1/hardwareKeys")
		if each.refusal != nil {
			api.Refuse["/api/v1/hardwareKeys"] = *each.refusal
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
		noCodeKept(t, out, state)
	}
}

func TestSetUpGivesAServerNotTrustedNothing(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes[code] = true
	ok, out := setUpWith(t, code+" "+api.URL, settings.Settings{}, t.TempDir(), &http.Client{})
	if ok || out != saidNotTrusted+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Sent("/api/v1/hardwareKeys")) != 0 {
		t.Fatal("a server not trusted was sent the code")
	}
}

func TestSetUpRefusesWithAKeyHeldAndSendsNothing(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes[code] = true
	state := t.TempDir()
	if err := os.WriteFile(filepath.Join(state, "key"), []byte("mhk_held\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	ok, out := setUpWith(t, code+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != "Already set up. Revoke it on the Hardware page first.\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("a display with a key handed a code in")
	}
	if key, _ := os.ReadFile(filepath.Join(state, "key")); string(key) != "mhk_held\n" {
		t.Fatal("the key held was changed")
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
	for _, want := range []string{"cleared the key a set-up code brought", "cleared the server it was set up with, https://members.example.org", "kept the settings"} {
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
	if _, _, err := h.current(); err == nil {
		t.Fatal("a display with no key has one")
	}
	if err := h.save("mhk_saved", "https://members.example.org"); err != nil {
		t.Fatal(err)
	}
	server, key, err := h.current()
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

func TestSetUpFollowsNoRedirectAndSendsTheCodeOnce(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes[code] = true
	api.Refuse["/api/v1/hardwareKeys"] = apitest.Refusal{Status: 308, Location: "/elsewhere"}
	state := t.TempDir()
	ok, out := setUpWith(t, code+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != saidRedirected+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Sent("/api/v1/hardwareKeys")) != 1 || len(api.Sent("/elsewhere")) != 0 {
		t.Fatal("the code was sent again")
	}
	noCodeKept(t, out, state)
}

func TestSetUpWithoutRootSaysToRunItAsRoot(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root reads every folder")
	}
	api := apitest.New("")
	defer api.Close()
	state := filepath.Join(t.TempDir(), "state")
	if err := os.Mkdir(state, 0o000); err != nil {
		t.Fatal(err)
	}
	defer os.Chmod(state, 0o700)
	ok, out := setUpWith(t, code+" "+api.URL, settings.Settings{}, state, api.Client())
	if ok || out != saidNotRoot+"\n" || strings.Contains(out, "Already set up") {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("the code was sent")
	}
}
