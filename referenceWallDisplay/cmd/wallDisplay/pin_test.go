package main

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"os"
	"path/filepath"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/server"
	"makerhome/referenceWallDisplay/internal/settings"
)

// wrongPin is a fingerprint of the right form that no certificate here has.
const wrongPin = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"

// fingerprintOf is the SHA-256 of the stand-in server's certificate, as the Hardware page shows it.
func fingerprintOf(api *apitest.API) string {
	sum := sha256.Sum256(api.Certificate().Raw)
	return hex.EncodeToString(sum[:])
}

// pinning is the display's own client, which trusts the stand-in's certificate only by a pin.
func pinning() *http.Client {
	return &http.Client{Timeout: 2 * time.Second, Transport: &server.Transport{}}
}

func TestSetUpWithTheFingerprintPinsItKeepsItWithTheServerAndEveryLaterCallPinsIt(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := t.TempDir()
	pin := fingerprintOf(api)
	if ok, out := setUpWith(t, typedKey+" "+api.URL, settings.Settings{}, state, pinning()); ok || out != saidNotTrusted+"\n" {
		t.Fatalf("with no fingerprint, a certificate the trust store does not know answered %v %q", ok, out)
	}
	ok, out := setUpWith(t, typedKey+" "+api.URL+" "+pin, settings.Settings{}, state, pinning())
	if !ok {
		t.Fatalf("answered %q", out)
	}
	if kept, _ := os.ReadFile(filepath.Join(state, "server")); string(kept) != api.URL+" "+pin+"\n" {
		t.Fatalf("the server file holds %q", kept)
	}
	h := home{state: state}
	address, key, kept, err := h.current()
	if err != nil || address != api.URL || key != typedKey || kept != pin {
		t.Fatalf("after set-up: %q, the key %v, pin %q, %v", address, key == typedKey, kept, err)
	}
	caller, err := server.New(address, key, version, pinning())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := caller.Pinned(kept).Current(context.Background()); err != nil {
		t.Fatalf("a later call pinning the kept fingerprint: %v", err)
	}
	before := len(api.Requests)
	if _, err := caller.Pinned(wrongPin).Current(context.Background()); !errors.Is(err, server.ErrNotTrusted) || len(api.Requests) != before {
		t.Fatalf("a call pinning another fingerprint: %v, reached %d times", err, len(api.Requests)-before)
	}
	noKeyShown(t, out, state)
}

func TestSetUpWhoseCertificateIsNotTheFingerprintTypedSendsNothing(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := t.TempDir()
	if ok, out := setUpWith(t, typedKey+" "+api.URL+" "+wrongPin, settings.Settings{}, state, pinning()); ok || out != saidNotTrusted+"\n" {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("a certificate that is not the one pinned was sent the key")
	}
	if entries, _ := os.ReadDir(state); len(entries) != 0 {
		t.Fatalf("kept %d files", len(entries))
	}
}

func TestTheSameServerWithAnotherFingerprintIsAnotherServerAndAFingerprintNotReadIsNotAKey(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	state := holding(t, "", api.URL+" "+fingerprintOf(api))
	if ok, out := setUpWith(t, typedKey+" "+api.URL+" "+wrongPin, settings.Settings{}, state, pinning()); ok || out != saidWrongServer+"\n" {
		t.Fatalf("another fingerprint answered %v %q", ok, out)
	}
	if ok, out := setUpWith(t, typedKey+" "+api.URL+" "+wrongPin[2:], settings.Settings{}, state, pinning()); ok || out != saidNotAKey+"\n" {
		t.Fatalf("a fingerprint not read answered %v %q", ok, out)
	}
	if len(api.Requests) != 0 {
		t.Fatal("a key was sent")
	}
	if ok, out := setUpWith(t, typedKey, settings.Settings{}, state, pinning()); !ok {
		t.Fatalf("a bare key at a pinned server answered %q", out)
	}
}

func TestAServerFixedInTheSettingsIsPinnedByTheFingerprintTheyFix(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	fixed := settings.Settings{Server: api.URL, ServerCertificateFingerprint: fingerprintOf(api)}
	if ok, out := setUpWith(t, typedKey, fixed, t.TempDir(), pinning()); !ok {
		t.Fatalf("answered %q", out)
	}
}
