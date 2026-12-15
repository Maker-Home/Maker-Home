package accesscheck

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
)

// pinnedStand is an HTTPS stand-in that answers the read of who is calling, with its certificate's
// fingerprint and a count of the requests that reach it.
func pinnedStand(t *testing.T) (*httptest.Server, string, *int) {
	t.Helper()
	reached := 0
	stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		reached++
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"name":"Front door","permissionsHeld":["access.access.check"],"hardware":{"id":"hw_1","state":"online"}}`))
	}))
	t.Cleanup(stand.Close)
	sum := sha256.Sum256(stand.Certificate().Raw)
	return stand, hex.EncodeToString(sum[:]), &reached
}

// pinningClient is the reader's own client: Transport, which trusts no certificate of a stand-in but by
// a pin.
func pinningClient() *http.Client {
	return &http.Client{Timeout: 2 * time.Second, Transport: &Transport{}}
}

const pinKeyText = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"

func TestACallPinningTheServersFingerprintTrustsItsCertificateAloneAndOneWithNoneChecksTheTrustStore(t *testing.T) {
	stand, fingerprint, reached := pinnedStand(t)
	keys := Keys{Version: "1.4.2", HTTP: pinningClient()}

	if err := keys.CheckKey(context.Background(), stand.URL, fingerprint, pinKeyText); err != nil {
		t.Fatalf("pinning its own fingerprint: %v", err)
	}
	if err := keys.CheckKey(context.Background(), stand.URL, "", pinKeyText); !errors.Is(err, core.ErrNotTrusted) {
		t.Fatalf("with no fingerprint, a certificate the trust store does not know: %v", err)
	}
	if *reached != 1 {
		t.Fatalf("the stand-in was reached %d times", *reached)
	}
}

func TestACertificateWhoseFingerprintIsNotThePinIsRefusedBeforeTheKeyIsSent(t *testing.T) {
	stand, fingerprint, reached := pinnedStand(t)
	keys := Keys{Version: "1.4.2", HTTP: pinningClient()}
	other := "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"
	for _, pin := range []string{other, fingerprint[:62], "not a fingerprint"} {
		if err := keys.CheckKey(context.Background(), stand.URL, pin, pinKeyText); !errors.Is(err, core.ErrNotTrusted) {
			t.Fatalf("pinning %q: %v", pin, err)
		}
	}
	if *reached != 0 {
		t.Fatalf("the stand-in was reached %d times", *reached)
	}
}

func TestAPinIsHeldEvenByAClientWhoseTransportDoesNotPin(t *testing.T) {
	stand, fingerprint, _ := pinnedStand(t)
	other := "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"
	trusting := Keys{Version: "1.4.2", HTTP: stand.Client()}
	if err := trusting.CheckKey(context.Background(), stand.URL, other, pinKeyText); !errors.Is(err, core.ErrNotTrusted) {
		t.Fatalf("a trusted certificate that is not the one pinned: %v", err)
	}
	if err := trusting.CheckKey(context.Background(), stand.URL, fingerprint, pinKeyText); err != nil {
		t.Fatalf("the one pinned: %v", err)
	}
}

func TestEachFingerprintsTransportIsMadeOnceAndKept(t *testing.T) {
	transport := &Transport{}
	pin := "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	if transport.pinning(pin) != transport.pinning(pin) {
		t.Fatal("a fingerprint's transport was made again, so its connections are not kept")
	}
}
