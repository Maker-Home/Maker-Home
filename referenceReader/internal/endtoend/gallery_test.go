package endtoend

import (
	"bytes"
	"fmt"
	"image"
	"image/color"
	"image/png"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/outputs/screen"
	"makerhome/referenceReader/plugins/outputs/screen/panels/file"
)

// The gallery is a picture of what the reader's screen shows for every scene and every card, kept in
// docs/screens. The test draws each one again through the real loop, the real layouts and the file
// panel, and fails where a picture differs from the one kept, so a change to a layout shows in review
// as a changed picture. To make them again after a change that is meant:
//
//	REMAKE_SCREENS=1 go test ./internal/endtoend -run TestTheGallery
const remakeScreens = "REMAKE_SCREENS"

var screens = filepath.Join("..", "..", "docs", "screens")

// galleryWords are the words of the reader's own settings in the gallery, as the example settings
// have them.
var galleryWords = screen.Words{
	Heading: "Welcome to Makerspace", Place: "Front Door", Link: "https://example.org/classes",
	Note: "Classes", Note2: "Scan for class info", Note3: "and docs",
}

// sessionEnds is when every session in the gallery is drawn as ending, so a picture does not depend
// on the time the test ran.
var sessionEnds = time.Unix((17*60+30)*60, 0)

// TestMain draws every clock time in UTC, so a picture does not depend on the machine's time zone.
func TestMain(m *testing.M) {
	time.Local = time.UTC
	os.Exit(m.Run())
}

// playing has the stand-in play a scene from the start.
func playing(name string) func(*rig, *core.Options) {
	return func(r *rig, _ *core.Options) {
		if err := r.stand.Play(name); err != nil {
			r.t.Fatal(err)
		}
	}
}

// startedAfter is a reader started the time given after the computer started, by its uptime, which
// runs on from there with the test's own clock.
func startedAfter(up time.Duration) func(*rig, *core.Options) {
	return func(_ *rig, o *core.Options) {
		from := time.Now()
		o.Uptime = func() (time.Duration, error) { return up + time.Since(from), nil }
	}
}

// inScene is a reader against a stand-in playing the named scene, which gives up on a call in 300
// milliseconds, so a silent server is out of reach soon.
func inScene(t *testing.T, name string, more ...func(*rig, *core.Options)) *rig {
	t.Helper()
	quick := func(_ *rig, o *core.Options) { o.CallTimeout = 300 * time.Millisecond }
	return start(t, standin.Options{}, "benchKey", "", append([]func(*rig, *core.Options){playing(name), quick}, more...)...)
}

// shot is one picture of the gallery: what is scanned in a scene, or in a demonstration, and the
// screen it ends on.
type shot struct {
	file          string
	scene         string
	demonstration string
	scans         []string
	says          string
	card          *standin.Card
	// setUp is set for a picture of setting a reader up: notSetUp, keyNotGood, firstHour, closed,
	// anotherServer, noServer or cannotReach.
	setUp string
}

// unknownDemonstration is the name the gallery's demonstration the reader does not have is given.
const unknownDemonstration = "backDoor"

func shots() []shot {
	var list []shot
	for _, scene := range standin.Scenes() {
		list = append(list, shot{file: "scene-" + scene.Name + ".png", scene: scene.Name,
			says: fmt.Sprintf("The scene `%s`, %s: %s", scene.Name, scene.Title, scene.Shows)})
	}
	for _, card := range standin.Cards() {
		scans := []string{card.Scan}
		if card.After != "" {
			scans = []string{card.After, card.Scan}
		}
		says := fmt.Sprintf("`%s`, %s, scanned in the scene `%s`", card.Scan, strings.ToLower(card.Label[:1])+card.Label[1:], card.Scene)
		if card.After != "" {
			says += fmt.Sprintf(" just after `%s`", card.After)
		}
		if card.Does != "" && card.Group != standin.GroupScenes {
			says += ". " + card.Does
		}
		list = append(list, shot{file: "card-" + strings.ReplaceAll(card.Scan, ":", "-") + ".png", scene: card.Scene, scans: scans, says: says, card: &card})
	}
	for _, d := range demonstration.All() {
		list = append(list,
			shot{file: "demonstration-" + d.Name + ".png", demonstration: d.Name,
				says: fmt.Sprintf("The demonstration `%s`, %s, waiting. A demonstration's screens are the real ones.", d.Name, d.Title)},
			shot{file: "demonstration-" + d.Name + "-member.png", demonstration: d.Name, scans: []string{"member"},
				says: fmt.Sprintf("`member` scanned in the demonstration `%s`, answered by its script with the latch off.", d.Name)})
	}
	list = append(list, shot{file: "demonstration-unknown.png", demonstration: unknownDemonstration,
		says: fmt.Sprintf("A demonstration the reader does not have, here `%s`: it refuses every scan and checks nothing.", unknownDemonstration)})
	list = append(list,
		shot{file: "setUp-notSetUp.png", setUp: "notSetUp",
			says: "A reader with no key: scan the key the Hardware page shows. The foot has the Pi's address, to load a key by hand."},
		shot{file: "setUp-keyNotGood.png", setUp: "keyNotGood",
			says: "A key the server refuses: replaced on the server since, or revoked. The reader goes on waiting for a good one."},
		shot{file: "setUp-firstHour.png", setUp: "firstHour",
			says: "A reader with a working key in the first hour after the computer started, 20 minutes in: a key scanned now is taken over its own, and the minutes left are counted down."},
		shot{file: "setUp-closed.png", setUp: "closed",
			says: "A key scanned at a reader whose key works, after the first hour. It changes nothing, and the key is never sent to the access check: turning the reader off and on opens the hour again."},
		shot{file: "setUp-anotherServer.png", setUp: "anotherServer",
			says: "A key that names another server, scanned after the first hour at a reader that belongs to a server, by its settings or learned. It uses nothing from the key: turning the reader off and on, or a reset at the reader, moves it."},
		shot{file: "setUp-noServer.png", setUp: "noServer",
			says: "A key that names no server, scanned at a reader that belongs to none yet. It needs the key as the Hardware page shows it, which carries the server's address."},
		shot{file: "setUp-cannotReach.png", setUp: "cannotReach",
			says: "A key scanned after the first hour at a reader that holds a key and cannot reach its server. It keeps its key, since a fault in the network is no reason to drop it: turning the reader off and on sets it up again."})
	return list
}

// take runs the reader in the shot's scene, scans what it says, and answers the waiting screen and the
// screen it ends on.
func (s shot) take(t *testing.T) (plugins.Status, plugins.Status) {
	if s.setUp != "" {
		return s.takeSetUp(t)
	}
	var r *rig
	if s.demonstration != "" {
		r = demonstrating(t, s.demonstration)
		defer func() {
			if r.everOn.Load() != 0 || r.stand.Checks() != 0 {
				t.Errorf("%s switched the latch on or sent a check", s.file)
			}
		}()
	} else {
		r = inScene(t, s.scene)
	}
	waiting := r.waitFor("the first screen", func(status plugins.Status) bool { return status.State != -1 && status.Demonstration == s.demonstration })
	last := waiting
	for _, scan := range s.scans {
		before := last
		r.scan(scan)
		last = r.waitFor(scan+"'s answer", func(status plugins.Status) bool { return status != before && status.State != plugins.Ready })
		if card := s.card; card != nil && scan == card.Scan && card.Group != standin.GroupPeople && card.Scan != standin.SceneCard+unlockedScene && r.latchOnWithin(100*time.Millisecond) {
			t.Fatalf("%s switched the latch on", scan)
		}
	}
	return waiting, last
}

// takeSetUp runs a reader through setting it up, and answers the screen it waits on and the one it
// ends on.
func (s shot) takeSetUp(t *testing.T) (plugins.Status, plugins.Status) {
	var r *rig
	switch s.setUp {
	case "closed", "cannotReach":
		r = start(t, standin.Options{}, "benchKey", "", playing("frontDoor"), (&settingUp{key: "benchKey"}).rig)
	case "firstHour":
		r = start(t, standin.Options{}, "benchKey", "", playing("frontDoor"), (&settingUp{key: "benchKey"}).rig, startedAfter(20*time.Minute))
	case "noServer":
		r = start(t, standin.Options{}, "", "", playing("frontDoor"), (&settingUp{noServer: true}).rig)
	default:
		r = start(t, standin.Options{}, "", "", playing("frontDoor"), (&settingUp{}).rig)
	}
	waiting := r.waitFor("the first screen", func(st plugins.Status) bool { return st.State != -1 })
	switch s.setUp {
	case "notSetUp":
		return waiting, waiting
	case "firstHour":
		open := r.waitFor("the first hour", func(st plugins.Status) bool { return st.Reason == "setUpOpen" })
		return open, open
	case "keyNotGood":
		replaced := r.stand.SetUp()
		r.stand.SetUp()
		r.scan(replaced)
		return waiting, r.waitFor("key not good", func(st plugins.Status) bool { return st.Reason == "setUpKeyNotGood" })
	case "anotherServer":
		r.scan(benchKeyForm + " https://members.example.org")
		return waiting, r.waitFor("another server", func(st plugins.Status) bool { return st.Reason == "setUpAnotherServer" })
	case "noServer":
		r.scan(benchKeyForm)
		return waiting, r.waitFor("no server", func(st plugins.Status) bool { return st.Reason == "setUpNoServer" })
	case "cannotReach":
		r.web.CloseClientConnections()
		r.web.Listener.Close()
		waiting = r.waitForState(plugins.Unreachable)
		r.scan(benchKeyForm)
		return waiting, r.waitFor("cannot reach", func(st plugins.Status) bool { return st.Reason == "setUpCannotReachServer" })
	}
	r.scan(benchKeyForm)
	return waiting, r.waitFor("set-up closed", func(st plugins.Status) bool { return st.Reason == "setUpClosed" })
}

// draw draws the statuses in order on a screen with the file panel, as the reader would, and answers
// the last picture in the three colours of the panel.
func draw(t *testing.T, statuses ...plugins.Status) *image.Paletted {
	path := filepath.Join(t.TempDir(), "screen.png")
	output := &screen.Output{Panel: file.Panel{Path: path, Size: image.Rect(0, 0, 400, 300)}, Words: galleryWords, ShowAnswers: true}
	for _, status := range statuses {
		if !status.Until.IsZero() {
			status.Until = sessionEnds
		}
		if err := output.Show(status); err != nil {
			t.Fatal(err)
		}
	}
	return readPicture(t, path)
}

var inkPalette = color.Palette{color.RGBA{255, 255, 255, 255}, color.RGBA{0, 0, 0, 255}, color.RGBA{255, 0, 0, 255}}

// readPicture reads a PNG as a picture in the panel's three colours.
func readPicture(t *testing.T, path string) *image.Paletted {
	t.Helper()
	opened, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer opened.Close()
	decoded, err := png.Decode(opened)
	if err != nil {
		t.Fatalf("reading %s: %v", path, err)
	}
	picture := image.NewPaletted(decoded.Bounds(), inkPalette)
	for y := decoded.Bounds().Min.Y; y < decoded.Bounds().Max.Y; y++ {
		for x := decoded.Bounds().Min.X; x < decoded.Bounds().Max.X; x++ {
			picture.Set(x, y, decoded.At(x, y))
		}
	}
	return picture
}

func TestTheGallery(t *testing.T) {
	list := shots()
	pictures := make([]*image.Paletted, len(list))
	t.Run("shots", func(t *testing.T) {
		for i, s := range list {
			t.Run(strings.TrimSuffix(s.file, ".png"), func(t *testing.T) {
				t.Parallel()
				waiting, last := s.take(t)
				if card := s.card; card != nil && (last.Line1 != card.Line1 || last.Line2 != card.Line2) {
					t.Errorf("%s in %s showed %q, %q, where its card says %q, %q", card.Scan, card.Scene, last.Line1, last.Line2, card.Line1, card.Line2)
				}
				if card := s.card; card != nil && (card.Group == standin.GroupServer || card.Group == standin.GroupReader) && strings.Contains(last.Line1+last.Line2, card.Scan) {
					t.Errorf("%s showed what was scanned", card.Scan)
				}
				pictures[i] = draw(t, waiting, last)
			})
		}
	})
	if t.Failed() {
		return
	}
	remake := os.Getenv(remakeScreens) != ""
	if remake {
		if err := os.MkdirAll(screens, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	wanted := map[string]bool{"README.md": true}
	for i, s := range list {
		wanted[s.file] = true
		path := filepath.Join(screens, s.file)
		if remake {
			var encoded bytes.Buffer
			if err := (&png.Encoder{CompressionLevel: png.BestCompression}).Encode(&encoded, pictures[i]); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(path, encoded.Bytes(), 0o644); err != nil {
				t.Fatal(err)
			}
			continue
		}
		if _, err := os.Stat(path); err != nil {
			t.Errorf("%s is not in docs/screens: make the pictures with %s=1", s.file, remakeScreens)
			continue
		}
		if kept := readPicture(t, path); !bytes.Equal(kept.Pix, pictures[i].Pix) || kept.Bounds() != pictures[i].Bounds() {
			t.Errorf("%s differs from the screen the reader draws now: look at the change, and if it is meant, make the pictures again with %s=1", s.file, remakeScreens)
		}
	}
	readme := galleryReadme(list)
	path := filepath.Join(screens, "README.md")
	if remake {
		if err := os.WriteFile(path, []byte(readme), 0o644); err != nil {
			t.Fatal(err)
		}
	} else if kept, err := os.ReadFile(path); err != nil || string(kept) != readme {
		t.Errorf("docs/screens/README.md is not the gallery's list: make it again with %s=1", remakeScreens)
	}
	found, err := os.ReadDir(screens)
	if err != nil {
		t.Fatal(err)
	}
	for _, entry := range found {
		if wanted[entry.Name()] {
			continue
		}
		if remake {
			if err := os.Remove(filepath.Join(screens, entry.Name())); err != nil {
				t.Fatal(err)
			}
			continue
		}
		t.Errorf("docs/screens/%s is no picture of the gallery: make the pictures again with %s=1", entry.Name(), remakeScreens)
	}
}

// galleryReadme is docs/screens/README.md: a line or two on what the pictures are, and each picture
// with what it shows.
func galleryReadme(list []shot) string {
	var b strings.Builder
	b.WriteString(`# What the reader's screen shows

These are the reader's screens for every scene of the stand-in server, every card on [the card page](../../demoCards.pdf), and every demonstration, drawn by the real loop and layouts through the file panel, at the e-paper panel's 400 by 300. A session's end is drawn as 17:30 whatever the time.

A test in ` + "`internal/endtoend`" + ` draws them all again and fails if one has changed, so a change to a layout shows up in review as a changed picture. When the change is meant, make them again:

` + "```sh\n" + remakeScreens + "=1 go test ./internal/endtoend -run TestTheGallery\n```" + `

That rewrites this file too.

| Screen | What it is |
|---|---|
`)
	for _, s := range list {
		fmt.Fprintf(&b, "| <img src=\"%s\" width=\"200\" alt=\"%s\"> | %s |\n", s.file, strings.TrimSuffix(s.file, ".png"), s.says)
	}
	return b.String()
}
