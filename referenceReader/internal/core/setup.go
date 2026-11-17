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

// Setting a reader up by a code the server shows. An admin adds the reader on the server, the server
// shows a set-up code as text and as a QR code, and a person holds it up to the reader's scanner. A
// reader that is not set up hands the code to the server as it was scanned, and saves the key that
// comes back. A reader that is set up never uses one, so a person holding a fresh code cannot move a
// working door's reader to another record by walking up to it. A set-up code is never sent to the
// access check, in any state, and never logged or shown.
//
// A reader belongs to one server: the one fixed in its settings, or else the one named by the first
// set-up code it took. A code may carry the address of the server that made it, after one space. A
// reader that belongs to no server yet takes that address, and keeps it with its key. A reader that
// belongs to a server uses nothing from a code that names another, and is moved only by a reset at the
// reader. The address is never sent: the server is handed the code alone.

// SetUpPrefix is how a set-up code begins. A printed code that is a credential begins mhc_, and a key
// mhk_.
const SetUpPrefix = "mhs_"

// setUpForm is the whole form of a set-up code, as the server makes it: the prefix and 12 capitals and
// digits, with 0, 1, I, L, O and U left out.
var setUpForm = regexp.MustCompile(`^` + SetUpPrefix + `[2-9A-HJKMNP-TV-Z]{12}$`)

// scanType is what a scan is: a credential, a set-up code, or text that begins as a set-up code and is
// not one, which is neither and is sent nowhere.
type scanType int

const (
	aCredential scanType = iota
	aSetUpCode
	aBadSetUpCode
)

// readScan tells a set-up code from a credential, by its form, and splits a set-up code into the code
// and the server's address, which is empty where the scan carries none. A set-up code as scanned is
// the code alone, or the code, one space and the server's address, as ServerAddress has it. Anything
// else that begins as a set-up code is not one.
func readScan(scan string) (what scanType, code, server string) {
	if !strings.HasPrefix(scan, SetUpPrefix) {
		return aCredential, "", ""
	}
	code, server, carries := strings.Cut(scan, " ")
	if !setUpForm.MatchString(code) {
		return aBadSetUpCode, "", ""
	}
	if !carries {
		return aSetUpCode, code, ""
	}
	if _, err := ServerAddress(server); err != nil {
		return aBadSetUpCode, "", ""
	}
	return aSetUpCode, code, server
}

// ServerAddress checks the address of a server as a set-up code carries it: https, a host name or an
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
// the reader belongs to a server and takes no code at all, and is reset at the reader to be set up.
const ServerUnreadable = "(unreadable)"

// The words a scanned set-up code shows. Each is shown for a while, over the screen that lasts.
var (
	alreadySetUp   = plugins.Status{State: plugins.Refused, Reason: "alreadySetUp", Line1: "Already set up", Line2: "To set it up again, revoke it on the server first"}
	anotherServer  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpAnotherServer", Line1: "Wrong server", Line2: "It belongs to another server: reset it at the reader to move it"}
	noServerNamed  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNoServer", Line1: "Code has no server", Line2: "Scan the code from the server's set-up page"}
	cannotReachOwn = plugins.Status{State: plugins.Unreachable, Reason: "setUpCannotReachServer", Line1: "Cannot reach its server", Line2: "To set it up again, reset it at the reader"}
	codeNotRead    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpCodeNotRead", Line1: "Code not read", Line2: "Scan the set-up code again"}
	codeNotGood    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpCodeNotGood", Line1: "Code not good", Line2: "Ask for a new set-up code"}
	tooManyTries   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpOverLimit", Line1: "Too many tries", Line2: "Wait a minute, then scan the code again"}
	notReadyYet    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpClockNotSet", Line1: "Not ready yet", Line2: "Waiting for the clock: scan again in a minute"}
	notReached     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "Scan the code again in a minute"}
	noNetworkYet   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "No network: check the cable or Wi-Fi"}
	notTrusted     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNotTrusted", Line1: "Server not trusted", Line2: "Check the code, or tell a volunteer"}
	codeNotTaken   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpRefused", Line1: "Code not taken", Line2: "Ask for a new set-up code, or tell a volunteer"}
	codeOffNetwork = plugins.Status{State: plugins.NotSetUp, Reason: "setUpAddressNotAllowed", Line1: "Code not taken", Line2: "Not on the building's network: check its network"}
	keyNotSaved    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpKeyNotSaved", Line1: "Key not saved", Line2: "The reader needs a look: tell a volunteer"}
	cannotTakeOne  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNotOffered", Line1: "Code not taken", Line2: "This reader cannot take a set-up code"}
)

// setUpScan acts on a scan that is a set-up code, or begins as one. It answers false for a credential,
// which the loop then handles as any other.
func (m *Machine) setUpScan(now time.Time, scan string) bool {
	what, code, server := readScan(scan)
	switch what {
	case aBadSetUpCode:
		m.o.Log.Info("a scan began as a set-up code and is not one, so it was sent nowhere")
		m.showBriefly(now, m.aboutSetUp(codeNotRead))
		return true
	case aSetUpCode:
		m.takeCode(now, code, server)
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

// takeCode hands a scanned set-up code to the server, once, if the reader is not set up. named is the
// server's address the code carried, and empty for none. A reader that belongs to another server uses
// nothing from the code. A reader that belongs to none, shown a code that names none, cannot use it. A
// reader that is set up, or in a demonstration, which only a working key can be, changes nothing. A
// code that fails is not tried again: a person scans again.
func (m *Machine) takeCode(now time.Time, code, named string) {
	server := m.server()
	switch {
	case server == ServerUnreadable, named != "" && server != "" && !SameServer(named, server):
		m.o.Log.Info("a set-up code for another server was scanned, and changed nothing: the reader is reset at the reader to be moved")
		m.showBriefly(now, m.aboutSetUp(anotherServer))
		return
	case named == "" && server == "":
		m.o.Log.Info("a set-up code that names no server was scanned at a reader that belongs to none, and changed nothing")
		m.showBriefly(now, m.aboutSetUp(noServerNamed))
		return
	}
	if m.checker == nil && m.demo == "" {
		m.lookForKey(now)
	}
	if m.checker != nil && m.demo == "" && m.cannotReach() {
		m.o.Log.Info("a set-up code was scanned at a reader whose key cannot reach its server, and changed nothing: it keeps its key, and is reset at the reader to be set up again")
		m.showBriefly(now, cannotReachOwn)
		return
	}
	if m.checker != nil || m.demo != "" {
		m.o.Log.Info("a set-up code was scanned at a reader that is set up, and changed nothing")
		m.showBriefly(now, alreadySetUp)
		return
	}
	if m.o.TakeCode == nil {
		m.showBriefly(now, m.aboutSetUp(cannotTakeOne))
		return
	}
	learned := ""
	if server == "" {
		server, learned = named, named
		m.o.Log.Info("a set-up code was scanned at a reader that belongs to no server, and the reader hands it to the server it names", "server", named)
	} else {
		m.o.Log.Info("a set-up code was scanned, and the reader hands it to its server")
	}
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	key, err := m.o.TakeCode.TakeCode(ctx, server, code)
	cancel()
	if err != nil {
		m.o.Log.Error("the server did not take the set-up code", "error", err)
		m.showBriefly(now, m.aboutSetUp(m.codeRefused(err)))
		return
	}
	if m.o.SaveKey == nil {
		m.showBriefly(now, m.aboutSetUp(keyNotSaved))
		return
	}
	if err := m.o.SaveKey(key, learned); err != nil {
		m.o.Log.Error("the key a set-up code brought could not be saved", "error", err)
		m.showBriefly(now, m.aboutSetUp(keyNotSaved))
		return
	}
	if learned != "" {
		m.o.Log.Info("the server took the set-up code, and the reader's key is saved with its server, which is the reader's from now on", "server", learned)
	} else {
		m.o.Log.Info("the server took the set-up code, and the reader's key is saved")
	}
	m.code, m.secret, m.link = "", "", ""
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

// aboutSetUp is a status about a scanned set-up code as this reader shows it: at a reader that is not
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

// codeRefused is what a set-up code the server did not take shows.
func (m *Machine) codeRefused(err error) plugins.Status {
	switch {
	case errors.Is(err, ErrCodeGone):
		return codeNotGood
	case errors.Is(err, ErrAlreadySetUp):
		return alreadySetUp
	case errors.Is(err, ErrOverLimit):
		return tooManyTries
	case errors.Is(err, ErrClockNotSet):
		return notReadyYet
	case errors.Is(err, ErrAddressNotAllowed):
		return codeOffNetwork
	case errors.Is(err, ErrNotTrusted):
		return notTrusted
	case callerRefused(err) || errors.Is(err, ErrKeyRefused) || errors.Is(err, ErrNotOffered):
		return codeNotTaken
	}
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		return noNetworkYet
	}
	return notReached
}
