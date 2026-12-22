package kiosk_test

import (
	"context"
	"encoding/json"
	"errors"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/kiosk"
)

const own = "http://127.0.0.1:8480/"

// newKiosk is a kiosk that writes into a folder of the test's own, its policy file there as the install
// makes it, with a clock the test moves and a check the test answers.
func newKiosk(t *testing.T) (*kiosk.Kiosk, *time.Time, *error) {
	t.Helper()
	folder := t.TempDir()
	policy := filepath.Join(folder, "policy.json")
	if err := os.WriteFile(policy, []byte("{}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	now := time.Date(2030, 1, 7, 14, 0, 0, 0, time.UTC)
	var refused error
	k := &kiosk.Kiosk{
		Own:        own,
		PageFile:   filepath.Join(folder, "page"),
		PolicyFile: policy,
		Check:      func(context.Context, string) error { return refused },
		Now:        func() time.Time { return now },
		Zone:       time.UTC,
	}
	return k, &now, &refused
}

func read(t *testing.T, path string) string {
	t.Helper()
	text, err := os.ReadFile(path)
	if err != nil {
		t.Fatal(err)
	}
	return string(text)
}

func TestTheAddressFileAndThePolicyHoldTheAddressAndItsOrigin(t *testing.T) {
	k, _, _ := newKiosk(t)
	if err := k.Show("https://members.example.org/hardware"); err != nil {
		t.Fatal(err)
	}
	if got := read(t, k.PageFile); got != "https://members.example.org/hardware\n" {
		t.Fatalf("the address file holds %q", got)
	}
	info, err := os.Stat(k.PageFile)
	if err != nil || info.Mode().Perm() != 0o644 {
		t.Fatalf("the address file is %v, %v; the browser's user reads it", info.Mode(), err)
	}
	var p struct {
		URLAllowlist            []string
		VideoCaptureAllowedUrls []string
	}
	if err := json.Unmarshal([]byte(read(t, k.PolicyFile)), &p); err != nil {
		t.Fatal(err)
	}
	if strings.Join(p.URLAllowlist, " ") != "http://127.0.0.1:8480 https://.members.example.org" || strings.Join(p.VideoCaptureAllowedUrls, " ") != "https://members.example.org" {
		t.Fatalf("the policy is %+v", p)
	}
	if err := k.Show(""); err != nil {
		t.Fatal(err)
	}
	if got := read(t, k.PageFile); got != own+"\n" {
		t.Fatalf("the address file holds %q for the program's own page", got)
	}
	if err := json.Unmarshal([]byte(read(t, k.PolicyFile)), &p); err != nil || strings.Join(p.URLAllowlist, " ") != "http://127.0.0.1:8480" || len(p.VideoCaptureAllowedUrls) != 0 {
		t.Fatalf("the policy for the program's own page is %+v, %v", p, err)
	}
}

func TestAMissingPolicyFileIsLoggedOnceAndTheAddressIsWrittenAllTheSame(t *testing.T) {
	k, _, _ := newKiosk(t)
	var logged strings.Builder
	k.Log = slog.New(slog.NewTextHandler(&logged, nil))
	if err := os.Remove(k.PolicyFile); err != nil {
		t.Fatal(err)
	}
	for _, address := range []string{"https://members.example.org/hardware", "https://example.org/news"} {
		if err := k.Show(address); err != nil {
			t.Fatalf("%s: %v", address, err)
		}
		if got := read(t, k.PageFile); got != address+"\n" {
			t.Fatalf("the address file holds %q", got)
		}
	}
	if n := strings.Count(logged.String(), "the browser's policy file is missing"); n != 1 {
		t.Fatalf("the missing file was logged %d times:\n%s", n, logged.String())
	}
	if _, err := os.Stat(k.PolicyFile); !errors.Is(err, os.ErrNotExist) {
		t.Fatalf("the program made the policy file in root's folder: %v", err)
	}
	if err := os.WriteFile(k.PolicyFile, []byte("{}\n"), 0o644); err != nil {
		t.Fatal(err)
	}
	if err := k.Show(""); err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(logged.String(), "the browser's policy file is there again") || !strings.Contains(read(t, k.PolicyFile), own[:len(own)-1]) {
		t.Fatalf("the policy file put back was not written:\n%s", logged.String())
	}
}

func TestAnIPAddressIsAllowedAsItIsAndAPortIsKept(t *testing.T) {
	text, err := kiosk.Policy(own, "https://192.0.2.20:8443/board")
	if err != nil {
		t.Fatal(err)
	}
	if !strings.Contains(string(text), `"https://192.0.2.20:8443"`) || strings.Contains(string(text), "/board") {
		t.Fatalf("the policy is %s", text)
	}
}

func TestTheFilesAreWrittenOnlyWhenTheAddressChangesAndShowingSaysSinceWhen(t *testing.T) {
	k, now, _ := newKiosk(t)
	if k.Showing() != nil {
		t.Fatal("something is shown before anything was written")
	}
	_ = k.Show("https://example.org/news")
	first := *now
	*now = now.Add(time.Minute)
	_ = os.Remove(k.PageFile)
	_ = k.Show("https://example.org/news")
	if _, err := os.Stat(k.PageFile); err == nil {
		t.Fatal("the same address was written again, which would restart the browser")
	}
	if shown := k.Showing(); shown == nil || shown.URL != "https://example.org/news" || !shown.Since.Equal(first) {
		t.Fatalf("showing %+v", shown)
	}
}

func TestARestartedProgramKnowsWhatTheBrowserShows(t *testing.T) {
	k, _, _ := newKiosk(t)
	_ = k.Show("https://example.org/news")
	again := &kiosk.Kiosk{Own: own, PageFile: k.PageFile, PolicyFile: k.PolicyFile}
	if shown := again.Showing(); shown == nil || shown.URL != "https://example.org/news" {
		t.Fatalf("showing %+v after a restart", shown)
	}
}

func TestThePageIsNotAnsweringAfterThePaceAndClearsOnOneAnswer(t *testing.T) {
	k, now, refused := newKiosk(t)
	ctx := context.Background()
	page := "https://example.org/news"
	pace := time.Minute
	if !k.Answers(ctx, page) || len(k.Faults(ctx, pace)) != 0 {
		t.Fatal("an answering page is not answering")
	}
	*refused = errors.New("no answer")
	*now = now.Add(30 * time.Second)
	if !k.Answers(ctx, page) {
		t.Fatal("one missed check sent the browser back")
	}
	if len(k.Faults(ctx, pace)) != 0 {
		t.Fatal("a fault within the pace")
	}
	*now = now.Add(31 * time.Second)
	if k.Answers(ctx, page) {
		t.Fatal("two missed checks kept the browser on the page")
	}
	faults := k.Faults(ctx, pace)
	if len(faults) != 1 || faults[0].Code != "pageNotAnswering" || faults[0].Part != "page" || faults[0].Text != "Not answering since 2:00 PM: "+page {
		t.Fatalf("faults %+v", faults)
	}
	*refused = nil
	if !k.Answers(ctx, page) || len(k.Faults(ctx, pace)) != 0 {
		t.Fatal("one answer did not clear it")
	}
}

func TestTheProgramsOwnPageAlwaysAnswers(t *testing.T) {
	k, _, refused := newKiosk(t)
	*refused = errors.New("no answer")
	for range 3 {
		if !k.Answers(context.Background(), "") || !k.Answers(context.Background(), own) {
			t.Fatal("the program's own page did not answer")
		}
	}
}

func TestTheBrowserNotRunningAndRestartedOnItsOwnAreFaults(t *testing.T) {
	k, _, _ := newKiosk(t)
	for _, c := range []struct {
		service kiosk.Service
		codes   string
	}{
		{kiosk.Service{State: "active"}, ""},
		{kiosk.Service{State: "failed"}, "browserNotRunning"},
		{kiosk.Service{State: "active", Restarts: 3}, "browserRestarted"},
		{kiosk.Service{State: "inactive", Restarts: 1}, "browserNotRunning browserRestarted"},
	} {
		k.Service = func(context.Context) (kiosk.Service, error) { return c.service, nil }
		var codes []string
		for _, fault := range k.Faults(context.Background(), time.Minute) {
			codes = append(codes, fault.Code)
			if fault.Part != "browser" {
				t.Errorf("the part is %q", fault.Part)
			}
		}
		if strings.Join(codes, " ") != c.codes {
			t.Errorf("%+v: faults %v", c.service, codes)
		}
	}
}

func TestWhatTheServiceManagerSaysIsRead(t *testing.T) {
	s, err := kiosk.ParseService("ActiveState=active\nNRestarts=2\n")
	if err != nil || s.State != "active" || s.Restarts != 2 {
		t.Fatalf("read %+v, %v", s, err)
	}
	if _, err := kiosk.ParseService("NRestarts=2\n"); err == nil {
		t.Fatal("took an answer with no state")
	}
}

func TestHeadCountsAnyAnswerARedirectIncludedAndNoAnswerFails(t *testing.T) {
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodHead {
			t.Errorf("asked with %s", r.Method)
		}
		http.Redirect(w, r, "/hardware/set-up", http.StatusSeeOther)
	}))
	if err := kiosk.Head(context.Background(), server.URL+"/hardware"); err != nil {
		t.Fatalf("a redirect is no answer: %v", err)
	}
	server.Close()
	if err := kiosk.Head(context.Background(), server.URL+"/hardware"); err == nil {
		t.Fatal("a closed server answered")
	}
}

func TestAFailedReadOfTheServiceIsLoggedOnceUntilItWorksAgain(t *testing.T) {
	k, _, _ := newKiosk(t)
	var logged strings.Builder
	k.Log = slog.New(slog.NewTextHandler(&logged, nil))
	failing := true
	k.Service = func(context.Context) (kiosk.Service, error) {
		if failing {
			return kiosk.Service{}, errors.New("no service manager")
		}
		return kiosk.Service{State: "active"}, nil
	}
	k.Faults(context.Background(), time.Minute)
	k.Faults(context.Background(), time.Minute)
	if strings.Count(logged.String(), "cannot be read") != 1 {
		t.Fatalf("logged:\n%s", logged.String())
	}
	failing = false
	k.Faults(context.Background(), time.Minute)
	if !strings.Contains(logged.String(), "can be read again") {
		t.Fatalf("logged:\n%s", logged.String())
	}
}

func TestTheAddressIsShownWithNoQuery(t *testing.T) {
	k, now, refused := newKiosk(t)
	page := "https://example.org/board?token=secret#top"
	k.Answers(context.Background(), page)
	*refused = errors.New("no answer")
	*now = now.Add(2 * time.Minute)
	k.Answers(context.Background(), page)
	faults := k.Faults(context.Background(), time.Minute)
	if len(faults) != 1 || strings.Contains(faults[0].Text, "secret") || !strings.HasSuffix(faults[0].Text, "https://example.org/board") {
		t.Fatalf("faults %+v", faults)
	}
}
