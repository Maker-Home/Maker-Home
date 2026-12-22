package server_test

import (
	"context"
	"errors"
	"net/http"
	"strings"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
	"makerhome/referenceRTSPBarcodeReader/internal/server"
)

const key = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJKL"

// api is the stand-in with one camera, of the key.
func api(t *testing.T) *apitest.API {
	t.Helper()
	a := apitest.New()
	t.Cleanup(a.Close)
	a.Add(key, "hw0000000000000000000c", "Front door camera", "192.0.2.40")
	return a
}

func client(t *testing.T, a *apitest.API) *server.Client {
	t.Helper()
	c, err := server.New(a.URL, key, "1.2.3", a.Client())
	if err != nil {
		t.Fatal(err)
	}
	return c
}

func TestCurrentReadsTheCameraAndEverySettingWithTheKeyInItsOwnHeader(t *testing.T) {
	a := api(t)
	a.Set(key, map[string]any{"cameraType": "reolinkDoorbell", "streamPath": "/h264Preview_01_main", "framesPerSecond": 2, "decodeFrames": "keyFramesOnly", "door": "hw0000000000000000000d", "openSeconds": 12,
		"allowedSays": "quickReply", "allowedQuickReply": 2, "refusedSays": "speech", "refusedSpeech": "Sorry,\nnot today"})
	found, err := client(t, a).Current(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	want := server.Settings{CameraType: "reolinkDoorbell", Address: "192.0.2.40", User: "admin", Password: "camera-password-1", StreamPath: "/h264Preview_01_main",
		FramesPerSecond: 2, DecodeFrames: "keyFramesOnly", Door: "hw0000000000000000000d", OpenSeconds: 12, AllowedSays: "quickReply", AllowedQuickReply: 2, RefusedSays: "speech", RefusedQuickReply: server.NoNumber, RefusedSpeech: "Sorry, not today"}
	if found.ID != "hw0000000000000000000c" || found.Name != "Front door camera" || !found.InService || found.Every != 120*time.Second || found.Settings != want {
		t.Fatalf("read %+v", found)
	}
	sent := a.Sent("/api/v1/integrationKeys/current")[0]
	if sent.Key != key || sent.Authorization != "" || sent.Agent != "makerhome-rtsp-barcode-reader/1.2.3" || sent.Method != http.MethodGet {
		t.Fatalf("sent the key %q, Authorization %q and the agent %q", sent.Key, sent.Authorization, sent.Agent)
	}
}

func TestASettingOfTheWrongFormIsEmptyAndASecretAnsweredAsTrueIsNoPassword(t *testing.T) {
	a := api(t)
	a.Set(key, map[string]any{"password": true, "openSeconds": "ten", "door": 7, "allowedSpeech": "Welcome\u0007 in"})
	found, err := client(t, a).Current(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	if found.Settings.Password != "" || found.Settings.OpenSeconds != server.NoNumber || found.Settings.Door != "" {
		t.Fatalf("read %+v", found.Settings)
	}
}

func TestARevokedOrRetiredCameraOrAnIdThatCannotNameAFileIsARefusedKey(t *testing.T) {
	for _, change := range []func(c *apitest.Camera){
		func(c *apitest.Camera) { c.State = "revoked" },
		func(c *apitest.Camera) { c.State = "retired" },
		func(c *apitest.Camera) { c.ID = "../../etc/passwd" },
		func(c *apitest.Camera) { c.ID = "" },
	} {
		a := api(t)
		change(a.Cameras[key])
		if _, err := client(t, a).Current(context.Background()); !errors.Is(err, server.ErrKeyRefused) {
			t.Errorf("answered %v", err)
		}
	}
}

func TestTheCheckSendsTheCodeAsReadWithStartAndReadsTheAnswer(t *testing.T) {
	a := api(t)
	a.Answers[apitest.Badge] = apitest.Answer{Allowed: true}
	c := client(t, a)
	allowed, err := c.Check(context.Background(), apitest.Badge)
	if err != nil || !allowed.Allowed {
		t.Fatalf("%+v %v", allowed, err)
	}
	refused, err := c.Check(context.Background(), apitest.Pass)
	if err != nil || refused.Allowed || refused.Reason != "credentialUnknown" {
		t.Fatalf("%+v %v", refused, err)
	}
	sent := a.Sent("/api/v1/access/check")
	if len(sent) != 2 || sent[0].Body != `{"credential":"`+apitest.Badge+`","action":"start"}` || sent[0].Method != http.MethodPost {
		t.Fatalf("sent %+v", sent)
	}
}

func TestEachRefusalOfTheCheckMeansWhatTheCameraDoes(t *testing.T) {
	for _, each := range []struct {
		refusal apitest.Refusal
		means   error
	}{
		{apitest.Refusal{Status: 401, Code: "noCredential"}, server.ErrKeyRefused},
		{apitest.Refusal{Status: 403, Code: "permissionMissing"}, server.ErrMayNotAsk},
		{apitest.Refusal{Status: 403, Code: "addressNotAllowed"}, server.ErrAddressNotAllowed},
		{apitest.Refusal{Status: 429, Code: "overLimit", RetryAfter: 42}, server.ErrOverLimit},
		{apitest.Refusal{Status: 307, Location: "/elsewhere"}, server.ErrRedirected},
	} {
		a := api(t)
		a.Refuse["/api/v1/access/check"] = each.refusal
		answer, err := client(t, a).Check(context.Background(), apitest.Badge)
		if !errors.Is(err, each.means) || answer.Allowed {
			t.Errorf("%+v answered %+v %v", each.refusal, answer, err)
		}
		if each.refusal.RetryAfter > 0 && server.RetryAfter(err) != 42*time.Second {
			t.Errorf("the wait is %v", server.RetryAfter(err))
		}
		if err != nil && strings.Contains(err.Error(), apitest.Badge) {
			t.Errorf("the error carries the code: %v", err)
		}
	}
}

func TestTheUnlockOpensTheDoorsHardwareForItsSeconds(t *testing.T) {
	a := api(t)
	c := client(t, a)
	if err := c.Unlock(context.Background(), "hw0000000000000000000d", 10); err != nil {
		t.Fatal(err)
	}
	sent := a.Sent("/api/v1/hardware/hw0000000000000000000d/unlock")
	if len(sent) != 1 || sent[0].Body != `{"seconds":10}` || sent[0].Method != http.MethodPost || sent[0].Key != key {
		t.Fatalf("sent %+v", sent)
	}
	a.Refuse["/api/v1/hardware/hw0000000000000000000d/unlock"] = apitest.Refusal{Status: 403, Code: "permissionMissing"}
	var status *server.StatusError
	if err := c.Unlock(context.Background(), "hw0000000000000000000d", 10); !errors.As(err, &status) || status.Code != "permissionMissing" {
		t.Fatalf("a refused unlock answered %v", err)
	}
	if err := c.Unlock(context.Background(), "../current/health", 10); err == nil || len(a.Sent("/api/v1/hardware/current/health")) != 0 {
		t.Fatalf("an id with a path in it reached another operation: %v", err)
	}
}

func TestTheReportCarriesTheCamerasFaultsBesideTheHooks(t *testing.T) {
	a := api(t)
	c := client(t, a).Hooking(&server.HookPort{Port: 8437})
	fault := server.Fault{Code: "streamLost", Part: "stream", Text: "The camera's video cannot be read"}
	if err := c.Report(context.Background(), []server.Fault{fault}); err != nil {
		t.Fatal(err)
	}
	if sent := a.Sent("/api/v1/hardware/current/health"); len(sent) != 1 || sent[0].Body != `{"version":"1.2.3","faults":[{"code":"streamLost","part":"stream","text":"The camera's video cannot be read"}],"hookPort":8437}` {
		t.Fatalf("sent %+v", sent)
	}
}

func TestAServerNotTrustedIsToldApart(t *testing.T) {
	a := api(t)
	c, err := server.New(a.URL, key, "1", &http.Client{})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := c.Current(context.Background()); !errors.Is(err, server.ErrNotTrusted) {
		t.Fatalf("answered %v", err)
	}
	if len(a.Sent("/api/v1/integrationKeys/current")) != 0 {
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
		typed + " https://192.0.2.5:8443/":     "https://192.0.2.5:8443/",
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
	a := api(t)
	a.Refuse["/api/v1/integrationKeys/current"] = apitest.Refusal{Status: 307, Location: "/elsewhere"}
	if _, err := client(t, a).Current(context.Background()); !errors.Is(err, server.ErrRedirected) {
		t.Fatalf("answered %v", err)
	}
	if len(a.Sent("/elsewhere")) != 0 {
		t.Fatal("the redirect was followed with the key")
	}
}

func TestTheReportNamesTheHookPortAndARefusedOneIsSentAgainWithoutItAndOfferedAfterAnHour(t *testing.T) {
	a := api(t)
	now := time.Now()
	c := client(t, a).Hooking(&server.HookPort{Port: 8437, Now: func() time.Time { return now }})
	if err := c.Report(context.Background(), nil); err != nil {
		t.Fatal(err)
	}
	a.Lock()
	a.RefuseHookAddress = true
	a.Unlock()
	if err := c.Report(context.Background(), nil); !errors.Is(err, server.ErrHookAddressRefused) {
		t.Fatalf("a refused port answered %v", err)
	}
	now = now.Add(server.RefusedFor - time.Second)
	if err := c.Report(context.Background(), nil); !errors.Is(err, server.ErrHookAddressRefused) {
		t.Fatalf("a port held back answered %v", err)
	}
	a.Lock()
	a.RefuseHookAddress = false
	a.Unlock()
	now = now.Add(time.Second)
	if err := c.Report(context.Background(), nil); err != nil {
		t.Fatal(err)
	}
	var bodies []string
	for _, sent := range a.Sent("/api/v1/hardware/current/health") {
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

func TestACameraThatTakesNoHooksReportsNoPort(t *testing.T) {
	a := api(t)
	if err := client(t, a).Hooking(&server.HookPort{}).Report(context.Background(), nil); err != nil {
		t.Fatal(err)
	}
	if sent := a.Sent("/api/v1/hardware/current/health"); len(sent) != 1 || sent[0].Body != `{"version":"1.2.3","faults":[],"hookPort":null}` || sent[0].Method != http.MethodPut {
		t.Fatalf("sent %+v", sent)
	}
}

func TestReadKeyTakesTheFingerprintAfterTheAddressAndRefusesOneThatIsNot(t *testing.T) {
	const typed = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	const pin = "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
	for line, want := range map[string]string{
		typed + " https://192.0.2.5 " + pin:                  pin,
		typed + " https://192.0.2.5 " + strings.ToUpper(pin): pin,
		typed + " https://members.example.org:8443/ " + pin:  pin,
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
