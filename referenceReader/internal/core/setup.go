package core

import (
	"errors"
	"fmt"
	"net"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"

	"makerhome/referenceReader/internal/wifi"
	"makerhome/referenceReader/plugins"
)

// Setting a reader up by the key the server shows. An admin sets the reader up on the server's
// Hardware page, which shows its key once, as text and as a QR code, and a person holds it up to the
// reader's scanner. The reader checks the key with the read of who is calling at its server, and keeps
// it only where the server answers 200. In the first hour after the computer starts it takes a key
// whatever it holds, so a reader is set up again, or moved to another server, by starting it again and
// scanning. After that hour a reader that is set up never takes one, so a person holding a key cannot
// move a working door's reader to another record by walking up to it. A key is never sent to the access
// check, in any state, and never logged or shown.
//
// A reader belongs to one server: the one fixed in its settings, or else the one named by the first
// key it took. A key may carry the address of the server that made it, after one space. A reader that
// belongs to no server yet takes that address, and keeps it with its key. A reader that belongs to a
// server uses nothing from a key that names another after the first hour, and is moved by a start of
// the computer and a scan, or by a reset at the reader. A server taken in a first hour stands over the
// one fixed in the settings from then on.
//
// A key that names its server may carry, after one more space, the SHA-256 fingerprint of that server's
// certificate, where the certificate is self-signed. The check of the key then trusts the certificate
// whose fingerprint that is, and nothing else about it, and the fingerprint is kept with the server, so
// every later call to it is checked the same way: the reader pins it. A server and its fingerprint are
// one: the same address with another fingerprint is another server. A key with no fingerprint is checked
// against the reader's trust store, as every call to its server then is.
//
// A key may also carry a Wi-Fi network, for a device with no keyboard: the standard Wi-Fi code, after
// one more space. Where the key would be checked, the network is handed to root to join first, so a
// reader with no network yet gets one from the same scan. A key with no Wi-Fi code leaves the network as
// it is.

// KeyPrefix is how a key begins.
const KeyPrefix = "mhk_"

// keyForm is the whole form of a key, as the server makes it: the prefix, 12 letters and digits, an
// underscore, and 32 letters and digits.
var keyForm = regexp.MustCompile(`^` + KeyPrefix + `[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$`)

// scanType is what a scan is: a credential, a key, or text that begins as a key and is not one, which
// is neither and is sent nowhere.
type scanType int

const (
	aCredential scanType = iota
	aKey
	aBadKey
)

// readScan tells a key from a credential, by its form, and splits a key into the key, the server's
// address, the fingerprint of the server's certificate and the Wi-Fi code, each empty where the scan
// carries none. A key as scanned is the key, then, each after one space and each where it is given, the
// server's address, as ServerAddress has it, the fingerprint, as Fingerprint has it, which follows only
// an address, and a Wi-Fi code, which begins WIFI: and runs to the end, spaces and all. The Wi-Fi code is
// read only where the key is used (takeKey). Anything else that begins as a key is not one.
func readScan(scan string) (what scanType, key, server, pin, network string) {
	if !strings.HasPrefix(scan, KeyPrefix) {
		return aCredential, "", "", "", ""
	}
	key, rest, carries := strings.Cut(scan, " ")
	if !keyForm.MatchString(key) {
		return aBadKey, "", "", "", ""
	}
	if !carries {
		return aKey, key, "", "", ""
	}
	if strings.HasPrefix(rest, wifi.Prefix) {
		return aKey, key, "", "", rest
	}
	server, rest, _ = strings.Cut(rest, " ")
	if _, err := ServerAddress(server); err != nil {
		return aBadKey, "", "", "", ""
	}
	if rest != "" && !strings.HasPrefix(rest, wifi.Prefix) {
		text, after, _ := strings.Cut(rest, " ")
		read, err := Fingerprint(text)
		if err != nil {
			return aBadKey, "", "", "", ""
		}
		pin, rest = read, after
	}
	if rest != "" && !strings.HasPrefix(rest, wifi.Prefix) {
		return aBadKey, "", "", "", ""
	}
	return aKey, key, server, pin, rest
}

// fingerprintForm is the SHA-256 fingerprint of a certificate as a key carries it and the reader keeps
// it: 64 hexadecimal characters.
var fingerprintForm = regexp.MustCompile(`^[0-9A-Fa-f]{64}$`)

// Fingerprint checks the SHA-256 fingerprint of a server's certificate, as a scanned key carries it or
// the settings fix it: 64 hexadecimal characters. It answers the fingerprint in lower case, or an error
// that says what is wrong with it.
func Fingerprint(text string) (string, error) {
	if !fingerprintForm.MatchString(text) {
		return "", errors.New("a certificate's fingerprint is 64 hexadecimal characters")
	}
	return strings.ToLower(text), nil
}

// ServerAddress checks the address of a server as a scanned key carries it: https, a host name or an
// IP address (IPv4, or IPv6 in brackets), and a port or none, with nothing after but one slash. It
// answers the address as it was given, or an error that says what is wrong with it.
func ServerAddress(text string) (string, error) {
	if !strings.HasPrefix(strings.ToLower(text), "https://") {
		return "", errors.New("a server's address begins https://")
	}
	if strings.ContainsAny(text, "?#@ \t\\") {
		return "", errors.New("a server's address has no query, fragment, user or space")
	}
	address, err := url.Parse(text)
	if err != nil {
		return "", fmt.Errorf("reading the server's address: %w", err)
	}
	if address.Opaque != "" || address.User != nil || address.RawQuery != "" || address.ForceQuery || address.Fragment != "" {
		return "", errors.New("a server's address has no query, fragment or user")
	}
	if address.Path != "" && address.Path != "/" || address.RawPath != "" {
		return "", errors.New("a server's address has no path")
	}
	host, port := address.Hostname(), address.Port()
	if strings.HasSuffix(address.Host, ":") {
		return "", errors.New("a server's address gives no port after its colon")
	}
	if port != "" {
		number, err := strconv.Atoi(port)
		if err != nil || number < 1 || number > 65535 || strings.HasPrefix(port, "0") {
			return "", errors.New("a server's port is a number from 1 to 65535")
		}
	}
	if strings.HasPrefix(address.Host, "[") {
		if ip := net.ParseIP(host); ip == nil || !strings.Contains(host, ":") {
			return "", errors.New("only an IPv6 address goes in brackets")
		}
		return text, nil
	}
	if ip := net.ParseIP(host); ip != nil {
		return text, nil
	}
	if !hostName(host) {
		return "", errors.New("a server's host is a name, an IPv4 address, or an IPv6 address in brackets")
	}
	return text, nil
}

// hostName says whether a host is a name: labels of letters, digits and hyphens, each 1 to 63 long
// and neither beginning nor ending with a hyphen, at most 253 in all, and the last not all digits, which
// would be an IPv4 address that is not one.
func hostName(host string) bool {
	if host == "" || len(host) > 253 {
		return false
	}
	labels := strings.Split(host, ".")
	for _, label := range labels {
		if label == "" || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
			return false
		}
		for _, r := range label {
			if !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '-') {
				return false
			}
		}
	}
	last := labels[len(labels)-1]
	return strings.Trim(last, "0123456789") != ""
}

// SameServer says whether two addresses name the same server: the same scheme, the same host without
// regard to case, an IP address however it is written, and the same port, 443 where none is given. A
// path is not compared. An address that cannot be read is no server, and the same as none.
func SameServer(a, b string) bool {
	one, ok := serverOf(a)
	other, also := serverOf(b)
	return ok && also && one == other
}

// serverOf is an address's scheme, host and port, made plain to compare.
func serverOf(text string) (string, bool) {
	address, err := url.Parse(strings.TrimSpace(text))
	if err != nil || address.Host == "" {
		return "", false
	}
	scheme, host, port := strings.ToLower(address.Scheme), strings.ToLower(address.Hostname()), address.Port()
	if ip := net.ParseIP(host); ip != nil {
		host = ip.String()
	}
	if port == "" {
		port = map[string]string{"https": "443", "http": "80"}[scheme]
	}
	return scheme + "://" + net.JoinHostPort(host, port), true
}

// ServerUnreadable is the server of a reader whose learned server cannot be read. It is no address, so
// the reader belongs to a server and takes no key at all, and is reset at the reader to be set up.
const ServerUnreadable = "(unreadable)"

// FirstHour is how long after the computer starts a scanned key is taken whatever the reader holds: a
// working key, a server fixed in its settings or one it learned. It is measured by the computer's own
// uptime, never by the wall clock, so a clock set back or forward neither opens nor lengthens it, and a
// restart of the reader's program alone, by its watchdog, an update or a crash, does not open it again.
// It is the server's rule for a reader at a door, not a choice for one, so it is not a setting.
const FirstHour = time.Hour

// The words a scanned key shows. Each is shown as a refusal, for as long as any refusal is shown, over
// the screen that lasts, and is drawn whether or not the screen shows answers. Each says what happened
// and what to do.
var (
	setUpClosed    = plugins.Status{Reason: "setUpClosed", Line1: "Set-up is closed", Line2: "Turn the reader off and on, then scan the key within an hour"}
	anotherServer  = plugins.Status{Reason: "setUpAnotherServer", Line1: "Wrong server", Line2: "To move it, turn it off and on, then scan the key within an hour"}
	noServerNamed  = plugins.Status{Reason: "setUpNoServer", Line1: "Key has no server", Line2: "Scan the key from the Hardware page"}
	cannotReachOwn = plugins.Status{Reason: "setUpCannotReachServer", Line1: "Cannot reach its server", Line2: "Turn the reader off and on, then scan the key within an hour"}
	keyNotRead     = plugins.Status{Reason: "setUpKeyNotRead", Line1: "Key not read", Line2: "Scan the key again"}
	keyNotGood     = plugins.Status{Reason: "setUpKeyNotGood", Line1: "Key not good", Line2: "Ask for the key to be shown again on the Hardware page"}
	tooManyTries   = plugins.Status{Reason: "setUpOverLimit", Line1: "Too many tries", Line2: "Wait a minute, then scan the key again"}
	notReadyYet    = plugins.Status{Reason: "setUpClockNotSet", Line1: "Not ready yet", Line2: "Waiting for the clock: scan again in a minute"}
	notReached     = plugins.Status{Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "Scan the key again in a minute"}
	noNetworkYet   = plugins.Status{Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "No network: check the cable or Wi-Fi"}
	notTrusted     = plugins.Status{Reason: "setUpNotTrusted", Line1: "Server not trusted", Line2: "Check the address, or tell an admin"}
	redirected     = plugins.Status{Reason: "setUpRedirected", Line1: "Key not taken", Line2: "The server sent it elsewhere: check the address"}
	answerNotRead  = plugins.Status{Reason: "setUpAnswerUnreadable", Line1: "Key not taken", Line2: "The server's answer could not be read: tell an admin"}
	keyNotTaken    = plugins.Status{Reason: "setUpRefused", Line1: "Key not taken", Line2: "Ask for the key to be shown again, or tell an admin"}
	keyOffNetwork  = plugins.Status{Reason: "setUpAddressNotAllowed", Line1: "Key not taken", Line2: "Not on the building's network: check its network"}
	keyNotSaved    = plugins.Status{Reason: "setUpKeyNotSaved", Line1: "Key not saved", Line2: "The reader needs a look: tell an admin"}
	cannotTakeOne  = plugins.Status{Reason: "setUpNotOffered", Line1: "Key not taken", Line2: "This reader cannot take a key"}
	wifiNotRead    = plugins.Status{Reason: "setUpWifiNotRead", Line1: "Wi-Fi not read", Line2: "Check the network's name and password, then scan again"}
	wifiNotSaved   = plugins.Status{Reason: "setUpWifiNotSaved", Line1: "Wi-Fi not saved", Line2: "The reader needs a look: tell an admin"}
	wifiNotJoined  = plugins.Status{Reason: "setUpWifiNotJoined", Line1: "Wi-Fi not joined", Line2: "Check the network's name and password, then scan again"}
	wifiJoining    = plugins.Status{State: plugins.NotSetUp, SetUp: true, Reason: "setUpWifiJoining", Line1: "Joining Wi-Fi", Line2: "Then the key is checked: this takes up to 2 minutes"}
)

// JoinWait is how long a reader waits for a Wi-Fi network its scan carried to come up, checking the key
// again by itself every JoinRetry while the Pi has an address. It is the reader's own rule, not a
// setting.
const (
	JoinWait  = 2 * time.Minute
	JoinRetry = 10 * time.Second
)

// joiningKey is a key that could not reach its server only because the network its scan carried was not
// up yet: the key, the server it is checked at and the fingerprint pinned there, the server to keep with
// it, whether it came in the first hour, and until when and how often it is checked again.
type joiningKey struct {
	key, at, pin, keep string
	open               bool
	until, next        time.Time
}

// setUpScan acts on a scan that is a key, or begins as one. It answers false for a credential, which
// the loop then handles as any other.
func (m *Machine) setUpScan(now time.Time, scan string) bool {
	what, key, server, pin, network := readScan(scan)
	switch what {
	case aBadKey:
		m.notTaken(now, keyNotRead, "a scan began as a key and is not one, so it was sent nowhere")
		return true
	case aKey:
		m.takeKey(now, key, server, pin, network)
		return true
	}
	return false
}

// notTaken shows why a scanned key was not taken, as a refusal, and logs it by its reason alone, never
// with the key or the scanned text. Nothing of the reader's key or server changes.
func (m *Machine) notTaken(now time.Time, status plugins.Status, why string) {
	m.o.Log.Info(why, "reason", status.Reason)
	status.State, status.SetUp = plugins.Refused, true
	m.showBriefly(now, status)
}

// server is the address of the server the reader belongs to, and empty while it belongs to none.
func (m *Machine) server() string {
	if m.o.Server == nil {
		return ""
	}
	return m.o.Server()
}

// serverPin is the fingerprint the reader pins for its server, and empty for none.
func (m *Machine) serverPin() string {
	if m.o.ServerPin == nil {
		return ""
	}
	return m.o.ServerPin()
}

// takeKey acts on a scanned key. named is the server's address the key carried, and empty for none.
// pin is the fingerprint of that server's certificate it carried, and empty for none. network is the
// Wi-Fi code it carried, and empty for none. A server named with another fingerprint than the reader's
// own is another server, so a certificate replaced is taken as a server is: in the first hour.
//
// In the first hour after the computer started, the key is taken whatever the reader holds: it is
// checked at the server it names, or at the reader's own where it names none, and once that server
// takes it, the key and the server it was checked at replace the reader's own, both or neither. The
// reader then locks and reads its state afresh with the new key.
//
// After that hour a key is taken only by a reader that is not set up, checked at its own server, or at
// the server the key names where the reader belongs to none. A reader that belongs to another server
// uses nothing from the key, and one whose key works, or cannot reach its server, changes nothing.
//
// Where the key is to be checked, a Wi-Fi network it carries is handed to root to join first, and a
// key that then cannot reach its server is held while the reader joins the network, and checked again
// by itself once the network is up (waitForNetwork).
//
// A key that fails is not tried again: a person scans again. Every key not taken says why.
func (m *Machine) takeKey(now time.Time, key, named, pin, network string) {
	server, ownPin := m.server(), m.serverPin()
	open := m.setUpLeft(now) > 0
	same := named != "" && SameServer(named, server) && pin == ownPin
	at, atPin, keep := server, ownPin, ""
	switch {
	case open && named != "" && !same:
		at, atPin, keep = named, pin, named
	case open && (server == "" || server == ServerUnreadable):
		m.notTaken(now, noServerNamed, "a key that names no server was scanned at a reader that has none it can use, and changed nothing")
		return
	case open:
	case server == ServerUnreadable, named != "" && server != "" && !same:
		m.notTaken(now, anotherServer, "a key for another server was scanned after the first hour, and changed nothing")
		return
	case named == "" && server == "":
		m.notTaken(now, noServerNamed, "a key that names no server was scanned at a reader that belongs to none, and changed nothing")
		return
	case server == "":
		at, atPin, keep = named, pin, named
	}
	if !open {
		if m.checker == nil {
			m.lookForKey(now)
		}
		if m.checker != nil && m.cannotReach() {
			m.notTaken(now, cannotReachOwn, "a key was scanned after the first hour at a reader whose key cannot reach its server, and changed nothing: it keeps its key")
			return
		}
		if m.checker != nil {
			m.notTaken(now, setUpClosed, "a key was scanned after the first hour at a reader whose key works, and changed nothing")
			return
		}
	}
	if m.o.TakeKey == nil {
		m.notTaken(now, cannotTakeOne, "a key was scanned at a reader that cannot take one")
		return
	}
	joining := false
	if network != "" {
		if joining = m.joinNetwork(now, network); !joining {
			return
		}
	}
	if keep != "" {
		m.o.Log.Info("a key was scanned, and the reader checks it at the server it names", "server", named, "firstHour", open)
	} else {
		m.o.Log.Info("a key was scanned, and the reader checks it at its server", "firstHour", open)
	}
	ctx, cancel := m.callContext()
	err := m.o.TakeKey.CheckKey(ctx, at, atPin, key)
	cancel()
	if err != nil {
		status := m.keyRefused(err)
		if joining && (status == notReached || status == noNetworkYet) {
			m.waitForNetwork(now, joiningKey{key: key, at: at, pin: atPin, keep: keep, open: open, until: now.Add(JoinWait)})
			return
		}
		m.o.Log.Error("the server did not take the key", "error", err)
		m.notTaken(now, status, "a scanned key was not taken, and changed nothing")
		return
	}
	m.keepKey(now, key, keep, atPin, open)
}

// waitForNetwork holds a key whose scan carried a Wi-Fi network that is not up yet, shows that the
// reader is joining it, and checks the key again by itself every JoinRetry until JoinWait has passed.
// It is the one case in which the reader checks a key again unasked: nothing was refused, the network
// it was given is only still coming up. Anything else scanned ends the wait.
func (m *Machine) waitForNetwork(now time.Time, waiting joiningKey) {
	waiting.next = now.Add(JoinRetry)
	m.joining = &waiting
	m.brief, m.briefUntil = wifiJoining, waiting.until
	m.o.Log.Info("the Wi-Fi network is not up yet: the reader checks the key again once it is", "waitsFor", JoinWait)
}

// checkJoiningKey checks a held key again, where the Pi now has an address. A key that still cannot
// reach its server waits on to the end of JoinWait, and then says the network was not joined. Any other
// answer ends the wait, as the answer to a scan would.
func (m *Machine) checkJoiningKey(now time.Time) {
	waiting := m.joining
	if !now.Before(waiting.until) {
		m.joining = nil
		m.notTaken(now, wifiNotJoined, "the Wi-Fi network a key carried did not come up in time, so the key was not checked")
		return
	}
	waiting.next = now.Add(JoinRetry)
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		return
	}
	ctx, cancel := m.callContext()
	err := m.o.TakeKey.CheckKey(ctx, waiting.at, waiting.pin, waiting.key)
	cancel()
	if err != nil {
		if status := m.keyRefused(err); status != notReached && status != noNetworkYet {
			m.joining = nil
			m.o.Log.Error("the server did not take the key", "error", err)
			m.notTaken(now, status, "a scanned key was not taken, and changed nothing")
		}
		return
	}
	m.joining = nil
	m.o.Log.Info("the Wi-Fi network is up, and the server took the key")
	m.keepKey(now, waiting.key, waiting.keep, waiting.pin, waiting.open)
}

// keepKey saves a key the server took, with the server to keep where that changes and the fingerprint
// pinned for it, and reads the reader's state afresh with it. open says whether it came in the first
// hour. A server kept at the same address as the old, with another fingerprint, keeps the ends of
// sessions the reader has still to tell it.
func (m *Machine) keepKey(now time.Time, key, keep, pin string, open bool) {
	if m.o.SaveKey == nil {
		m.notTaken(now, keyNotSaved, "a key the server took cannot be saved by this reader")
		return
	}
	newServer := keep != "" && !SameServer(keep, m.server())
	if err := m.o.SaveKey(key, keep, pin, open); err != nil {
		m.o.Log.Error("the key could not be saved", "error", err)
		m.notTaken(now, keyNotSaved, "a key the server took could not be saved, and changed nothing")
		return
	}
	switch {
	case keep != "" && open:
		m.o.Log.Info("the server took the key, and it is saved with its server, which is the reader's from now on, over any in its settings", "server", keep)
	case keep != "":
		m.o.Log.Info("the server took the key, and it is saved with its server, which is the reader's from now on", "server", keep)
	default:
		m.o.Log.Info("the server took the key, and it is saved")
	}
	if open {
		m.changeOver(now, newServer)
	}
	m.keyWhy = ""
	m.briefUntil = time.Time{}
	m.lookForKey(now)
}

// joinNetwork reads the Wi-Fi code a key carried and hands the network to root to join, and answers
// whether it did. A code that cannot be read, or a network that cannot be handed over, is shown as a
// refusal, and the key is then not checked. The password is never logged.
func (m *Machine) joinNetwork(now time.Time, code string) bool {
	n, err := wifi.Parse(code)
	if err != nil {
		m.o.Log.Info("a key carried a Wi-Fi code that could not be read", "problem", err.Error())
		m.notTaken(now, wifiNotRead, "a key's Wi-Fi code could not be read, and nothing changed")
		return false
	}
	if m.o.SaveWifi == nil {
		m.notTaken(now, wifiNotSaved, "a key carried a Wi-Fi network at a reader that cannot join one")
		return false
	}
	if err := m.o.SaveWifi(n); err != nil {
		m.o.Log.Error("the Wi-Fi network could not be handed over", "error", err)
		m.notTaken(now, wifiNotSaved, "a key's Wi-Fi network could not be handed over, and nothing changed")
		return false
	}
	m.o.Log.Info("a key carried a Wi-Fi network, handed to root to join", "ssid", n.SSID, "security", string(n.Security))
	return true
}

// changeOver leaves what the reader held with its old key, once a key taken in the first hour replaces
// it, whether or not the old key still worked: a session open is ended, told to the old server where
// the reader still holds a key for it, and the latch goes off, which locks a door kept unlocked. What
// the old server said is forgotten, its waiting screen included, so the state is read afresh, and
// where the server changed, so are the ends of sessions the old one was not told.
func (m *Machine) changeOver(now time.Time, newServer bool) {
	if m.sessionID != "" {
		m.tellServerEnded(now, m.sessionID, EndStopped)
	}
	m.latchOff()
	if newServer {
		m.unsent = nil
	}
	m.checker = nil
	m.inService, m.why, m.waiting, m.place = true, "", plugins.Screen{}, ""
	m.mayCheck, m.every, m.waitUntil, m.reportAfter = true, 0, time.Time{}, time.Time{}
	m.lasting = m.notSetUp("")
	m.o.Log.Info("the reader is locked, and reads its state afresh with the key it took")
}

// setUpLeft is how long is left of the first hour after the computer started, by its uptime, and zero
// once the hour has passed or where the uptime cannot be read, when it is closed. Once closed it stays
// closed for the life of the program. now is when it was asked.
func (m *Machine) setUpLeft(now time.Time) time.Duration {
	if m.hourOver {
		return 0
	}
	up, err := m.uptime()
	if err != nil || up >= FirstHour {
		m.hourOver = true
		if m.started {
			m.o.Log.Info("the first hour since the computer started has passed: a scanned key is now taken only by a reader with no key that works")
		}
		return 0
	}
	return FirstHour - up
}

// uptime is the computer's uptime, or an error where it cannot be read or none is given.
func (m *Machine) uptime() (time.Duration, error) {
	if m.o.Uptime == nil {
		return 0, errors.New("the reader is given no uptime")
	}
	up, err := m.o.Uptime()
	if err == nil && up < 0 {
		err = fmt.Errorf("the uptime read is below zero")
	}
	return up, err
}

// sayFirstHour logs once, as the reader starts, whether the first hour is open and until when by the
// computer's uptime.
func (m *Machine) sayFirstHour() {
	if m.o.Uptime == nil {
		m.hourOver = true
		return
	}
	up, err := m.uptime()
	switch {
	case err != nil:
		m.hourOver = true
		m.o.Log.Error("the computer's uptime cannot be read, so a scanned key is taken only by a reader with no key that works", "error", err)
	case up >= FirstHour:
		m.hourOver = true
		m.o.Log.Info("the first hour since the computer started has passed: a scanned key is taken only by a reader with no key that works", "uptime", up.Round(time.Second))
	default:
		m.o.Log.Info("in the first hour since the computer started, a scanned key is taken over the reader's own", "uptime", up.Round(time.Second), "openUntilUptime", FirstHour)
	}
}

// cannotReach says whether the reader's server is out of reach now, as the reader shows it: a key it
// holds that has had no answer, which it keeps, since a fault in the network is no reason to drop it.
// A clock not set yet is not this, since it mends by itself.
func (m *Machine) cannotReach() bool {
	return m.lasting.State == plugins.Unreachable && m.lasting.Reason == "unreachable"
}

// keyRefused is what a key the server did not take shows.
func (m *Machine) keyRefused(err error) plugins.Status {
	switch {
	case errors.Is(err, ErrKeyRefused):
		return keyNotGood
	case errors.Is(err, ErrOverLimit):
		return tooManyTries
	case errors.Is(err, ErrClockNotSet):
		return notReadyYet
	case errors.Is(err, ErrAddressNotAllowed):
		return keyOffNetwork
	case errors.Is(err, ErrNotTrusted):
		return notTrusted
	case errors.Is(err, ErrRedirected):
		return redirected
	case errors.Is(err, ErrAnswerUnreadable):
		return answerNotRead
	case callerRefused(err) || errors.Is(err, ErrNotOffered):
		return keyNotTaken
	}
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		return noNetworkYet
	}
	return notReached
}
