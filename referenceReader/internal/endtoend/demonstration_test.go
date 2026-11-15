package endtoend

import (
	"html"
	"io"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// demonstrating is a reader whose stand-in names the demonstration from the start, which gives up on
// a call in 300 milliseconds and leaves a demonstration 600 milliseconds after the server stops
// answering.
func demonstrating(t *testing.T, name string, more ...func(*rig, *core.Options)) *rig {
	t.Helper()
	quick := func(_ *rig, o *core.Options) {
		o.CallTimeout, o.LeaveDemonstrationAfter = 300*time.Millisecond, 600*time.Millisecond
	}
	r := start(t, standin.Options{Demonstration: name}, "benchKey", "", append([]func(*rig, *core.Options){quick}, more...)...)
	r.waitFor("the demonstration", func(s plugins.Status) bool { return s.Demonstration == name })
	return r
}

// markedFrom fails unless every status shown from the one at from carries the demonstration's name.
func (r *rig) markedFrom(from int, name string) {
	r.t.Helper()
	for _, status := range r.output.everything()[from:] {
		if status.Demonstration != name {
			r.t.Fatalf("%+v was shown in the demonstration without its mark", status)
		}
	}
}

// firstMarked is the index of the first status shown with the demonstration's name.
func (r *rig) firstMarked(name string) int {
	for i, status := range r.output.everything() {
		if status.Demonstration == name {
			return i
		}
	}
	r.t.Fatalf("nothing was shown in %s", name)
	return 0
}

func TestTheStateReadStartsADemonstrationEveryScreenIsMarkedAndTheReaderLeavesByItself(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	if err := r.stand.Demonstrate("frontDoor", 0); err != nil {
		t.Fatal(err)
	}
	r.waitFor("the front door's demonstration", func(s plugins.Status) bool {
		return s.Demonstration == "frontDoor" && s.State == plugins.Ready && s.Screen.Layout == "welcome"
	})
	from, checks := r.firstMarked("frontDoor"), r.stand.Checks()
	r.scan("member")
	if allowed := r.waitForState(plugins.Allowed); allowed.Line1 != "Sam R." || allowed.Line2 != "Welcome in" {
		t.Fatalf("the script allowed with %+v", allowed)
	}
	r.waitForState(plugins.Ready)
	r.scan("refuse-suspended")
	if refused := r.waitForState(plugins.Refused); refused.Line1 != "Access suspended" {
		t.Fatalf("the script refused with %+v", refused)
	}
	if r.stand.Checks() != checks || r.everOn.Load() != 0 {
		t.Fatalf("the stand-in was sent %d checks, the latch was switched on %d times", r.stand.Checks()-checks, r.everOn.Load())
	}
	if err := r.stand.Demonstrate("", 0); err != nil {
		t.Fatal(err)
	}
	r.waitFor("the laser for real", func(s plugins.Status) bool {
		return s.Demonstration == "" && s.State == plugins.Ready && s.Screen.Layout == "device"
	})
	shown := r.output.everything()
	for i := len(shown) - 1; i >= 0 && shown[i].Demonstration == ""; i-- {
		shown = shown[:i]
	}
	for _, status := range shown[from:] {
		if status.Demonstration != "frontDoor" {
			t.Fatalf("%+v was shown in the demonstration without its mark", status)
		}
	}
	r.scan("member")
	if session := r.waitForState(plugins.Allowed); !session.Session || !r.latch.IsOn() || r.stand.Checks() != checks+1 {
		t.Fatalf("after the demonstration it showed %+v, latch on %v", session, r.latch.IsOn())
	}
}

func TestASessionInADemonstrationPlaysOnTheScreenWithTheLatchOffThroughout(t *testing.T) {
	r := demonstrating(t, "laserFree")
	from := r.firstMarked("laserFree")
	r.scan("member")
	session := r.waitForState(plugins.Allowed)
	if !session.Session || session.Until.Before(time.Now().Add(29*time.Minute)) || session.Line2 != "Laser cutter ready" {
		t.Fatalf("the session showed %+v", session)
	}
	r.scan("member2")
	if inUse := r.waitForState(plugins.Refused); inUse.Line1 != "In use" {
		t.Fatalf("another person showed %+v", inUse)
	}
	if back := r.waitForState(plugins.Allowed); back != session {
		t.Fatalf("the session did not come back: %+v", back)
	}
	r.scan("/done")
	r.waitFor("the laser free", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("state") == "Free" })
	r.scan("member")
	r.waitForState(plugins.Allowed)
	time.Sleep(200 * time.Millisecond)
	r.scan("member")
	r.waitFor("scanned off", func(s plugins.Status) bool { return s.State == plugins.Ready })
	if r.everOn.Load() != 0 || r.stand.Checks() != 0 {
		t.Fatalf("the latch was switched on %d times, and %d checks were sent", r.everOn.Load(), r.stand.Checks())
	}
	r.markedFrom(from, "laserFree")
}

func TestWhereTheScriptAllowsEveryoneOrOneWhoHasTheClassTheLatchStaysOff(t *testing.T) {
	r := demonstrating(t, "laserNeedsClass")
	r.scan("member")
	r.waitForState(plugins.Refused)
	r.waitForState(plugins.Ready)
	r.scan(demonstration.AllowCard)
	if session := r.waitForState(plugins.Allowed); !session.Session || r.latchOnWithin(200*time.Millisecond) || r.everOn.Load() != 0 {
		t.Fatalf("shown %+v, latch switched on %d times", session, r.everOn.Load())
	}
}

func TestASessionOpenWhenADemonstrationBeginsIsEndedFirst(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	r.scan("member")
	r.waitForState(plugins.Allowed)
	if !r.latch.IsOn() || r.stand.OpenSession() == "" {
		t.Fatal("the real session did not open")
	}
	if err := r.stand.Demonstrate("laserFree", 0); err != nil {
		t.Fatal(err)
	}
	waiting := r.waitFor("the demonstration", func(s plugins.Status) bool { return s.Demonstration == "laserFree" })
	if r.latch.IsOn() || r.stand.OpenSession() != "" || waiting.State != plugins.Ready || waiting.Screen.Text("state") != "Free" {
		t.Fatalf("latch on %v, the stand-in's session %q, shown %+v", r.latch.IsOn(), r.stand.OpenSession(), waiting)
	}
}

func TestAServerThatGoesAwayEndsTheDemonstrationAfterItsTimeAndIsOutOfReach(t *testing.T) {
	r := demonstrating(t, "frontDoor")
	r.web.CloseClientConnections()
	r.web.Listener.Close()
	gone := time.Now()
	unreachable := r.waitForState(plugins.Unreachable)
	if unreachable.Demonstration != "" || unreachable.Line2 != "Cannot reach the server" {
		t.Fatalf("shown %+v", unreachable)
	}
	if held := time.Since(gone); held < 500*time.Millisecond {
		t.Fatalf("the demonstration ended %v after the server went away", held)
	}
	r.scan("member")
	if r.latchOnWithin(400*time.Millisecond) || r.everOn.Load() != 0 {
		t.Fatal("a scan switched the latch on")
	}
}

func TestADemonstrationEndsByItselfAtItsEnd(t *testing.T) {
	r := start(t, standin.Options{}, "benchKey", "")
	r.waitForState(plugins.Ready)
	if err := r.stand.Demonstrate("frontDoor", 2*time.Second); err != nil {
		t.Fatal(err)
	}
	r.waitFor("the demonstration", func(s plugins.Status) bool { return s.Demonstration == "frontDoor" })
	r.waitFor("the end of the demonstration", func(s plugins.Status) bool { return s.Demonstration == "" && s.State == plugins.Ready })
	if named, _ := r.stand.Demonstrating(); named != "" {
		t.Fatalf("the stand-in still names %q", named)
	}
}

func TestADemonstrationTheReaderDoesNotHaveRefusesEveryScanAndChecksNothing(t *testing.T) {
	r := demonstrating(t, "backDoor")
	from := r.firstMarked("backDoor")
	if shown := r.output.last(); shown.Line1 != "No such demonstration" {
		t.Fatalf("shown %+v", shown)
	}
	for _, scan := range []string{"member", demonstration.AllowCard, "scene:frontDoor"} {
		r.scan(scan)
		if refused := r.waitForState(plugins.Refused); refused.Line1 != "No such demonstration" {
			t.Fatalf("%s showed %+v", scan, refused)
		}
		r.waitFor("the screen back", func(s plugins.Status) bool { return s.State != plugins.Refused })
	}
	if r.stand.Checks() != 0 || r.everOn.Load() != 0 {
		t.Fatalf("%d checks sent, the latch switched on %d times", r.stand.Checks(), r.everOn.Load())
	}
	r.markedFrom(from, "backDoor")
}

func TestAScannedCardNeverStartsADemonstration(t *testing.T) {
	r := inScene(t, "frontDoor")
	r.waitForState(plugins.Ready)
	for _, scan := range []string{"demonstration:laserFree", "laserFree", "scene:laserFree"} {
		r.scan(scan)
		r.waitFor(scan+"'s answer", func(s plugins.Status) bool { return s.State == plugins.Refused || s.State == plugins.Allowed })
		r.waitForState(plugins.Ready)
	}
	time.Sleep(300 * time.Millisecond)
	for _, status := range r.output.everything() {
		if status.Demonstration != "" {
			t.Fatalf("a scanned card started a demonstration: %+v", status)
		}
	}
}

func TestInADemonstrationASceneCardChangesNothing(t *testing.T) {
	r := demonstrating(t, "printer")
	r.scan("scene:frontDoor")
	refused := r.waitForState(plugins.Refused)
	if refused.Line1 != demonstration.Chosen[0] || refused.Line2 != demonstration.Chosen[1] || refused.Demonstration != "printer" {
		t.Fatalf("shown %+v", refused)
	}
	r.waitFor("the printer again", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Text("name") == "3D printer" })
	if r.stand.Playing().Name != "started" {
		t.Fatalf("the stand-in now plays %s", r.stand.Playing().Name)
	}
}

func TestACheckAnsweredAsMadeInADemonstrationAsksTheStateAtOnceAndEntersIt(t *testing.T) {
	r := start(t, standin.Options{}, "benchKey", "", func(_ *rig, o *core.Options) { o.Heartbeat = time.Hour })
	r.waitForState(plugins.Ready)
	if err := r.stand.Demonstrate("frontDoor", 0); err != nil {
		t.Fatal(err)
	}
	r.scan("member")
	answered := r.waitFor("the script's answer", func(s plugins.Status) bool { return s.State == plugins.Allowed })
	if answered.Demonstration != "frontDoor" || answered.Line2 != "Welcome in" || r.everOn.Load() != 0 || r.stand.Checks() != 1 {
		t.Fatalf("shown %+v, latch switched on %d times, %d checks", answered, r.everOn.Load(), r.stand.Checks())
	}
	for _, status := range r.output.everything() {
		if status.State == plugins.Fault || status.State == plugins.NotSetUp || status.Line1 == demonstration.InDemonstration[0] {
			t.Fatalf("the answer was shown as %+v", status)
		}
	}
}

func TestTheStandInAnswersACheckInADemonstrationAsTheServerDoes(t *testing.T) {
	web := httptest.NewTLSServer(standin.New(standin.Options{Demonstration: "frontDoor"}).Handler())
	defer web.Close()
	request, _ := http.NewRequest(http.MethodPost, web.URL+"/api/v1/access/check", strings.NewReader(`{"credential":"member","action":"start"}`))
	request.Header.Set("MH-Integration-Key", "benchKey")
	response, err := web.Client().Do(request)
	if err != nil {
		t.Fatal(err)
	}
	body, _ := io.ReadAll(response.Body)
	response.Body.Close()
	want := `{"allowed":false,"reason":"keyInDemonstration","line1":"Demonstration only","line2":"Nobody is let in","sessionId":"","seconds":0}`
	if response.StatusCode != http.StatusOK || strings.TrimSpace(string(body)) != want {
		t.Fatalf("answered %d %s", response.StatusCode, body)
	}
}

func TestEveryCardInADemonstrationShowsWhatItsCardSays(t *testing.T) {
	for _, card := range standin.Cards() {
		if _, ok := demonstration.Find(card.Scene); !ok {
			continue
		}
		t.Run(strings.ReplaceAll(card.Scan, ":", "-"), func(t *testing.T) {
			t.Parallel()
			r := demonstrating(t, card.Scene)
			if card.After != "" {
				r.scan(card.After)
				r.waitFor(card.After, func(s plugins.Status) bool { return s.State != plugins.Ready })
			}
			before := r.output.last()
			r.scan(card.Scan)
			shown := r.waitFor(card.Scan, func(s plugins.Status) bool { return s != before && s.State != plugins.Ready })
			line1, line2 := card.Line1, card.Line2
			if card.Group == standin.GroupScenes {
				line1, line2 = demonstration.Chosen[0], demonstration.Chosen[1]
			}
			if shown.Line1 != line1 || shown.Line2 != line2 || shown.Demonstration != card.Scene {
				t.Fatalf("%s in the demonstration %s showed %+v, where its card says %q, %q", card.Scan, card.Scene, shown, line1, line2)
			}
			if r.everOn.Load() != 0 || r.stand.Checks() != 0 {
				t.Fatalf("%s switched the latch on or sent a check", card.Scan)
			}
		})
	}
}

func TestTheBenchPageStartsAndEndsADemonstration(t *testing.T) {
	r := inScene(t, "frontDoor")
	r.waitForState(plugins.Ready)
	page := httptest.NewServer(r.stand.PagesHandler())
	defer page.Close()
	shown, err := page.Client().Get(page.URL + "/bench")
	if err != nil {
		t.Fatal(err)
	}
	text, _ := io.ReadAll(shown.Body)
	shown.Body.Close()
	for _, d := range demonstration.All() {
		if !strings.Contains(string(text), html.EscapeString(d.Title)) {
			t.Fatalf("the page does not offer %s", d.Title)
		}
	}
	press := func(name string, status int) {
		t.Helper()
		answer, err := page.Client().PostForm(page.URL+"/bench/demonstration", url.Values{"name": {name}})
		if err != nil {
			t.Fatal(err)
		}
		answer.Body.Close()
		if answer.StatusCode != status {
			t.Fatalf("%q answered %d", name, answer.StatusCode)
		}
	}
	press("classInSession", http.StatusOK)
	r.waitFor("the class", func(s plugins.Status) bool {
		return s.Demonstration == "classInSession" && s.Screen.Layout == "classInSession"
	})
	press("backDoor", http.StatusNotFound)
	press("", http.StatusOK)
	r.waitFor("the front door for real", func(s plugins.Status) bool { return s.Demonstration == "" && s.State == plugins.Ready })
}
