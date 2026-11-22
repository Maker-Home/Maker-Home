package core

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/url"
	"regexp"
	"strconv"
	"strings"
	"time"

	"makerhome/referenceReader/plugins"
)

// Setting a reader up by the key the server shows. An admin sets the reader up on the server's
// Hardware page, which shows its key once, as text and as a QR code, and a person holds it up to the
// reader's scanner. A reader that is not set up checks the key with the read of who is calling at its
// server, and keeps it only where the server answers 200. A reader that is set up never takes one, so
// a person holding a key cannot move a working door's reader to another record by walking up to it. A
// key is never sent to the access check, in any state, and never logged or shown.
//
// A reader belongs to one server: the one fixed in its settings, or else the one named by the first
// key it took. A key may carry the address of the server that made it, after one space. A reader that
// belongs to no server yet takes that address, and keeps it with its key. A reader that belongs to a
// server uses nothing from a key that names another, and is moved only by a reset at the reader.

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

// readScan tells a key from a credential, by its form, and splits a key into the key and the server's
// address, which is empty where the scan carries none. A key as scanned is the key alone, or the key,
// one space and the server's address, as ServerAddress has it. Anything else that begins as a key is
// not one.
func readScan(scan string) (what scanType, key, server string) {
	if !strings.HasPrefix(scan, KeyPrefix) {
		return aCredential, "", ""
	}
	key, server, carries := strings.Cut(scan, " ")
	if !keyForm.MatchString(key) {
		return aBadKey, "", ""
	}
	if !carries {
		return aKey, key, ""
	}
	if _, err := ServerAddress(server); err != nil {
		return aBadKey, "", ""
	}
	return aKey, key, server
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

// The words a scanned key shows. Each is shown for a while, over the screen that lasts.
var (
	alreadySetUp   = plugins.Status{State: plugins.Refused, Reason: "alreadySetUp", Line1: "Already set up", Line2: "To set it up again, replace its key on the server first"}
	anotherServer  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpAnotherServer", Line1: "Wrong server", Line2: "It belongs to another server: reset it at the reader to move it"}
	noServerNamed  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNoServer", Line1: "Key has no server", Line2: "Scan the key from the Hardware page"}
	cannotReachOwn = plugins.Status{State: plugins.Unreachable, Reason: "setUpCannotReachServer", Line1: "Cannot reach its server", Line2: "To set it up again, reset it at the reader"}
	keyNotRead     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpKeyNotRead", Line1: "Key not read", Line2: "Scan the key again"}
	keyNotGood     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpKeyNotGood", Line1: "Key not good", Line2: "Ask for the key to be shown again on the Hardware page"}
	tooManyTries   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpOverLimit", Line1: "Too many tries", Line2: "Wait a minute, then scan the key again"}
	notReadyYet    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpClockNotSet", Line1: "Not ready yet", Line2: "Waiting for the clock: scan again in a minute"}
	notReached     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "Scan the key again in a minute"}
	noNetworkYet   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "No network: check the cable or Wi-Fi"}
	notTrusted     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNotTrusted", Line1: "Server not trusted", Line2: "Check the address, or tell an admin"}
	redirected     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpRedirected", Line1: "Key not taken", Line2: "The server sent it elsewhere: check the address"}
	keyNotTaken    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpRefused", Line1: "Key not taken", Line2: "Ask for the key to be shown again, or tell an admin"}
	keyOffNetwork  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpAddressNotAllowed", Line1: "Key not taken", Line2: "Not on the building's network: check its network"}
	keyNotSaved    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpKeyNotSaved", Line1: "Key not saved", Line2: "The reader needs a look: tell an admin"}
	cannotTakeOne  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNotOffered", Line1: "Key not taken", Line2: "This reader cannot take a key"}
)

// setUpScan acts on a scan that is a key, or begins as one. It answers false for a credential, which
// the loop then handles as any other.
func (m *Machine) setUpScan(now time.Time, scan string) bool {
	what, key, server := readScan(scan)
	switch what {
	case aBadKey:
		m.o.Log.Info("a scan began as a key and is not one, so it was sent nowhere")
		m.showBriefly(now, m.aboutSetUp(keyNotRead))
		return true
	case aKey:
		m.takeKey(now, key, server)
		return true
	}
	return false
}

// server is the address of the server the reader belongs to, and empty while it belongs to none.
func (m *Machine) server() string {
	if m.o.Server == nil {
		return ""
	}
	return m.o.Server()
}

// takeKey checks a scanned key at the reader's server, once, if the reader is not set up, and keeps
// it where the server answers 200. named is the server's address the key carried, and empty for none.
// A reader that belongs to another server uses nothing from the key. A reader that belongs to none,
// shown a key that names none, cannot use it. A reader whose key works, or in a demonstration, which
// only a working key can be, changes nothing, and nor does one whose key cannot reach its server. A key
// that fails is not tried again: a person scans again.
func (m *Machine) takeKey(now time.Time, key, named string) {
	server := m.server()
	switch {
	case server == ServerUnreadable, named != "" && server != "" && !SameServer(named, server):
		m.o.Log.Info("a key for another server was scanned, and changed nothing: the reader is reset at the reader to be moved")
		m.showBriefly(now, m.aboutSetUp(anotherServer))
		return
	case named == "" && server == "":
		m.o.Log.Info("a key that names no server was scanned at a reader that belongs to none, and changed nothing")
		m.showBriefly(now, m.aboutSetUp(noServerNamed))
		return
	}
	if m.checker == nil && m.demo == "" {
		m.lookForKey(now)
	}
	if m.checker != nil && m.demo == "" && m.cannotReach() {
		m.o.Log.Info("a key was scanned at a reader whose key cannot reach its server, and changed nothing: it keeps its key, and is reset at the reader to be set up again")
		m.showBriefly(now, cannotReachOwn)
		return
	}
	if m.checker != nil || m.demo != "" {
		m.o.Log.Info("a key was scanned at a reader whose key works, and changed nothing")
		m.showBriefly(now, alreadySetUp)
		return
	}
	if m.o.TakeKey == nil {
		m.showBriefly(now, m.aboutSetUp(cannotTakeOne))
		return
	}
	learned := ""
	if server == "" {
		server, learned = named, named
		m.o.Log.Info("a key was scanned at a reader that belongs to no server, and the reader checks it at the server it names", "server", named)
	} else {
		m.o.Log.Info("a key was scanned, and the reader checks it at its server")
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	err := m.o.TakeKey.CheckKey(ctx, server, key)
	cancel()
	if err != nil {
		m.o.Log.Error("the server did not take the key", "error", err)
		m.showBriefly(now, m.aboutSetUp(m.keyRefused(err)))
		return
	}
	if m.o.SaveKey == nil {
		m.showBriefly(now, m.aboutSetUp(keyNotSaved))
		return
	}
	if err := m.o.SaveKey(key, learned); err != nil {
		m.o.Log.Error("the key could not be saved", "error", err)
		m.showBriefly(now, m.aboutSetUp(keyNotSaved))
		return
	}
	if learned != "" {
		m.o.Log.Info("the server took the key, and it is saved with its server, which is the reader's from now on", "server", learned)
	} else {
		m.o.Log.Info("the server took the key, and it is saved")
	}
	m.keyWhy = ""
	m.briefUntil = time.Time{}
	m.lookForKey(now)
}

// cannotReach says whether the reader's server is out of reach now, as the reader shows it: a key it
// holds that has had no answer, which it keeps, since a fault in the network is no reason to drop it.
// A clock not set yet is not this, since it mends by itself.
func (m *Machine) cannotReach() bool {
	return m.lasting.State == plugins.Unreachable && m.lasting.Reason == "unreachable"
}

// aboutSetUp is a status about a scanned key as this reader shows it: at a reader that is not
// set up, a screen of not set up with the address at its foot, as every screen of not set up has, so it
// is drawn whether or not the screen shows answers; and at one that is set up, a refusal, so the mark
// that the server is in reach stays.
func (m *Machine) aboutSetUp(status plugins.Status) plugins.Status {
	if m.checker != nil || m.demo != "" {
		status.State = plugins.Refused
		return status
	}
	status.State, status.Address = plugins.NotSetUp, m.notSetUp("").Address
	return status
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
	case callerRefused(err) || errors.Is(err, ErrNotOffered):
		return keyNotTaken
	}
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		return noNetworkYet
	}
	return notReached
}
