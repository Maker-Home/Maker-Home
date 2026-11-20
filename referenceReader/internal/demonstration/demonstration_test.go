package demonstration

import (
	"testing"
	"time"
	"unicode/utf8"
)

func TestEveryDemonstrationIsComplete(t *testing.T) {
	for _, d := range All() {
		if !WellFormed(d.Name) || d.Title == "" || utf8.RuneCountInString(d.Title) > 20 || d.Shows == "" || d.Member == "" || d.Opened == "" {
			t.Errorf("%s is not complete: %+v", d.Name, d)
		}
		if d.Screen == nil || d.Screen.Values[0] != (Value{Name: "heading", Text: Heading}) {
			t.Errorf("%s's screen does not begin with the heading", d.Name)
		}
		if d.Refuses != "" && words[d.Refuses][0] == "" {
			t.Errorf("%s refuses with %s, which has no words", d.Name, d.Refuses)
		}
	}
	if len(All()) >= 10 {
		t.Error("ten or more demonstrations are too many to choose from in front of a group")
	}
}

func TestANameHasALayoutsForm(t *testing.T) {
	for name, good := range map[string]bool{
		"frontDoor": true, "laser2": true, "2laser": false, "": false, "front door": false, "front-door": false,
		"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa": true, "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa": false, "café": false,
	} {
		if WellFormed(name) != good {
			t.Errorf("%q well formed: %v", name, !good)
		}
	}
}

func TestACopyIsItsOwn(t *testing.T) {
	d, _ := Find("frontDoor")
	d.Screen.Values[0].Text = "changed"
	if again, _ := Find("frontDoor"); again.Screen.Values[0].Text != Heading {
		t.Fatal("a change to one copy changed the demonstration")
	}
}

func TestADevicesSessionPlaysAsTheServersDoes(t *testing.T) {
	d, _ := Find("laserFree")
	p := NewPlay(d, "demo")
	now := time.Unix(1000, 0)
	opened := p.Answer("member", now)
	if !opened.Allowed || opened.SessionID != "demo1" || opened.Seconds != 1800 || p.Waiting(now).Values[2].Text != "In use" {
		t.Fatalf("opened %+v", opened)
	}
	if other := p.Answer("member2", now); other.Allowed || other.Reason != "inUse" {
		t.Fatalf("another person was answered %+v", other)
	}
	if off := p.Answer("member", now); off.Allowed || off.Reason != SessionEnded || off.Line1 != "Session ended" || off.SessionID != "demo1" || off.Seconds != 0 || p.Open(now) != "" {
		t.Fatalf("scanning again answered %+v", off)
	}
	if card := p.Answer("scene:printer", now); card.Allowed || card.Line1 != Chosen[0] {
		t.Fatalf("a scene card answered %+v", card)
	}
}
