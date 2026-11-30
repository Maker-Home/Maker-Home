package standin

import (
	"slices"
	"testing"
	"time"
	"unicode/utf8"
)

func TestEverySceneIsComplete(t *testing.T) {
	for _, scene := range Scenes() {
		if scene.Title == "" || utf8.RuneCountInString(scene.Title) > 20 || scene.Shows == "" || scene.Member == "" || scene.Opened == "" || scene.ExpectedEvery != scenePace {
			t.Errorf("%s is not complete: %+v", scene.Name, scene)
		}
		if scene.Screen != nil && scene.Screen.Values[0] != (Value{Name: "heading", Text: SceneHeading}) {
			t.Errorf("%s's screen does not begin with the scenes' heading", scene.Name)
		}
		if scene.Refuses != "" && said(scene.Refuses)[0] == "" {
			t.Errorf("%s refuses with %s, which has no words", scene.Name, scene.Refuses)
		}
	}
	if len(Scenes()) > 10 {
		t.Error("more than ten scenes are too many to choose from in front of a group")
	}
}

func TestAScenesCopyIsItsOwn(t *testing.T) {
	scene, err := FindScene("frontDoor")
	if err != nil {
		t.Fatal(err)
	}
	scene.Screen.Values[0].Text = "changed"
	if again, _ := FindScene("frontDoor"); again.Screen.Values[0].Text != SceneHeading {
		t.Fatal("a change to one copy of a scene changed the scene")
	}
}

func TestEveryCardIsScannedInASceneThereIs(t *testing.T) {
	seen := map[string]bool{}
	for _, card := range Cards() {
		if seen[card.Scan] {
			t.Errorf("%s is on two cards", card.Scan)
		}
		seen[card.Scan] = true
		if !slices.Contains(SceneNames(), card.Scene) || card.Label == "" || card.Line1 == "" {
			t.Errorf("%s is not complete: %+v", card.Scan, card)
		}
	}
	for _, reason := range reasons {
		said := said(reason)
		if said[0] == "" || said[1] == "" || utf8.RuneCountInString(said[0]) > 20 || utf8.RuneCountInString(said[1]) > 20 || labels[reason] == "" {
			t.Errorf("%s has no words of at most 20 characters, or no label: %q", reason, said)
		}
	}
}

func TestADevicesSessionPlaysAsTheServersDoes(t *testing.T) {
	scene, err := FindScene("laserFree")
	if err != nil {
		t.Fatal(err)
	}
	p := newScript(scene)
	now := time.Unix(1000, 0)
	opened := p.answer("member", now)
	if !opened.Allowed || opened.SessionID != "standIn1" || opened.Seconds != 1800 || p.waiting(now).Values[2].Text != "In use" {
		t.Fatalf("opened %+v", opened)
	}
	if other := p.answer("member2", now); other.Allowed || other.Reason != "inUse" {
		t.Fatalf("another person was answered %+v", other)
	}
	if off := p.answer("member", now); off.Allowed || off.Reason != sessionEnded || off.Line1 != "Session ended" || off.SessionID != "standIn1" || off.Seconds != 0 || p.open(now) != "" {
		t.Fatalf("scanning again answered %+v", off)
	}
}
