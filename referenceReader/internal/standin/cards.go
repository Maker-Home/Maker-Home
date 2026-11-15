package standin

import "makerhome/referenceReader/internal/demonstration"

//go:generate go run ../../cmd/demoCards -out ../../demoCards.pdf

// Card is one thing a presenter scans, with what the reader's screen then says. The card page and the
// gallery of screens are made from these, and a test scans each one at the reader and checks that its
// screen says Line1 and Line2.
type Card struct {
	// Scan is the text the card holds.
	Scan string
	// Label is what the card is, in a few plain words.
	Label string
	// Group is the heading the card is listed under.
	Group string
	// Does is what scanning it does, where its label does not say it all.
	Does string
	// Scene is the scene the card is scanned in for its two lines and its picture, and After a card
	// scanned just before it, such as a member already at a machine. Where the scene is also a
	// demonstration, a reader playing that demonstration shows the same two lines, except for a scene
	// card, which a demonstration answers with demonstration.Chosen.
	Scene string
	After string
	// Line1 and Line2 are what the reader's screen then says, in Scene.
	Line1, Line2 string
}

// The groups of cards, in the order they are listed.
const (
	GroupScenes  = "Scenes"
	GroupPeople  = "People"
	GroupServer  = "Refused, in the server's words"
	GroupReader  = "Refused, in the reader's own words"
	GroupCallers = "The server refuses the reader itself"
)

// SceneChanged is the second line of a scene card's answer, and UnknownScene the two lines of a card
// that names no scene.
const SceneChanged = "Scene now playing"

var UnknownScene = [2]string{"No such scene", "Nothing changed"}

// reasons are the reasons the access check can give (docs/design.md ACC-3), in the design's order.
var reasons = []string{
	"credentialUnknown", "badgeExpired", "badgeReplayed", "enrollmentRevoked", "suspended", "outOfService",
	"inUse", "noMembership", "membershipPending", "membershipLapsed", "membershipPaused", "outsideHours",
	"passNotValidNow", "passNotValidHere", "agreementMissing", "ageLimit", "guardianRequired",
	"certificationMissing", "certificationExpired", "ruleDenied",
}

// labels are each reason in plain words, for a card.
var labels = map[string]string{
	"credentialUnknown":    "A code nobody holds",
	"badgeExpired":         "A badge code too old",
	"badgeReplayed":        "A badge code used twice",
	"enrollmentRevoked":    "A phone no longer enrolled",
	"suspended":            "A member suspended",
	"outOfService":         "What it guards is out of service",
	"inUse":                "A machine someone else is using",
	"noMembership":         "A person with no membership",
	"membershipPending":    "A member not joined yet",
	"membershipLapsed":     "A member whose dues are unpaid",
	"membershipPaused":     "A member who has paused",
	"outsideHours":         "A member outside their hours",
	"passNotValidNow":      "A class pass at the wrong time",
	"passNotValidHere":     "A class pass at the wrong door",
	"agreementMissing":     "A person who has not signed",
	"ageLimit":             "A person under the age limit",
	"guardianRequired":     "A youth with no guardian",
	"certificationMissing": "A member without the class",
	"certificationExpired": "A member whose class ran out",
	"ruleDenied":           "A rule says no",
}

// said is the script's two lines for a reason.
func said(reason string) [2]string {
	lines, _ := demonstration.Words(reason)
	return lines
}

// Cards is every card, in order: one for each scene, then the people, then the refusals.
func Cards() []Card {
	var cards []Card
	for _, scene := range scenes() {
		cards = append(cards, Card{
			Scan: SceneCard + scene.Name, Label: scene.Title, Group: GroupScenes, Does: scene.Shows,
			Scene: "frontDoor", Line1: scene.Title, Line2: SceneChanged,
		})
	}
	cards = append(cards,
		Card{Scan: "member", Label: "A member", Group: GroupPeople, Scene: "frontDoor", Line1: "Sam R.", Line2: "Welcome in",
			Does: "Let in at a door. At a machine it opens a session, and is refused where the class is needed."},
		Card{Scan: "member2", Label: "Another member", Group: GroupPeople, Scene: "laserFree", After: "member", Line1: "In use", Line2: "Wait till it is free",
			Does: "At a machine in use by the first member, refused as in use. The session goes on."},
		Card{Scan: AllowCard, Label: "A member who has the class", Group: GroupPeople, Scene: "laserNeedsClass", Line1: "Sam R.", Line2: "Laser cutter ready",
			Does: "Allowed even where the class is needed. At a machine it opens a session."},
		Card{Scan: "overdue", Label: "A member behind on dues", Group: GroupPeople, Scene: "frontDoor", Line1: "Sam R.", Line2: "Payment overdue",
			Does: "Let in at a door, with a word about the payment."},
		Card{Scan: "refuse", Label: labels["certificationMissing"], Group: GroupServer, Scene: "frontDoor",
			Line1: said("certificationMissing")[0], Line2: said("certificationMissing")[1]},
	)
	for _, reason := range reasons {
		if reason == "certificationMissing" {
			continue
		}
		cards = append(cards, Card{Scan: "refuse-" + reason, Label: labels[reason], Group: GroupServer, Scene: "frontDoor",
			Line1: said(reason)[0], Line2: said(reason)[1]})
	}
	does := "The server gives only its reason, and the reader words it."
	cards = append(cards,
		Card{Scan: "bare-membershipLapsed", Label: labels["membershipLapsed"], Group: GroupReader, Does: does, Scene: "frontDoor", Line1: "Dues not paid", Line2: "Pay to use this"},
		Card{Scan: "bare-guardianRequired", Label: labels["guardianRequired"], Group: GroupReader, Does: does, Scene: "frontDoor", Line1: "Guardian needed", Line2: "Come with your guardian"},
		Card{Scan: "bare-certificationMissing", Label: labels["certificationMissing"], Group: GroupReader, Does: does, Scene: "frontDoor", Line1: "Not certified", Line2: "Take the class for it first"},
		Card{Scan: "bare-somethingNew", Label: "A reason the reader does not know", Group: GroupReader, Scene: "frontDoor", Line1: "Not allowed", Line2: "",
			Does: "A reason too new for the reader, which says only that it is not allowed."},
		Card{Scan: "caller-permissionMissing", Label: "The reader may not check now", Group: GroupCallers, Scene: "frontDoor",
			Line1: "Out of order", Line2: "This reader may not check codes just now", Does: "It sends no scan until it may again, and comes back within about 10 seconds."},
		Card{Scan: "caller-addressBlocked", Label: "The reader's address is blocked", Group: GroupCallers, Scene: "frontDoor",
			Line1: "Out of order", Line2: "The server has blocked this reader: tell a volunteer", Does: "It comes back by itself within about 10 seconds."},
		Card{Scan: "caller-overLimit", Label: "The reader asked too often", Group: GroupCallers, Scene: "frontDoor",
			Line1: "Too busy", Line2: "Try again in a minute", Does: "Every scan is refused so for the next 30 seconds."},
		Card{Scan: "caller-malformed", Label: "A request the server cannot read", Group: GroupCallers, Scene: "frontDoor",
			Line1: "Out of order", Line2: "The reader needs a look: tell a volunteer", Does: "It comes back by itself within about 10 seconds."},
		Card{Scan: "caller-requestTooLarge", Label: "A request too large", Group: GroupCallers, Scene: "frontDoor",
			Line1: "Out of order", Line2: "The reader needs a look: tell a volunteer", Does: "It comes back by itself within about 10 seconds."},
	)
	return cards
}
