package core

import (
	"context"
	"errors"
	"regexp"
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

// scanTypeOf tells a set-up code from a credential, by its form.
func scanTypeOf(scan string) scanType {
	switch {
	case setUpForm.MatchString(scan):
		return aSetUpCode
	case strings.HasPrefix(scan, SetUpPrefix):
		return aBadSetUpCode
	}
	return aCredential
}

// The words a scanned set-up code shows. Each is shown for a while, over the screen that lasts.
var (
	alreadySetUp   = plugins.Status{State: plugins.Refused, Reason: "alreadySetUp", Line1: "Already set up", Line2: "To set it up again, revoke it on the server first"}
	codeNotRead    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpCodeNotRead", Line1: "Code not read", Line2: "Scan the set-up code again"}
	codeNotGood    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpCodeNotGood", Line1: "Code not good", Line2: "Ask for a new set-up code"}
	tooManyTries   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpOverLimit", Line1: "Too many tries", Line2: "Wait a minute, then scan the code again"}
	notReadyYet    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpClockNotSet", Line1: "Not ready yet", Line2: "Waiting for the clock: scan again in a minute"}
	notReached     = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "Scan the code again in a minute"}
	noNetworkYet   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpUnreachable", Line1: "Server not reached", Line2: "No network: check the cable or Wi-Fi"}
	codeNotTaken   = plugins.Status{State: plugins.NotSetUp, Reason: "setUpRefused", Line1: "Code not taken", Line2: "Ask for a new set-up code, or tell a volunteer"}
	codeOffNetwork = plugins.Status{State: plugins.NotSetUp, Reason: "setUpAddressNotAllowed", Line1: "Code not taken", Line2: "Not on the building's network: check its network"}
	keyNotSaved    = plugins.Status{State: plugins.NotSetUp, Reason: "setUpKeyNotSaved", Line1: "Key not saved", Line2: "The reader needs a look: tell a volunteer"}
	cannotTakeOne  = plugins.Status{State: plugins.NotSetUp, Reason: "setUpNotOffered", Line1: "Code not taken", Line2: "This reader cannot take a set-up code"}
)

// setUpScan acts on a scan that is a set-up code, or begins as one. It answers false for a credential,
// which the loop then handles as any other.
func (m *Machine) setUpScan(now time.Time, scan string) bool {
	switch scanTypeOf(scan) {
	case aBadSetUpCode:
		m.o.Log.Info("a scan began as a set-up code and is not one, so it was sent nowhere")
		m.showBriefly(now, m.aboutSetUp(codeNotRead))
		return true
	case aSetUpCode:
		m.takeCode(now, scan)
		return true
	}
	return false
}

// takeCode hands a scanned set-up code to the server, once, if the reader is not set up. A reader that
// is set up, or in a demonstration, which only a working key can be, changes nothing. A code that fails
// is not tried again: a person scans again.
func (m *Machine) takeCode(now time.Time, code string) {
	if m.checker == nil && m.demo == "" {
		m.lookForKey(now)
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
	m.o.Log.Info("a set-up code was scanned, and the reader hands it to the server")
	ctx, cancel := context.WithTimeout(context.Background(), m.o.CallTimeout)
	key, err := m.o.TakeCode.TakeCode(ctx, code)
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
	if err := m.o.SaveKey(key); err != nil {
		m.o.Log.Error("the key a set-up code brought could not be saved", "error", err)
		m.showBriefly(now, m.aboutSetUp(keyNotSaved))
		return
	}
	m.o.Log.Info("the server took the set-up code, and the reader's key is saved")
	m.code, m.secret, m.link = "", "", ""
	m.keyWhy = ""
	m.briefUntil = time.Time{}
	m.lookForKey(now)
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
	case callerRefused(err) || errors.Is(err, ErrKeyRefused) || errors.Is(err, ErrNotOffered):
		return codeNotTaken
	}
	if m.o.Address != nil && m.o.Address() == NoNetwork {
		return noNetworkYet
	}
	return notReached
}
