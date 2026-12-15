package core

import (
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// benchPin and otherPin are fingerprints of the form a key carries. Neither is a real certificate's.
const (
	benchPin = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	otherPin = "fedcba9876543210fedcba9876543210fedcba9876543210fedcba9876543210"
)

func TestAScannedKeyMayCarryItsServersFingerprintAfterTheAddressAndBeforeTheWifiCode(t *testing.T) {
	for _, c := range []struct {
		scan, server, pin, network string
	}{
		{goodKey + " " + otherServer + " " + benchPin, otherServer, benchPin, ""},
		{goodKey + " " + otherServer + " " + strings.ToUpper(benchPin), otherServer, benchPin, ""},
		{goodKey + " " + otherServer + " " + benchPin + " " + shopWifi, otherServer, benchPin, shopWifi},
		{goodKey + " " + otherServer + " " + shopWifi, otherServer, "", shopWifi},
		{goodKey + " " + otherServer, otherServer, "", ""},
	} {
		what, key, server, pin, network := readScan(c.scan)
		if what != aKey || key != goodKey || server != c.server || pin != c.pin || network != c.network {
			t.Errorf("a scan of %d characters read as %v, server %q, pin %q, network read %v", len(c.scan), what, server, pin, network == c.network)
		}
	}
	for _, bad := range []string{
		goodKey + " " + otherServer + " " + benchPin[1:],
		goodKey + " " + otherServer + " " + benchPin + "0",
		goodKey + " " + otherServer + " " + benchPin[1:] + "g",
		goodKey + " " + otherServer + " " + benchPin + " extra",
		goodKey + " " + otherServer + " " + benchPin + " " + benchPin,
		goodKey + " " + benchPin,
		goodKey + " " + otherServer + "  " + benchPin,
	} {
		if what, _, _, _, _ := readScan(bad); what != aBadKey {
			t.Errorf("a scan of %d characters with a fingerprint that is not one read as %v", len(bad), what)
		}
	}
}

func TestAFingerprintThatIsNot64HexadecimalCharactersIsAKeyNotRead(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.server = ""
	b.start()
	b.scan(goodKey + " " + otherServer + " " + benchPin[2:])
	if line1, line2 := b.lines(); len(taker.keys) != 0 || len(*saved) != 0 || line1 != "Key not read" || line2 != "Scan the key again" {
		t.Fatalf("checked %d, saved %d, shown %+v", len(taker.keys), len(*saved), b.last())
	}
}

func TestAKeyThatCarriesAFingerprintIsCheckedPinningItAndTheFingerprintIsKeptWithItsServer(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.server = ""
	b.start()
	b.scan(goodKey + " " + otherServer + " " + benchPin)
	if len(taker.keys) != 1 || taker.servers[0] != otherServer || taker.pins[0] != benchPin {
		t.Fatalf("checked %d at %q pinning %q", len(taker.keys), taker.servers, taker.pins)
	}
	if len(*saved) != 1 || b.server != otherServer || b.pin != benchPin || b.state() != plugins.Ready {
		t.Fatalf("saved %d, server %q, pin %q, shown %+v", len(*saved), b.server, b.pin, b.last())
	}
}

func TestAKeyWithNoFingerprintIsCheckedAgainstTheTrustStoreAndABareKeyPinsTheReadersOwn(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.server = ""
	b.start()
	b.scan(goodKey + " " + otherServer)
	if len(taker.pins) != 1 || taker.pins[0] != "" || b.pin != "" {
		t.Fatalf("a key with no fingerprint pinned %q, and kept %q", taker.pins, b.pin)
	}

	pinned, keys, _, _ := keyBench(t)
	pinned.server, pinned.pin = otherServer, benchPin
	pinned.start()
	pinned.scan(goodKey)
	if len(keys.keys) != 1 || keys.servers[0] != otherServer || keys.pins[0] != benchPin || pinned.state() != plugins.Ready {
		t.Fatalf("a bare key at a pinned reader: checked %d at %q pinning %q, shown %+v", len(keys.keys), keys.servers, keys.pins, pinned.last())
	}
}

func TestAMismatchedCertificateIsRefusedAsAServerNotTrusted(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.server = ""
	taker.err = ErrNotTrusted
	b.start()
	b.scan(goodKey + " " + otherServer + " " + benchPin)
	if line1, line2 := b.lines(); len(*saved) != 0 || b.server != "" || b.pin != "" || line1 != "Server not trusted" || line2 != "Check the address, or tell an admin" {
		t.Fatalf("saved %d, server %q, pin %q, shown %+v", len(*saved), b.server, b.pin, b.last())
	}
}

func TestAfterTheHourTheSameAddressWithAnotherFingerprintIsAnotherServer(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.server, b.pin = otherServer, benchPin
	b.start()
	b.scan(goodKey + " " + otherServer + " " + otherPin)
	if line1, _ := b.lines(); len(taker.keys) != 0 || len(*saved) != 0 || line1 != "Wrong server" || b.pin != benchPin {
		t.Fatalf("checked %d, saved %d, pin %q, shown %+v", len(taker.keys), len(*saved), b.pin, b.last())
	}
	b.after(10 * time.Second)
	b.scan(goodKey + " " + otherServer + " " + benchPin)
	if len(taker.keys) != 1 || taker.pins[0] != benchPin || b.state() != plugins.Ready {
		t.Fatalf("its own server and fingerprint: checked %d pinning %q, shown %+v", len(taker.keys), taker.pins, b.last())
	}
}

func TestInTheFirstHourAReplacedCertificateIsTakenWithItsKey(t *testing.T) {
	b, taker, takings, _ := inFirstHour(t)
	b.server, b.pin = benchServer, benchPin
	b.scan(otherKey + " " + benchServer + " " + otherPin)
	if len(taker.keys) != 1 || taker.servers[0] != benchServer || taker.pins[0] != otherPin {
		t.Fatalf("checked %d at %q pinning %q", len(taker.keys), taker.servers, taker.pins)
	}
	if len(*takings) != 1 || (*takings)[0] != (taking{benchServer, true, otherPin}) || b.pin != otherPin {
		t.Fatalf("taken %+v, pin %q", *takings, b.pin)
	}
}
