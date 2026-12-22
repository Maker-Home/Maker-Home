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
	if len(names) != 500 || names[0].Name != "Person 0" || names[499].Name != "Person 499" {
		t.Fatalf("read %d names, from %q", len(names), names[0].Name)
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

func TestAPhotoIsReadAtTheAddressTheRosterGivesAndOnlyOnTheDisplaysServer(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.Names = []string{"Ada Sample", "Bo Plain"}
	api.Photos = map[string][]byte{"Ada Sample": []byte("\x89PNG\r\n\x1a\nsample")}
	c := client(t, api)
	people, err := c.Presences(context.Background())
	if err != nil || len(people) != 2 {
		t.Fatalf("read %v, %v", people, err)
	}
	if people[0].PhotoURL != api.URL+"/api/v1/presencePhotos/"+apitest.PhotoID("Ada Sample") || people[0].PhotoID != apitest.PhotoID("Ada Sample") || people[1].PhotoURL != "" {
		t.Fatalf("read the photos %+v", people)
	}
	picture, err := c.PresencePhoto(context.Background(), people[0].PhotoURL)
	if err != nil || picture.Type != "image/png" {
		t.Fatalf("read %q, %v", picture.Type, err)
	}
	for _, address := range []string{"https://elsewhere.example.org/api/v1/presencePhotos/" + apitest.PhotoID("Ada Sample"), api.URL + "/api/v1/organization", api.URL + "/api/v1/presencePhotos/../organization"} {
		if _, err := c.PresencePhoto(context.Background(), address); err == nil {
			t.Fatalf("read %s, which is no photo of the server", address)
		}
	}
	if sent := api.Sent("/api/v1/presencePhotos/" + apitest.PhotoID("Ada Sample")); len(sent) != 1 {
		t.Fatalf("asked for the photo %d times", len(sent))
	}
}

func TestAPhotoAddressNamesTheServerWithOrWithoutItsDefaultPort(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.Names = []string{"Ada Sample"}
	api.Photos = map[string][]byte{"Ada Sample": []byte("\x89PNG\r\n\x1a\nsample")}
	id := apitest.PhotoID("Ada Sample")
	for _, pair := range [][2]string{
		{"https://server.example", "https://server.example:443/api/v1/presencePhotos/" + id},
		{"https://server.example:443", "https://server.example/api/v1/presencePhotos/" + id},
		{"https://SERVER.example:443/", "https://server.example/api/v1/presencePhotos/" + id},
	} {
		c, err := server.New(pair[0], key, "1.2.3", api.Client())
		if err != nil {
			t.Fatal(err)
		}
		if _, err := c.PresencePhoto(context.Background(), pair[1]); err == nil || strings.Contains(err.Error(), "not one of the server's photos") {
			t.Fatalf("%s refused %s as another server's: %v", pair[0], pair[1], err)
		}
	}
	c, err := server.New("https://server.example:8443", key, "1.2.3", api.Client())
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.PresencePhoto(context.Background(), "https://server.example/api/v1/presencePhotos/"+id); err == nil || !strings.Contains(err.Error(), "not one of the server's photos") {
		t.Fatalf("another port was taken as the same server: %v", err)
	}
}

func TestSessionsFollowsEveryPageUpTo100Sessions(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	now := time.Now()
	for i := range 130 {
		api.Sessions = append(api.Sessions, apitest.Session{Title: fmt.Sprintf("Session %d", i), Members: i%2 == 1, Canceled: i == 3, StartsAt: now, Day: now.Format(time.DateOnly)})
	}
	sessions, err := client(t, api).Sessions(context.Background(), "2", "3")
	if err != nil {
		t.Fatal(err)
	}
	if len(sessions) != 100 || sessions[99].Title != "Session 99" || !sessions[1].Members || sessions[0].Members || !sessions[3].Canceled || !sessions[0].StartsAt.Equal(now.Truncate(time.Second)) || sessions[0].Day != now.Format(time.DateOnly) {
		t.Fatalf("read %d sessions: %+v", len(sessions), sessions[:4])
	}
	sent := api.Sent("/api/v1/sessions")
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

func TestReadKeyTakesTheKeyAloneOrWithTheServersAddress(t *testing.T) {
	const typed = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	for line, want := range map[string]string{
		typed:                                  "",
		typed + " https://members.example.org": "https://members.example.org",
		typed + " https://192.0.2.5:8443/":      "https://192.0.2.5:8443/",
		typed + " https://[2001:db8::1]:8443":  "https://[2001:db8::1]:8443",
	} {
		got, named, _, err := server.ReadKey(line)
		if err != nil || got != typed || named != want {
			t.Errorf("a line was read as %q with %v", named, err)
		}
	}
}

func TestReadKeyRefusesANearKeyAndACredential(t *testing.T) {
	const typed = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	for i, line := range []string{
		"",
		typed[:len(typed)-1],
		typed + "4",
		"mhk_AbCdEfGh123_0123456789abcdefghijABCDEFGHIJ014",
		"mhk_AbCdEfGh1234-0123456789abcdefghijABCDEFGHIJ01",
		"mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ0!",
		"abc_7KQM3XWDP2HN",
		"0004567890",
		typed + " http://members.example.org",
		typed + " https://members.example.org/path",
		typed + "  https://members.example.org",
	} {
		_, _, _, err := server.ReadKey(line)
		if !errors.Is(err, server.ErrNotAKey) {
			t.Errorf("line %d was read as a key", i)
		}
		if err != nil && strings.Contains(err.Error(), "mhk_") {
			t.Errorf("line %d: the error carries what was typed", i)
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

func TestTheReportNamesTheHookPortAndARefusedOneIsSentAgainWithoutItAndOfferedAfterAnHour(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	now := time.Now()
	c := client(t, api).Hooking(&server.HookPort{Port: 8437, Now: func() time.Time { return now }})
	if err := c.Report(context.Background(), server.Health{}); err != nil {
		t.Fatal(err)
	}
	api.Lock()
	api.RefuseHookAddress = true
	api.Unlock()
	if err := c.Report(context.Background(), server.Health{}); !errors.Is(err, server.ErrHookAddressRefused) {
		t.Fatalf("a refused port answered %v", err)
	}
	now = now.Add(server.RefusedFor - time.Second)
	if err := c.Report(context.Background(), server.Health{}); !errors.Is(err, server.ErrHookAddressRefused) {
		t.Fatalf("a port held back answered %v", err)
	}
	api.Lock()
	api.RefuseHookAddress = false
	api.Unlock()
	now = now.Add(time.Second)
	if err := c.Report(context.Background(), server.Health{}); err != nil {
		t.Fatal(err)
	}
	var bodies []string
	for _, sent := range api.Sent("/api/v1/hardware/current/health") {
		bodies = append(bodies, sent.Body)
	}
	well := `{"version":"1.2.3","faults":[],"hookPort":8437}`
	held := `{"version":"1.2.3","faults":[{"code":"hookAddressRefused","part":"hooks","text":"The server cannot send changes here: check the building network setting"}],"hookPort":null}`
	// Taken; offered and refused, then sent again without it; held back; offered again after the hour.
	want := []string{well, well, held, held, well}
	if strings.Join(bodies, "\n") != strings.Join(want, "\n") {
		t.Fatalf("sent\n%s\nwant\n%s", strings.Join(bodies, "\n"), strings.Join(want, "\n"))
	}
}

func TestADisplayThatTakesNoHooksReportsNoPort(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	if err := client(t, api).Hooking(&server.HookPort{}).Report(context.Background(), server.Health{}); err != nil {
		t.Fatal(err)
	}
	if sent := api.Sent("/api/v1/hardware/current/health"); len(sent) != 1 || sent[0].Body != `{"version":"1.2.3","faults":[],"hookPort":null}` || sent[0].Method != http.MethodPut {
		t.Fatalf("sent %+v", sent)
	}
}

func TestTheReportCarriesWhatTheBrowserShowsAndEachFaultBesideTheHooks(t *testing.T) {
	api := apitest.New(key)
	defer api.Close()
	api.RefuseHookAddress = true
	since := time.Date(2030, 1, 7, 14, 14, 0, 0, time.FixedZone("organization", -5*3600))
	browser := server.Fault{Code: "browserRestarted", Part: "browser", Text: "The kiosk browser restarted on its own once since it was last started"}
	err := client(t, api).Hooking(&server.HookPort{Port: 8437}).Report(context.Background(), server.Health{Faults: []server.Fault{browser}, Showing: &server.Showing{URL: "https://example.org/news", Since: since}})
	if !errors.Is(err, server.ErrHookAddressRefused) {
		t.Fatal(err)
	}
	sent := api.Sent("/api/v1/hardware/current/health")
	want := `{"version":"1.2.3","faults":[{"code":"browserRestarted","part":"browser","text":"The kiosk browser restarted on its own once since it was last started"},{"code":"hookAddressRefused","part":"hooks","text":"The server cannot send changes here: check the building network setting"}],"hookPort":null,"showing":{"url":"https://example.org/news","since":"2030-01-07T19:14:00Z"}}`
	if len(sent) != 2 || sent[1].Body != want {
		t.Fatalf("sent %+v", sent)
	}
}

func TestAWebPageIsAWholeHttpsAddressWithAHostAndNoUser(t *testing.T) {
	for text, good := range map[string]bool{
		"https://example.org/news?day=1":      true,
		"https://192.0.2.20:8443/board":        true,
		"http://example.org/":                 false,
		"https:///news":                       false,
		"https://someone:secret@example.org/": false,
		"https://example.org/a b":             false,
		"javascript:alert(1)":                 false,
		"https://example.org/" + strings.Repeat("a", server.WebPageLength): false,
	} {
		if _, err := server.WebPage(text); (err == nil) != good {
			t.Errorf("%q: %v", text, err)
		}
	}
}

func TestReadKeyTakesTheFingerprintAfterTheAddressAndRefusesOneThatIsNot(t *testing.T) {
	const typed = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	const pin = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	for line, want := range map[string]string{
		typed + " https://192.0.2.5 " + pin:                  pin,
		typed + " https://192.0.2.5 " + strings.ToUpper(pin): pin,
		typed + " https://members.example.org:8443/ " + pin: pin,
	} {
		got, named, read, err := server.ReadKey(line)
		if err != nil || got != typed || named == "" || read != want {
			t.Errorf("a line was read with the fingerprint %q and %v", read, err)
		}
	}
	for i, line := range []string{
		typed + " https://192.0.2.5 " + pin[1:],
		typed + " https://192.0.2.5 " + pin + "0",
		typed + " https://192.0.2.5 " + pin[1:] + "g",
		typed + " https://192.0.2.5 " + pin + " more",
		typed + " https://192.0.2.5  " + pin,
		typed + " " + pin,
	} {
		if _, _, _, err := server.ReadKey(line); !errors.Is(err, server.ErrNotAKey) {
			t.Errorf("line %d was read as a key", i)
		}
	}
}
