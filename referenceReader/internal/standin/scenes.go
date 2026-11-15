package standin

import (
	"fmt"
	"strings"
)

// Scene is one complete description of what the stand-in plays: a door or a device, how a session
// ends, the waiting screen, whether it is out of service, and what an ordinary scan is answered. A
// demonstration switches between scenes, and a test names one instead of building it. A scene is only
// ever the stand-in's: the reader has no demonstration of its own, and is sent a scene's answers as it
// would be sent the server's.
type Scene struct {
	// Name is what a flag, the bench page and a scene card call it by: letters and digits only.
	Name string
	// Title is the scene in a few plain words, at most 20 characters, since the reader shows it as the
	// first line of a scene card's answer.
	Title string
	// Shows is one plain sentence of what a person sees while it plays.
	Shows string

	// Device is set to play a device, which opens sessions, and is a door otherwise.
	Device bool
	// OnAndOff is set for a device whose sessions end when the member scans off or presses Done. A
	// device that is on only extends a session when its member scans again.
	OnAndOff bool
	// Seconds is how long an allowed answer leaves the latch on. A door sends 0, as the server does,
	// and the reader holds its latch for the time in its own settings. A device left at 0 has 300.
	Seconds int
	// Screen is the waiting screen the state read sends, and nil to send none, so the reader shows the
	// words in its own settings.
	Screen *Screen
	// OutOfService is the reason, in words, while what it plays is out of service.
	OutOfService string
	// RefuseCaller refuses every keyed call as the server refuses a caller: permissionMissing,
	// addressBlocked or overLimit. Empty refuses none.
	RefuseCaller string
	// ExpectedEvery is how often the server expects to hear from the reader, in seconds, and 0 for no
	// word. The reader then asks at least twice in that time, and never more often than every 10
	// seconds, so 20 has it ask every 10 seconds and a new scene shows within about that.
	ExpectedEvery int

	// Member is the first line of an allowed answer, as the server writes a person's name.
	Member string
	// Opened is the second line of an allowed answer at a door, or as a device's session opens.
	Opened string
	// Refuses is a reason every ordinary scan is refused with, such as certificationMissing, and empty
	// to allow. The card AllowCard is allowed even then, as a person who has what is needed.
	Refuses string
	// Silent answers no call but a scene card: each call is held until the reader gives up on it, and
	// then cut off with no answer, as a server that does not answer. A scene card is still answered,
	// so a scene card leaves it.
	Silent bool
}

// SceneCard is how a scene card begins: scene:frontDoor plays the scene frontDoor.
const SceneCard = "scene:"

// AllowCard is the card allowed in every scene that refuses ordinary scans.
const AllowCard = "allow"

// SceneHeading is the heading of every scene's waiting screen. It is the same in each, so that the
// panel's red heading bar is not drawn again on a change of scene, and a change shows in a quick draw.
const SceneHeading = "Welcome to Makerspace"

// demoPace is how often, in seconds, every scene says the server expects to hear from the reader.
const demoPace = 20

func laserScreen() *Screen {
	return &Screen{Layout: "device", Values: []Value{
		{"heading", SceneHeading},
		{"name", "Laser cutter"},
		{"state", "Free"},
		{"needs", "Needs Laser Basics"},
		{"note", "Press Done when you finish"},
	}}
}

// scenes are the named scenes, in the order the bench page and the card page list them. To add one,
// add it here: the flag, the page, its card, the card page and the gallery of screens all follow. Its
// words read as a real place would put them, each value one line.
var scenes = []Scene{
	{
		Name: "frontDoor", Title: "Front door",
		Shows:  "A door. The waiting screen shows a link to the classes as a QR code, and anyone scanned is let in.",
		Member: "Sam R.", Opened: "Welcome in",
		Screen: &Screen{Layout: "welcome", Values: []Value{
			{"heading", SceneHeading},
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
			{"heading", SceneHeading},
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
			{"heading", SceneHeading},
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
	{
		Name: "serverSilent", Title: "Server not answering",
		Shows:  "A server that does not answer: the reader says it cannot reach the server, and lets nobody in. A scene card still works.",
		Silent: true, Member: "Sam R.", Opened: "Welcome in",
	},
	{
		Name: "ownWords", Title: "Reader's own words",
		Shows:  "A server that sends no waiting screen: the reader shows the words in its own settings.",
		Member: "Sam R.", Opened: "Welcome in",
	},
}

func init() {
	for i := range scenes {
		scenes[i].ExpectedEvery = demoPace
	}
}

// Scenes is every named scene, in order.
func Scenes() []Scene {
	list := make([]Scene, len(scenes))
	for i, scene := range scenes {
		list[i] = scene.copied()
	}
	return list
}

// FindScene is the named scene, or an error that lists the scenes there are.
func FindScene(name string) (Scene, error) {
	for _, scene := range scenes {
		if scene.Name == name {
			return scene.copied(), nil
		}
	}
	return Scene{}, fmt.Errorf("there is no scene %q: the scenes are %s", name, strings.Join(SceneNames(), ", "))
}

// SceneNames is the name of every named scene, in order.
func SceneNames() []string {
	names := make([]string, len(scenes))
	for i, scene := range scenes {
		names[i] = scene.Name
	}
	return names
}

// copied is the scene with a screen of its own, so that nothing done to one copy changes another.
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
		Name: "started", Title: "As its flags set it", Shows: "What the stand-in's own flags say, with its own words.",
		Device: o.Device, OnAndOff: o.OnAndOff, Seconds: o.Seconds, Screen: o.Screen, OutOfService: o.OutOfService,
		RefuseCaller: o.RefuseCaller, ExpectedEvery: o.ExpectedEvery, Member: "Stand-in M.", Opened: "Go ahead",
	}
	if o.Device {
		scene.Opened = "Bench laser ready"
	}
	return scene.copied()
}
