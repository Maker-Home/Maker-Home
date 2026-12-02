package decode

import (
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
)

func TestEachCodeIsReadWholeFromItsFrameAndAFrameWithNoneGivesNothing(t *testing.T) {
	d := New()
	for picture, want := range map[string]string{"badge.png": apitest.Badge, "pass.png": apitest.Pass, "passDataMatrix.png": apitest.Pass} {
		got, ok := d.Read(apitest.Picture(picture))
		if !ok || got != want {
			t.Errorf("%s: read %q %v, want %q", picture, got, ok, want)
		}
	}
	if len(apitest.Badge) != 168 {
		t.Fatalf("the badge is %d characters, not a full badge's 168", len(apitest.Badge))
	}
	if got, ok := d.Read(apitest.Picture("nothing.png")); ok {
		t.Fatalf("a frame with no code read %q", got)
	}
}

func TestTheSameBadgeIsSentOnceInTwentySecondsWhateverCameBetween(t *testing.T) {
	var g Guard
	at := time.Now()
	if g.Repeated(at, apitest.Badge) {
		t.Fatal("the first badge was a repeat")
	}
	if g.Repeated(at.Add(time.Second), apitest.Pass) {
		t.Fatal("a pass after a badge was a repeat")
	}
	if !g.Repeated(at.Add(19*time.Second), apitest.Badge) {
		t.Fatal("the same badge within 20 seconds, with a pass between, was sent again")
	}
	if g.Repeated(at.Add(BadgeLife), apitest.Badge) {
		t.Fatal("the same badge after 20 seconds was ignored")
	}
	if g.Repeated(at.Add(BadgeLife+time.Second), "mb.v1.another") {
		t.Fatal("another badge was ignored")
	}
}

func TestACodeHeldUpIsSentOnceAndAgainOnlyOnceItWasGone(t *testing.T) {
	var g Guard
	at := time.Now()
	if g.Repeated(at, apitest.Pass) {
		t.Fatal("the first read was a repeat")
	}
	for second := 1; second <= 30; second++ {
		if !g.Repeated(at.Add(time.Duration(second)*time.Second), apitest.Pass) {
			t.Fatalf("a pass held up was sent again after %d seconds", second)
		}
	}
	if g.Repeated(at.Add(30*time.Second+RepeatGuard), apitest.Pass) {
		t.Fatal("the pass shown again after it was gone was ignored")
	}
}
