package server_test

import (
	"context"
	"errors"
	"fmt"
	"net/http"
	"strings"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/server"
)

const key = "mhk_testkey000000000000000"

func client(t *testing.T, api *apitest.API) *server.Client {
	t.Helper()
	c, err := server.New(api.URL, key, "1.2.3", api.Client())
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func TestCurrentReadsTheHardwareWithTheKeyInItsOwnHeader(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.Layout, api.Every = "whosHere", 30
	found, err := client(t, api).Current(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if found.Name != "Lobby display" || found.Layout != "whosHere" || found.Every != 30*time.Second {
		t.Fatalf("read %+v", found)
	}
	sent := api.Sent("/api/v1/integrationKeys/current")[0]
	if sent.Key != key || sent.Authorization != "" || sent.Agent != "makerhome-wall-display/1.2.3" {
		t.Fatalf("sent the key %q, Authorization %q and the agent %q", sent.Key, sent.Authorization, sent.Agent)
	}
}

func TestARevokedHardwareIsARefusedKey(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.State = "revoked"
	if _, err := client(t, api).Current(context.Background()); !errors.Is(err, server.ErrKeyRefused) {
		t.Fatalf("answered %v", err)
	}
}

func TestEachRefusalMeansWhatTheDisplayDoes(t *testing.T) {
	for _, each := range []struct {
		refusal apitest.Refusal
		means   error
	}{
		{apitest.Refusal{Status: 401, Code: "noCredential"}, server.ErrKeyRefused},
		{apitest.Refusal{Status: 403, Code: "permissionMissing"}, server.ErrMayNotAsk},
		{apitest.Refusal{Status: 403, Code: "addressNotAllowed"}, server.ErrAddressNotAllowed},
		{apitest.Refusal{Status: 429, Code: "overLimit", RetryAfter: 42}, server.ErrOverLimit},
	} {
		api := apitest.New(key)
		api.Refuse["/api/v1/presences"] = each.refusal
		_, err := client(t, api).Presences(context.Background())
		api.Close()
		if !errors.Is(err, each.means) {
			t.Errorf("%+v answered %v", each.refusal, err)
		}
		if each.refusal.RetryAfter > 0 && server.RetryAfter(err) != 42*time.Second {
			t.Errorf("the wait is %v", server.RetryAfter(err))
		}
	}
}

func TestPresencesFollowsEveryPageUpTo500Names(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	for i := range 620 {
		api.Names = append(api.Names, fmt.Sprintf("Person %d", i))
	}
	names, err := client(t, api).Presences(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if len(names) != 500 || names[0] != "Person 0" || names[499] != "Person 499" {
		t.Fatalf("read %d names, from %q", len(names), names[0])
	}
	sent := api.Sent("/api/v1/presences")
	if len(sent) != 3 || sent[0].Query.Get("limit") != "200" || sent[2].Query.Get("limit") != "100" || sent[1].Query.Get("cursor") != "200" {
		t.Fatalf("asked %d pages: %v", len(sent), sent)
	}
}

func TestPresencesStopsAtTheLastPage(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.Names = []string{"Member One", "Member Two"}
	names, err := client(t, api).Presences(context.Background())
	if err != nil || len(names) != 2 || len(api.Sent("/api/v1/presences")) != 1 {
		t.Fatalf("read %v, %v", names, err)
	}
}

func TestEventsFollowsEveryPageUpTo100Events(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	now := time.Now()
	for i := range 130 {
		api.Events = append(api.Events, apitest.Event{Title: fmt.Sprintf("Event %d", i), Members: i%2 == 1, Canceled: i == 3, Meetings: []apitest.Meeting{{StartsAt: now, Day: now.Format(time.DateOnly)}}})
	}
	events, err := client(t, api).Events(context.Background(), "2", "3")
	if err != nil {
		t.Fatal(err)
	}
	if len(events) != 100 || events[99].Title != "Event 99" || !events[1].Members || events[0].Members || !events[3].Canceled || len(events[0].Meetings) != 1 {
		t.Fatalf("read %d events: %+v", len(events), events[:4])
	}
	sent := api.Sent("/api/v1/events")
	if len(sent) != 1 || sent[0].Query.Get("coming") != "true" || sent[0].Query.Get("limit") != "100" || sent[0].Query.Get("from") != "2" || sent[0].Query.Get("until") != "3" {
		t.Fatalf("asked %v", sent)
	}
}

func TestAServerNotTrustedIsToldApart(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	c, err := server.New(api.URL, key, "1", &http.Client{})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.Current(context.Background()); !errors.Is(err, server.ErrNotTrusted) {
		t.Fatalf("answered %v", err)
	}
	if len(api.Sent("/api/v1/integrationKeys/current")) != 0 {
		t.Fatal("a server not trusted was sent the key")
	}
}

func TestNewRefusesAnAddressThatIsNotHTTPS(t *testing.T) {
	if _, err := server.New("http://example.org", key, "1", &http.Client{}); err == nil {
		t.Fatal("took a plain address")
	}
}

func TestAgentVersionKeepsToItsForm(t *testing.T) {
	if got := server.AgentVersion("0.1 beta/" + strings.Repeat("9", 40)); got != "0.1.beta."+strings.Repeat("9", 23) {
		t.Fatalf("made %q", got)
	}
	if server.AgentVersion("") != "dev" {
		t.Fatal("an empty version is not dev")
	}
}

func TestTakeCodeHandsInTheCodeAloneWithNoKey(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes["mhs_7KQM3XWDP2HN"] = true
	got, name, err := server.TakeCode(context.Background(), api.URL, "mhs_7KQM3XWDP2HN", "1", api.Client())
	if err != nil || got != api.NewKey || name != "Lobby display" {
		t.Fatalf("answered %q, %q, %v", got, name, err)
	}
	sent := api.Sent("/api/v1/hardwareKeys")[0]
	if sent.Body != `{"code":"mhs_7KQM3XWDP2HN"}` || sent.Key != "" || sent.Authorization != "" {
		t.Fatalf("sent %q with the key %q", sent.Body, sent.Key)
	}
}

func TestTakeCodeAnswersACodeNotGoodAndAlreadySetUp(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	if _, _, err := server.TakeCode(context.Background(), api.URL, "mhs_7KQM3XWDP2HN", "1", api.Client()); !errors.Is(err, server.ErrCodeGone) {
		t.Fatalf("a code not good answered %v", err)
	}
	api.Refuse["/api/v1/hardwareKeys"] = apitest.Refusal{Status: 422, Code: "alreadySetUp"}
	if _, _, err := server.TakeCode(context.Background(), api.URL, "mhs_7KQM3XWDP2HN", "1", api.Client()); !errors.Is(err, server.ErrAlreadySetUp) {
		t.Fatalf("alreadySetUp answered %v", err)
	}
}

func TestTakeCodeGivesAServerNotTrustedNothing(t *testing.T) {
	api := apitest.New("")
	defer api.Close()
	api.Codes["mhs_7KQM3XWDP2HN"] = true
	if _, _, err := server.TakeCode(context.Background(), api.URL, "mhs_7KQM3XWDP2HN", "1", &http.Client{}); !errors.Is(err, server.ErrNotTrusted) {
		t.Fatalf("answered %v", err)
	}
	if len(api.Sent("/api/v1/hardwareKeys")) != 0 {
		t.Fatal("a server not trusted was sent the code")
	}
}

func TestReadCodeTakesTheReadersForms(t *testing.T) {
	for line, want := range map[string]string{
		"mhs_7KQM3XWDP2HN": "",
		"mhs_7KQM3XWDP2HN https://members.example.org": "https://members.example.org",
		"mhs_7KQM3XWDP2HN https://192.0.2.1:8443/":      "https://192.0.2.1:8443/",
		"mhs_7KQM3XWDP2HN https://[2001:db8::1]:8443":  "https://[2001:db8::1]:8443",
	} {
		code, named, err := server.ReadCode(line)
		if err != nil || code != "mhs_7KQM3XWDP2HN" || named != want {
			t.Errorf("%q read as %q, %q, %v", line, code, named, err)
		}
	}
	for _, line := range []string{"", "mhs_7KQM3XWDP2H", "mhs_7KQM3XWDP2HI", "mhs_7kqm3xwdp2hn", "mhs_7KQM3XWDP2HN http://members.example.org", "mhs_7KQM3XWDP2HN https://members.example.org/path", "mhs_7KQM3XWDP2HN  https://members.example.org", "mhc_7KQM3XWDP2HN"} {
		if _, _, err := server.ReadCode(line); err == nil {
			t.Errorf("%q was read as a code", line)
		}
	}
}

func TestSameServerComparesSchemeHostAndPort(t *testing.T) {
	if !server.SameServer("https://Members.Example.org", "https://members.example.org:443/") {
		t.Error("the same server was told apart")
	}
	if server.SameServer("https://members.example.org", "https://members.example.org:8443") {
		t.Error("two ports were the same server")
	}
}

func TestTheHeartbeatFollowsNoRedirect(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.Refuse["/api/v1/integrationKeys/current"] = apitest.Refusal{Status: 307, Location: "/elsewhere"}
	if _, err := client(t, api).Current(context.Background()); !errors.Is(err, server.ErrRedirected) {
		t.Fatalf("answered %v", err)
	}
	if len(api.Sent("/elsewhere")) != 0 {
		t.Fatal("the redirect was followed with the key")
	}
}
