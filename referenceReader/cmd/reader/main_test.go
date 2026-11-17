package main

import (
	"errors"
	"io/fs"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"makerhome/referenceReader/internal/core"
)

func TestTheKeyLoadedByHandComesFirstAndARefusedKeyIsPassedOver(t *testing.T) {
	folder := t.TempDir()
	byHand, saved := filepath.Join(folder, "etc", "key"), filepath.Join(folder, "state", "key")
	k := &keys{files: []string{byHand, saved}, saved: saved}
	if _, err := k.current(); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with no key: %v", err)
	}
	if err := k.save("from-a-code"); err != nil {
		t.Fatal(err)
	}
	info, err := os.Stat(saved)
	if err != nil || info.Mode().Perm() != 0o400 {
		t.Fatalf("the saved key's mode is %v: %v", info.Mode(), err)
	}
	if key, _ := k.current(); key != "from-a-code" {
		t.Fatalf("the saved key was not found: %q", key)
	}
	if err := os.MkdirAll(filepath.Dir(byHand), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(byHand, []byte("by-hand\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(); key != "by-hand" {
		t.Fatalf("the key loaded by hand did not come first: %q", key)
	}
	k.refused()
	if key, _ := k.current(); key != "from-a-code" {
		t.Fatalf("a refused key loaded by hand was given again: %q", key)
	}
	k.refused()
	if _, err := os.Stat(saved); err == nil {
		t.Fatal("a refused saved key was kept")
	}
	if _, err := k.current(); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with both keys refused: %v", err)
	}
	if err := k.save("a-second-code"); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(); key != "a-second-code" {
		t.Fatalf("a new saved key over a refused one: %q", key)
	}
}

func TestALearnedServerIsKeptInTheReadersFolderAndTheSettingsServerWins(t *testing.T) {
	state := t.TempDir()
	learned := home{file: filepath.Join(state, serverFile)}
	if learned.server() != "" {
		t.Fatalf("with nothing learned: %q", learned.server())
	}
	if _, err := learned.connectTo(); !errors.Is(err, core.ErrNoServer) {
		t.Fatalf("with no server: %v", err)
	}
	if err := learned.learn("https://192.0.2.1:8443"); err != nil {
		t.Fatal(err)
	}
	info, err := os.Stat(learned.file)
	if err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("the server's file: %v, %v", info, err)
	}
	if again := (home{file: filepath.Join(state, serverFile)}); again.server() != "https://192.0.2.1:8443" {
		t.Fatalf("after a restart: %q", again.server())
	}
	if fixed := (home{fixed: "https://members.example.org", file: learned.file}); fixed.server() != "https://members.example.org" {
		t.Fatalf("the settings' server did not win: %q", fixed.server())
	}
	if err := learned.learn("https://192.0.2.1:8443/path"); err == nil {
		t.Fatal("a server with a path was kept")
	}
	if err := os.WriteFile(learned.file, []byte("not an address\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if learned.server() != core.ServerUnreadable {
		t.Fatalf("a file that is no address: %q", learned.server())
	}
	if _, err := learned.connectTo(); err == nil || errors.Is(err, core.ErrNoServer) {
		t.Fatalf("a file that is no address: %v", err)
	}
}

// installed is a reader's folders as the install leaves them, with a key a code brought and a server
// it learned, and the settings file's path.
func installed(t *testing.T, settings string) (string, string) {
	t.Helper()
	etc, state := filepath.Join(t.TempDir(), "etc"), filepath.Join(t.TempDir(), "state")
	files := map[string]string{
		filepath.Join(etc, "settings.json"):                settings,
		filepath.Join(etc, "release.pub"):                  "the release key",
		filepath.Join(state, keyFile):                      "mhk_fromTheCode\n",
		filepath.Join(state, serverFile):                   "https://192.0.2.1:8443\n",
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
	want := "reset: cleared the key a set-up code brought, " + filepath.Join(state, keyFile) + "\n" +
		"reset: cleared the server it had learned, https://192.0.2.1:8443\n" +
		"reset: it now takes the server named by the first set-up code it is shown\n" +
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
	if !strings.Contains(said.String(), "reset: there was no key from a set-up code to clear\n") || !strings.Contains(said.String(), "reset: it had learned no server\n") ||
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
