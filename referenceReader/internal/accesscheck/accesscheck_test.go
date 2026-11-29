package accesscheck

import (
	"bytes"
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"errors"
	"io"
	"math/big"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"
	"unicode/utf8"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/plugins"
)

func server(t *testing.T, handler http.HandlerFunc) (*Client, *httptest.Server) {
	t.Helper()
	stand := httptest.NewTLSServer(handler)
	t.Cleanup(stand.Close)
	client, err := New(stand.URL, "mhk_test", "laser1", "1.4.2", stand.Client())
	if err != nil {
		t.Fatal(err)
	}
	return client, stand
}

func TestTheAccessCheckSendsTheCredentialUnchangedWithTheKey(t *testing.T) {
	var body map[string]any
	var key, bearer, path, contentType string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		key, bearer, path, contentType = r.Header.Get("MH-Integration-Key"), r.Header.Get("Authorization"), r.URL.Path, r.Header.Get("Content-Type")
		raw, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(raw, &body)
		_, _ = w.Write([]byte(`{"allowed":true,"reason":"","line1":"Sam R.","line2":"Laser 1 ready","sessionId":"c9","seconds":14400}`))
	})
	answer, err := client.Start(context.Background(), "mb.v1.aE-s3_bV.x9==")
	if err != nil {
		t.Fatal(err)
	}
	if key != "mhk_test" || bearer != "" || path != "/api/v1/access/check" || body["credential"] != "mb.v1.aE-s3_bV.x9==" || body["action"] != "start" || len(body) != 2 || contentType != "application/json" {
		t.Fatalf("key %q, path %q, body %v, type %q", key, path, body, contentType)
	}
	want := core.Answer{Allowed: true, Line1: "Sam R.", Line2: "Laser 1 ready", SessionID: "c9", Seconds: 14400}
	if answer != want {
		t.Fatalf("answer %+v", answer)
	}
}

func TestABadgeAtItsFullLengthIsSentByteForByte(t *testing.T) {
	const alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_"
	badge := "mb.v1."
	for i := 0; len(badge) < 168; i++ {
		if i == 100 {
			badge += "."
			continue
		}
		badge += string(alphabet[(i*13)%len(alphabet)])
	}
	var sent []byte
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		sent, _ = io.ReadAll(r.Body)
		_, _ = w.Write([]byte(`{"allowed":true,"reason":"","line1":"Sam R.","line2":"New phone enrolled","sessionId":"","seconds":0}`))
	})
	answer, err := client.Start(context.Background(), badge)
	if err != nil || !answer.Allowed || answer.Line2 != "New phone enrolled" {
		t.Fatalf("answer %+v, err %v", answer, err)
	}
	var body map[string]string
	if err := json.Unmarshal(sent, &body); err != nil || body["credential"] != badge || len(badge) != 168 {
		t.Fatalf("sent %s", sent)
	}
	if !bytes.Contains(sent, []byte(`"credential":"`+badge+`"`)) {
		t.Fatalf("the badge was not sent as it was scanned: %s", sent)
	}
}

func TestEachRefusalOfTheCallerIsToldApartByItsCodeAndCarriesTheRequestID(t *testing.T) {
	for _, c := range []struct {
		status int
		code   string
		want   error
	}{
		{http.StatusUnauthorized, "noCredential", core.ErrKeyRefused},
		{http.StatusForbidden, "permissionMissing", core.ErrMayNotAsk},
		{http.StatusForbidden, "addressBlocked", core.ErrAddressBlocked},
		{http.StatusTooManyRequests, "overLimit", core.ErrOverLimit},
		{http.StatusBadRequest, "malformed", core.ErrOwnFault},
		{http.StatusRequestEntityTooLarge, "requestTooLarge", core.ErrOwnFault},
		{http.StatusInternalServerError, "unexpected", nil},
		{http.StatusServiceUnavailable, "unavailable", nil},
	} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("MH-Request-Id", "req-42")
			w.Header().Set("Retry-After", "30")
			w.WriteHeader(c.status)
			_, _ = w.Write([]byte(`{"error":{"code":"` + c.code + `","message":"x","devMessage":"y","fields":{}}}`))
		})
		for _, call := range []func() error{
			func() error { _, err := client.Start(context.Background(), "x"); return err },
			func() error { _, err := client.State(context.Background()); return err },
		} {
			err := call()
			var refused *StatusError
			if !errors.As(err, &refused) || refused.Status != c.status || refused.Code != c.code || !strings.Contains(err.Error(), "req-42") {
				t.Fatalf("%d %s: %v", c.status, c.code, err)
			}
			if c.want != nil && !errors.Is(err, c.want) {
				t.Fatalf("%d %s is not %v", c.status, c.code, c.want)
			}
			for _, other := range []error{core.ErrKeyRefused, core.ErrMayNotAsk, core.ErrAddressBlocked, core.ErrOverLimit, core.ErrOwnFault} {
				if other != c.want && errors.Is(err, other) {
					t.Fatalf("%d %s is also %v", c.status, c.code, other)
				}
			}
			if c.code == "overLimit" && refused.RetryAfter() != 30*time.Second {
				t.Fatalf("Retry-After read as %v", refused.RetryAfter())
			}
		}
	}
}

func TestEndingASessionAndReadingTheStateCallTheirAddresses(t *testing.T) {
	var paths []string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.Method+" "+r.URL.Path)
		_, _ = w.Write([]byte(`{"inService":false}`))
	})
	if err := client.End(context.Background(), "c9", core.EndDone, time.Now()); err != nil {
		t.Fatal(err)
	}
	guarded, err := client.State(context.Background())
	if err != nil || guarded.InService {
		t.Fatalf("guarded %+v, err %v", guarded, err)
	}
	if paths[0] != "POST /api/v1/toolSessions/c9/end" || paths[1] != "GET /api/v1/integrationKeys/current" {
		t.Fatalf("paths %q", paths)
	}
}

func TestEndingASessionSendsItsReasonAndItsMomentInUTCToTheMillisecond(t *testing.T) {
	var method, path, key, contentType string
	var body map[string]any
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		method, path, key, contentType = r.Method, r.URL.Path, r.Header.Get("MH-Integration-Key"), r.Header.Get("Content-Type")
		raw, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(raw, &body)
		w.WriteHeader(http.StatusNoContent)
	})
	ended := time.Date(2030, 1, 2, 10, 4, 5, 123456789, time.FixedZone("east", 5*3600))
	if err := client.End(context.Background(), "ts_7/a", core.EndTimeUp, ended); err != nil {
		t.Fatal(err)
	}
	if method != http.MethodPost || path != "/api/v1/toolSessions/ts_7/a/end" || key != "mhk_test" || contentType != "application/json" {
		t.Fatalf("sent %s %s, key %q, type %q", method, path, key, contentType)
	}
	if len(body) != 2 || body["reason"] != "timeUp" || body["endedAt"] != "2030-01-02T05:04:05.123Z" {
		t.Fatalf("body %v", body)
	}
}

func TestEndingASessionTellsAnEndTheServerWillNeverTakeFromOneToSendAgain(t *testing.T) {
	cases := []struct {
		status int
		body   string
		final  bool
		means  error
	}{
		{http.StatusNoContent, ``, false, nil},
		{http.StatusNotFound, `{"error":{"code":"notFound"}}`, true, core.ErrEndNotTaken},
		{http.StatusNotFound, ``, true, core.ErrEndNotTaken},
		{http.StatusForbidden, `{"error":{"code":"notFound"}}`, true, core.ErrEndNotTaken},
		{http.StatusBadRequest, `{"error":{"code":"malformed"}}`, true, core.ErrEndNotTaken},
		{http.StatusTooManyRequests, `{"error":{"code":"overLimit"}}`, false, core.ErrOverLimit},
		{http.StatusInternalServerError, `{"error":{"code":"unexpected"}}`, false, nil},
		{http.StatusServiceUnavailable, ``, false, nil},
		{http.StatusUnauthorized, `{"error":{"code":"noCredential"}}`, false, core.ErrKeyRefused},
	}
	for _, c := range cases {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("MH-Request-Id", "req-1")
			if c.status == http.StatusTooManyRequests {
				w.Header().Set("Retry-After", "12")
			}
			w.WriteHeader(c.status)
			_, _ = w.Write([]byte(c.body))
		})
		err := client.End(context.Background(), "ts_1", core.EndDone, time.Now())
		if c.status == http.StatusNoContent {
			if err != nil {
				t.Fatalf("204 answered %v", err)
			}
			continue
		}
		if err == nil || errors.Is(err, core.ErrEndNotTaken) != c.final || (c.means != nil && !errors.Is(err, c.means)) {
			t.Fatalf("%d %s answered %v", c.status, c.body, err)
		}
		if !strings.Contains(err.Error(), "req-1") {
			t.Fatalf("%d answered %v, with no request id", c.status, err)
		}
		var waiter core.Waiter
		if c.status == http.StatusTooManyRequests && (!errors.As(err, &waiter) || waiter.RetryAfter() != 12*time.Second) {
			t.Fatalf("429 answered %v", err)
		}
	}
}

func TestTheStateReadNamesTheSessionTheKeyOpenedOrNone(t *testing.T) {
	for body, want := range map[string]string{
		`{"permissionsHeld":[],"hardware":{"state":"online","session":{"id":"ts_9","startedAt":"2030-01-02T15:04:05Z","endsAt":"2030-01-02T19:04:05Z"}}}`: "ts_9",
		`{"permissionsHeld":[],"hardware":{"state":"online","session":null}}`:                                                                             "",
		`{"permissionsHeld":[],"hardware":{"state":"online"}}`:                                                                                            "",
		`{"permissionsHeld":[],"hardware":{"state":"online","session":"ts_9"}}`:                                                                           "",
		`{"permissionsHeld":[],"session":{"id":"ts_9"}}`:                                                                                                  "",
	} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(body)) })
		guarded, err := client.State(context.Background())
		if err != nil || guarded.Session != want {
			t.Fatalf("%s read as %q, %v", body, guarded.Session, err)
		}
	}
}

func TestACertificateTheReaderDoesNotTrustIsNotAnswered(t *testing.T) {
	_, stand := server(t, func(w http.ResponseWriter, r *http.Request) {})
	client, err := New(stand.URL, "mhk_test", "", "dev", &http.Client{})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := client.Start(context.Background(), "x"); err == nil {
		t.Fatal("a server with an unknown certificate was believed")
	}
}

func TestAnAddressThatIsNotHTTPSIsRefused(t *testing.T) {
	if _, err := New("http://server.example", "mhk_test", "", "dev", &http.Client{}); err == nil {
		t.Fatal("a plain address was accepted")
	}
}

func TestEveryCallNamesTheReaderAndItsVersionAndNothingElse(t *testing.T) {
	var agents []string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		agents = append(agents, r.Header.Get("User-Agent"))
		_, _ = w.Write([]byte(`{"allowed":false,"inService":true}`))
	})
	if _, err := client.Start(context.Background(), "x"); err != nil {
		t.Fatal(err)
	}
	if err := client.End(context.Background(), "c9", core.EndDone, time.Now()); err != nil {
		t.Fatal(err)
	}
	if _, err := client.State(context.Background()); err != nil {
		t.Fatal(err)
	}
	if len(agents) != 3 {
		t.Fatalf("the server was called %d times", len(agents))
	}
	for _, agent := range agents {
		if agent != "makerhome-reader/1.4.2" {
			t.Fatalf("a call named the reader %q", agent)
		}
	}
}

func TestAnAnswerCarriesItsLayoutAndItsWordsAreMadePlain(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"allowed":false,"reason":"certificationMissing","line1":"Not\u0000 certified\n","line2":"` + strings.Repeat("x", 300) + `","sessionId":"","seconds":0,"layout":"refused","extra":{"a":1}}`))
	})
	answer, err := client.Start(context.Background(), "x")
	if err != nil {
		t.Fatal(err)
	}
	if answer.Layout != "refused" || answer.Line1 != "Not certified" || len(answer.Line2) != plugins.LongestText {
		t.Fatalf("answer %+v", answer)
	}
}

func TestAnAnswerAsTheServersFirstSliceGivesItIsRead(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"allowed":true,"reason":"","line1":"Sam R.","line2":"Payment overdue","sessionId":"","seconds":0}`))
	})
	answer, err := client.Start(context.Background(), "x")
	if err != nil || answer != (core.Answer{Allowed: true, Line1: "Sam R.", Line2: "Payment overdue"}) {
		t.Fatalf("answer %+v, err %v", answer, err)
	}
}

func TestTheStateReadCarriesTheWaitingScreenInTheServersOrder(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"permissionsHeld":["access.access.check"],"screen":{"layout":"welcome","values":{"place":"Wood Shop","heading":"Welcome","count":3,"note":["a","list"],"note2":"Open daily","link":"https://example.org","deep":{"x":"y"}}}}`))
	})
	guarded, err := client.State(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, value := range guarded.Screen.Values() {
		names = append(names, value.Name)
	}
	if guarded.Screen.Layout != "welcome" || strings.Join(names, " ") != "place heading note2 link" {
		t.Fatalf("screen %v with %q: a list or a number was kept", guarded.Screen, names)
	}
}

func TestNothingTheServerSendsForTheScreenFailsTheStateRead(t *testing.T) {
	for _, body := range []string{
		`{"inService":true}`,
		`{"inService":true,"screen":null}`,
		`{"inService":true,"screen":"a picture"}`,
		`{"inService":true,"screen":{"layout":42}}`,
		`{"inService":true,"screen":{"layout":"welcome","values":["a","b"]}}`,
		`{"inService":true,"screen":{"layout":"welcome","values":{"a":{"deep":[1,2]}}}}`,
		`{"inService":true,"screen":{"layout":"welcome\u0000\n","values":{"note":"x"}}}`,
	} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(body)) })
		guarded, err := client.State(context.Background())
		if err != nil || !guarded.InService {
			t.Fatalf("%s: guarded %+v, err %v", body, guarded, err)
		}
	}
}

func TestOutOfServiceCarriesTheServersWhy(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"inService":false,"outOfServiceReason":"The lens\nis cracked"}`))
	})
	guarded, err := client.State(context.Background())
	if err != nil || guarded.InService || guarded.Why != "The lens is cracked" {
		t.Fatalf("guarded %+v, err %v", guarded, err)
	}
}

func TestTheStateReadIsTheKeysOwnWithNoIDOrQueryForADoorAndADevice(t *testing.T) {
	for _, c := range []struct {
		body     string
		layout   string
		mayCheck bool
		every    time.Duration
	}{
		{`{"name":"Sample reader","permissionsHeld":["access.access.check"],"expectedEverySeconds":null,"endsAt":null,"screen":{"layout":"","values":{}},"demonstration":null}`, "", true, 0},
		{`{"name":"Sample reader","permissionsHeld":["access.access.check"],"expectedEverySeconds":null,"endsAt":null,"screen":{"layout":"welcome","values":{"heading":"Welcome","place":"Sample place","link":"https://example.org","note":"Scan your code here"}},"demonstration":null}`, "welcome", true, 0},
		{`{"name":"Sample reader","permissionsHeld":[],"expectedEverySeconds":120,"endsAt":"2030-01-01T00:00:00Z","screen":{"layout":"","values":{}},"demonstration":null}`, "", false, 2 * time.Minute},
		{`{"name":"Sample reader","permissionsHeld":["access.access.check"],"expectedEverySeconds":null,"endsAt":null,"screen":{"layout":"welcome","values":{"heading":"Welcome"}},"demonstration":{"name":"laserFree","endsAt":"2030-01-01T02:00:00Z"}}`, "welcome", true, 0},
		{`{"permissionsHeld":["something.else"],"screen":{"layout":"","values":{"place":"no layout"}}}`, "", false, 0},
		{`{"permissionsHeld":["access.check.start","access.toolSession.end"],"screen":{"layout":"","values":{}}}`, "", false, 0},
	} {
		for _, device := range []string{"", "laser1"} {
			var path, query string
			stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				path, query = r.URL.Path, r.URL.RawQuery
				_, _ = w.Write([]byte(c.body))
			}))
			client, err := New(stand.URL, "mhk_test", device, "1.4.2", stand.Client())
			if err != nil {
				t.Fatal(err)
			}
			guarded, err := client.State(context.Background())
			stand.Close()
			if err != nil || !guarded.InService || guarded.Screen.Layout != c.layout || guarded.MayCheck != c.mayCheck || guarded.Every != c.every {
				t.Fatalf("%s: guarded %+v, err %v", c.body, guarded, err)
			}
			if path != "/api/v1/integrationKeys/current" || query != "" {
				t.Fatalf("asked %s?%s", path, query)
			}
		}
	}
}

func TestTheVersionTheUserAgentCarriesFitsTheServersShape(t *testing.T) {
	for given, want := range map[string]string{
		"0.3.0":                 "0.3.0",
		"":                      "dev",
		"e3ff466e-dirty":        "e3ff466e-dirty",
		"bench build/2 (test)":  "bench.build.2..test.",
		strings.Repeat("9", 40): strings.Repeat("9", 32),
		"ünïcode":               ".n.code",
	} {
		if got := AgentVersion(given); got != want {
			t.Errorf("%q became %q, not %q", given, got, want)
		}
	}
}

func TestACertificateNotValidYetIsTheClockAndNotTheServer(t *testing.T) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	template := &x509.Certificate{
		SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "later"},
		NotBefore: time.Now().Add(24 * time.Hour), NotAfter: time.Now().Add(48 * time.Hour),
		IsCA: true, BasicConstraintsValid: true, KeyUsage: x509.KeyUsageCertSign | x509.KeyUsageDigitalSignature,
		ExtKeyUsage: []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth}, IPAddresses: []net.IP{net.ParseIP("127.0.0.1")},
	}
	raw, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	certificate, err := x509.ParseCertificate(raw)
	if err != nil {
		t.Fatal(err)
	}
	stand := httptest.NewUnstartedServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	stand.TLS = &tls.Config{Certificates: []tls.Certificate{{Certificate: [][]byte{raw}, PrivateKey: key}}}
	stand.StartTLS()
	defer stand.Close()
	trusted := x509.NewCertPool()
	trusted.AddCert(certificate)
	client, err := New(stand.URL, "mhk_test", "laser1", "dev", &http.Client{Transport: &http.Transport{TLSClientConfig: &tls.Config{RootCAs: trusted}}})
	if err != nil {
		t.Fatal(err)
	}
	if _, err := client.State(context.Background()); !errors.Is(err, core.ErrClockNotSet) {
		t.Fatalf("got %v", err)
	}
	if _, err := client.Start(context.Background(), "x"); !errors.Is(err, core.ErrClockNotSet) {
		t.Fatalf("got %v", err)
	}
}

func TestTheHealthReportCarriesTheVersionAndEachFaultAndAnEmptyListWhenWell(t *testing.T) {
	var bodies []string
	var method, path string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		text, _ := io.ReadAll(r.Body)
		bodies, method, path = append(bodies, string(text)), r.Method, r.URL.Path
		w.WriteHeader(http.StatusNoContent)
	})
	if err := client.Report(context.Background(), nil); err != nil {
		t.Fatal(err)
	}
	if err := client.Report(context.Background(), []core.Fault{{Code: "inputDown", Part: "serialScanner", Text: "It is not answering"}}); err != nil {
		t.Fatal(err)
	}
	if method != http.MethodPut || path != "/api/v1/hardware/current/health" {
		t.Fatalf("%s %s", method, path)
	}
	if bodies[0] != `{"version":"1.4.2","faults":[],"hookPort":null}` || bodies[1] != `{"version":"1.4.2","faults":[{"code":"inputDown","part":"serialScanner","text":"It is not answering"}],"hookPort":null}` {
		t.Fatalf("bodies %q", bodies)
	}
}

func TestWantedIsTheVersionTheStateReadOrdersExactlyAsGiven(t *testing.T) {
	for body, want := range map[string]string{
		`{"hardware":{"release":{"version":"0.4.0","orderedAt":"2030-01-02T15:04:05Z"}}}`: "0.4.0",
		`{"hardware":{"release":{"version":"0.4","orderedAt":"2030-01-02T15:04:05Z"}}}`:   "0.4",
		`{"hardware":{"release":null}}`:                       "",
		`{"hardware":{"state":"online"}}`:                     "",
		`{"hardware":{"release":{"version":4}}}`:              "",
		`{"permissionsHeld":["access.access.check"]}`:         "",
		`{"hardware":null,"release":{"version":"0.4.0"}}`:     "",
		`{"hardware":{"release":{"orderedAt":"2030-01-02"}}}`: "",
	} {
		var asked []string
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
			asked = append(asked, r.Method+" "+r.URL.Path)
			_, _ = w.Write([]byte(body))
		})
		wanted, err := client.Wanted(context.Background())
		if err != nil || wanted != want || strings.Join(asked, ", ") != "GET /api/v1/integrationKeys/current" {
			t.Fatalf("%s: %q %v, asked %q", body, wanted, err, asked)
		}
	}
}

func TestWantedTakesTheLoopsStateReadAndMakesNoCallOfItsOwn(t *testing.T) {
	var calls int
	release := `{"version":"0.4.0","orderedAt":"2030-01-02T15:04:05Z"}`
	stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		_, _ = w.Write([]byte(`{"hardware":{"release":` + release + `}}`))
	}))
	defer stand.Close()
	order := &ReleaseOrder{}
	keyed := func(key string) *Client {
		client, err := New(stand.URL, key, "", "1.4.2", stand.Client())
		if err != nil {
			t.Fatal(err)
		}
		return client.Keeping(order)
	}
	loop, update := keyed("mhk_test"), keyed("mhk_test")
	if _, err := loop.State(context.Background()); err != nil {
		t.Fatal(err)
	}
	if wanted, err := update.Wanted(context.Background()); err != nil || wanted != "0.4.0" || calls != 1 {
		t.Fatalf("after the loop's read: %q %v, %d calls", wanted, err, calls)
	}
	release = "null"
	if _, err := loop.State(context.Background()); err != nil {
		t.Fatal(err)
	}
	if wanted, err := update.Wanted(context.Background()); err != nil || wanted != "" || calls != 2 {
		t.Fatalf("after the order ended: %q %v, %d calls", wanted, err, calls)
	}
	release = `{"version":"0.5.0","orderedAt":"2030-01-02T15:04:05Z"}`
	if wanted, err := keyed("mhk_other").Wanted(context.Background()); err != nil || wanted != "0.5.0" || calls != 3 {
		t.Fatalf("another key took the last read's order: %q %v, %d calls", wanted, err, calls)
	}
}

func TestTheReleaseFilesAreAskedAtTheServersAddressesWithTheKey(t *testing.T) {
	type call struct{ method, path, key, bearer, rangeAsked string }
	var asked []call
	status := http.StatusOK
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		asked = append(asked, call{r.Method, r.URL.Path, r.Header.Get("MH-Integration-Key"), r.Header.Get("Authorization"), r.Header.Get("Range")})
		w.WriteHeader(status)
		_, _ = w.Write([]byte("text"))
	})
	client.WaitingBeforePrograms(func() time.Duration { return 0 })
	if text, err := client.Statement(context.Background(), "0.4.0"); err != nil || string(text) != "text" {
		t.Fatalf("the statement: %q %v", text, err)
	}
	body, fromStart, err := client.Program(context.Background(), "0.4.0", 0)
	if err != nil || !fromStart {
		t.Fatalf("the program whole: %v %v", fromStart, err)
	}
	body.Close()
	status = http.StatusPartialContent
	body, fromStart, err = client.Program(context.Background(), "0.4.0", 10)
	if err != nil || fromStart {
		t.Fatalf("the program from a byte: %v %v", fromStart, err)
	}
	body.Close()
	want := []call{
		{"GET", "/api/v1/hardware/current/releases/0.4.0/statement", "mhk_test", "", ""},
		{"GET", "/api/v1/hardware/current/releases/0.4.0/program", "mhk_test", "", ""},
		{"GET", "/api/v1/hardware/current/releases/0.4.0/program", "mhk_test", "", "bytes=10-"},
	}
	if len(asked) != len(want) {
		t.Fatalf("asked %+v", asked)
	}
	for i := range want {
		if asked[i] != want[i] {
			t.Fatalf("call %d was %+v, not %+v", i, asked[i], want[i])
		}
	}
}

func TestAReleaseNotOrderedIsNotFoundAndAKeyRefusedIsSaidSo(t *testing.T) {
	for status, want := range map[int]error{http.StatusNotFound: core.ErrNotOffered, http.StatusUnauthorized: core.ErrKeyRefused} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
			code := map[int]string{http.StatusNotFound: "notFound", http.StatusUnauthorized: "noCredential"}[status]
			w.Header().Set("Content-Type", "application/json")
			w.WriteHeader(status)
			_, _ = w.Write([]byte(`{"error":{"code":"` + code + `","message":"x","devMessage":"y","fields":{}}}`))
		})
		client.WaitingBeforePrograms(func() time.Duration { return 0 })
		if _, err := client.Statement(context.Background(), "0.4.0"); !errors.Is(err, want) {
			t.Fatalf("%d to the statement: %v", status, err)
		}
		if _, _, err := client.Program(context.Background(), "0.4.0", 0); !errors.Is(err, want) {
			t.Fatalf("%d to the program: %v", status, err)
		}
	}
}

func TestTheWaitBeforeAProgramIsDrawnForEachFetchAndHeldToItsBounds(t *testing.T) {
	var fetched time.Time
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { fetched = time.Now() })
	draws := 0
	client.WaitingBeforePrograms(func() time.Duration { draws++; return 150 * time.Millisecond })
	asked := time.Now()
	body, _, err := client.Program(context.Background(), "0.4.0", 0)
	if err != nil {
		t.Fatal(err)
	}
	body.Close()
	if waited := fetched.Sub(asked); waited < 150*time.Millisecond {
		t.Fatalf("the program was fetched %v after it was asked for, before its wait", waited)
	}
	if _, err := client.Statement(context.Background(), "0.4.0"); err != nil || draws != 1 {
		t.Fatalf("the statement: %v, %d draws", err, draws)
	}
	if body, _, err := client.Program(context.Background(), "0.4.0", 0); err != nil || draws != 2 {
		t.Fatalf("a second fetch: %v, %d draws", err, draws)
	} else {
		body.Close()
	}
	for drawn, held := range map[time.Duration]string{2 * time.Hour: "1m0s", -time.Hour: ""} {
		fetched = time.Time{}
		client.WaitingBeforePrograms(func() time.Duration { return drawn })
		ctx, cancel := context.WithTimeout(context.Background(), 100*time.Millisecond)
		body, _, err := client.Program(ctx, "0.4.0", 0)
		cancel()
		switch {
		case held == "" && (err != nil || fetched.IsZero()):
			t.Fatalf("a wait drawn below none: %v", err)
		case held == "":
			body.Close()
		case err == nil || !strings.Contains(err.Error(), "waiting "+held) || !errors.Is(err, context.DeadlineExceeded) || !fetched.IsZero():
			t.Fatalf("a wait drawn past its bound: %v", err)
		}
	}
	seen := map[time.Duration]bool{}
	for range 1000 {
		wait := randomWait()
		if wait < 0 || wait > ProgramWaitAtMost {
			t.Fatalf("a wait of %v was drawn", wait)
		}
		seen[wait] = true
	}
	if len(seen) < 900 {
		t.Fatalf("1000 draws gave %d waits", len(seen))
	}
}

func TestEachCallTheServerDoesNotOfferAnswersNotOffered(t *testing.T) {
	notFound := func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusNotFound)
		_, _ = w.Write([]byte(`{"error":{"code":"notFound","message":"x","devMessage":"y","fields":{}}}`))
	}
	client, _ := server(t, notFound)
	if _, err := client.Wanted(context.Background()); !errors.Is(err, core.ErrNotOffered) {
		t.Fatalf("the state read the release is taken from: %v", err)
	}
	if err := client.Report(context.Background(), nil); !errors.Is(err, core.ErrNotOffered) {
		t.Fatalf("the health report: %v", err)
	}
}

func TestTheStateReadCarriesTheDemonstrationAndWhenItEnds(t *testing.T) {
	ends := time.Date(2030, 1, 2, 15, 4, 5, 0, time.UTC)
	for body, want := range map[string]core.Guarded{
		`{}`:                     {},
		`{"demonstration":null}`: {},
		`{"demonstration":{"name":"laserFree","endsAt":"2030-01-02T15:04:05Z"}}`: {Demonstration: "laserFree", DemonstrationEnds: ends},
		`{"demonstration":{"name":"laserFree"}}`:                                 {Demonstration: "laserFree"},
		`{"demonstration":{"name":"laserFree","endsAt":"soon"}}`:                 {Demonstration: "laserFree"},
		`{"demonstration":{"name":"backDoor","endsAt":"2030-01-02T15:04:05Z"}}`:  {Demonstration: "backDoor", DemonstrationEnds: ends},
		`{"demonstration":{"name":"laser free"}}`:                                {Demonstration: core.NameUnreadable},
		`{"demonstration":{"name":"2laser"}}`:                                    {Demonstration: core.NameUnreadable},
		`{"demonstration":{"name":42}}`:                                          {Demonstration: core.NameUnreadable},
		`{"demonstration":{}}`:                                                   {Demonstration: core.NameUnreadable},
		`{"demonstration":"laserFree"}`:                                          {Demonstration: core.NameUnreadable},
		`{"demonstration":true}`:                                                 {Demonstration: core.NameUnreadable},
	} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(body)) })
		guarded, err := client.State(context.Background())
		if err != nil || guarded.Demonstration != want.Demonstration || !guarded.DemonstrationEnds.Equal(want.DemonstrationEnds) {
			t.Fatalf("%s: guarded %+v, err %v", body, guarded, err)
		}
	}
}

func TestACheckRefusedForADemonstrationIsToldApart(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusConflict)
		_, _ = w.Write([]byte(`{"error":{"code":"keyInDemonstration"}}`))
	})
	_, err := client.Start(context.Background(), "member")
	if !errors.Is(err, core.ErrInDemonstration) || errors.Is(err, core.ErrKeyRefused) {
		t.Fatalf("answered %v", err)
	}
}

func TestACheckAnsweredAsMadeInADemonstrationIsReadAsTheServerSendsIt(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"allowed":false,"reason":"keyInDemonstration","line1":"Demonstration only","line2":"Nobody is let in","sessionId":"","seconds":0}`))
	})
	answer, err := client.Start(context.Background(), "member")
	if err != nil || answer.Allowed || answer.Reason != "keyInDemonstration" {
		t.Fatalf("answer %+v, err %v", answer, err)
	}
}

func TestTheStateReadTakesTheHardwaresScreenAndDemonstrationFirstAndTheTopsFromAServerBeforeHardware(t *testing.T) {
	ends := time.Date(2030, 1, 2, 15, 4, 5, 0, time.UTC)
	for _, c := range []struct {
		what, body, layout, place, demo string
		every                           time.Duration
	}{
		{"hardware with both inside",
			`{"permissionsHeld":["access.access.check"],"hardware":{"id":"hw_1","kind":"reader","state":"working","place":null,"heartbeat":{"lastHeardAt":null,"connected":false,"expectedEverySeconds":30,"quiet":false},"screen":{"layout":"device","values":{"name":"Laser"}},"demonstration":{"name":"laserFree","endsAt":"2030-01-02T15:04:05Z"},"key":null,"addedBy":null}}`,
			"device", "", "laserFree", 30 * time.Second},
		{"no hardware, both at the top, as a server before hardware",
			`{"permissionsHeld":["access.access.check"],"expectedEverySeconds":120,"screen":{"layout":"welcome","values":{"note":"x"}},"demonstration":{"name":"printer","endsAt":"2030-01-02T15:04:05Z"}}`,
			"welcome", "", "printer", 2 * time.Minute},
		{"hardware null",
			`{"permissionsHeld":["access.access.check"],"hardware":null,"expectedEverySeconds":120,"screen":{"layout":"welcome","values":{"note":"x"}},"demonstration":null}`,
			"welcome", "", "", 2 * time.Minute},
		{"both places filled, the hardware's wins, but a pace at the top wins over the heartbeat's",
			`{"permissionsHeld":["access.access.check"],"expectedEverySeconds":120,"screen":{"layout":"welcome","values":{"note":"top"}},"demonstration":{"name":"printer"},"hardware":{"state":"working","place":{"kind":"area","id":"a_1","name":"Wood Shop"},"heartbeat":{"expectedEverySeconds":30},"screen":{"layout":"classInSession","values":{"title":"inside"}},"demonstration":{"name":"laserFree","endsAt":"2030-01-02T15:04:05Z"}}}`,
			"classInSession", "Wood Shop", "laserFree", 2 * time.Minute},
		{"hardware with no screen or demonstration of its own, and none taken from the top",
			`{"permissionsHeld":["access.access.check"],"screen":{"layout":"welcome","values":{"note":"top"}},"demonstration":{"name":"printer"},"expectedEverySeconds":120,"hardware":{"state":"working","screen":null,"demonstration":null}}`,
			"", "", "", 2 * time.Minute},
		{"hardware that is not an object, read as none",
			`{"permissionsHeld":["access.access.check"],"hardware":"a reader","screen":{"layout":"welcome","values":{"note":"top"}}}`,
			"welcome", "", "", 0},
		{"fields of the hardware that cannot be read are none",
			`{"permissionsHeld":["access.access.check"],"hardware":{"state":7,"place":"Wood Shop","heartbeat":{"expectedEverySeconds":"often"},"screen":{"layout":"welcome","values":{"note":"x"}},"demonstration":null,"saysItIs":{"name":3}}}`,
			"welcome", "", "", 0},
	} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(c.body)) })
		guarded, err := client.State(context.Background())
		if err != nil || !guarded.MayCheck || guarded.Screen.Layout != c.layout || guarded.Place != c.place || guarded.Demonstration != c.demo || guarded.Every != c.every {
			t.Fatalf("%s: guarded %+v, err %v", c.what, guarded, err)
		}
		if c.demo == "laserFree" && !guarded.DemonstrationEnds.Equal(ends) {
			t.Fatalf("%s: ends %v", c.what, guarded.DemonstrationEnds)
		}
	}
}

func TestHardwareRevokedOrRetiredByItsOldNameIsARefusedKeyAndEveryOtherStateWorks(t *testing.T) {
	for state, refused := range map[string]bool{"working": false, "notSetUp": false, "somethingNew": false, "cutOff": true, "retired": true} {
		client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
			_, _ = w.Write([]byte(`{"permissionsHeld":["access.access.check"],"hardware":{"state":"` + state + `"}}`))
		})
		_, err := client.State(context.Background())
		if errors.Is(err, core.ErrKeyRefused) != refused || (!refused && err != nil) {
			t.Fatalf("%s: %v", state, err)
		}
	}
}

func TestAScannedKeyIsCheckedByTheStateReadWithTheKeyInItsHeaderAlone(t *testing.T) {
	const key = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01"
	var asked []string
	var sent, agent, bearer string
	status, answer := http.StatusOK, `{"name":"Front door","permissionsHeld":["access.access.check"],"hardware":{"id":"hw_1","state":"online"}}`
	stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		text, _ := io.ReadAll(r.Body)
		asked = append(asked, r.Method+" "+r.URL.RequestURI()+" "+string(text))
		sent, agent, bearer = r.Header.Get("MH-Integration-Key"), r.Header.Get("User-Agent"), r.Header.Get("Authorization")
		w.Header().Set("Content-Type", "application/json")
		if status == http.StatusTooManyRequests {
			w.Header().Set("Retry-After", "60")
		}
		w.WriteHeader(status)
		_, _ = w.Write([]byte(answer))
	}))
	defer stand.Close()
	keys := Keys{Device: "laser1", Version: "1.4.2", HTTP: stand.Client()}
	if err := keys.CheckKey(context.Background(), stand.URL, key); err != nil {
		t.Fatal(err)
	}
	if len(asked) != 1 || asked[0] != "GET /api/v1/integrationKeys/current " || sent != key || agent != "makerhome-reader/1.4.2" || bearer != "" {
		t.Fatalf("asked %q, the key sent %v, agent %q, an Authorization header %v", asked, sent == key, agent, bearer != "")
	}
	for _, c := range []struct {
		status int
		answer string
		want   error
	}{
		{http.StatusUnauthorized, `{"error":{"code":"noCredential","message":"x","devMessage":"y","fields":{}}}`, core.ErrKeyRefused},
		{http.StatusOK, `{"name":"Front door","permissionsHeld":[],"hardware":{"id":"hw_1","state":"revoked"}}`, core.ErrKeyRefused},
		{http.StatusForbidden, `{"error":{"code":"addressNotAllowed","message":"x","devMessage":"y","fields":{}}}`, core.ErrAddressNotAllowed},
		{http.StatusTooManyRequests, `{"error":{"code":"overLimit","message":"x","devMessage":"y","fields":{}}}`, core.ErrOverLimit},
		{http.StatusOK, `not an answer`, core.ErrAnswerUnreadable},
	} {
		status, answer = c.status, c.answer
		err := keys.CheckKey(context.Background(), stand.URL, key)
		if !errors.Is(err, c.want) {
			t.Fatalf("%d %s: %v", c.status, c.answer, err)
		}
		if strings.Contains(err.Error(), key) {
			t.Fatalf("%d: the error holds the key", c.status)
		}
	}
	if err := (Keys{Version: "1.4.2", HTTP: stand.Client()}).CheckKey(context.Background(), "http://members.example.org", key); err == nil || strings.Contains(err.Error(), key) {
		t.Fatal("a key was checked at an address that is not HTTPS, or the error holds it")
	}
}

func TestARedirectIsNeverFollowedSoTheKeyGoesNowhereElse(t *testing.T) {
	elsewhere := 0
	other := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { elsewhere++ }))
	defer other.Close()
	stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Redirect(w, r, other.URL+r.URL.Path, http.StatusFound)
	}))
	defer stand.Close()
	err := Keys{Version: "1.4.2", HTTP: stand.Client()}.CheckKey(context.Background(), stand.URL, "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJ01")
	if !errors.Is(err, core.ErrRedirected) || elsewhere != 0 {
		t.Fatalf("a redirect: %v, followed %d times", err, elsewhere)
	}
}

// stateWith reads a state read whose body is given.
func stateWith(t *testing.T, body string) (core.Guarded, error) {
	t.Helper()
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) { _, _ = w.Write([]byte(body)) })
	return client.State(context.Background())
}

func TestEachRenamedFieldIsReadByItsOldNameAloneItsNewNameAloneAndTheNewOneWins(t *testing.T) {
	const held = `"permissionsHeld":["access.access.check"]`
	for _, c := range []struct {
		what, body string
		every      time.Duration
	}{
		{"the pace in the heartbeat alone: null at the top and 30 in the heartbeat, as the server before it renamed it",
			`{` + held + `,"expectedEverySeconds":null,"hardware":{"state":"working","heartbeat":{"lastHeardAt":null,"connected":false,"expectedEverySeconds":30,"quiet":false}}}`, 30 * time.Second},
		{"the pace at the top alone, with lastSeenAt and no heartbeat",
			`{` + held + `,"expectedEverySeconds":40,"hardware":{"state":"online","lastSeenAt":"2030-01-01T00:00:00Z"}}`, 40 * time.Second},
		{"the pace at the top and in the heartbeat, and they differ: the top wins",
			`{` + held + `,"expectedEverySeconds":40,"hardware":{"state":"online","heartbeat":{"expectedEverySeconds":30}}}`, 40 * time.Second},
		{"the pace at the top, old alone: expectedEverySeconds, as the server is now",
			`{` + held + `,"expectedEverySeconds":40,"hardware":{"state":"online"}}`, 40 * time.Second},
		{"the pace at the top, new alone: heartbeatIntervalSeconds, as the server is to have it",
			`{` + held + `,"heartbeatIntervalSeconds":50,"hardware":{"state":"online"}}`, 50 * time.Second},
		{"the pace at the top, both, and they differ: heartbeatIntervalSeconds wins",
			`{` + held + `,"heartbeatIntervalSeconds":50,"expectedEverySeconds":40,"hardware":{"state":"online","heartbeat":{"expectedEverySeconds":30}}}`, 50 * time.Second},
		{"the new name null, and the old one at the top",
			`{` + held + `,"heartbeatIntervalSeconds":null,"expectedEverySeconds":40,"hardware":{"state":"online"}}`, 40 * time.Second},
		{"the new name not a number, and only the heartbeat's",
			`{` + held + `,"heartbeatIntervalSeconds":"often","expectedEverySeconds":null,"hardware":{"state":"online","heartbeat":{"expectedEverySeconds":30}}}`, 30 * time.Second},
		{"the new name alone, with no hardware, from a server before hardware",
			`{` + held + `,"heartbeatIntervalSeconds":50}`, 50 * time.Second},
		{"a heartbeat with none of its fields",
			`{` + held + `,"hardware":{"state":"working","heartbeat":{}}}`, 0},
		{"a heartbeat that is not an object",
			`{` + held + `,"hardware":{"state":"working","heartbeat":"now"}}`, 0},
		{"no heartbeat and no pace at all",
			`{` + held + `,"hardware":{"state":"online"}}`, 0},
	} {
		guarded, err := stateWith(t, c.body)
		if err != nil || guarded.Every != c.every || !guarded.MayCheck {
			t.Fatalf("%s: guarded %+v, err %v", c.what, guarded, err)
		}
	}
	for _, c := range []struct{ what, hardware, place string }{
		{"the place, old alone", `"place":{"kind":"area","id":"a_1","name":"Wood Shop"}`, "Wood Shop"},
		{"the place, new alone", `"location":{"type":"area","id":"a_1","name":"Laser Room"}`, "Laser Room"},
		{"the place, both: the location wins", `"place":{"kind":"area","name":"Wood Shop"},"location":{"type":"area","name":"Laser Room"}`, "Laser Room"},
		{"a location with no name, and a place", `"location":{"type":"area"},"place":{"name":"Wood Shop"}`, "Wood Shop"},
		{"neither", `"location":null,"place":null`, ""},
	} {
		guarded, err := stateWith(t, `{`+held+`,"hardware":{"state":"online",`+c.hardware+`}}`)
		if err != nil || guarded.Place != c.place {
			t.Fatalf("%s: guarded %+v, err %v", c.what, guarded, err)
		}
	}
	for _, c := range []struct{ what, hardware string }{
		{"what it says it is, old alone", `"saysItIs":{"name":"makerhome-reader","version":"0.7.6"}`},
		{"what it says it is, new alone", `"software":{"name":"makerhome-reader","version":"0.7.6"}`},
		{"what it says it is, both, and odd", `"saysItIs":7,"software":[1]`},
		{"its type, old name alone", `"kind":"reader"`},
		{"its type, new name alone", `"type":"reader"`},
		{"its type, both names, and odd", `"kind":{"x":1},"type":false`},
		{"the area it is placed at, under its old name", `"shop":{"id":"s_1","name":"Wood Shop"}`},
		{"the area it is placed at", `"area":{"id":"a_1","name":"Wood Shop"}`},
		{"the area it is placed at, under both names, and odd", `"shop":7,"area":[1]`},
		{"a field it no longer has, old name alone", `"setUpEndsAt":"2030-01-01T00:10:00Z"`},
		{"a field it no longer has, new name alone", `"setUpExpiresAt":"2030-01-01T00:10:00Z"`},
		{"a field it no longer has, both names, and odd", `"setUpEndsAt":7,"setUpExpiresAt":{"x":1}`},
	} {
		with, err := stateWith(t, `{`+held+`,"hardware":{"state":"online","screen":{"layout":"welcome","values":{"note":"x"}},`+c.hardware+`}}`)
		without, _ := stateWith(t, `{`+held+`,"hardware":{"state":"online","screen":{"layout":"welcome","values":{"note":"x"}}}}`)
		if err != nil || with != without {
			t.Fatalf("%s changed the read: %+v against %+v, err %v", c.what, with, without, err)
		}
	}
}

func TestWhenTheKeyRunsOutIsIgnoredUnderEitherName(t *testing.T) {
	const rest = `"permissionsHeld":["access.access.check"],"expectedEverySeconds":30,"hardware":{"state":"online","screen":{"layout":"welcome","values":{"note":"x"}}}`
	without, err := stateWith(t, `{`+rest+`}`)
	if err != nil {
		t.Fatal(err)
	}
	for _, top := range []string{`"endsAt":null`, `"endsAt":"2030-01-01T00:00:00Z"`, `"expiresAt":null`, `"expiresAt":"2030-01-01T00:00:00Z"`, `"endsAt":"2030-01-01T00:00:00Z","expiresAt":"2031-01-01T00:00:00Z"`, `"endsAt":7,"expiresAt":[1]`} {
		with, err := stateWith(t, `{`+top+`,`+rest+`}`)
		if err != nil || with != without {
			t.Fatalf("%s changed the read: %+v against %+v, err %v", top, with, without, err)
		}
	}
}

func TestTheHardwaresStateByEitherNameIsAWorkingKeyOrAGuardAgainstOneGone(t *testing.T) {
	for state, gone := range map[string]bool{"working": false, "online": false, "offline": false, "notSetUp": false, "cutOff": true, "revoked": true, "retired": true} {
		_, err := stateWith(t, `{"permissionsHeld":["access.access.check"],"hardware":{"state":"`+state+`"}}`)
		if errors.Is(err, core.ErrKeyRefused) != gone || (!gone && err != nil) {
			t.Fatalf("%s: %v", state, err)
		}
	}
}

func TestACallFromOutsideTheBuildingsNetworkIsToldApart(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(http.StatusForbidden)
		_, _ = w.Write([]byte(`{"error":{"code":"addressNotAllowed","message":"x","devMessage":"y","fields":{}}}`))
	})
	_, err := client.State(context.Background())
	if !errors.Is(err, core.ErrAddressNotAllowed) || errors.Is(err, core.ErrKeyRefused) {
		t.Fatalf("the state read: %v", err)
	}
	if _, err := client.Start(context.Background(), "member"); !errors.Is(err, core.ErrAddressNotAllowed) {
		t.Fatalf("the access check: %v", err)
	}
}

func TestTheStateReadInTheNamesBeforeHeartbeatIntervalIsRead(t *testing.T) {
	guarded, err := stateWith(t, `{"name":"Bench reader","permissionsHeld":["access.access.check"],"expectedEverySeconds":30,"endsAt":null,"hardware":{"id":"hw_1","name":"Bench reader","createdAt":"2030-01-01T00:00:00Z","kind":"reader","location":null,"state":"offline","setUpEndsAt":null,"lastSeenAt":"2030-01-01T00:00:00Z","software":{"name":"makerhome-reader","version":"0.7.6"},"screen":{"layout":"welcome","values":{"note":"Hello"}},"demonstration":null,"key":null,"addedBy":null}}`)
	if err != nil || !guarded.MayCheck || guarded.Every != 30*time.Second || guarded.Screen.Layout != "welcome" || guarded.Place != "" || guarded.Demonstration != "" || !guarded.InService {
		t.Fatalf("guarded %+v, err %v", guarded, err)
	}
}

func TestTheStateReadAsTheServerSendsItIsRead(t *testing.T) {
	guarded, err := stateWith(t, `{"name":"Bench reader","permissionsHeld":["access.access.check"],"heartbeatIntervalSeconds":30,"expiresAt":null,"hardware":{"id":"hw_1","name":"Bench reader","createdAt":"2030-01-01T00:00:00Z","type":"reader","location":{"type":"area","id":"a_1","name":"Wood Shop"},"state":"online","setUpExpiresAt":null,"lastSeenAt":"2030-01-01T00:00:00Z","software":{"name":"makerhome-reader","version":"0.7.9"},"screen":{"layout":"welcome","values":{"note":"Hello"}},"demonstration":{"name":"laserFree","endsAt":"2030-01-02T15:04:05Z"},"key":null,"addedBy":null}}`)
	if err != nil || !guarded.MayCheck || guarded.Every != 30*time.Second || guarded.Screen.Layout != "welcome" || guarded.Place != "Wood Shop" || guarded.Demonstration != "laserFree" || !guarded.InService {
		t.Fatalf("guarded %+v, err %v", guarded, err)
	}
	if !guarded.DemonstrationEnds.Equal(time.Date(2030, 1, 2, 15, 4, 5, 0, time.UTC)) {
		t.Fatalf("the demonstration ends %v", guarded.DemonstrationEnds)
	}
}

func TestTheServersServiceIsReadInsideTheHardware(t *testing.T) {
	const top = `"name":"Bench reader","permissionsHeld":["access.access.check"],"heartbeatIntervalSeconds":30,"expiresAt":null`
	for _, c := range []struct {
		what, hardware, why string
		in                  bool
	}{
		{"in service, with no reason", `"inService":true,"outOfServiceReason":null`, "", true},
		{"out of service, with a reason", `"inService":false,"outOfServiceReason":"Lens being cleaned"`, "Lens being cleaned", false},
		{"out of service, with no reason", `"inService":false,"outOfServiceReason":null`, "", false},
	} {
		guarded, err := stateWith(t, `{`+top+`,"inService":true,"hardware":{"id":"hw_1","type":"reader","location":{"type":"area","id":"a_1","name":"Front door"},"area":null,`+c.hardware+`,"state":"online","setUpExpiresAt":null,"screen":{"layout":"welcome","values":{"note":"x"}},"demonstration":null}}`)
		if err != nil || guarded.InService != c.in || guarded.Why != c.why || guarded.Place != "Front door" {
			t.Fatalf("%s: guarded %+v, err %v", c.what, guarded, err)
		}
	}
}

func TestTheStateReadTakesUnlockedUntilFromTheHardwareAlone(t *testing.T) {
	moment := time.Date(2030, 1, 2, 3, 4, 5, 0, time.UTC)
	for body, want := range map[string]time.Time{
		`{"hardware":{"unlockedUntil":"2030-01-02T03:04:05Z"}}`:        moment,
		`{"hardware":{"unlockedUntil":"2030-01-02T03:04:05.000Z"}}`:    moment,
		`{"hardware":{"unlockedUntil":null}}`:                          {},
		`{"hardware":{}}`:                                              {},
		`{"hardware":null,"unlockedUntil":"2030-01-02T03:04:05Z"}`:     {},
		`{"unlockedUntil":"2030-01-02T03:04:05Z"}`:                     {},
		`{"hardware":{},"unlockedUntil":"2030-01-02T03:04:05Z"}`:       {},
		`{"hardware":{"unlockedUntil":"soon"}}`:                        {},
		`{"hardware":{"unlockedUntil":1893553445}}`:                    {},
		`{"hardware":{"unlockedUntil":{"at":"2030-01-02T03:04:05Z"}}}`: {},
	} {
		guarded, err := stateWith(t, body)
		if err != nil {
			t.Fatalf("%s: %v", body, err)
		}
		if !guarded.UnlockedUntil.Equal(want) {
			t.Errorf("%s read as %v, not %v", body, guarded.UnlockedUntil, want)
		}
		unreadable := strings.Contains(body, "soon") || strings.Contains(body, "1893553445") || strings.Contains(body, `"at"`)
		if guarded.UnlockedUnreadable != unreadable {
			t.Errorf("%s read as unreadable %v", body, guarded.UnlockedUnreadable)
		}
	}
}

func TestTheStateReadSaysWhereTheReaderIsLocatedAtATool(t *testing.T) {
	for body, want := range map[string]bool{
		`{"hardware":{"location":{"type":"tool","id":"tl_1","name":"Laser cutter"}}}`: true,
		`{"hardware":{"place":{"kind":"tool","id":"tl_1","name":"Laser cutter"}}}`:    true,
		`{"hardware":{"location":{"type":"area","id":"ar_1","name":"Front door"}}}`:   false,
		`{"hardware":{"location":null}}`:                                              false,
	} {
		guarded, err := stateWith(t, body)
		if err != nil {
			t.Fatalf("%s: %v", body, err)
		}
		if guarded.AtTool != want {
			t.Errorf("%s read as at a tool %v", body, guarded.AtTool)
		}
	}
}

func TestAFaultsTextIsFoldedToOneLineAndCutOnACharactersBoundary(t *testing.T) {
	text := " \tThe scanner\r\n\tsaid:\x00  no " + strings.Repeat("a", 480) + "éé" + strings.Repeat("é", 40) + "\n"
	got := fitted([]core.Fault{{Code: "inputDown", Part: "serialScanner", Text: text}})[0].Text
	want := "The scanner said: no " + strings.Repeat("a", 478) + "…"
	if got != want {
		t.Fatalf("got %q", got)
	}
	cut := fitText(strings.Repeat("a", 497) + "ééé" + "é")
	if utf8.RuneCountInString(cut) != 500 || !utf8.ValidString(cut) || !strings.HasSuffix(cut, "éé…") {
		t.Fatalf("got %q", cut)
	}
	if exact := strings.Repeat("é", 500); fitText(exact) != exact {
		t.Fatal("a text of exactly 500 characters was cut")
	}
}

func TestAFaultsPartKeepsOnlyLettersDigitsAndDotDashUnderscore(t *testing.T) {
	got := fitted([]core.Fault{{Code: "outputDown", Part: "front light/1 v2_a.b", Text: "x"}})[0].Part
	if got != "front-light-1-v2_a.b" {
		t.Fatalf("got %q", got)
	}
	if long := fitPart(strings.Repeat("p", 70)); long != strings.Repeat("p", 64) {
		t.Fatalf("got %q", long)
	}
}

func TestOfMoreThanSixteenFaultsTheFirstAreSentWithTheUpdatesAmongThem(t *testing.T) {
	var faults []core.Fault
	for i := range 20 {
		faults = append(faults, core.Fault{Code: "outputDown", Part: "light" + string(rune('a'+i)), Text: "x"})
	}
	faults[18] = core.Fault{Code: "updateFailed", Part: "update", Text: "x"}
	got := fitted(faults)
	if len(got) != 16 || got[15].Part != "update" || got[14].Part != "lighto" {
		t.Fatalf("got %+v", got)
	}
}

func TestAFaultWhoseCodeDoesNotFitIsLeftOut(t *testing.T) {
	got := fitted([]core.Fault{{Code: "1bad", Part: "a", Text: "x"}, {Code: "bad code", Part: "a", Text: "x"}, {Code: "inputDown", Part: "a", Text: "x"}})
	if len(got) != 1 || got[0].Code != "inputDown" {
		t.Fatalf("got %+v", got)
	}
}

func TestTheReportNamesTheHookPortAndARefusedOneIsSentAgainWithoutItAndOfferedAfterAnHour(t *testing.T) {
	var bodies []string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		text, _ := io.ReadAll(r.Body)
		bodies = append(bodies, string(text))
		if strings.Contains(string(text), `"hookPort":8437`) {
			w.WriteHeader(http.StatusUnprocessableEntity)
			_, _ = w.Write([]byte(`{"error":{"code":"addressRefused"}}`))
			return
		}
		w.WriteHeader(http.StatusNoContent)
	})
	now := time.Unix(1000, 0)
	client.Hooking(&HookPort{Port: 8437, Now: func() time.Time { return now }})

	if err := client.Report(context.Background(), nil); !errors.Is(err, core.ErrHookAddressRefused) {
		t.Fatalf("got %v", err)
	}
	if err := client.Report(context.Background(), nil); !errors.Is(err, core.ErrHookAddressRefused) {
		t.Fatalf("within the hour: got %v", err)
	}
	now = now.Add(RefusedFor)
	_ = client.Report(context.Background(), nil)
	want := []string{`"hookPort":8437`, `"hookPort":null`, `"hookPort":null`, `"hookPort":8437`, `"hookPort":null`}
	if len(bodies) != len(want) {
		t.Fatalf("bodies %q", bodies)
	}
	for i, part := range want {
		if !strings.Contains(bodies[i], part) {
			t.Fatalf("body %d is %s, want %s", i, bodies[i], part)
		}
	}
}
