package main

import (
	"bytes"
	"errors"
	"log/slog"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"makerhome/referenceReader/internal/wifi"
)

func TestTheFileIsReadOnceAndRemoved(t *testing.T) {
	path := filepath.Join(t.TempDir(), wifi.Pending)
	text, _ := wifi.Network{SSID: "Shop", Security: wifi.WPA, Password: "password1"}.Encode()
	if err := os.WriteFile(path, text, 0o600); err != nil {
		t.Fatal(err)
	}
	n, err := take(path)
	if err != nil || n.SSID != "Shop" {
		t.Fatalf("took %+v %v", n, err)
	}
	if _, err := os.Stat(path); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("the file was left")
	}
}

func TestALinkIsNeverFollowedAndIsRemoved(t *testing.T) {
	folder := t.TempDir()
	other := filepath.Join(folder, "other")
	text, _ := wifi.Network{SSID: "Shop", Security: wifi.WPA, Password: "password1"}.Encode()
	os.WriteFile(other, text, 0o600)
	path := filepath.Join(folder, wifi.Pending)
	if err := os.Symlink(other, path); err != nil {
		t.Fatal(err)
	}
	if _, err := take(path); err == nil {
		t.Fatal("a link was followed")
	}
	if _, err := os.Lstat(path); !errors.Is(err, os.ErrNotExist) {
		t.Fatal("the link was left")
	}
}

func TestJoiningReplacesTheProfileAndAnUpThatFailsStillSavesIt(t *testing.T) {
	var calls [][]string
	run := func(arguments ...string) (string, error) {
		calls = append(calls, arguments)
		if arguments[1] == "up" {
			return "no network with SSID found", errors.New("exit status 10")
		}
		return "", nil
	}
	logged := &bytes.Buffer{}
	n := wifi.Network{SSID: "Shop", Security: wifi.WPA, Password: "password1"}
	if err := join(n, "", run, slog.New(slog.NewTextHandler(logged, nil))); err != nil {
		t.Fatal(err)
	}
	if len(calls) != 3 || !slices.Equal(calls[0], []string{"connection", "delete", "id", wifi.Profile}) || calls[1][1] != "add" || calls[2][1] != "up" {
		t.Fatalf("called %q", calls)
	}
	if strings.Contains(logged.String(), "password1") {
		t.Fatal("the password was logged")
	}
}

func TestAPasswordIsTakenOutOfWhatNmcliSaid(t *testing.T) {
	if got := hide("bad key password1 here", "password1"); strings.Contains(got, "password1") {
		t.Fatalf("got %q", got)
	}
}
