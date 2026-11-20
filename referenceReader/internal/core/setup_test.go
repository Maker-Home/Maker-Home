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

// fakeTaker is the server's side of handing in a set-up code.
type fakeTaker struct {
	codes   []string
	servers []string
	key     string
	err     error
}

func (f *fakeTaker) TakeCode(_ context.Context, server, code string) (string, error) {
	f.codes = append(f.codes, code)
	f.servers = append(f.servers, server)
	return f.key, f.err
}

const goodCode = "mhs_7KQM3XWDP2HN"

// setUpBench is a reader with no key and no screen, which saves the key a set-up code brings, with the
// server it learned where it learned one, and keeps its log.
func setUpBench(t *testing.T) (*bench, *fakeTaker, *[]string, *bytes.Buffer) {
	b := newBench(t)
	b.hasKey = false
	taker := &fakeTaker{key: "mhk_fromTheCode"}
	saved := &[]string{}
	logged := &bytes.Buffer{}
	b.machine.o.Log = slog.New(slog.NewTextHandler(logged, nil))
	b.machine.o.TakeCode = taker
	b.machine.o.SaveKey = func(key, learned string) error {
		*saved = append(*saved, key)
		b.hasKey = true
		if learned != "" {
			b.server = learned
		}
		return nil
	}
	return b, taker, saved, logged
}

func TestASetUpCodeIsToldFromACredentialByItsForm(t *testing.T) {
	for scan, want := range map[string]scanType{
		"mhs_7KQM3XWDP2HN":   aSetUpCode,
		"mhs_ZZZZZZZZZZZZ":   aSetUpCode,
		"mhs_23456789ABCD":   aSetUpCode,
		"mhs_7KQM3XWDP2H":    aBadSetUpCode,
		"mhs_7KQM3XWDP2HNN":  aBadSetUpCode,
		"mhs_7kqm3xwdp2hn":   aBadSetUpCode,
		"mhs_7KQM3XWDP2H0":   aBadSetUpCode,
		"mhs_7KQM3XWDP2H1":   aBadSetUpCode,
		"mhs_7KQM3XWDP2HI":   aBadSetUpCode,
		"mhs_7KQM3XWDP2HL":   aBadSetUpCode,
		"mhs_7KQM3XWDP2HO":   aBadSetUpCode,
		"mhs_7KQM3XWDP2HU":   aBadSetUpCode,
		"mhs_":               aBadSetUpCode,
		"mhs_7KQM-3XWD-P2HN": aBadSetUpCode,
		" mhs_7KQM3XWDP2HN":  aCredential,
		"MHS_7KQM3XWDP2HN":   aCredential,
		"mhp_7KQM3XWDP2HN":   aCredential,
		"mhk_7KQM3XWDP2HN":   aCredential,
		"member":             aCredential,
		"mb.v1.one":          aCredential,

		"mhs_7KQM3XWDP2HN https://members.example.org":       aSetUpCode,
		"mhs_7KQM3XWDP2HN https://192.0.2.1:8443/":          aSetUpCode,
		"mhs_7KQM3XWDP2HN ":                                  aBadSetUpCode,
		"mhs_7KQM3XWDP2HN  https://members.example.org":      aBadSetUpCode,
		"mhs_7KQM3XWDP2HN\thttps://members.example.org":      aBadSetUpCode,
		"mhs_7KQM3XWDP2HN http://members.example.org":        aBadSetUpCode,
		"mhs_7KQM3XWDP2HN https://members.example.org extra": aBadSetUpCode,
		"mhs_7KQM3XWDP2H https://members.example.org":        aBadSetUpCode,
	} {
		if got, _, _ := readScan(scan); got != want {
			t.Errorf("%q is %v, not %v", scan, got, want)
		}
	}
	if what, code, server := readScan("mhs_7KQM3XWDP2HN https://192.0.2.1:8443"); what != aSetUpCode || code != "mhs_7KQM3XWDP2HN" || server != "https://192.0.2.1:8443" {
		t.Fatalf("read as %v, %q, %q", what, code, server)
	}
	if what, code, server := readScan("mhs_7KQM3XWDP2HN"); what != aSetUpCode || code != "mhs_7KQM3XWDP2HN" || server != "" {
		t.Fatalf("a bare code read as %v, %q, %q", what, code, server)
	}
}

func TestAServersAddressInACodeIsHttpsAHostAndAPortAndNothingMore(t *testing.T) {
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

func TestAReaderNotSetUpTakesASetUpCodeAndIsReady(t *testing.T) {
	b, taker, saved, logged := setUpBench(t)
	b.start()
	if b.state() != plugins.NotSetUp || b.last().Line2 != setUpWords || b.last().Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", b.last())
	}
	b.scan(goodCode)
	if len(taker.codes) != 1 || taker.codes[0] != goodCode {
		t.Fatalf("handed in %q", taker.codes)
	}
	if len(*saved) != 1 || (*saved)[0] != "mhk_fromTheCode" || b.state() != plugins.Ready || b.checker.stateCalls != 1 {
		t.Fatalf("saved %q, shown %+v, state read %d times", *saved, b.last(), b.checker.stateCalls)
	}
	if len(b.checker.started) != 0 || b.latch.on {
		t.Fatal("a set-up code was sent to the access check, or the latch went on")
	}
	if strings.Contains(logged.String(), goodCode) || strings.Contains(logged.String(), "mhk_fromTheCode") {
		t.Fatalf("the log holds the code or the key:\n%s", logged)
	}
	b.scan("member")
	if len(b.checker.started) != 1 || b.checker.started[0] != "member" {
		t.Fatalf("the reader set up did not check a scan: %+v", b.last())
	}
}

func TestACodeTheServerDoesNotTakeSaysSoOnceAndIsNotTriedAgain(t *testing.T) {
	for _, c := range []struct {
		err     error
		address string
		line1   string
		line2   string
	}{
		{fmt.Errorf("404: %w", ErrCodeGone), "192.0.2.1", "Code not good", "Ask for a new set-up code"},
		{fmt.Errorf("422 alreadySetUp: %w", ErrAlreadySetUp), "192.0.2.1", "Already set up", "To set it up again, revoke it on the server first"},
		{fmt.Errorf("429: %w", ErrOverLimit), "192.0.2.1", "Too many tries", "Wait a minute, then scan the code again"},
		{fmt.Errorf("x509: %w", ErrClockNotSet), "192.0.2.1", "Not ready yet", "Waiting for the clock: scan again in a minute"},
		{errors.New("connection refused"), "192.0.2.1", "Server not reached", "Scan the code again in a minute"},
		{errors.New("no route"), NoNetwork, "Server not reached", "No network: check the cable or Wi-Fi"},
		{fmt.Errorf("403 addressBlocked: %w", ErrAddressBlocked), "192.0.2.1", "Code not taken", "Ask for a new set-up code, or tell a volunteer"},
		{fmt.Errorf("x509: unknown authority: %w", ErrNotTrusted), "192.0.2.1", "Server not trusted", "Check the code, or tell a volunteer"},
	} {
		b, taker, saved, _ := setUpBench(t)
		b.address = c.address
		taker.err = c.err
		b.start()
		lasting := b.last()
		b.scan(goodCode)
		if line1, line2 := b.lines(); line1 != c.line1 || line2 != c.line2 || b.state() != plugins.NotSetUp {
			t.Fatalf("%v: shown %+v", c.err, b.last())
		}
		for range 10 {
			b.after(10 * time.Second)
		}
		if len(taker.codes) != 1 || len(*saved) != 0 || b.last() != lasting || len(b.checker.started) != 0 || b.latch.on {
			t.Fatalf("%v: handed in %d times, saved %q, shown %+v", c.err, len(taker.codes), *saved, b.last())
		}
	}
}

func TestAScanThatBeginsAsASetUpCodeAndIsNotOneIsSentNowhere(t *testing.T) {
	b, taker, _, _ := setUpBench(t)
	b.start()
	b.scan("mhs_7kqm3xwdp2hn")
	if len(taker.codes) != 0 || b.last().Line1 != "Code not read" || b.last().Line2 != "Scan the set-up code again" {
		t.Fatalf("handed in %q, shown %+v", taker.codes, b.last())
	}
	b2 := newBench(t)
	b2.start()
	b2.scan("mhs_0000")
	if len(b2.checker.started) != 0 || b2.last().Line1 != "Code not read" {
		t.Fatalf("a reader set up sent %q, shown %+v", b2.checker.started, b2.last())
	}
}

func TestAReaderSetUpNeverUsesASetUpCode(t *testing.T) {
	b, taker, saved, _ := setUpBench(t)
	b.hasKey = true
	b.start()
	b.scan(goodCode)
	if len(taker.codes) != 0 || len(*saved) != 0 || len(b.checker.started) != 0 || b.latch.on {
		t.Fatalf("handed in %q, saved %q, checked %q", taker.codes, *saved, b.checker.started)
	}
	if line1, line2 := b.lines(); line1 != "Already set up" || line2 != "To set it up again, revoke it on the server first" {
		t.Fatalf("shown %+v", b.last())
	}
	b.after(10 * time.Second)
	if b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
	b.checker.stateErr = errors.New("no route")
	b.after(60 * time.Second)
	b.after(10 * time.Second)
	b.scan("mhs_7KQM3XWDP2HP")
	if len(taker.codes) != 0 || b.last().Line1 == "Already set up" || b.machine.checker == nil {
		t.Fatalf("with the server out of reach, a reader with a key handed in %q, shown %+v", taker.codes, b.last())
	}
}

func TestInADemonstrationASetUpCodeChangesNothing(t *testing.T) {
	b := inDemonstration(t, "frontDoor")
	taker := &fakeTaker{key: "mhk_x"}
	b.machine.o.TakeCode = taker
	from := len(b.shown)
	b.scan(goodCode)
	if len(taker.codes) != 0 || len(b.checker.started) != 0 || b.latch.on || b.last().Line1 != "Already set up" {
		t.Fatalf("handed in %q, checked %q, shown %+v", taker.codes, b.checker.started, b.last())
	}
	b.marked(t, from, "frontDoor")
	b.after(10 * time.Second)
	if b.last().Demonstration != "frontDoor" || b.state() != plugins.Ready {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestAReaderRevokedIsNotSetUpAndASetUpCodeSetsItUpAgain(t *testing.T) {
	b, taker, saved, _ := setUpBench(t)
	b.hasKey = true
	refused := 0
	b.machine.o.KeyRefused = func() { refused++; b.hasKey = false }
	b.start()
	b.scan(goodCode)
	if len(taker.codes) != 0 {
		t.Fatal("a working reader took a code")
	}
	b.checker.stateErr = ErrKeyRefused
	b.after(60 * time.Second)
	if refused != 1 || b.state() != plugins.NotSetUp || b.last().Line2 != keyRefusedWords {
		t.Fatalf("refused %d, shown %+v", refused, b.last())
	}
	b.checker.stateErr = nil
	b.after(5 * time.Second)
	b.scan("mhs_7KQM3XWDP2HP")
	if len(taker.codes) != 1 || len(*saved) != 1 || b.state() != plugins.Ready {
		t.Fatalf("handed in %q, saved %q, shown %+v", taker.codes, *saved, b.last())
	}
}

func TestAReaderWithNoScreenIsSetUpByScanning(t *testing.T) {
	b, taker, _, _ := setUpBench(t)
	enroler := &fakeEnroler{}
	b.machine.o.Enrol = enroler
	b.machine.o.CanShowCode = func() bool { return false }
	b.start()
	if len(enroler.begun) != 0 || b.last().Code != "" {
		t.Fatalf("a reader with no screen offered a code of its own: %+v", b.last())
	}
	b.scan(goodCode)
	if len(taker.codes) != 1 || b.state() != plugins.Ready {
		t.Fatalf("handed in %q, shown %+v", taker.codes, b.last())
	}
}

func TestAKeyThatCannotBeSavedLeavesTheReaderNotSetUpAndSaysSo(t *testing.T) {
	b, _, _, _ := setUpBench(t)
	b.machine.o.SaveKey = func(string, string) error { return errors.New("read-only file system") }
	b.start()
	b.scan(goodCode)
	if b.last().Line1 != "Key not saved" || b.state() != plugins.NotSetUp {
		t.Fatalf("shown %+v", b.last())
	}
}

func TestTheReadersOwnCodeAndTheServersCodeCanBothSetItUpAndTheServersWayComesFirst(t *testing.T) {
	b, enroler, saved := enrolBench(t)
	taker := &fakeTaker{key: "mhk_fromTheCode"}
	b.machine.o.TakeCode = taker
	b.start()
	shown := b.last()
	if shown.Code == "" || shown.Line1 != "Not set up" || shown.Line2 != setUpWords || shown.Address != "Or load its key at 192.0.2.1" {
		t.Fatalf("shown %+v", shown)
	}
	b.scan(goodCode)
	if *saved != "mhk_fromTheCode" || b.state() != plugins.Ready || b.last().Code != "" {
		t.Fatalf("saved %q, shown %+v", *saved, b.last())
	}
	enroler.approved = enroler.begun[0]
	b.after(10 * time.Second)
	if *saved != "mhk_fromTheCode" {
		t.Fatalf("the code of its own was claimed after the reader was set up: %q", *saved)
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

func TestAReaderThatBelongsToNoServerAsksNothingAndTakesTheServerOfTheFirstCodeThatNamesOne(t *testing.T) {
	b, taker, saved, logged := setUpBench(t)
	b.server = ""
	enroler := &fakeEnroler{}
	b.machine.o.Enrol = enroler
	b.machine.o.CanShowCode = func() bool { return true }
	b.start()
	if line1, line2 := b.lines(); b.state() != plugins.NotSetUp || line1 != "Not set up" || line2 != setUpWords || b.last().Code != "" {
		t.Fatalf("shown %+v", b.last())
	}
	b.scan("member")
	for range 10 {
		b.after(10 * time.Second)
	}
	if b.checker.stateCalls != 0 || len(b.checker.started) != 0 || len(enroler.begun) != 0 || b.state() != plugins.NotSetUp {
		t.Fatalf("a reader with no server asked something: state read %d times, checked %q, own codes %q", b.checker.stateCalls, b.checker.started, enroler.begun)
	}
	b.scan(goodCode)
	if line1, line2 := b.lines(); len(taker.codes) != 0 || line1 != "Code has no server" || line2 != "Scan the code from the server's set-up page" || b.state() != plugins.NotSetUp {
		t.Fatalf("a bare code at a reader with no server: handed in %q, shown %+v", taker.codes, b.last())
	}
	b.after(10 * time.Second)
	b.scan(goodCode + " " + otherServer)
	if len(taker.codes) != 1 || taker.codes[0] != goodCode || taker.servers[0] != otherServer {
		t.Fatalf("handed in %q at %q", taker.codes, taker.servers)
	}
	if len(*saved) != 1 || b.server != otherServer || b.state() != plugins.Ready {
		t.Fatalf("saved %q, server %q, shown %+v", *saved, b.server, b.last())
	}
	if strings.Contains(logged.String(), goodCode) || strings.Contains(logged.String(), "mhk_fromTheCode") {
		t.Fatalf("the log holds the code or the key:\n%s", logged)
	}
}

func TestAReaderWhoseServerIsFixedUsesNothingFromACodeThatNamesAnother(t *testing.T) {
	b, taker, saved, _ := setUpBench(t)
	b.start()
	b.scan(goodCode + " " + otherServer)
	if line1, line2 := b.lines(); len(taker.codes) != 0 || line1 != "Wrong server" || line2 != "It belongs to another server: reset it at the reader to move it" || b.state() != plugins.NotSetUp {
		t.Fatalf("handed in %q, shown %+v", taker.codes, b.last())
	}
	if b.server != benchServer || len(*saved) != 0 {
		t.Fatalf("the server is %q, saved %q", b.server, *saved)
	}
	b.after(10 * time.Second)
	b.scan(goodCode + " https://MEMBERS.example.org:443/")
	if len(taker.codes) != 1 || taker.servers[0] != benchServer || b.state() != plugins.Ready || b.server != benchServer {
		t.Fatalf("a code naming its own server: handed in %q at %q, shown %+v", taker.codes, taker.servers, b.last())
	}
}

func TestAReaderSetUpShownAnotherServersCodeSaysItBelongsToAnother(t *testing.T) {
	b, taker, _, _ := setUpBench(t)
	b.hasKey = true
	b.start()
	b.scan(goodCode + " " + otherServer)
	if line1, _ := b.lines(); len(taker.codes) != 0 || line1 != "Wrong server" {
		t.Fatalf("handed in %q, shown %+v", taker.codes, b.last())
	}
	b.after(10 * time.Second)
	b.scan("mhs_7KQM3XWDP2HP " + benchServer)
	if line1, _ := b.lines(); len(taker.codes) != 0 || line1 != "Already set up" {
		t.Fatalf("its own server's code: handed in %q, shown %+v", taker.codes, b.last())
	}
}

func TestALearnedServerIsKeptAndRefusesAnotherServersCodeAfterItsKeyIsRevoked(t *testing.T) {
	b, taker, saved, _ := setUpBench(t)
	b.server = ""
	refused := 0
	b.machine.o.KeyRefused = func() { refused++; b.hasKey = false }
	b.start()
	b.scan(goodCode + " " + otherServer)
	if b.server != otherServer || b.state() != plugins.Ready {
		t.Fatalf("server %q, shown %+v", b.server, b.last())
	}
	b.checker.stateErr = ErrKeyRefused
	b.after(60 * time.Second)
	if refused != 1 || b.state() != plugins.NotSetUp || b.server != otherServer {
		t.Fatalf("refused %d, server %q, shown %+v", refused, b.server, b.last())
	}
	b.checker.stateErr = nil
	b.scan("mhs_7KQM3XWDP2HP " + benchServer)
	if line1, _ := b.lines(); len(taker.codes) != 1 || line1 != "Wrong server" || b.server != otherServer {
		t.Fatalf("another server's code at a learned server: handed in %q, shown %+v", taker.codes, b.last())
	}
	b.after(10 * time.Second)
	b.scan("mhs_7KQM3XWDP2HQ")
	if len(taker.codes) != 2 || taker.servers[1] != otherServer || b.state() != plugins.Ready || len(*saved) != 2 {
		t.Fatalf("a bare code at a learned server: handed in %q at %q, shown %+v", taker.codes, taker.servers, b.last())
	}
}

func TestAServerThatCannotBeReadTakesNoCode(t *testing.T) {
	b, taker, _, _ := setUpBench(t)
	b.server = ServerUnreadable
	b.start()
	for _, scan := range []string{goodCode, "mhs_7KQM3XWDP2HP " + otherServer} {
		b.scan(scan)
		if line1, _ := b.lines(); len(taker.codes) != 0 || line1 != "Wrong server" {
			t.Fatalf("%q: handed in %q, shown %+v", scan, taker.codes, b.last())
		}
		b.after(10 * time.Second)
	}
}

func TestAReaderWhoseKeyCannotReachItsServerKeepsItAndSaysToResetIt(t *testing.T) {
	for _, named := range []string{"", " " + benchServer} {
		b, taker, _, _ := setUpBench(t)
		b.hasKey = true
		refused := 0
		b.machine.o.KeyRefused = func() { refused++ }
		b.checker.stateErr = errors.New("no route to host")
		b.start()
		if b.state() != plugins.Unreachable {
			t.Fatalf("shown %+v", b.last())
		}
		b.scan(goodCode + named)
		shown := b.last()
		if shown.Line1 != "Cannot reach its server" || shown.Line2 != "To set it up again, reset it at the reader" || shown.State != plugins.Unreachable {
			t.Fatalf("%q: shown %+v", named, shown)
		}
		for range 10 {
			b.after(10 * time.Second)
		}
		if len(taker.codes) != 0 || refused != 0 || b.machine.checker == nil || b.state() != plugins.Unreachable {
			t.Fatalf("%q: handed in %q, key refused %d times, shown %+v", named, taker.codes, refused, b.last())
		}
		b.checker.stateErr = nil
		b.after(10 * time.Second)
		b.scan("mhs_7KQM3XWDP2HP" + named)
		if line1, _ := b.lines(); line1 != "Already set up" || len(taker.codes) != 0 {
			t.Fatalf("%q: back in reach, shown %+v", named, b.last())
		}
	}
}

func TestAReaderWithNoServerDoesNotOfferItsOwnCodeUntilItHasOne(t *testing.T) {
	b, enroler, _ := enrolBench(t)
	b.server = ""
	b.start()
	b.after(10 * time.Second)
	if len(enroler.begun) != 0 || b.last().Code != "" {
		t.Fatalf("own codes %q, shown %+v", enroler.begun, b.last())
	}
	b.server = benchServer
	b.after(10 * time.Second)
	if len(enroler.begun) != 1 || b.last().Code == "" {
		t.Fatalf("with a server: own codes %q, shown %+v", enroler.begun, b.last())
	}
}
