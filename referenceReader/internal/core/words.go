package core

// reasonWords are the reader's own words for each reason the access check can give (docs/design.md
// ACC-3): what went wrong, then what to do about it. For the reasons of the server's first slice they
// are the server's own words. They are shown only when the server sends a
// reason and no words of its own. The reason's code is never shown to a person.
var reasonWords = map[string][2]string{
	"credentialUnknown":    {"Code not known", "Ask for a new one"},
	"badgeExpired":         {"Code too old", "Show the badge again"},
	"badgeReplayed":        {"Code already used", "Wait for a new code"},
	"enrollmentRevoked":    {"Phone not enrolled", "Open the badge in the portal again"},
	"suspended":            {"Access suspended", "Ask an admin"},
	"outOfService":         {"Out of service", "Use it when it is back in service"},
	"inUse":                {"In use", "Wait until it is free"},
	"noMembership":         {"No membership", "Join to use this"},
	"membershipPending":    {"Not a member yet", "Finish joining"},
	"membershipLapsed":     {"Dues not paid", "Pay to use this"},
	"membershipPaused":     {"Membership paused", "Resume to use this"},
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
