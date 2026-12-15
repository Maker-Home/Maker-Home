package endtoend

import (
	"crypto/sha256"
	"encoding/hex"
	"testing"
	"time"

	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// fingerprintOf is the SHA-256 of the stand-in's certificate, as the server's made key carries it.
func (r *rig) fingerprintOf() string {
	sum := sha256.Sum256(r.web.Certificate().Raw)
	return hex.EncodeToString(sum[:])
}

// wrongPin is a fingerprint of the right form that no certificate here has.
const wrongPin = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"

func TestAKeyThatCarriesTheServersFingerprintIsTakenByThePinAloneAndEveryLaterCallPinsIt(t *testing.T) {
	s := &settingUp{noServer: true, pinning: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	key := r.stand.SetUp()
	r.scan(keyNaming(key, r.web.URL))
	r.waitFor("not trusted with no fingerprint", func(st plugins.Status) bool { return st.Reason == "setUpNotTrusted" })
	if s.current() != "" || s.server(r) != "" {
		t.Fatal("a key with no fingerprint was taken from a server the trust store does not know")
	}
	r.waitFor("not set up again", func(st plugins.Status) bool { return st.Reason == "notSetUp" })
	r.scan(keyNaming(key, r.web.URL) + " " + r.fingerprintOf())
	r.waitForState(plugins.Ready)
	if s.current() != key || s.server(r) != r.web.URL || s.pinned() != r.fingerprintOf() {
		t.Fatalf("the key saved %v, server %q, pin kept %v", s.current() == key, s.server(r), s.pinned() == r.fingerprintOf())
	}
	r.restart()
	r.waitForState(plugins.Ready)
	r.scan("member-one")
	r.waitForState(plugins.Allowed)
	if r.stand.Checks() != 1 {
		t.Fatalf("checks %d after a restart, which pins the kept fingerprint", r.stand.Checks())
	}
	r.neverShown(s, key)
}

func TestACertificateWhoseFingerprintIsNotThePinIsNeverSentTheKey(t *testing.T) {
	s := &settingUp{noServer: true, pinning: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	key := r.stand.SetUp()
	r.scan(keyNaming(key, r.web.URL) + " " + wrongPin)
	refused := r.waitFor("not trusted", func(st plugins.Status) bool { return st.Reason == "setUpNotTrusted" })
	if refused.Line1 != "Server not trusted" || refused.Line2 != "Check the address, or tell an admin" || refused.State != plugins.Refused {
		t.Fatalf("shown %+v", refused)
	}
	if r.calls.Load() != 0 || s.current() != "" || s.server(r) != "" {
		t.Fatalf("the stand-in was reached %d times, server %q", r.calls.Load(), s.server(r))
	}
	r.neverShown(s, key)
}

func TestACallLaterPinningAnotherFingerprintReachesNothing(t *testing.T) {
	s := &settingUp{noServer: true, pinning: true}
	r := start(t, standin.Options{Seconds: 1}, "", "", s.rig)
	r.waitForState(plugins.NotSetUp)
	r.scan(keyNaming(r.stand.SetUp(), r.web.URL) + " " + r.fingerprintOf())
	r.waitForState(plugins.Ready)
	r.restartWith(func() {
		s.mu.Lock()
		s.pin = wrongPin
		s.mu.Unlock()
	})
	before := r.calls.Load()
	r.scan("member-one")
	if r.latchOnWithin(500*time.Millisecond) || r.calls.Load() != before || r.stand.Checks() != 0 {
		t.Fatalf("a call pinning another fingerprint reached the stand-in %d times, checks %d", r.calls.Load()-before, r.stand.Checks())
	}
}
