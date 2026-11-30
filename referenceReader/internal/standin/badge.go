package standin

import (
	"strings"

	"makerhome/referenceReader/internal/core"
)

// The stand-in plays a member's phone badge (docs/design.md 10.3) as a small test double: it checks
// no signature and no time. A badge is core.BadgePrefix, then who it is, a dot, and anything, such as
// mb.v1.sam.7Qx_2-k. The same text sent a second time is refused as badgeReplayed, as the server
// refuses it. Otherwise who it is decides:
//   - expired: refused as badgeExpired, a code too old.
//   - revoked: refused as enrollmentRevoked, a phone no longer enrolled.
//   - newPhone: answered as any member's scan, and where it is allowed, with "New phone enrolled" as
//     its second line, as the server answers a newly enrolled phone's first badge.
//   - anyone else: answered as any member's scan in the scene, with who it is as the member, so that
//     the next code of one phone is the same person at a device.

// NewPhone is the second line of an allowed answer to a newly enrolled phone's first badge.
const NewPhone = "New phone enrolled"

// mostBadgesKept is how many badges the stand-in remembers before it forgets them all.
const mostBadgesKept = 1000

// badge answers a scan of the badge's form, and is false for any other scan. It is called with mu
// held.
func (s *Server) badge(credential string) (answer, bool) {
	rest, ok := strings.CutPrefix(credential, core.BadgePrefix)
	if !ok {
		return answer{}, false
	}
	who, _, _ := strings.Cut(rest, ".")
	now := s.o.Now()
	switch {
	case s.badges[credential]:
		return answer(s.script.answer("refuse-badgeReplayed", now)), true
	case who == "expired":
		return answer(s.script.answer("refuse-badgeExpired", now)), true
	case who == "revoked":
		return answer(s.script.answer("refuse-enrollmentRevoked", now)), true
	}
	if s.badges == nil || len(s.badges) >= mostBadgesKept {
		s.badges = map[string]bool{}
	}
	s.badges[credential] = true
	given := answer(s.script.answer(core.BadgePrefix+who, now))
	if given.Allowed && who == "newPhone" {
		given.Line2 = NewPhone
	}
	return given, true
}
