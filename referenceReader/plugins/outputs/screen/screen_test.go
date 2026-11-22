package screen

import (
	"bytes"
	"image"
	"strings"
	"sync"
	"testing"
	"time"

	"makerhome/referenceReader/plugins"
)

type countingPanel struct{ draws int }

// settlingPanel counts its draws and settles, and takes as long as it is told to settle.
type settlingPanel struct {
	mu       sync.Mutex
	draws    []image.Image
	settles  int
	settling time.Duration
	quiet    time.Duration
}

func (p *settlingPanel) QuietFor() time.Duration { return p.quiet }

func (*settlingPanel) Bounds() image.Rectangle { return image.Rect(0, 0, 400, 300) }

func (p *settlingPanel) Draw(picture image.Image) error {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.draws = append(p.draws, picture)
	return nil
}

func (p *settlingPanel) Settle() error {
	time.Sleep(p.settling)
	p.mu.Lock()
	defer p.mu.Unlock()
	p.settles++
	return nil
}

func (p *settlingPanel) counts() (int, int) {
	p.mu.Lock()
	defer p.mu.Unlock()
	return len(p.draws), p.settles
}

// eventually waits up to a second for check to hold.
func eventually(t *testing.T, check func() bool) {
	t.Helper()
	for deadline := time.Now().Add(time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if check() {
			return
		}
	}
	t.Fatal("it did not happen within a second")
}

func TestThePanelIsSettledOnceTheReaderHasBeenQuiet(t *testing.T) {
	panel := &settlingPanel{quiet: 60 * time.Millisecond}
	output := &Output{Panel: panel, Words: words, ShowAnswers: true}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	for range 4 {
		time.Sleep(20 * time.Millisecond)
		_ = output.Show(plugins.Status{State: plugins.Allowed, Line1: "Access granted"})
		_ = output.Show(plugins.Status{State: plugins.Ready})
	}
	if _, settles := panel.counts(); settles != 0 {
		t.Fatal("the panel was settled while the reader was busy")
	}
	eventually(t, func() bool { _, settles := panel.counts(); return settles == 1 })
	time.Sleep(100 * time.Millisecond)
	if _, settles := panel.counts(); settles != 1 {
		t.Fatalf("the panel was settled %d times for one quiet spell", settles)
	}
}

func TestAStatusThatComesWhileThePanelSettlesIsDrawnAfterIt(t *testing.T) {
	panel := &settlingPanel{settling: 150 * time.Millisecond, quiet: 10 * time.Millisecond}
	output := &Output{Panel: panel, Words: words, ShowAnswers: true}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	time.Sleep(50 * time.Millisecond)
	done := make(chan error)
	go func() { done <- output.Show(plugins.Status{State: plugins.Allowed, Line1: "Access granted"}) }()
	if err := <-done; err != nil {
		t.Fatal(err)
	}
	draws, settles := panel.counts()
	if settles < 1 || draws != 2 {
		t.Fatalf("draws %d, settles %d", draws, settles)
	}
	allowed := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Allowed, Line1: "Access granted"}, false)
	if last := panel.draws[1].(*image.RGBA); !bytes.Equal(last.Pix, allowed.Pix) {
		t.Fatal("the status that came while the panel settled was not the one drawn after")
	}
}

func TestAPanelThatCannotSettleIsNeverAskedTo(t *testing.T) {
	panel := &countingPanel{}
	output := &Output{Panel: panel, Words: words}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	time.Sleep(20 * time.Millisecond)
	if panel.draws != 1 {
		t.Fatalf("the panel was drawn %d times", panel.draws)
	}
}

func (*countingPanel) Bounds() image.Rectangle  { return image.Rect(0, 0, 400, 300) }
func (p *countingPanel) Draw(image.Image) error { p.draws++; return nil }

var words = Words{Heading: "Welcome", Place: "Front Door", Link: "https://example.org/classes", Note: "Next class", Note2: "Scan for details"}

// everyScreen is a status for every state and every layout built in, with words in each.
func everyScreen() []plugins.Status {
	statuses := []plugins.Status{
		{State: plugins.NotSetUp, Line1: "Not set up", Line2: "Scan the key the Hardware page shows", Address: "Or load its key at 192.0.2.1"},
		{State: plugins.NotSetUp, Line1: "Not set up", Line2: "Key refused: scan the new key the Hardware page shows", Address: "Or load its key at 192.0.2.1"},
		{State: plugins.NotSetUp, Line1: "Key not good", Line2: "Ask for the key to be shown again on the Hardware page"},
		{State: plugins.Ready},
		{State: plugins.Allowed, Line1: "Access granted", Line2: "abcdefghijklmnopqrstuvwxyz0123456"},
		{State: plugins.Allowed, Line1: "Sam R.", Line2: "Laser 1 ready", Session: true, Until: time.Date(2000, 1, 1, 14, 30, 0, 0, time.Local)},
		{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"},
		{State: plugins.Unreachable, Line1: "Out of order", Line2: "Cannot reach the server"},
		{State: plugins.OutOfService, Line1: "Out of service", Line2: "The lens is cracked"},
		{State: plugins.Fault, Line1: "Out of order", Line2: "The scanner or a button is not answering"},
	}
	for _, screen := range []plugins.Screen{
		plugins.NewScreen("welcome", []plugins.Value{{Name: "place", Text: "Wood Shop"}, {Name: "link", Text: "https://example.org/wood"}, {Name: "note", Text: "Open hours"}, {Name: "note2", Text: "Every evening"}}),
		plugins.NewScreen("classInSession", []plugins.Value{{Name: "title", Text: "Laser Basics"}, {Name: "line", Text: "In session until 8 pm"}}),
		plugins.NewScreen("device", []plugins.Value{{Name: "name", Text: "Laser 1"}, {Name: "state", Text: "Free"}, {Name: "needs", Text: "Needs Laser Basics"}}),
		plugins.NewScreen("device", []plugins.Value{{Name: "name", Text: "Laser 1"}, {Name: "state", Text: "In use"}, {Name: "needs", Text: "Needs Laser Basics"}, {Name: "note", Text: "Press Done when you finish"}, {Name: "link", Text: "https://example.org/classes/laser-basics"}, {Name: "linkNote", Text: "Scan to sign up for Laser Basics"}}),
		plugins.NewScreen("message", []plugins.Value{{Name: "first", Text: "Closed today"}, {Name: "second", Text: "Back tomorrow"}}),
		plugins.NewScreen("notALayout", []plugins.Value{{Name: "title", Text: "Something new"}}),
	} {
		statuses = append(statuses, plugins.Status{State: plugins.Ready, Screen: screen})
	}
	for _, layout := range []string{"allowed", "refused", "message", "welcome", "notALayout"} {
		statuses = append(statuses, plugins.Status{State: plugins.Refused, Line1: "Not allowed", Line2: "Ask a volunteer", Screen: plugins.NewScreen(layout, nil)})
	}
	statuses = append(statuses,
		plugins.Status{State: plugins.Refused, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics", Link: "https://example.org/classes/laser-basics"},
		plugins.Status{State: plugins.Refused, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics", Link: "https://example.org/classes/laser-basics", LinkNote: "Sign up here"})
	return statuses
}

func TestEveryStateAndLayoutDrawsInThePanelsThreeColoursOnly(t *testing.T) {
	for _, status := range everyScreen() {
		picture := Render(image.Rect(0, 0, 400, 300), words, status, false)
		for i := 0; i < len(picture.Pix); i += 4 {
			pixel := [3]uint8{picture.Pix[i], picture.Pix[i+1], picture.Pix[i+2]}
			if pixel != [3]uint8{255, 255, 255} && pixel != [3]uint8{0, 0, 0} && pixel != [3]uint8{255, 0, 0} {
				t.Fatalf("%v %v has a pixel of another colour: %v", status.State, status.Screen, pixel)
			}
		}
	}
}

func TestInBlackAndWhiteNoLayoutDrawsRedAndTheBarIsBlack(t *testing.T) {
	for _, status := range everyScreen() {
		picture := Render(image.Rect(0, 0, 400, 300), words, status, true)
		for i := 0; i < len(picture.Pix); i += 4 {
			pixel := [3]uint8{picture.Pix[i], picture.Pix[i+1], picture.Pix[i+2]}
			if pixel != [3]uint8{255, 255, 255} && pixel != [3]uint8{0, 0, 0} {
				t.Fatalf("%v %v has a pixel of another colour: %v", status.State, status.Screen, pixel)
			}
		}
	}
	ready := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready}, true)
	if ready.RGBAAt(2, 2) != black {
		t.Fatalf("the ready bar is %v", ready.RGBAAt(2, 2))
	}
	if Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready}, false).RGBAAt(2, 2) != red {
		t.Fatal("the ready bar is not red with red allowed")
	}
}

func TestAChangeOfStateOrLayoutChangesNoRedPixelAndTheBarOnlyInTheMarksBox(t *testing.T) {
	bounds := image.Rect(0, 0, 400, 300)
	statuses := everyScreen()
	pictures := make([]*image.RGBA, len(statuses))
	for i, status := range statuses {
		pictures[i] = Render(bounds, words, status, false)
	}
	markBox := image.Rect(400-16-50, 0, 400-16, 60)
	for i := range pictures {
		for j := range pictures {
			for y := 0; y < 300; y++ {
				for x := 0; x < 400; x++ {
					a, b := pictures[i].RGBAAt(x, y), pictures[j].RGBAAt(x, y)
					if a == b {
						continue
					}
					if a == red || b == red {
						t.Fatalf("%v %v and %v %v differ in a red pixel at %d,%d", statuses[i].State, statuses[i].Screen, statuses[j].State, statuses[j].Screen, x, y)
					}
					if y < 60 && !image.Pt(x, y).In(markBox) {
						t.Fatalf("%v %v and %v %v differ in the bar at %d,%d", statuses[i].State, statuses[i].Screen, statuses[j].State, statuses[j].Screen, x, y)
					}
				}
			}
		}
	}
}

func TestLongWordsAreFittedOrWrappedAndNeverOverlapOrRunOffInAnyLayout(t *testing.T) {
	long := []string{
		"abcdefghijklmnopqrstuvwxyz0123456",
		"Your membership has lapsed, please see the front desk before you come in again today",
		"Averyveryverylongwordwithnospacesatallthatcannotbebrokenbetweenwordsanywhereatall",
		strings.Repeat("Wide words everywhere ", 12),
		"",
	}
	var statuses []plugins.Status
	for _, line1 := range []string{"Access granted", "An answer from the server that is far too long for one line"} {
		for _, line2 := range long {
			for _, state := range []plugins.State{plugins.Allowed, plugins.Refused, plugins.Unreachable, plugins.OutOfService} {
				statuses = append(statuses, plugins.Status{State: state, Line1: line1, Line2: line2, Session: state == plugins.Allowed, Until: time.Now()})
			}
		}
		for _, line2 := range append([]string{"New phone enrolled"}, long...) {
			statuses = append(statuses, plugins.Status{State: plugins.Allowed, Line1: line1, Line2: line2})
		}
		for _, line2 := range long {
			statuses = append(statuses, plugins.Status{State: plugins.NotSetUp, Line1: line1, Line2: line2, Address: line2})
		}
		for _, line2 := range long {
			statuses = append(statuses, plugins.Status{State: plugins.Refused, Reason: "certificationMissing", Line1: line1, Line2: line2, Link: "https://example.org/" + strings.Repeat("a", 150), LinkNote: line2})
		}
		linked := []plugins.Value{{Name: "link", Text: "https://example.org/classes/laser-basics"}, {Name: "linkNote", Text: long[3]}}
		for _, name := range []string{"name", "state", "needs", "note", "note2", "note3"} {
			linked = append(linked, plugins.Value{Name: name, Text: line1 + " " + long[1]})
		}
		statuses = append(statuses, plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", linked)})
		for _, layout := range []string{"welcome", "classInSession", "device", "message", "unknownOne"} {
			values := []plugins.Value{}
			for _, name := range []string{"heading", "place", "title", "line", "name", "state", "needs", "extra"} {
				values = append(values, plugins.Value{Name: name, Text: line1 + " " + long[1]})
			}
			for i, name := range []string{"note", "note2", "note3"} {
				values = append(values, plugins.Value{Name: name, Text: long[i]})
			}
			statuses = append(statuses, plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen(layout, values)})
		}
	}
	for _, status := range statuses {
		_, lines := render(image.Rect(0, 0, 400, 300), words, status, false)
		for i, a := range lines {
			if !a.boundary.In(image.Rect(16, 60, 384, 300)) {
				t.Errorf("%v %v: %q runs off the body: %v", status.State, status.Screen, a.text, a.boundary)
			}
			for _, b := range lines[i+1:] {
				if a.boundary.Overlaps(b.boundary) {
					t.Errorf("%v %v: %q and %q overlap", status.State, status.Screen, a.text, b.text)
				}
			}
		}
	}
}

// texts is every line of text a status is drawn with.
func texts(status plugins.Status) string {
	_, lines := render(image.Rect(0, 0, 400, 300), words, status, false)
	var all []string
	for _, line := range lines {
		all = append(all, line.text)
	}
	return strings.Join(all, " | ")
}

func TestAnUnknownLayoutFallsBackToThePlainOneWithItsValuesAndIgnoresNothingItKnows(t *testing.T) {
	screen := plugins.NewScreen("fancyNewThing", []plugins.Value{{Name: "title", Text: "Open day"}, {Name: "when", Text: "All afternoon"}})
	got := texts(plugins.Status{State: plugins.Ready, Screen: screen})
	if got != "Open day | All afternoon" {
		t.Fatalf("drew %q", got)
	}
	for _, name := range []string{"fancyNewThing", "welcome", "device"} {
		refusal := texts(plugins.Status{State: plugins.Refused, Line1: "No", Line2: "Ask", Screen: plugins.NewScreen(name, nil)})
		if refusal != "No | Ask" {
			t.Fatalf("%s drew %q", name, refusal)
		}
	}
	waiting := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("refused", []plugins.Value{{Name: "title", Text: "Still shown"}})})
	if waiting != "Still shown" {
		t.Fatalf("an answer layout named for the waiting screen drew %q", waiting)
	}
}

func TestALayoutIgnoresAValueItDoesNotKnowAndLeavesAMissingOneBlank(t *testing.T) {
	screen := plugins.NewScreen("classInSession", []plugins.Value{{Name: "title", Text: "Laser Basics"}, {Name: "colour", Text: "Purple"}})
	if got := texts(plugins.Status{State: plugins.Ready, Screen: screen}); got != "Laser Basics" {
		t.Fatalf("drew %q", got)
	}
	if got := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", nil)}); got != "" {
		t.Fatalf("drew %q", got)
	}
}

func TestTheReadersOwnScreensNeverTakeTheServersScreen(t *testing.T) {
	screen := plugins.NewScreen("welcome", []plugins.Value{{Name: "place", Text: "Server words"}})
	for _, state := range []plugins.State{plugins.NotSetUp, plugins.Unreachable, plugins.OutOfService, plugins.Fault} {
		got := texts(plugins.Status{State: state, Line1: "Own words", Screen: screen})
		if strings.Contains(got, "Server words") || !strings.Contains(got, "Own words") {
			t.Fatalf("%v drew %q", state, got)
		}
	}
}

func TestTheServersPlaceIsShownWhereTheWaitingScreenNamesNone(t *testing.T) {
	own := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("welcome", []plugins.Value{{Name: "note", Text: "Hello"}}), Place: "Wood Shop"})
	if !strings.Contains(own, "Wood Shop") {
		t.Fatalf("a welcome naming no place drew %q", own)
	}
	named := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("welcome", []plugins.Value{{Name: "place", Text: "Front Door"}}), Place: "Wood Shop"})
	if strings.Contains(named, "Wood Shop") || !strings.Contains(named, "Front Door") {
		t.Fatalf("a welcome naming its place drew %q", named)
	}
	unnamed := Words{Heading: "Welcome"}
	_, lines := render(image.Rect(0, 0, 400, 300), unnamed, plugins.Status{State: plugins.Ready, Place: "Wood Shop"}, false)
	if len(lines) == 0 || lines[0].text != "Wood Shop" {
		t.Fatalf("the settings' words with no place drew %v", lines)
	}
}

func TestANotSetUpScreenShowsHowToSetItUpAndTheAddressAtItsFoot(t *testing.T) {
	plain := texts(plugins.Status{State: plugins.NotSetUp, Line1: "Not set up", Line2: "Scan the key the Hardware page shows", Address: "Or load its key at 192.0.2.1"})
	if !strings.Contains(plain, "Not set up | Scan the key the Hardware page shows") || !strings.Contains(plain, "Or load its key at 192.0.2.1") || strings.Contains(plain, "Front Door") {
		t.Fatalf("drew %q", plain)
	}
}

func TestWithNoScreenFromTheServerTheSettingsWordsAreTheWelcome(t *testing.T) {
	sent := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready, Screen: words.screen()}, false)
	none := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready}, false)
	if !bytes.Equal(sent.Pix, none.Pix) {
		t.Fatal("the settings' words are not drawn as the welcome layout")
	}
}

func TestALinkIsDrawnAsACodeOnlyWhenItIsAWebAddress(t *testing.T) {
	blackIn := func(link string) int {
		screen := plugins.NewScreen("welcome", []plugins.Value{{Name: "link", Text: link}})
		picture := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready, Screen: screen}, false)
		count := 0
		for y := 140; y < 290; y++ {
			for x := 16; x < 160; x++ {
				if picture.RGBAAt(x, y) == black {
					count++
				}
			}
		}
		return count
	}
	if blackIn("https://example.org/classes") == 0 || blackIn("http://example.org") == 0 {
		t.Fatal("a web address was not drawn as a code")
	}
	for _, link := range []string{"javascript:alert(1)", "ftp://example.org", "example.org", "WIFI:S:shop;P:secret;;"} {
		if n := blackIn(link); n != 0 {
			t.Fatalf("%q was drawn as a code", link)
		}
	}
}

func TestARefusalFramesWhatToDo(t *testing.T) {
	picture := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"}, false)
	plainLine := Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Refused, Line1: "Not certified"}, false)
	if bytes.Equal(picture.Pix, plainLine.Pix) {
		t.Fatal("line 2 was not drawn")
	}
	_, lines := render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"}, false)
	if len(lines) != 2 || lines[1].boundary.Dy() < lines[0].boundary.Dy()/2 {
		t.Fatalf("line 2 is small print: %v", lines)
	}
}

func TestASessionShowsTheClockTimeItEnds(t *testing.T) {
	until := time.Date(2000, 1, 1, 14, 30, 0, 0, time.Local)
	got := texts(plugins.Status{State: plugins.Allowed, Line1: "Sam R.", Line2: "Laser 1 ready", Session: true, Until: until})
	if got != "Sam R. | Laser 1 ready | Until 14:30" {
		t.Fatalf("drew %q", got)
	}
}

func TestTheHeadingBarFollowsTheServersWaitingScreenAndStaysForEveryLayout(t *testing.T) {
	panel := &settlingPanel{}
	output := &Output{Panel: panel, Words: words, ShowAnswers: true}
	screen := plugins.NewScreen("welcome", []plugins.Value{{Name: "heading", Text: "Open House"}})
	_ = output.Show(plugins.Status{State: plugins.Ready, Screen: screen})
	_ = output.Show(plugins.Status{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"})
	wantWords := words
	wantWords.Heading = "Open House"
	want := Render(image.Rect(0, 0, 400, 300), wantWords, plugins.Status{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"}, false)
	if got := panel.draws[1].(*image.RGBA); !bytes.Equal(got.Pix, want.Pix) {
		t.Fatal("the refusal was not drawn under the server's heading")
	}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	if got := panel.draws[2].(*image.RGBA); !bytes.Equal(got.Pix, Render(image.Rect(0, 0, 400, 300), words, plugins.Status{State: plugins.Ready}, false).Pix) {
		t.Fatal("with no screen from the server the settings' heading did not come back")
	}
}

func TestALayoutIsAddedByRegisteringIt(t *testing.T) {
	RegisterLayout("testBanner", func(page *Page, content Content) {
		page.Lines(Bold, "Banner "+content.Text("word"), 1.0/8, 1.0/12, page.Top())
	})
	screen := plugins.NewScreen("testBanner", []plugins.Value{{Name: "word", Text: "here"}})
	if got := texts(plugins.Status{State: plugins.Ready, Screen: screen}); got != "Banner here" {
		t.Fatalf("drew %q", got)
	}
}

func TestASessionIsDrawnEvenWhereAnswersAreNot(t *testing.T) {
	panel := &countingPanel{}
	output := &Output{Panel: panel, Words: words}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	_ = output.Show(plugins.Status{State: plugins.Allowed, Line1: "Sam R.", Session: true, Until: time.Now()})
	if panel.draws != 2 {
		t.Fatalf("the panel was drawn %d times", panel.draws)
	}
}

func TestASlowPanelIsNotDrawnForEachAnswerOrForTheSamePictureTwice(t *testing.T) {
	panel := &countingPanel{}
	output := &Output{Panel: panel, Words: words}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	_ = output.Show(plugins.Status{State: plugins.Allowed, Line1: "Sam R."})
	_ = output.Show(plugins.Status{State: plugins.Ready})
	if panel.draws != 1 {
		t.Fatalf("the panel was drawn %d times", panel.draws)
	}
	_ = output.Show(plugins.Status{State: plugins.Unreachable, Line1: "Out of order"})
	if panel.draws != 2 {
		t.Fatalf("the panel was drawn %d times", panel.draws)
	}
}

func TestAPanelSetToShowAnswersDrawsThem(t *testing.T) {
	panel := &countingPanel{}
	output := &Output{Panel: panel, Words: words, ShowAnswers: true}
	_ = output.Show(plugins.Status{State: plugins.Allowed, Line1: "Access granted", Line2: "abc"})
	if panel.draws != 1 {
		t.Fatalf("the panel was drawn %d times", panel.draws)
	}
}

// clearingPanel records whether each draw was a plain one or a clearing one.
type clearingPanel struct{ draws []string }

func (*clearingPanel) Bounds() image.Rectangle { return image.Rect(0, 0, 400, 300) }

func (p *clearingPanel) Draw(image.Image) error {
	p.draws = append(p.draws, "plain")
	return nil
}

func (p *clearingPanel) DrawClearing(image.Image) error {
	p.draws = append(p.draws, "clearing")
	return nil
}

func TestOnlyTheWayBackFromAnAnswerToAScreenThatLastsIsCleared(t *testing.T) {
	panel := &clearingPanel{}
	output := &Output{Panel: panel, Words: words, ShowAnswers: true}
	for _, status := range []plugins.Status{
		{State: plugins.Ready},
		{State: plugins.Allowed, Line1: "Access granted", Line2: "one"},
		{State: plugins.Refused, Line1: "Access refused", Line2: "two"},
		{State: plugins.Ready},
		{State: plugins.Unreachable, Line1: "Out of order", Line2: "Cannot reach the server"},
		{State: plugins.Allowed, Line1: "Access granted", Line2: "three"},
		{State: plugins.Unreachable, Line1: "Out of order", Line2: "Cannot reach the server"},
	} {
		if err := output.Show(status); err != nil {
			t.Fatal(err)
		}
	}
	want := []string{"plain", "plain", "plain", "clearing", "plain", "plain", "clearing"}
	if strings.Join(panel.draws, " ") != strings.Join(want, " ") {
		t.Fatalf("the draws were %v", panel.draws)
	}
}

func TestAnAnswerTheScreenDoesNotShowIsNoReturn(t *testing.T) {
	panel := &clearingPanel{}
	output := &Output{Panel: panel, Words: words}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	_ = output.Show(plugins.Status{State: plugins.Allowed, Line1: "Access granted"})
	_ = output.Show(plugins.Status{State: plugins.Unreachable, Line1: "Out of order"})
	if strings.Join(panel.draws, " ") != "plain plain" {
		t.Fatalf("the draws were %v", panel.draws)
	}
}

func TestADemonstrationsScreenIsTheRealOne(t *testing.T) {
	for _, status := range everyScreen() {
		shown := status
		shown.Demonstration = "laserFree"
		real, demonstrated := Render(image.Rect(0, 0, 400, 300), words, status, false), Render(image.Rect(0, 0, 400, 300), words, shown, false)
		if !bytes.Equal(real.Pix, demonstrated.Pix) {
			t.Fatalf("%v %v is drawn otherwise in a demonstration", status.State, status.Screen)
		}
	}
}

func TestADeviceDrawsItsClassLinkAsACodeWithItsNote(t *testing.T) {
	values := []plugins.Value{{Name: "name", Text: "Laser cutter"}, {Name: "state", Text: "Free"}, {Name: "needs", Text: "Needs Laser Basics"}}
	without := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", values)})
	with := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", append(values, plugins.Value{Name: "link", Text: "https://example.org/classes/laser-basics"}))})
	worded := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", append(values, plugins.Value{Name: "link", Text: "https://example.org/x"}, plugins.Value{Name: "linkNote", Text: "Sign up for Laser Basics"}))})
	notWeb := texts(plugins.Status{State: plugins.Ready, Screen: plugins.NewScreen("device", append(values, plugins.Value{Name: "link", Text: "javascript:alert(1)"}))})
	if strings.Contains(without, ClassNote) || !strings.Contains(with, ClassNote) || !strings.Contains(worded, "Sign up for Laser Basics") || notWeb != without {
		t.Fatalf("without %q, with %q, worded %q, not a web address %q", without, with, worded, notWeb)
	}
	refusal := plugins.Status{State: plugins.Refused, Reason: "certificationMissing", Line1: "Not certified", Line2: "Take Laser Basics"}
	plain := Render(image.Rect(0, 0, 400, 300), words, refusal, false)
	refusal.Link = "https://example.org/classes/laser-basics"
	linked := Render(image.Rect(0, 0, 400, 300), words, refusal, false)
	if bytes.Equal(plain.Pix, linked.Pix) || !strings.Contains(texts(refusal), ClassNote) {
		t.Fatal("a refusal with the class's link does not draw it")
	}
}

func TestTheFirstHoursTwoLinesAreDrawnInPlaceOfTheWaitingScreen(t *testing.T) {
	screen := plugins.NewScreen("welcome", []plugins.Value{{Name: "note", Text: "Hello"}})
	if got := texts(plugins.Status{State: plugins.Ready, Screen: screen, Line1: "Ready, or set up by a key", Line2: "Scan a key within 40 minutes"}); got != "Ready, or set up by a key | Scan a key within 40 minutes" {
		t.Fatalf("drew %q", got)
	}
}

func TestAKeyNotTakenIsDrawnWhereTheScreenShowsNoAnswers(t *testing.T) {
	panel := &countingPanel{}
	output := &Output{Panel: panel, Words: words}
	_ = output.Show(plugins.Status{State: plugins.Ready})
	_ = output.Show(plugins.Status{State: plugins.Refused, Line1: "Not certified", Line2: "Take Laser Basics"})
	if panel.draws != 1 {
		t.Fatalf("an answer was drawn on a screen that shows none: %d draws", panel.draws)
	}
	_ = output.Show(plugins.Status{State: plugins.Refused, SetUp: true, Line1: "Set-up is closed", Line2: "Turn the reader off and on, then scan the key within an hour"})
	if panel.draws != 2 {
		t.Fatal("a key not taken was not drawn")
	}
}
