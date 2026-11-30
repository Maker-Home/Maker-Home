package standin

import (
	"bytes"
	"encoding/json"
	"fmt"
	"strings"
	"time"
)

// Screen is a waiting screen: a layout's name and its values, in order. A value is one line of text.
type Screen struct {
	Layout string
	Values []Value
}

// Value is one named value of a screen.
type Value struct {
	Name string
	Text string
}

// MarshalJSON writes the screen as the server sends it, with the values as one object in their order.
func (s Screen) MarshalJSON() ([]byte, error) {
	var values bytes.Buffer
	values.WriteByte('{')
	for i, value := range s.Values {
		if i > 0 {
			values.WriteByte(',')
		}
		name, err := json.Marshal(value.Name)
		if err != nil {
			return nil, err
		}
		text, err := json.Marshal(value.Text)
		if err != nil {
			return nil, err
		}
		values.Write(name)
		values.WriteByte(':')
		values.Write(text)
	}
	values.WriteByte('}')
	return json.Marshal(struct {
		Layout string          `json:"layout"`
		Values json.RawMessage `json:"values"`
	}{s.Layout, values.Bytes()})
}

// scriptAnswer is what the script answers one scan with, in the shape of the access check's answer
// (docs/design.md ACC-8).
type scriptAnswer struct {
	Allowed   bool
	Reason    string
	Line1     string
	Line2     string
	SessionID string
	Seconds   int
}

// sessionPrefix begins the id of every session a scene's script opens.
const sessionPrefix = "standIn"

// script is the scene playing, with the session its script has open. It is not safe for use from two
// goroutines at once.
type script struct {
	Scene
	session *session
	count   int
	// opened are the ids of every session the script opened, and ended those ended by an act: an end
	// sent, Done, or a scan off. One past its limit is over without being ended so.
	opened, ended map[string]bool
}

type session struct {
	id      string
	person  string
	started time.Time
	ends    time.Time
}

// newScript starts playing a scene's script, with no session open.
func newScript(scene Scene) *script {
	return &script{Scene: scene.copied(), opened: map[string]bool{}, ended: map[string]bool{}}
}

// words are the server's words for the reasons of its first slice, and the script's own, each line at
// most 20 characters, for the refusals the server has not yet.
var words = map[string][2]string{
	"credentialUnknown":    {"Code not known", "Ask for a new one"},
	"suspended":            {"Access suspended", "Ask an admin"},
	"noMembership":         {"No membership", "Join to use this"},
	"membershipPending":    {"Not a member yet", "Finish joining"},
	"membershipLapsed":     {"Dues not paid", "Pay to use this"},
	"badgeExpired":         {"Code too old", "Show the badge again"},
	"badgeReplayed":        {"Code already used", "Wait for a new code"},
	"enrollmentRevoked":    {"Phone not enrolled", "Set up phone again"},
	"outsideHours":         {"Outside your hours", "Check your plan"},
	"passNotValidNow":      {"Pass not valid now", "Check the class time"},
	"passNotValidHere":     {"Pass not valid here", "Use your class door"},
	"ruleDenied":           {"Not allowed", "Ask a volunteer"},
	"certificationMissing": {"Not certified", "Take Laser Basics"},
	"certificationExpired": {"Certificate expired", "Take Laser Basics"},
	"ageLimit":             {"Age limit", "Members 18 and over"},
	"guardianRequired":     {"Guardian needed", "Come with a guardian"},
	"agreementMissing":     {"Not signed yet", "Sign on your phone"},
	"outOfService":         {"Out of service", "Back soon"},
	"inUse":                {"In use", "Try again later"},
}

func refusal(reason string, bare bool) scriptAnswer {
	refused := scriptAnswer{Reason: reason}
	if !bare {
		said, ok := words[reason]
		if !ok {
			said = [2]string{"Not allowed", "Refused at the bench"}
		}
		refused.Line1, refused.Line2 = said[0], said[1]
	}
	return refused
}

// answer answers one scanned text by the script. The person is the text scanned, which is enough for
// a bench.
//   - "refuse" or "refuse-<reason>": refused with that reason, certificationMissing when none is given.
//   - "bare-<reason>": refused with that reason and no words, so the reader shows its own.
//   - "overdue": allowed at a door, with "Payment overdue".
//   - "allow": allowed, even where the scene refuses ordinary scans.
//   - Anything else: allowed, or refused with the scene's reason where it has one. A device opens a
//     session, and a scan by another person while it is open is refused as in use. A scan by the same
//     person extends it from now where the device is on only, and ends it where it is on and off,
//     answered as the server answers a scan off: not allowed, with the reason sessionEnded, the
//     session's id, no seconds, and "Session ended" and its length.
//
// While it is out of service every scan is refused with outOfService.
func (p *script) answer(credential string, now time.Time) scriptAnswer {
	p.expire(now)
	switch {
	case strings.HasPrefix(credential, "bare-"):
		return refusal(strings.TrimPrefix(credential, "bare-"), true)
	case strings.HasPrefix(credential, "refuse-"):
		return refusal(strings.TrimPrefix(credential, "refuse-"), false)
	case strings.HasPrefix(credential, "refuse"):
		return refusal("certificationMissing", false)
	case credential == "overdue" && !p.Device:
		return scriptAnswer{Allowed: true, Line1: p.Member, Line2: "Payment overdue", Seconds: p.Seconds}
	case p.OutOfService != "":
		refused := refusal("outOfService", false)
		refused.Line2 = p.OutOfService
		return refused
	case p.Refuses != "" && credential != AllowCard:
		return refusal(p.Refuses, false)
	case !p.Device:
		return scriptAnswer{Allowed: true, Line1: p.Member, Line2: p.Opened, Seconds: p.Seconds}
	case p.session != nil && p.session.person != credential:
		return refusal("inUse", false)
	case p.session != nil && p.OnAndOff:
		id, lasted := p.session.id, length(now.Sub(p.session.started))
		p.end(id)
		return scriptAnswer{Reason: sessionEnded, Line1: "Session ended", Line2: lasted, SessionID: id}
	case p.session != nil:
		p.session.ends = now.Add(time.Duration(p.Seconds) * time.Second)
		return scriptAnswer{Allowed: true, Line1: p.Member, Line2: "Session extended", SessionID: p.session.id, Seconds: p.Seconds}
	}
	p.count++
	// A session ends by itself at its limit, as the server's do, so one a reader never says it ended is
	// over then.
	p.session = &session{id: fmt.Sprintf("%s%d", sessionPrefix, p.count), person: credential, started: now, ends: now.Add(time.Duration(p.Seconds) * time.Second)}
	p.opened[p.session.id] = true
	return scriptAnswer{Allowed: true, Line1: p.Member, Line2: p.Opened, SessionID: p.session.id, Seconds: p.Seconds}
}

// sessionEnded is the reason a scan off is answered with: the server has ended the session it names.
const sessionEnded = "sessionEnded"

// length is how long a session lasted, in the words the answer that ends it gives: "1 h 12 min",
// "12 min", or "Under a minute".
func length(d time.Duration) string {
	hours, minutes := int(d/time.Hour), int(d%time.Hour/time.Minute)
	switch {
	case hours > 0:
		return fmt.Sprintf("%d h %d min", hours, minutes)
	case minutes > 0:
		return fmt.Sprintf("%d min", minutes)
	}
	return "Under a minute"
}

// end ends the session with this id, open or past its limit, if the script opened it.
func (p *script) end(id string) {
	if p.session != nil && p.session.id == id {
		p.session = nil
	}
	if p.opened[id] {
		p.ended[id] = true
	}
}

// had says whether the script opened the session with this id, and whether it has been ended by an
// act since.
func (p *script) had(id string) (opened, ended bool) {
	return p.opened[id], p.ended[id]
}

// openSession is the session open now, its id, when it started and when it ends, or false for none.
func (p *script) openSession(now time.Time) (id string, started, ends time.Time, open bool) {
	p.expire(now)
	if p.session == nil {
		return "", time.Time{}, time.Time{}, false
	}
	return p.session.id, p.session.started, p.session.ends, true
}

// open is the id of the session open now, and empty for none.
func (p *script) open(now time.Time) string {
	p.expire(now)
	if p.session == nil {
		return ""
	}
	return p.session.id
}

func (p *script) expire(now time.Time) {
	if p.session != nil && !now.Before(p.session.ends) {
		p.session = nil
	}
}

// waiting is the waiting screen now, with a device's state "In use" while a session is open, and nil
// where the scene sends none.
func (p *script) waiting(now time.Time) *Screen {
	if p.Screen == nil {
		return nil
	}
	screen := *p.Screen
	screen.Values = append([]Value(nil), screen.Values...)
	if p.open(now) != "" {
		for i, value := range screen.Values {
			if value.Name == "state" {
				screen.Values[i].Text = "In use"
			}
		}
	}
	return &screen
}
