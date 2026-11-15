// Package demonstration is the list of named demonstrations and the script each one plays. A reader
// plays one when the server's state read names it: it asks the server nothing about a scan, answers
// each from the script, and never switches its latch on. Its screens are the real ones. The
// stand-in server plays the same list as its scenes, where it answers as a real server would and the
// reader switches its latch for real, so a door or a machine looks the same in both.
package demonstration

import (
	"bytes"
	"encoding/json"
	"unicode"
)

// Demonstration is one named demonstration: a door or a device, how a session ends, the waiting
// screen, whether it is out of service, and what each scanned text is answered with.
type Demonstration struct {
	// Name is what the server names it by: letters and digits only, at most LongestName.
	Name string
	// Title is the demonstration in a few plain words, at most 20 characters, as an admin is offered it.
	Title string
	// Shows is one plain sentence of what a person sees while it plays.
	Shows string

	// Device is set for a device, which opens sessions, and is a door otherwise.
	Device bool
	// OnAndOff is set for a device whose sessions end when the member scans again or presses Done. A
	// device that is on only extends a session when its member scans again.
	OnAndOff bool
	// Seconds is how long an allowed answer lasts. A door sends 0, as the server does, and the reader
	// uses the time in its own settings. A device left at 0 has 300.
	Seconds int
	// Screen is the waiting screen, and nil for none, so the reader shows the words in its own settings.
	Screen *Screen
	// OutOfService is the reason, in words, while what it plays is out of service.
	OutOfService string

	// Member is the first line of an allowed answer, as the server writes a person's name.
	Member string
	// Opened is the second line of an allowed answer at a door, or as a device's session opens.
	Opened string
	// Refuses is a reason every ordinary scan is refused with, such as certificationMissing, and empty
	// to allow. The card AllowCard is allowed even then, as a person who has what is needed.
	Refuses string
}

// LongestName is the most characters a demonstration's name may have, as for a layout's name.
const LongestName = 32

// RefusalCode is the reason the server answers an access check with while the reader's key is in a
// demonstration, in an ordinary answer with a 200: allowed false, and InDemonstration's two lines.
const RefusalCode = "keyInDemonstration"

// InDemonstration is the two lines of the server's answer to a check made in a demonstration. The
// reader never shows them: it enters the demonstration instead.
var InDemonstration = [2]string{"Demonstration only", "Nobody is let in"}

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

// Heading is the heading of every demonstration's waiting screen. It is the same in each, so that the
// panel's red heading bar is not drawn again on a change, and a change shows in a quick draw.
const Heading = "Welcome to Makerspace"

// AllowCard is the card allowed in every demonstration that refuses ordinary scans.
const AllowCard = "allow"

// SceneCard is how a scene card begins: scene:frontDoor names frontDoor. Only the stand-in server is
// switched by one. In a demonstration it is answered with Chosen, since only the server chooses.
const SceneCard = "scene:"

// Chosen is the two lines a scene card is answered with in a demonstration.
var Chosen = [2]string{"Chosen at the server", "Change it there"}

func laserScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{"heading", Heading},
		{"name", "Laser cutter"},
		{"state", "Free"},
		{"needs", "Needs Laser Basics"},
		{"note", "Press Done when you finish"},
		{"link", ClassLink},
		{"linkNote", "Scan to sign up for Laser Basics"},
	}}
}

// ClassLink is the made-up page to sign up for Laser Basics, which the laser's waiting screen shows as
// a QR code.
const ClassLink = "https://example.org/classes/laser-basics"

// list is the named demonstrations, in the order they are offered. To add one, add it here: the
// stand-in's scene, its card, the card page and the gallery of screens follow. Its words read as a
// real place would put them, each value one line.
var list = []Demonstration{
	{
		Name: "frontDoor", Title: "Front door",
		Shows:  "A door. The waiting screen shows a link to the classes as a QR code, and anyone scanned is let in.",
		Member: "Sam R.", Opened: "Welcome in",
		Screen: &Screen{Layout: "welcome", Values: []Value{
			{"heading", Heading},
			{"place", "Front door"},
			{"link", "https://example.org/classes"},
			{"note", "Classes and events"},
			{"note2", "Scan the code to see"},
			{"note3", "what is on this week"},
		}},
	},
	{
		Name: "laserFree", Title: "Laser cutter",
		Shows:  "A machine that is free. A scan opens a session until a set time, and scanning again or pressing Done ends it.",
		Device: true, OnAndOff: true, Seconds: 1800,
		Member: "Sam R.", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
	{
		Name: "laserNeedsClass", Title: "Laser, class needed",
		Shows:  "The same machine for a person without its class: every scan is refused as not certified, except the card of a member who has it.",
		Device: true, OnAndOff: true, Seconds: 1800, Refuses: "certificationMissing",
		Member: "Sam R.", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
	{
		Name: "printer", Title: "3D printer",
		Shows:  "A machine whose session runs on: scanning again gives more time, and only the time running out ends it.",
		Device: true, Seconds: 3600,
		Member: "Sam R.", Opened: "3D printer ready",
		Screen: &Screen{Layout: "device", Values: []Value{
			{"heading", Heading},
			{"name", "3D printer"},
			{"state", "Free"},
			{"needs", "Open to every member"},
			{"note", "Scan again for more time"},
		}},
	},
	{
		Name: "classInSession", Title: "Class in session",
		Shows:  "The classroom door while a class is on. The waiting screen names the class and when it ends.",
		Member: "Alex P.", Opened: "Welcome to class",
		Screen: &Screen{Layout: "classInSession", Values: []Value{
			{"heading", Heading},
			{"title", "Laser Basics"},
			{"line", "Class in session until 9 pm"},
			{"note", "Class members, scan in"},
		}},
	},
	{
		Name: "laserOutOfService", Title: "Laser out of service",
		Shows:  "The machine out of service: the reader shows why, on its own screen, and refuses every scan.",
		Device: true, OnAndOff: true, Seconds: 1800, OutOfService: "The lens is being cleaned",
		Member: "Sam R.", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
}

// All is every named demonstration, in order.
func All() []Demonstration {
	all := make([]Demonstration, len(list))
	for i, d := range list {
		all[i] = d.Copied()
	}
	return all
}

// Names is the name of every named demonstration, in order.
func Names() []string {
	names := make([]string, len(list))
	for i, d := range list {
		names[i] = d.Name
	}
	return names
}

// Find is the named demonstration, and false where there is none by that name.
func Find(name string) (Demonstration, bool) {
	for _, d := range list {
		if d.Name == name {
			return d.Copied(), true
		}
	}
	return Demonstration{}, false
}

// WellFormed says whether a name has a demonstration's form: a letter, then letters or digits, at
// most LongestName. The server keeps any name of that form, whether or not the reader has it.
func WellFormed(name string) bool {
	if name == "" || len(name) > LongestName {
		return false
	}
	for i, r := range name {
		if r > unicode.MaxASCII || !(unicode.IsLetter(r) || (i > 0 && unicode.IsDigit(r))) {
			return false
		}
	}
	return true
}

// Copied is the demonstration with a screen of its own, so that nothing done to one copy changes
// another, and a device's seconds filled in.
func (d Demonstration) Copied() Demonstration {
	if d.Screen != nil {
		screen := *d.Screen
		screen.Values = append([]Value(nil), d.Screen.Values...)
		d.Screen = &screen
	}
	if d.Device && d.Seconds <= 0 {
		d.Seconds = 300
	}
	return d
}
