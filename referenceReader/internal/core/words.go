package core

// reasonWords are the reader's own words for each reason the access check can give (docs/design.md
// ACC-3): what went wrong, then what to do about it. They are shown only when the server sends a
// reason and no words of its own. The reason's code is never shown to a person.
var reasonWords = map[string][2]string{
	"credentialUnknown":    {"Not recognized", "Ask a volunteer to set up your badge"},
	"badgeExpired":         {"Code too old", "Show the badge again"},
	"badgeReplayed":        {"Code already used", "Wait for a new code"},
	"enrollmentRevoked":    {"Phone not enrolled", "Open the badge in the portal again"},
	"suspended":            {"Not allowed", "Please contact the membership team"},
	"outOfService":         {"Out of service", "Use it when it is back in service"},
	"inUse":                {"In use", "Wait until it is free"},
	"noMembership":         {"No membership", "Join or renew in the portal"},
	"membershipPending":    {"Membership not active yet", "Check the portal"},
	"membershipLapsed":     {"Membership lapsed", "Renew in the portal"},
	"membershipPaused":     {"Membership paused", "Resume it in the portal"},
	"outsideHours":         {"Outside your hours", "Check your plan's hours in the portal"},
	"passNotValidNow":      {"Pass not valid now", "Check your class's time"},
	"passNotValidHere":     {"Pass not valid here", "Use it at your class's door"},
	"agreementMissing":     {"Agreement needed", "Sign it in the portal"},
	"ageLimit":             {"Age limit", "This is for older members"},
	"guardianRequired":     {"Guardian needed", "Come with your guardian"},
	"certificationMissing": {"Not certified", "Take the class for it first"},
	"certificationExpired": {"Certification expired", "Take the class again"},
	"ruleDenied":           {"Not allowed", "Ask a volunteer"},
}

// refusalWords are the two lines a refusal shows: the server's, or where it sent none, the reader's
// own for its reason, and for a reason the reader does not know, a plain "Not allowed".
func refusalWords(answer Answer) (string, string) {
	if answer.Line1 != "" || answer.Line2 != "" {
		return answer.Line1, answer.Line2
	}
	if words, ok := reasonWords[answer.Reason]; ok {
		return words[0], words[1]
	}
	return "Not allowed", ""
}
