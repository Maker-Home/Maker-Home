package endtoend

import (
	"context"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/demonstration"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// aBadge is a badge of the stand-in's form at the length of a real one, 168 characters of letters of
// both cases, digits, dots, dashes and underscores, for the member who.
func aBadge(who string) string {
	const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_"
	badge := "mb.v1." + who + "."
	for i := 0; len(badge) < 168; i++ {
		badge += string(alphabet[(i*11)%len(alphabet)])
	}
	return badge
}

func TestABadgeGoesToTheServerWholeAndIsNeverSentTwice(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, Screen: standin.Welcome()}, "benchKey", "", func(_ *rig, o *core.Options) { o.RepeatGuard = 100 * time.Millisecond })
	r.waitForState(plugins.Ready)
	badge := aBadge("sam")
	r.scan(badge)
	if allowed := r.waitForState(plugins.Allowed); allowed.Line1 != "Stand-in M." {
		t.Fatalf("shown %+v", allowed)
	}
	checks := r.stand.Checks()
	r.waitForState(plugins.Ready)
	r.scan(badge)
	r.scan("card-between")
	r.waitForState(plugins.Allowed)
	r.waitForState(plugins.Ready)
	r.scan(badge)
	time.Sleep(300 * time.Millisecond)
	if got := r.stand.Checks(); got != checks+1 {
		t.Fatalf("the stand-in was sent %d checks after the badge, not one, for the card between", got-checks)
	}
	// The stand-in holds the badge exactly as the reader sent it: the same text sent again is refused
	// as used, and one that differs in its last character is not.
	checker, err := accesscheck.New(r.web.URL, "benchKey", "", "endToEnd", r.web.Client())
	if err != nil {
		t.Fatal(err)
	}
	if again, err := checker.Start(context.Background(), badge); err != nil || again.Reason != "badgeReplayed" || again.Allowed {
		t.Fatalf("the same badge sent again: %+v, %v", again, err)
	}
	other := badge[:len(badge)-1] + "Z"
	if other == badge {
		other = badge[:len(badge)-1] + "Y"
	}
	if fresh, err := checker.Start(context.Background(), other); err != nil || !fresh.Allowed {
		t.Fatalf("a badge one character apart: %+v, %v", fresh, err)
	}
}

func TestTheStandInsBadgesAnswerAsTheServerDoes(t *testing.T) {
	r := start(t, standin.Options{Seconds: 1, Screen: standin.Welcome()}, "benchKey", "")
	r.waitForState(plugins.Ready)
	expired, _ := demonstration.Words("badgeExpired")
	revoked, _ := demonstration.Words("enrollmentRevoked")
	for badge, want := range map[string][2]string{
		aBadge("expired"):  expired,
		aBadge("revoked"):  revoked,
		aBadge("newPhone"): {"Stand-in M.", standin.NewPhone},
	} {
		r.scan(badge)
		shown := r.waitFor(badge[:20], func(s plugins.Status) bool { return s.Line1 == want[0] })
		if shown.Line2 != want[1] || r.latch.IsOn() != (shown.State == plugins.Allowed) {
			t.Fatalf("%s showed %+v", badge[:20], shown)
		}
		r.waitForState(plugins.Ready)
	}
	if strings.Contains(strings.Join(func() []string {
		var all []string
		for _, s := range r.output.everything() {
			all = append(all, s.Line1, s.Line2)
		}
		return all
	}(), " "), "mb.v1.") {
		t.Fatal("a badge was shown")
	}
}
