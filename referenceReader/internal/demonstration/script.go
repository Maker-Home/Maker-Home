package demonstration

import (
	"fmt"
	"strings"
	"time"
)

// Answer is what the script answers one scan with, in the shape of the access check's answer
// (docs/design.md ACC-8).
type Answer struct {
	Allowed   bool
	Reason    string
	Line1     string
	Line2     string
	SessionID string
	Seconds   int
}

// Play is one demonstration being played, with the session its script has open. It is not safe for
// use from two goroutines at once.
type Play struct {
	Demonstration
	// Prefix begins every session's id.
	Prefix  string
	session *session
	count   int
}

type session struct {
	id     string
	person string
	ends   time.Time
}

// NewPlay starts playing a demonstration, with no session open.
func NewPlay(d Demonstration, prefix string) *Play {
	return &Play{Demonstration: d.Copied(), Prefix: prefix}
}

// words are the server's words for the reasons of its first slice, and the script's own, each line at
// most 20 characters, for the refusals the server has not yet.
var words = map[string][2]string{
	"credentialUnknown":    {"Code not known", "Ask for a new one"},
	"suspended":            {"Access suspended", "Ask an admin"},
	"noMembership":         {"No membership", "Join to use this"},
	"membershipPending":    {"Not a member yet", "Finish joining"},
	"membershipLapsed":     {"Dues not paid", "Pay to use this"},
	"membershipPaused":     {"Membership paused", "Resume to use this"},
	"badgeExpired":         {"Code too old", "Show the badge again"},
	"badgeReplayed":        {"Code already used", "Wait for a new code"},
	"enrollmentRevoked":    {"Phone not enrolled", "Set it up again"},
	"outsideHours":         {"Outside your hours", "Check your plan"},
	"passNotValidNow":      {"Pass not valid now", "Check the class time"},
	"passNotValidHere":     {"Pass not valid here", "Use your class door"},
	"ruleDenied":           {"Not allowed", "Ask a volunteer"},
	"certificationMissing": {"Not certified", "Take Laser Basics"},
	"certificationExpired": {"Certificate expired", "Take Laser Basics"},
	"ageLimit":             {"Age limit", "Members 18 and over"},
	"guardianRequired":     {"Guardian needed", "Come with a guardian"},
	"agreementMissing":     {"Agreement needed", "Sign the waiver"},
	"outOfService":         {"Out of service", "Back soon"},
	"inUse":                {"In use", "Wait till it is free"},
}

// Words are the script's two lines for a reason, and false for a reason it has no words for.
func Words(reason string) ([2]string, bool) {
	said, ok := words[reason]
	return said, ok
}

// callerWords are the two lines the reader shows for each refusal of the reader itself, which a
// caller card is answered with in a demonstration. The stand-in server refuses the call instead.
var callerWords = map[string][2]string{
	"permissionMissing": {"Out of order", "This reader may not check codes just now"},
	"addressBlocked":    {"Out of order", "The server has blocked this reader: tell a volunteer"},
	"overLimit":         {"Too busy", "Try again in a minute"},
	"malformed":         {"Out of order", "The reader needs a look: tell a volunteer"},
	"requestTooLarge":   {"Out of order", "The reader needs a look: tell a volunteer"},
}

func refusal(reason string, bare bool) Answer {
	refused := Answer{Reason: reason}
	if !bare {
		said, ok := words[reason]
		if !ok {
			said = [2]string{"Not allowed", "Refused at the bench"}
		}
		refused.Line1, refused.Line2 = said[0], said[1]
	}
	return refused
}

// Answer answers one scanned text by the script. The person is the text scanned, which is enough for
// a demonstration.
//   - "scene:<name>": refused with Chosen, since only the server chooses a demonstration.
//   - "caller-<code>": refused with the words the reader shows for that refusal of the reader itself.
//   - "refuse" or "refuse-<reason>": refused with that reason, certificationMissing when none is given.
//   - "bare-<reason>": refused with that reason and no words, so the reader shows its own.
//   - "overdue": allowed at a door, with "Payment overdue".
//   - "allow": allowed, even where the demonstration refuses ordinary scans.
//   - Anything else: allowed, or refused with the demonstration's reason where it has one. A device
//     opens a session, and a scan by another person while it is open is refused as in use. A scan by
//     the same person extends it where the device is on only, and ends it where it is on and off.
//
// While it is out of service every scan is refused with outOfService.
func (p *Play) Answer(credential string, now time.Time) Answer {
	p.expire(now)
	if strings.HasPrefix(credential, SceneCard) {
		return Answer{Reason: "demonstrationChosen", Line1: Chosen[0], Line2: Chosen[1]}
	}
	if code, ok := strings.CutPrefix(credential, "caller-"); ok {
		if said, known := callerWords[code]; known {
			return Answer{Reason: code, Line1: said[0], Line2: said[1]}
		}
	}
	switch {
	case strings.HasPrefix(credential, "bare-"):
		return refusal(strings.TrimPrefix(credential, "bare-"), true)
	case strings.HasPrefix(credential, "refuse-"):
		return refusal(strings.TrimPrefix(credential, "refuse-"), false)
	case strings.HasPrefix(credential, "refuse"):
		return refusal("certificationMissing", false)
	case credential == "overdue" && !p.Device:
		return Answer{Allowed: true, Line1: p.Member, Line2: "Payment overdue", Seconds: p.Seconds}
	case p.OutOfService != "":
		refused := refusal("outOfService", false)
		refused.Line2 = p.OutOfService
		return refused
	case p.Refuses != "" && credential != AllowCard:
		return refusal(p.Refuses, false)
	case !p.Device:
		return Answer{Allowed: true, Line1: p.Member, Line2: p.Opened, Seconds: p.Seconds}
	case p.session != nil && p.session.person != credential:
		return refusal("inUse", false)
	case p.session != nil && p.OnAndOff:
		id := p.session.id
		p.session = nil
		return Answer{Allowed: true, Line1: p.Member, Line2: "Session ended", SessionID: id, Seconds: 0}
	case p.session != nil:
		p.session.ends = now.Add(time.Duration(p.Seconds+60) * time.Second)
		return Answer{Allowed: true, Line1: p.Member, Line2: "Session extended", SessionID: p.session.id, Seconds: p.Seconds}
	}
	p.count++
	// A session ends by itself a minute after its time, since a reader that restarts in the middle of
	// one never says it ended.
	p.session = &session{id: fmt.Sprintf("%s%d", p.Prefix, p.count), person: credential, ends: now.Add(time.Duration(p.Seconds+60) * time.Second)}
	return Answer{Allowed: true, Line1: p.Member, Line2: p.Opened, SessionID: p.session.id, Seconds: p.Seconds}
}

// End ends the session with this id, if it is the one open.
func (p *Play) End(id string) {
	if p.session != nil && p.session.id == id {
		p.session = nil
	}
}

// Open is the id of the session open now, and empty for none.
func (p *Play) Open(now time.Time) string {
	p.expire(now)
	if p.session == nil {
		return ""
	}
	return p.session.id
}

func (p *Play) expire(now time.Time) {
	if p.session != nil && now.After(p.session.ends) {
		p.session = nil
	}
}

// Waiting is the waiting screen now, with a device's state "In use" while a session is open, and nil
// where the demonstration sends none.
func (p *Play) Waiting(now time.Time) *Screen {
	if p.Screen == nil {
		return nil
	}
	screen := *p.Screen
	screen.Values = append([]Value(nil), screen.Values...)
	if p.Open(now) != "" {
		for i, value := range screen.Values {
			if value.Name == "state" {
				screen.Values[i].Text = "In use"
			}
		}
	}
	return &screen
}
