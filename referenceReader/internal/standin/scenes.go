package standin

import (
	"fmt"
	"strings"
	"time"

	"makerhome/referenceReader/internal/demonstration"
)

// Scene is what the stand-in plays as a real server would for one place: a named demonstration's door
// or device, its waiting screen and its service, with the reader asking for every scan and switching
// its latch for real. The reader's tests of real behaviour use scenes. A scene is never a
// demonstration: a demonstration is the server telling the reader to act, which the stand-in does
// with Demonstrate.
type Scene struct {
	demonstration.Demonstration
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
	// plays, out of service and a demonstration included, so a bench sees the reader's own rules keep
	// the door locked then.
	UnlockedFor time.Duration
}

// SceneCard is how a scene card begins: scene:frontDoor plays the scene frontDoor.
const SceneCard = demonstration.SceneCard

// AllowCard is the card allowed in every scene that refuses ordinary scans.
const AllowCard = demonstration.AllowCard

// SceneHeading is the heading of every scene's waiting screen, the same as every demonstration's.
const SceneHeading = demonstration.Heading

// demoPace is how often, in seconds, every scene, and the stand-in while it names a demonstration,
// says the server expects to hear from the reader.
const demoPace = 20

// DoorUnlockedFor is how far ahead the scene doorUnlocked says the door is kept unlocked until.
const DoorUnlockedFor = 10 * time.Minute

// standInOnly are the scenes that only a stand-in server plays, after the demonstrations' own.
var standInOnly = []Scene{
	{Demonstration: demonstration.Demonstration{
		Name: "laserShort", Title: "Laser, one minute",
		Shows:  "The laser cutter with a session of one minute, to see a session end by itself when its time runs out.",
		Device: true, OnAndOff: true, Seconds: 60,
		Member: "Sam R.", Opened: "Laser cutter ready",
		Screen: &demonstration.Screen{Layout: "device", Values: []demonstration.Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "name", Text: "Laser cutter"},
			{Name: "state", Text: "Free"},
			{Name: "needs", Text: "Sessions of one minute"},
			{Name: "link", Text: demonstration.ClassLink},
			{Name: "linkNote", Text: "Scan to sign up for Laser Basics"},
		}},
	}},
	{Demonstration: demonstration.Demonstration{
		Name: "serverSilent", Title: "Server not answering",
		Shows:  "A server that does not answer: the reader says it cannot reach the server, and lets nobody in. A scene card still works.",
		Member: "Sam R.", Opened: "Welcome in",
	}, Silent: true},
	{Demonstration: demonstration.Demonstration{
		Name: "doorUnlocked", Title: "Door unlocked",
		Shows:  "A door the server keeps unlocked for a class: the reader holds its latch on and says no scan is needed, until the server says otherwise or stops answering. A scan is still checked.",
		Member: "Sam R.", Opened: "Welcome in",
		Screen: &demonstration.Screen{Layout: "welcome", Values: []demonstration.Value{
			{Name: "heading", Text: SceneHeading},
			{Name: "place", Text: "Classroom door"},
			{Name: "note", Text: "Open for a class"},
		}},
	}, UnlockedFor: DoorUnlockedFor},
	{Demonstration: demonstration.Demonstration{
		Name: "ownWords", Title: "Reader's own words",
		Shows:  "A server that sends no waiting screen: the reader shows the words in its own settings.",
		Member: "Sam R.", Opened: "Welcome in",
	}},
}

// scenes is every named scene, in the order the bench page and the card page list them: one for each
// demonstration, then the stand-in's own.
func scenes() []Scene {
	var list []Scene
	for _, d := range demonstration.All() {
		list = append(list, Scene{Demonstration: d, ExpectedEvery: demoPace})
	}
	for _, scene := range standInOnly {
		scene.ExpectedEvery = demoPace
		list = append(list, scene.copied())
	}
	return list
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

// copied is the scene with a screen of its own, so that nothing done to one copy changes another.
func (s Scene) copied() Scene {
	s.Demonstration = s.Demonstration.Copied()
	return s
}

// started is the scene its options describe, which the stand-in plays until it is told another. Its
// words are the stand-in's own, which say they are a bench's.
func (o Options) started() Scene {
	scene := Scene{
		Demonstration: demonstration.Demonstration{
			Name: "started", Title: "The stand-in's own", Shows: "What the stand-in's options say, with its own words.",
			Device: o.Device, OnAndOff: o.OnAndOff, Seconds: o.Seconds, Screen: o.Screen, OutOfService: o.OutOfService,
			Member: "Stand-in M.", Opened: "Go ahead",
		},
		RefuseCaller: o.RefuseCaller, ExpectedEvery: o.ExpectedEvery,
	}
	if o.Device {
		scene.Opened = "Bench laser ready"
	}
	return scene.copied()
}
