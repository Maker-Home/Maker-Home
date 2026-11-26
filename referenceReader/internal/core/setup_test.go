package core

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

// fakeKeys is the server's side of checking a scanned key: the read of who is calling with it.
type fakeKeys struct {
	keys    []string
	servers []string
	err     error
}

func (f *fakeKeys) CheckKey(_ context.Context, server, key string) error {
	f.keys = append(f.keys, key)
	f.servers = append(f.servers, server)
	return f.err
}

// goodKey, otherKey and thirdKey are keys of the server's form. None is a real one.
const (
	goodKey  = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	otherKey = "mhk_ZyXwVuTs9876_9876543210zyxwvutsrqZYXWVUTSRQ98"
	thirdKey = "mhk_Mm00Nn11Pp22_mmmmmmmmmmnnnnnnnnnnpppppppppp00"
)

// keyBench is a reader with no key and no screen, which saves a key it takes, with the server it
// learned where it learned one, and keeps its log.
func keyBench(t *testing.T) (*bench, *fakeKeys, *[]string, *bytes.Buffer) {
	b := newBench(t)
	b.hasKey = false
	taker := &fakeKeys{}
	saved := &[]string{}
	logged := &bytes.Buffer{}
	b.machine.o.Log = slog.New(slog.NewTextHandler(logged, nil))
	b.machine.o.TakeKey = taker
	b.machine.o.SaveKey = func(key, server string, _ bool) error {
		*saved = append(*saved, key)
		b.hasKey = true
		if server != "" {
			b.server = server
		}
		return nil
	}
	return b, taker, saved, logged
}

// noKeyShown fails where a key reached the access check, the log or anything the reader showed. It
// never names the key or prints the log.
func noKeyShown(t *testing.T, b *bench, logged *bytes.Buffer, keys ...string) {
	t.Helper()
	for _, key := range keys {
		if strings.Contains(logged.String(), key) {
			t.Fatal("the log holds a key")
		}
		for _, sent := range b.checker.started {
			if strings.Contains(sent, key) {
				t.Fatal("a key was sent to the access check")
			}
		}
		for _, shown := range b.shown {
			if strings.Contains(fmt.Sprintf("%+v", shown), key) {
				t.Fatal("a key was shown")
			}
		}
	}
}

func TestAKeyIsToldFromACredentialByItsForm(t *testing.T) {
	for scan, want := range map[string]scanType{
		goodKey:  aKey,
		otherKey: aKey,
		"mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ0":   aBadKey,
		"mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ012": aBadKey,
		"mhk_AbCdEfGh123_0123456789abcdefghijABCDEFGHIJ012":  aBadKey,
		"mhk_AbCdEfGh1234-0123456789abcdefghijABCDEFGHIJ01":  aBadKey,
		"mhk_AbCdEfGh1234_0123456789abcdefghij-BCDEFGHIJ01":  aBadKey,
		"mhk_AbCdEfGh1234_": aBadKey,
		"mhk_":              aBadKey,
		"mhk_7KQM3XWDP2HN":  aBadKey,
		" " + goodKey:       aCredential,
		"MHK_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01": aCredential,
		"abc_7KQM3XWDP2HN": aCredential,
		"member":           aCredential,
		"mb.v1.one":        aCredential,

		goodKey + " https://members.example.org":            aKey,
		goodKey + " https://192.0.2.1:8443/":               aKey,
		goodKey + " ":                                       aBadKey,
		goodKey + "  https://members.example.org":           aBadKey,
		goodKey + "\thttps://members.example.org":           aBadKey,
		goodKey + " http://members.example.org":             aBadKey,
		goodKey + " https://members.example.org extra":      aBadKey,
		"mhk_AbCdEfGh1234_0123 https://members.example.org": aBadKey,
	} {
		if got, _, _, _ := readScan(scan); got != want {
			t.Errorf("scan %d characters long beginning %q is %v, not %v", len(scan), scan[:min(len(scan), 8)], got, want)
		}
	}
	if what, key, server, _ := readScan(goodKey + " https://192.0.2.1:8443"); what != aKey || key != goodKey || server != "https://192.0.2.1:8443" {
		t.Fatalf("a key with an address read as %v, the key read %v, the server %q", what, key == goodKey, server)
	}
	if what, key, server, _ := readScan(goodKey); what != aKey || key != goodKey || server != "" {
		t.Fatalf("a bare key read as %v, the key read %v, the server %q", what, key == goodKey, server)
	}
}

func TestAServersAddressInAKeyIsHttpsAHostAndAPortAndNothingMore(t *testing.T) {
	for _, good := range []string{
		"https://members.example.org", "https://members.example.org/", "https://Members.Example.ORG",
		"https://localhost:8443", "https://192.0.2.1", "https://192.0.2.1:8443/", "https://[fd00::5]:8443",
		"https://[::1]", "https://a-b.c-d.example", "HTTPS://members.example.org", "https://x:65535",
	} {
		if _, err := ServerAddress(good); err != nil {
			t.Errorf("%q was refused: %v", good, err)
		}
	}
	for _, bad := range []string{
		"", "members.example.org", "http://members.example.org", "ftp://members.example.org", "https://",
		"https://members.example.org/path", "https://members.example.org//", "https://members.example.org/?",
		"https://members.example.org?x=1", "https://members.example.org#top", "https://user@members.example.org",
		"https://user:pass@members.example.org", "https://members.example.org:", "https://members.example.org:0",
		"https://members.example.org:65536", "https://members.example.org:08443", "https://members.example.org:port",
		"https://fd00::5", "https://[fd00::5", "https://[192.0.2.1]", "https://[fe80::1%25eth0]", "https://-x.example.org",
		"https://x-.example.org", "https://x..example.org", "https://x.example.org.", "https://x_y.example.org",
		"https://10.0.0", "https://010.0.0.5", "https://300.1.1.1", "https://members.example.org\\x",
		"https:// members.example.org", "https://members.example.org/%2e", "https:members.example.org",
		"https://" + strings.Repeat("a", 64) + ".example.org",
	} {
		if _, err := ServerAddress(bad); err == nil {
			t.Errorf("%q was taken", bad)
		}
	}
}

func TestTwoAddressesAreTheSameServerByTheirSchemeHostAndPort(t *testing.T) {
	for _, same := range [][2]string{
		{"https://members.example.org", "https://members.example.org/"},
		{"https://Members.Example.org", "https://members.example.ORG"},
		{"https://members.example.org", "https://members.example.org:443"},
		{"HTTPS://members.example.org", "https://members.example.org"},
		{"https://[FD00::5]:8443", "https://[fd00:0::5]:8443"},
		{"https://members.example.org/api", "https://members.example.org"},
	} {
		if !SameServer(same[0], same[1]) || !SameServer(same[1], same[0]) {
			t.Errorf("%q and %q are not the same", same[0], same[1])
		}
	}
	for _, other := range [][2]string{
		{"https://members.example.org", "https://members.example.org:8443"},
		{"https://members.example.org", "http://members.example.org"},
		{"https://members.example.org", "https://www.members.example.org"},
		{"https://192.0.2.1", "https://192.0.2.1"},
		{"https://localhost:8443", "https://127.0.0.1:8443"},
		{"https://members.example.org", ""},
		{"", ""},
		{ServerUnreadable, ServerUnreadable},
	} {
		if SameServer(other[0], other[1]) {
			t.Errorf("%q and %q are the same", other[0], other[1])
		}
	}
}

func TestAReaderWithNoKeyTakesAScannedKeyAndIsReady(t *testing.T) {
	b, taker, saved, logged := keyBench(t)
	b.start()
	if b.state() != plugins.NotSetUp || b.last().Line2 != setUpWords || b.last().Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", b.last())
	}
	if b.checker.stateCalls != 0 {
		t.Fatal("a reader with no key asked the server")
	}
	b.scan(goodKey)
	if len(taker.keys) != 1 || taker.keys[0] != goodKey || taker.servers[0] != benchServer {
		t.Fatalf("checked %d keys, at %q", len(taker.keys), taker.servers)
	}
	if len(*saved) != 1 || (*saved)[0] != goodKey || b.state() != plugins.Ready || b.checker.stateCalls != 1 {
		t.Fatalf("saved %d keys, shown %+v, state read %d times", len(*saved), b.last(), b.checker.stateCalls)
	}
	if b.latch.on {
		t.Fatal("the latch went on")
	}
	noKeyShown(t, b, logged, goodKey)
	b.scan("member")
	if len(b.checker.started) != 1 || b.checker.started[0] != "member" {
		t.Fatalf("the reader set up did not check a scan: %+v", b.last())
	}
}

func TestAKeyTheServerDoesNotTakeSaysSoOnceAndIsNotTriedAgain(t *testing.T) {
	for _, c := range []struct {
		err     error
		address string
		line1   string
		line2   string
	}{
		{fmt.Errorf("401 noCredential: %w", ErrKeyRefused), "192.0.2.1", "Key not good", "Ask for the key to be shown again on the Hardware page"},
		{fmt.Errorf("403 addressNotAllowed: %w", ErrAddressNotAllowed), "192.0.2.1", "Key not taken", "Not on the building's network: check its network"},
		{fmt.Errorf("429: %w", ErrOverLimit), "192.0.2.1", "Too many tries", "Wait a minute, then scan the key again"},
		{fmt.Errorf("x509: %w", ErrClockNotSet), "192.0.2.1", "Not ready yet", "Waiting for the clock: scan again in a minute"},
		{fmt.Errorf("x509: unknown authority: %w", ErrNotTrusted), "192.0.2.1", "Server not trusted", "Check the address, or tell an admin"},
		{fmt.Errorf("302: %w", ErrRedirected), "192.0.2.1", "Key not taken", "The server sent it elsewhere: check the address"},
		{errors.New("connection refused"), "192.0.2.1", "Server not reached", "Scan the key again in a minute"},
		{errors.New("no route"), NoNetwork, "Server not reached", "No network: check the cable or Wi-Fi"},
		{fmt.Errorf("403 addressBlocked: %w", ErrAddressBlocked), "192.0.2.1", "Key not taken", "Ask for the key to be shown again, or tell an admin"},
		{fmt.Errorf("503: %w", errors.New("the server answered 503")), "192.0.2.1", "Server not reached", "Scan the key again in a minute"},
		{fmt.Errorf("reading the server's answer: %w", ErrAnswerUnreadable), "192.0.2.1", "Key not taken", "The server's answer could not be read: tell an admin"},
	} {
		b, taker, saved, logged := keyBench(t)
		b.address = c.address
		taker.err = c.err
		b.start()
		lasting := b.last()
		b.scan(goodKey)
		if line1, line2 := b.lines(); line1 != c.line1 || line2 != c.line2 || b.state() != plugins.Refused || !b.last().SetUp {
			t.Fatalf("%v: shown %+v", c.err, b.last())
		}
		for range 10 {
			b.after(10 * time.Second)
		}
		if len(taker.keys) != 1 || len(*saved) != 0 || b.last() != lasting || b.checker.stateCalls != 0 || len(b.checker.started) != 0 || b.latch.on {
			t.Fatalf("%v: checked %d times, saved %d, shown %+v", c.err, len(taker.keys), len(*saved), b.last())
		}
		noKeyShown(t, b, logged, goodKey)
	}
}

func TestAScanThatBeginsAsAKeyAndIsNotOneIsSentNowhere(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.start()
	b.scan("mhk_AbCdEfGh1234_0123")
	if len(taker.keys) != 0 || b.last().Line1 != "Key not read" || b.last().Line2 != "Scan the key again" {
		t.Fatalf("checked %d keys, shown %+v", len(taker.keys), b.last())
	}
	b2 := newBench(t)
	b2.start()
	b2.scan("mhk_0000")
	if len(b2.checker.started) != 0 || b2.last().Line1 != "Key not read" {
		t.Fatalf("a reader set up sent %d checks, shown %+v", len(b2.checker.started), b2.last())
	}
}

func TestAReaderWhoseKeyWorksNeverTakesAKey(t *testing.T) {
	b, taker, saved, logged := keyBench(t)
	b.hasKey = true
	b.start()
	b.scan(goodKey)
	if len(taker.keys) != 0 || len(*saved) != 0 || b.latch.on {
		t.Fatalf("checked %d keys, saved %d", len(taker.keys), len(*saved))
	}
	if line1, line2 := b.lines(); line1 != "Set-up is closed" || line2 != "Turn the reader off and on, then scan the key within an hour" || b.state() != plugins.Refused {
		t.Fatalf("shown %+v", b.last())
	}
	noKeyShown(t, b, logged, goodKey)
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestInADemonstrationAKeyChangesNothing(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	taker := &fakeKeys{}
	logged := &bytes.Buffer{}
	b.machine.o.Log = slog.New(slog.NewTextHandler(logged, nil))
	b.machine.o.TakeKey = taker
	from := len(b.shown)
	b.scan(goodKey)
	if len(taker.keys) != 0 || len(b.checker.started) != 0 || b.latch.on || b.last().Line1 != "Set-up is closed" {
		t.Fatalf("checked %d keys, sent %d checks, shown %+v", len(taker.keys), len(b.checker.started), b.last())
	}
	noKeyShown(t, b, logged, goodKey)
	b.marked(t, from, "frontDoor")
	b.after(10 * time.Second)
	if b.last().Demonstration != "frontDoor" || b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestAReaderWhoseKeyIsRefusedIsNotSetUpAndTakesANewKey(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.hasKey = true
	refused := 0
	b.machine.o.KeyRefused = func() { refused++; b.hasKey = false }
	b.start()
	b.checker.stateErr = ErrKeyRefused
	b.after(60 * time.Second)
	if refused != 1 || b.state() != plugins.NotSetUp || b.last().Line2 != keyRefusedWords {
		t.Fatalf("refused %d, shown %+v", refused, b.last())
	}
	b.checker.stateErr = nil
	b.after(5 * time.Second)
	b.scan(otherKey)
	if len(taker.keys) != 1 || len(*saved) != 1 || (*saved)[0] != otherKey || b.state() != plugins.Ready {
		t.Fatalf("checked %d keys, saved %d, shown %+v", len(taker.keys), len(*saved), b.last())
	}
}

func TestAKeyThatCannotBeSavedLeavesTheReaderNotSetUpAndSaysSo(t *testing.T) {
	b, _, _, _ := keyBench(t)
	b.machine.o.SaveKey = func(string, string, bool) error { return errors.New("read-only file system") }
	b.start()
	b.scan(goodKey)
	if b.last().Line1 != "Key not saved" || b.state() != plugins.Refused || b.machine.checker != nil {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestThePlaceTheServerNamesIsCarriedToTheWaitingScreen(t *testing.T) {
	b := newBench(t)
	b.checker.place = "Wood Shop"
	b.start()
	if b.last().Place != "Wood Shop" || b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.place = ""
	b.after(60 * time.Second)
	if b.last().Place != "" {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestACallFromOutsideTheBuildingsNetworkKeepsTheKeyIsOutOfOrderAndComesBackByItself(t *testing.T) {
	b := newBench(t)
	refused := 0
	b.machine.o.KeyRefused = func() { refused++ }
	b.start()
	b.checker.stateErr = fmt.Errorf("403 addressNotAllowed: %w", ErrAddressNotAllowed)
	b.after(60 * time.Second)
	if line1, line2 := b.lines(); b.state() != plugins.Fault || line1 != "Out of order" || line2 != "Not on the building's network: check its network" {
		t.Fatalf("shown %+v", b.last())
	}
	if refused != 0 || b.machine.checker == nil {
		t.Fatal("the key was passed over")
	}
	if next := b.machine.Next(); !next.Equal(b.now.Add(60 * time.Second)) {
		t.Fatalf("the next read is in %v, not at the reader's own pace", next.Sub(b.now))
	}
	b.scan("member")
	if len(b.checker.started) != 0 || b.latch.on || b.last().Line2 != "Not on the building's network: check its network" {
		t.Fatalf("checked %q, latch %v, shown %+v", b.checker.started, b.latch.on, b.last())
	}
	calls := b.checker.stateCalls
	b.after(60 * time.Second)
	if b.checker.stateCalls != calls+1 || b.state() != plugins.Fault {
		t.Fatalf("read %d times, shown %+v", b.checker.stateCalls-calls, b.last())
	}
	b.checker.stateErr = nil
	b.after(60 * time.Second)
	if b.state() != plugins.Ready || refused != 0 {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestACheckRefusedFromOutsideTheBuildingsNetworkIsOutOfOrderAndNotNotSetUp(t *testing.T) {
	b := newBench(t)
	b.start()
	b.checker.startErr = fmt.Errorf("403 addressNotAllowed: %w", ErrAddressNotAllowed)
	b.scan("member")
	if b.state() != plugins.Fault || b.last().Reason != "addressNotAllowed" || b.latch.on || b.machine.checker == nil {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestOutOfServiceHasTheReadersOwnWordsAndTheServersWin(t *testing.T) {
	if line1, line2 := refusalWords(Answer{Reason: "outOfService"}); line1 != "Out of service" || line2 != "Use it when it is back in service" {
		t.Fatalf("the reader's own words: %q, %q", line1, line2)
	}
	if line1, line2 := refusalWords(Answer{Reason: "outOfService", Line1: "Laser 1 is down", Line2: "Back on Monday"}); line1 != "Laser 1 is down" || line2 != "Back on Monday" {
		t.Fatalf("the server's words: %q, %q", line1, line2)
	}
}

// otherServer is a server the bench's reader does not belong to.
const otherServer = "https://192.0.2.1:8443"

func TestAReaderThatBelongsToNoServerAsksNothingAndTakesTheServerOfTheFirstKeyThatNamesOne(t *testing.T) {
	b, taker, saved, logged := keyBench(t)
	b.server = ""
	b.start()
	if line1, line2 := b.lines(); b.state() != plugins.NotSetUp || line1 != "Not set up" || line2 != setUpWords {
		t.Fatalf("shown %+v", b.last())
	}
	b.scan("member")
	for range 10 {
		b.after(10 * time.Second)
	}
	if b.checker.stateCalls != 0 || len(b.checker.started) != 0 || b.state() != plugins.NotSetUp {
		t.Fatalf("a reader with no server asked something: state read %d times, checked %q", b.checker.stateCalls, b.checker.started)
	}
	b.scan(goodKey)
	if line1, line2 := b.lines(); len(taker.keys) != 0 || line1 != "Key has no server" || line2 != "Scan the key from the Hardware page" || b.state() != plugins.Refused {
		t.Fatalf("a bare key at a reader with no server: checked %d, shown %+v", len(taker.keys), b.last())
	}
	b.after(10 * time.Second)
	b.scan(goodKey + " " + otherServer)
	if len(taker.keys) != 1 || taker.keys[0] != goodKey || taker.servers[0] != otherServer {
		t.Fatalf("checked %d keys at %q", len(taker.keys), taker.servers)
	}
	if len(*saved) != 1 || b.server != otherServer || b.state() != plugins.Ready {
		t.Fatalf("saved %d, server %q, shown %+v", len(*saved), b.server, b.last())
	}
	noKeyShown(t, b, logged, goodKey)
}

func TestAReaderWhoseServerIsFixedUsesNothingFromAKeyThatNamesAnother(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.start()
	b.scan(goodKey + " " + otherServer)
	if line1, line2 := b.lines(); len(taker.keys) != 0 || line1 != "Wrong server" || line2 != "To move it, turn it off and on, then scan the key within an hour" || b.state() != plugins.Refused {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
	if b.server != benchServer || len(*saved) != 0 {
		t.Fatalf("the server is %q, saved %d", b.server, len(*saved))
	}
	b.after(10 * time.Second)
	b.scan(goodKey + " https://MEMBERS.example.org:443/")
	if len(taker.keys) != 1 || taker.servers[0] != benchServer || b.state() != plugins.Ready || b.server != benchServer {
		t.Fatalf("a key naming its own server: checked %d at %q, shown %+v", len(taker.keys), taker.servers, b.last())
	}
}

func TestAReaderSetUpShownAnotherServersKeySaysItBelongsToAnother(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.hasKey = true
	b.start()
	b.scan(goodKey + " " + otherServer)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Wrong server" {
		t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
	}
	b.after(10 * time.Second)
	b.scan(otherKey + " " + benchServer)
	if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Set-up is closed" {
		t.Fatalf("its own server's key: checked %d, shown %+v", len(taker.keys), b.last())
	}
}

func TestALearnedServerIsKeptAndRefusesAnotherServersKeyAfterItsKeyIsRefused(t *testing.T) {
	b, taker, saved, _ := keyBench(t)
	b.server = ""
	refused := 0
	b.machine.o.KeyRefused = func() { refused++; b.hasKey = false }
	b.start()
	b.scan(goodKey + " " + otherServer)
	if b.server != otherServer || b.state() != plugins.Ready {
		t.Fatalf("server %q, shown %+v", b.server, b.last())
	}
	b.checker.stateErr = ErrKeyRefused
	b.after(60 * time.Second)
	if refused != 1 || b.state() != plugins.NotSetUp || b.server != otherServer {
		t.Fatalf("refused %d, server %q, shown %+v", refused, b.server, b.last())
	}
	b.checker.stateErr = nil
	b.scan(otherKey + " " + benchServer)
	if line1, _ := b.lines(); len(taker.keys) != 1 || line1 != "Wrong server" || b.server != otherServer {
		t.Fatalf("another server's key at a learned server: checked %d, shown %+v", len(taker.keys), b.last())
	}
	b.after(10 * time.Second)
	b.scan(thirdKey)
	if len(taker.keys) != 2 || taker.servers[1] != otherServer || b.state() != plugins.Ready || len(*saved) != 2 {
		t.Fatalf("a bare key at a learned server: checked %d at %q, shown %+v", len(taker.keys), taker.servers, b.last())
	}
}

func TestAServerThatCannotBeReadTakesNoKey(t *testing.T) {
	b, taker, _, _ := keyBench(t)
	b.server = ServerUnreadable
	b.start()
	for _, scan := range []string{goodKey, otherKey + " " + otherServer} {
		b.scan(scan)
		if line1, _ := b.lines(); len(taker.keys) != 0 || line1 != "Wrong server" {
			t.Fatalf("checked %d, shown %+v", len(taker.keys), b.last())
		}
		b.after(10 * time.Second)
	}
}

func TestAReaderWhoseKeyCannotReachItsServerKeepsItAndSaysToResetIt(t *testing.T) {
	for _, named := range []string{"", " " + benchServer} {
		b, taker, _, _ := keyBench(t)
		b.hasKey = true
		refused := 0
		b.machine.o.KeyRefused = func() { refused++ }
		b.checker.stateErr = errors.New("no route to host")
		b.start()
		if b.state() != plugins.Unreachable {
			t.Fatalf("shown %+v", b.last())
		}
		b.scan(goodKey + named)
		shown := b.last()
		if shown.Line1 != "Cannot reach its server" || shown.Line2 != "Turn the reader off and on, then scan the key within an hour" || shown.State != plugins.Refused {
			t.Fatalf("%q: shown %+v", named, shown)
		}
		for range 10 {
			b.after(10 * time.Second)
		}
		if len(taker.keys) != 0 || refused != 0 || b.machine.checker == nil || b.state() != plugins.Unreachable {
			t.Fatalf("%q: checked %d, key refused %d times, shown %+v", named, len(taker.keys), refused, b.last())
		}
		b.checker.stateErr = nil
		b.after(10 * time.Second)
		b.scan(otherKey + named)
		if line1, _ := b.lines(); line1 != "Set-up is closed" || len(taker.keys) != 0 {
			t.Fatalf("%q: back in reach, shown %+v", named, b.last())
		}
	}
}
