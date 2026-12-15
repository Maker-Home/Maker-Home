package main

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
	"makerhome/referenceRTSPBarcodeReader/internal/server"
	"makerhome/referenceRTSPBarcodeReader/internal/settings"
)

// wrongPin is a fingerprint of the right form that no certificate here has.
const wrongPin = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"

// fingerprintOf is the SHA-256 of the stand-in server's certificate, as the Hardware page shows it.
func fingerprintOf(api *apitest.API) string {
	sum := sha256.Sum256(api.Certificate().Raw)
	return hex.EncodeToString(sum[:])
}

// pinning is the program's own client, which trusts the stand-in's certificate only by a pin.
func pinning() *http.Client {
	return &http.Client{Timeout: 2 * time.Second, Transport: &server.Transport{}}
}

func TestSetUpWithTheFingerprintPinsItKeepsItWithTheServerAndEveryLaterCallPinsIt(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	pin := fingerprintOf(api)
	if ok, out := setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, pinning()); ok || strings.TrimSpace(out) != saidNotTrusted {
		t.Fatalf("with no fingerprint, a certificate the trust store does not know answered %v %q", ok, out)
	}
	ok, out := setUpWith(t, frontKey+" "+api.URL+" "+pin, settings.Settings{}, state, pinning())
	if !ok {
		t.Fatalf("answered %q", out)
	}
	if kept, _ := os.ReadFile(filepath.Join(state, serverFile)); string(kept) != api.URL+" "+pin+"\n" {
		t.Fatalf("the server file holds %q", kept)
	}
	if ok, out := setUpWith(t, backKey, settings.Settings{}, state, pinning()); !ok {
		t.Fatalf("a second camera's bare key, at the pinned server: %q", out)
	}
	address, kept, err := home{state: state}.server()
	if err != nil || address != api.URL || kept != pin {
		t.Fatalf("after set-up: %q pinning %q, %v", address, kept, err)
	}
	caller, err := server.New(address, frontKey, version, pinning())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := caller.Pinned(kept).Current(context.Background()); err != nil {
		t.Fatalf("a later call pinning the kept fingerprint: %v", err)
	}
	before := len(api.Sent("/api/v1/integrationKeys/current"))
	if _, err := caller.Pinned(wrongPin).Current(context.Background()); !errors.Is(err, server.ErrNotTrusted) || len(api.Sent("/api/v1/integrationKeys/current")) != before {
		t.Fatalf("a call pinning another fingerprint: %v", err)
	}
	noKeyShown(t, out, state)
}

func TestSetUpWhoseCertificateIsNotTheFingerprintTypedSendsNothing(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	if ok, out := setUpWith(t, frontKey+" "+api.URL+" "+wrongPin, settings.Settings{}, state, pinning()); ok || strings.TrimSpace(out) != saidNotTrusted {
		t.Fatalf("answered %v %q", ok, out)
	}
	if len(api.Sent("/api/v1/integrationKeys/current")) != 0 || keyFile(state, frontID) != "" {
		t.Fatal("a certificate that is not the one pinned was sent the key, or it was kept")
	}
}

func TestTheSameServerWithAnotherFingerprintIsAnotherServerAndAFingerprintNotReadIsNotAKey(t *testing.T) {
	api := standIn(t)
	state := t.TempDir()
	if err := os.WriteFile(filepath.Join(state, serverFile), []byte(api.URL+" "+fingerprintOf(api)+"\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if ok, out := setUpWith(t, frontKey+" "+api.URL+" "+wrongPin, settings.Settings{}, state, pinning()); ok || strings.TrimSpace(out) != saidWrongServer {
		t.Fatalf("another fingerprint answered %v %q", ok, out)
	}
	if ok, out := setUpWith(t, frontKey+" "+api.URL+" "+wrongPin[2:], settings.Settings{}, state, pinning()); ok || strings.TrimSpace(out) != saidNotAKey {
		t.Fatalf("a fingerprint not read answered %v %q", ok, out)
	}
	if len(api.Sent("/api/v1/integrationKeys/current")) != 0 {
		t.Fatal("a key was sent")
	}
	fixed := settings.Settings{Server: api.URL, ServerCertificateFingerprint: fingerprintOf(api)}
	if ok, out := setUpWith(t, frontKey, fixed, t.TempDir(), pinning()); !ok {
		t.Fatalf("a server fixed in the settings with its fingerprint: %q", out)
	}
}
