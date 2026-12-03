package standin

import (
	"fmt"
	"strings"
	"time"
)

// Scene is what the stand-in plays as a real server would for one place: a door or a device, its
// waiting screen and its service, with the reader asking for every scan and switching its latch for
// real. The reader's tests of real behaviour use scenes, and its script (script.go) answers each scan.
type Scene struct {
	// Name is what a scene card and the bench page name it by: letters and digits only.
	Name string
	// Title is the scene in a few plain words, at most 20 characters, as its card and the bench page
	// show it.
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

	// RefuseCaller refuses every keyed call as the server refuses a caller: permissionMissing,
	// addressBlocked, addressNotAllowed or overLimit. Empty refuses none.
	RefuseCaller string
	// ExpectedEvery is how often the server expects to hear from the reader, in seconds, and 0 for no
	// word. The reader then asks at least twice in that time, and never more often than every 10
	// seconds, so 20 has it ask every 10 seconds and a change shows within about that.
	ExpectedEvery int
	// Silent answers no call but a scene card: each call is held until the reader gives up on it, and
	// then cut off with no answer, as a server that does not answer. A scene card is still answered,
	// so a scene card leaves it.
	Silent bool
	// UnlockedFor is how far ahead of the stand-in's clock the state read's hardware says the door is
	// kept unlocked until (unlockedUntil), and zero to say null. It is said whatever else the stand-in
	// plays, out of service included, so a bench sees the reader's own rules keep the door locked then.
	UnlockedFor time.Duration
}

// SceneCard is how a scene card begins: scene:frontDoor plays the scene frontDoor.
const SceneCard = "scene:"

// AllowCard is the card allowed in every scene that refuses ordinary scans.
const AllowCard = "allow"

// SceneHeading is the heading of every scene's waiting screen. It is the same in each, so that the
// panel's red heading bar is not drawn again on a change, and a change shows in a quick draw.
const SceneHeading = "Welcome to Makerspace"

// ClassLink is the made-up page to sign up for Laser Basics, which the laser's waiting screen shows as
// a QR code.
const ClassLink = "https://example.org/classes/laser-basics"

// scenePace is how often, in seconds, every scene says the server expects to hear from the reader.
const scenePace = 20

// DoorUnlockedFor is how far ahead the scene doorUnlocked says the door is kept unlocked until.
const DoorUnlockedFor = 10 * time.Minute

// laserScreen is the laser cutter's waiting screen, which three scenes share.
func laserScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{Name: "heading", Text: SceneHeading},
		{Name: "name", Text: "Laser cutter"},
		{Name: "state", Text: "Free"},
		{Name: "needs", Text: "Needs Laser Basics"},
		{Name: "note", Text: "Scan QR for next class"},
		{Name: "link", Text: ClassLink},
		{Name: "linkNote", Text: "Scan your badge to use"},
	}}
}

// list is the named scenes, in the order the bench page and the card page list them. To add one, add
// it here: its card, the card page and the gallery of screens follow. Its words read as a real place
// would put them, each value one line.
var list = []Scene{
	{
		Name: "frontDoor", Title: "Front door",
		Shows:  "A door. The waiting screen shows a link to the classes as a QR code, and anyone scanned is let in.",
		Member: "Sam Rivera", Opened: "Welcome in",
		Screen: &Screen{Layout: "welcome", Values: []Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "place", Text: "Front door"},
			{Name: "link", Text: "https://example.org/classes"},
			{Name: "note", Text: "Classes and events"},
			{Name: "note2", Text: "Scan the code to see"},
			{Name: "note3", Text: "what is on this week"},
		}},
	},
	{
		Name: "laserFree", Title: "Laser cutter",
		Shows:  "A machine that is free. A scan opens a session until a set time, and scanning again or pressing Done ends it.",
		Device: true, OnAndOff: true, Seconds: 1800,
		Member: "Sam Rivera", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
	{
		Name: "laserNeedsClass", Title: "Laser, class needed",
		Shows:  "The same machine for a person without its class: every scan is refused as not certified, except the card of a member who has it.",
		Device: true, OnAndOff: true, Seconds: 1800, Refuses: "certificationMissing",
		Member: "Sam Rivera", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
	{
		Name: "printer", Title: "3D printer",
		Shows:  "A machine whose session runs on: scanning again gives more time, and only the time running out ends it.",
		Device: true, Seconds: 3600,
		Member: "Sam Rivera", Opened: "3D printer ready",
		Screen: &Screen{Layout: "device", Values: []Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "name", Text: "3D printer"},
			{Name: "state", Text: "Free"},
			{Name: "needs", Text: "Open to every member"},
			{Name: "note", Text: "Scan again for more time"},
		}},
	},
	{
		Name: "classInSession", Title: "Class in session",
		Shows:  "The classroom door while a class is on. The waiting screen names the class and when it ends.",
		Member: "Alex P.", Opened: "Welcome to class",
		Screen: &Screen{Layout: "classInSession", Values: []Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "title", Text: "Laser Basics"},
			{Name: "line", Text: "Class in session until 9 pm"},
			{Name: "note", Text: "Class members, scan in"},
		}},
	},
	{
		Name: "laserOutOfService", Title: "Laser out of service",
		Shows:  "The machine out of service: the reader shows why, on its own screen, and refuses every scan.",
		Device: true, OnAndOff: true, Seconds: 1800, OutOfService: "The lens is being cleaned",
		Member: "Sam Rivera", Opened: "Laser cutter ready",
		Screen: laserScreen(),
	},
	{
		Name: "laserShort", Title: "Laser, one minute",
		Shows:  "The laser cutter with a session of one minute, to see a session end by itself when its time runs out.",
		Device: true, OnAndOff: true, Seconds: 60,
		Member: "Sam Rivera", Opened: "Laser cutter ready",
		Screen: &Screen{Layout: "device", Values: []Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "name", Text: "Laser cutter"},
			{Name: "state", Text: "Free"},
			{Name: "needs", Text: "Sessions of one minute"},
			{Name: "link", Text: ClassLink},
			{Name: "linkNote", Text: "Scan to sign up for Laser Basics"},
		}},
	},
	{
		Name: "serverSilent", Title: "Server not answering",
		Shows:  "A server that does not answer: the reader says it cannot reach the server, and lets nobody in. A scene card still works.",
		Member: "Sam Rivera", Opened: "Welcome in",
		Silent: true,
	},
	{
		Name: "doorUnlocked", Title: "Door unlocked",
		Shows:  "A door the server keeps unlocked for a class: the reader holds its latch on and says no scan is needed, until the server says otherwise or stops answering. A scan is still checked.",
		Member: "Sam Rivera", Opened: "Welcome in",
		Screen: &Screen{Layout: "welcome", Values: []Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "place", Text: "Classroom door"},
			{Name: "note", Text: "Open for a class"},
		}},
		UnlockedFor: DoorUnlockedFor,
	},
	{
		Name: "ownWords", Title: "Reader's own words",
		Shows:  "A server that sends no waiting screen: the reader shows the words in its own settings.",
		Member: "Sam Rivera", Opened: "Welcome in",
	},
}

// scenes is every named scene, in order, each a copy of its own with the scenes' pace.
func scenes() []Scene {
	all := make([]Scene, len(list))
	for i, scene := range list {
		scene.ExpectedEvery = scenePace
		all[i] = scene.copied()
	}
	return all
}

// Scenes is every named scene, in order.
func Scenes() []Scene { return scenes() }

// FindScene is the named scene, or an error that lists the scenes there are.
func FindScene(name string) (Scene, error) {
	for _, scene := range scenes() {
		if scene.Name == name {
			return scene, nil
		}
	}
	return Scene{}, fmt.Errorf("there is no scene %q: the scenes are %s", name, strings.Join(SceneNames(), ", "))
}

// SceneNames is the name of every named scene, in order.
func SceneNames() []string {
	var names []string
	for _, scene := range scenes() {
		names = append(names, scene.Name)
	}
	return names
}

// copied is the scene with a screen of its own, so that nothing done to one copy changes another, and
// a device's seconds filled in.
func (s Scene) copied() Scene {
	if s.Screen != nil {
		screen := *s.Screen
		screen.Values = append([]Value(nil), s.Screen.Values...)
		s.Screen = &screen
	}
	if s.Device && s.Seconds <= 0 {
		s.Seconds = 300
	}
	return s
}

// started is the scene its options describe, which the stand-in plays until it is told another. Its
// words are the stand-in's own, which say they are a bench's.
func (o Options) started() Scene {
	scene := Scene{
		Name: "started", Title: "The stand-in's own", Shows: "What the stand-in's options say, with its own words.",
		Device: o.Device, OnAndOff: o.OnAndOff, Seconds: o.Seconds, Screen: o.Screen, OutOfService: o.OutOfService,
		Member: "Stand-in M.", Opened: "Go ahead",
		RefuseCaller: o.RefuseCaller, ExpectedEvery: o.ExpectedEvery,
	}
	if o.Device {
		scene.Opened = "Bench laser ready"
	}
	return scene.copied()
}
