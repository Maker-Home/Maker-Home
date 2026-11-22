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

	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

func TestASceneCardPlaysItsSceneAndTheReaderShowsItWithItsOwnHeartbeat(t *testing.T) {
	r := inScene(t, "frontDoor")
	if ready := r.waitForState(plugins.Ready); ready.Screen.Layout != "welcome" {
		t.Fatalf("the front door showed %+v", ready)
	}
	r.scan("scene:laserFree")
	confirmed := r.waitForState(plugins.Refused)
	if confirmed.Line1 != "Laser cutter" || confirmed.Line2 != standin.SceneChanged {
		t.Fatalf("the scene card showed %+v", confirmed)
	}
	if r.stand.Playing().Name != "laserFree" {
		t.Fatalf("the stand-in plays %s", r.stand.Playing().Name)
	}
	r.waitFor("the laser's waiting screen", func(s plugins.Status) bool {
		return s.State == plugins.Ready && s.Screen.Layout == "device" && s.Screen.Text("name") == "Laser cutter"
	})
}

func TestNoSceneCardEverSwitchesTheLatchOn(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	for _, name := range append(standin.SceneNames(), "nowhere", "started") {
		if name == unlockedScene {
			// The scene's card switches nothing either, but the scene's state read then unlocks the door,
			// which is the server's word and not the card's.
			continue
		}
		r.scan(standin.SceneCard + name)
		r.waitFor(name+"'s answer", func(s plugins.Status) bool { return s.State == plugins.Refused })
		if r.latchOnWithin(50 * time.Millisecond) {
			t.Fatalf("scene:%s switched the latch on", name)
		}
		r.waitFor("the answer to clear", func(s plugins.Status) bool { return s.State != plugins.Refused })
	}
}

func TestASceneCardDuringASessionLeavesTheSessionAsItWas(t *testing.T) {
	r := inScene(t, "laserFree")
	r.waitForState(plugins.Ready)
	r.scan("member")
	session := r.waitForState(plugins.Allowed)
	r.scan("scene:frontDoor")
	r.waitForState(plugins.Refused)
	if back := r.waitForState(plugins.Allowed); back != session || !r.latch.IsOn() {
		t.Fatalf("after the scene card the reader showed %+v, latch on %v", back, r.latch.IsOn())
	}
}

func TestAnUnknownSceneIsRefusedPlainlyAndChangesNothing(t *testing.T) {
	r := inScene(t, "classInSession")
	r.waitForState(plugins.Ready)
	r.scan("scene:nowhere")
	refused := r.waitForState(plugins.Refused)
	if refused.Line1 != "No such scene" || refused.Line2 != "Nothing changed" || r.stand.Playing().Name != "classInSession" {
		t.Fatalf("shown %+v, playing %s", refused, r.stand.Playing().Name)
	}
	err := r.stand.Play("nowhere")
	if err == nil || !strings.Contains(err.Error(), `no scene "nowhere"`) || !strings.Contains(err.Error(), "frontDoor") {
		t.Fatalf("Play answered %v", err)
	}
	page := httptest.NewServer(r.stand.PagesHandler())
	defer page.Close()
	answer, err := page.Client().PostForm(page.URL+"/bench/scene", url.Values{"scene": {"nowhere"}})
	if err != nil {
		t.Fatal(err)
	}
	said, _ := io.ReadAll(answer.Body)
	answer.Body.Close()
	if answer.StatusCode != http.StatusNotFound || !strings.Contains(string(said), "there is no scene") {
		t.Fatalf("the page answered %d: %s", answer.StatusCode, said)
	}
	if r.stand.Playing().Name != "classInSession" {
		t.Fatal("an unknown scene changed what is played")
	}
}

func TestTheBenchPageSwitchesScenesAndService(t *testing.T) {
	r := inScene(t, "frontDoor")
	r.waitForState(plugins.Ready)
	page := httptest.NewServer(r.stand.PagesHandler())
	defer page.Close()
	press := func(path string, form url.Values) {
		t.Helper()
		answer, err := page.Client().PostForm(page.URL+path, form)
		if err != nil {
			t.Fatal(err)
		}
		answer.Body.Close()
		if answer.StatusCode != http.StatusOK || answer.Request.URL.Path != "/bench" {
			t.Fatalf("%s answered %d at %s", path, answer.StatusCode, answer.Request.URL.Path)
		}
	}
	shown, err := page.Client().Get(page.URL + "/bench")
	if err != nil {
		t.Fatal(err)
	}
	text, _ := io.ReadAll(shown.Body)
	shown.Body.Close()
	for _, scene := range standin.Scenes() {
		if !strings.Contains(string(text), html.EscapeString(scene.Title)) {
			t.Fatalf("the page does not list %s", scene.Title)
		}
	}
	if !strings.Contains(string(text), "Playing for real: <strong>Front door</strong>") || !strings.Contains(string(text), "refuse-ageLimit") {
		t.Fatal("the page does not say what is playing or list what to scan")
	}

	press("/bench/scene", url.Values{"scene": {"classInSession"}})
	r.waitFor("the class", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Layout == "classInSession" })

	press("/bench/service", url.Values{"out": {"yes"}, "why": {"Closed for a private event"}})
	if out := r.waitForState(plugins.OutOfService); out.Line2 != "Closed for a private event" {
		t.Fatalf("shown %+v", out)
	}
	press("/bench/service", url.Values{"out": {"no"}})
	r.waitForState(plugins.Ready)

	press("/bench/refuse", url.Values{"code": {"addressBlocked"}})
	if blocked := r.waitForState(plugins.Fault); blocked.Reason != "addressBlocked" {
		t.Fatalf("shown %+v", blocked)
	}
	press("/bench/refuse", url.Values{"code": {""}})
	r.waitForState(plugins.Ready)

	press("/bench/scene", url.Values{"scene": {"started"}})
	r.waitFor("the scene its options describe, which sends no screen", func(s plugins.Status) bool {
		return s.State == plugins.Ready && s.Screen.IsZero()
	})
}

func TestAMachineNeedingAClassRefusesAllButAMemberWhoHasIt(t *testing.T) {
	r := inScene(t, "laserNeedsClass")
	r.waitForState(plugins.Ready)
	r.scan("member")
	if refused := r.waitForState(plugins.Refused); refused.Line1 != "Not certified" || r.latchOnWithin(50*time.Millisecond) {
		t.Fatalf("shown %+v, latch on %v", refused, r.latch.IsOn())
	}
	r.waitForState(plugins.Ready)
	r.scan(standin.AllowCard)
	if session := r.waitForState(plugins.Allowed); !session.Session || !r.latch.IsOn() {
		t.Fatalf("shown %+v", session)
	}
}

func TestASilentServerIsOutOfReachLetsNobodyInAndASceneCardBringsItBack(t *testing.T) {
	r := inScene(t, "serverSilent")
	if shown := r.waitForState(plugins.Unreachable); shown.Line2 != "Cannot reach the server" {
		t.Fatalf("shown %+v", shown)
	}
	r.scan("member")
	if r.latchOnWithin(600 * time.Millisecond) {
		t.Fatal("a scan with the server silent switched the latch on")
	}
	r.scan("scene:frontDoor")
	r.waitFor("the scene card's answer", func(s plugins.Status) bool { return s.Line1 == "Front door" })
	r.waitFor("the front door", func(s plugins.Status) bool { return s.State == plugins.Ready && s.Screen.Layout == "welcome" })
}
