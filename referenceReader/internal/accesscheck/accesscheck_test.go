package accesscheck

import (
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
	var body map[string]string
	var key, bearer, path string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		key, bearer, path = r.Header.Get("MH-Integration-Key"), r.Header.Get("Authorization"), r.URL.Path
		raw, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(raw, &body)
		_, _ = w.Write([]byte(`{"allowed":true,"reason":"","line1":"Sam R.","line2":"Laser 1 ready","sessionId":"c9","seconds":14400}`))
	})
	answer, err := client.Start(context.Background(), "mb.v1.aE-s3_bV.x9==")
	if err != nil {
		t.Fatal(err)
	}
	if key != "mhk_test" || bearer != "" || path != "/api/v1/access/check" || body["credential"] != "mb.v1.aE-s3_bV.x9==" || body["action"] != "start" {
		t.Fatalf("key %q, path %q, body %v", key, path, body)
	}
	want := core.Answer{Allowed: true, Line1: "Sam R.", Line2: "Laser 1 ready", SessionID: "c9", Seconds: 14400}
	if answer != want {
		t.Fatalf("answer %+v", answer)
	}
}

func TestARefusedKeyIsToldApartFromOtherFaults(t *testing.T) {
	status, code := http.StatusUnauthorized, "noCredential"
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(status)
		_, _ = w.Write([]byte(`{"error":{"code":"` + code + `","message":"x"}}`))
	})
	if _, err := client.Start(context.Background(), "x"); !errors.Is(err, core.ErrKeyRefused) {
		t.Fatalf("got %v", err)
	}
	status, code = http.StatusForbidden, "permissionMissing"
	if _, err := client.Start(context.Background(), "x"); !errors.Is(err, core.ErrKeyNotAllowed) {
		t.Fatalf("got %v", err)
	}
	status, code = http.StatusTooManyRequests, "overLimit"
	var fault *StatusError
	if _, err := client.Start(context.Background(), "x"); !errors.As(err, &fault) || fault.Status != 429 || fault.Code != "overLimit" {
		t.Fatalf("got %v", err)
	}
}

func TestEndingASessionAndReadingTheStateCallTheirAddresses(t *testing.T) {
	var paths []string
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		paths = append(paths, r.Method+" "+r.URL.Path)
		_, _ = w.Write([]byte(`{"inService":false}`))
	})
	if err := client.End(context.Background(), "c9"); err != nil {
		t.Fatal(err)
	}
	guarded, err := client.State(context.Background())
	if err != nil || guarded.InService {
		t.Fatalf("guarded %+v, err %v", guarded, err)
	}
	if paths[0] != "POST /api/v1/access/sessions/c9/end" || paths[1] != "GET /api/v1/devices/laser1" {
		t.Fatalf("paths %q", paths)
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
	if err := client.End(context.Background(), "c9"); err != nil {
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

func TestAnAnswerWithNoLayoutIsReadAsBefore(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"allowed":true,"reason":"","line1":"Sam R.","line2":"","sessionId":"","seconds":5}`))
	})
	answer, err := client.Start(context.Background(), "x")
	if err != nil || answer != (core.Answer{Allowed: true, Line1: "Sam R.", Seconds: 5}) {
		t.Fatalf("answer %+v, err %v", answer, err)
	}
}

func TestTheStateReadCarriesTheWaitingScreenInTheServersOrder(t *testing.T) {
	client, _ := server(t, func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"inService":true,"screen":{"layout":"welcome","values":{"place":"Wood Shop","heading":"Welcome","count":3,"note":["Open","hours",7,"daily"],"link":"https://example.org","deep":{"x":"y"}}}}`))
	})
	guarded, err := client.State(context.Background())
	if err != nil {
		t.Fatal(err)
	}
	var names []string
	for _, value := range guarded.Screen.Values() {
		names = append(names, value.Name)
	}
	if guarded.Screen.Layout != "welcome" || strings.Join(names, " ") != "place heading note link" {
		t.Fatalf("screen %v with %q", guarded.Screen, names)
	}
	if strings.Join(guarded.Screen.Lines("note"), "|") != "Open|hours|daily" {
		t.Fatalf("note %q", guarded.Screen.Lines("note"))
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

func TestADoorReadsAWaitingScreenFromTheAPIsAddressAndAnythingElseAsInReach(t *testing.T) {
	for body, layout := range map[string]string{
		`{"screen":{"layout":"welcome","values":{"place":"Front Door"}}}`: "welcome",
		`not json at all`: "",
		`{}`:              "",
	} {
		var path string
		stand := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			path = r.URL.Path
			_, _ = w.Write([]byte(body))
		}))
		client, err := New(stand.URL, "mhk_test", "", "1.4.2", stand.Client())
		if err != nil {
			t.Fatal(err)
		}
		guarded, err := client.State(context.Background())
		stand.Close()
		if err != nil || !guarded.InService || guarded.Screen.Layout != layout || path != "/api/v1" {
			t.Fatalf("%s: guarded %+v, err %v, path %s", body, guarded, err, path)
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
