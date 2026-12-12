package hooks

import (
	"bytes"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"
	"time"
)

// serverFixture is the hook the server's own tests sign, with a secret a third tool worked out from the
// same key, so the camera barcode reader and the server are never wrong together.
const serverFixture = "../../../server/tests/Fixtures/hardwareHook/hook.json"

type fixture struct {
	Key               string `json:"key"`
	SecretByThirdTool string `json:"secretByThirdTool"`
	Timestamp         string `json:"timestamp"`
	Body              string `json:"body"`
	Signature         string `json:"signature"`
}

func readFixture(t *testing.T) fixture {
	t.Helper()
	raw, err := os.ReadFile(serverFixture)
	if err != nil {
		t.Fatalf("reading the server's fixture: %v", err)
	}
	var f fixture
	if err := json.Unmarshal(raw, &f); err != nil {
		t.Fatalf("reading the server's fixture: %v", err)
	}
	return f
}

func TestTheSecretAndTheSignatureAreTheServersByteForByte(t *testing.T) {
	f := readFixture(t)
	secret, err := Secret(f.Key)
	if err != nil {
		t.Fatal(err)
	}
	if secret != f.SecretByThirdTool {
		t.Fatalf("secret %s, want %s", secret, f.SecretByThirdTool)
	}
	if got := Sign(secret, f.Timestamp, []byte(f.Body)); got != f.Signature {
		t.Fatalf("signature %s, want %s", got, f.Signature)
	}
	at, _ := time.Parse(TimestampFormat, f.Timestamp)
	if err := Check(secret, f.Timestamp, f.Signature, []byte(f.Body), at.Add(Tolerance)); err != nil {
		t.Fatalf("the fixture's hook is refused: %v", err)
	}
}

func TestAWrongSignatureAndATimeTooOldOrTooFarAheadAreRefused(t *testing.T) {
	f := readFixture(t)
	secret, _ := Secret(f.Key)
	at, _ := time.Parse(TimestampFormat, f.Timestamp)
	cases := map[string]struct {
		secret, timestamp, signature, body string
		now                                time.Time
		why                                string
	}{
		"another body":      {secret, f.Timestamp, f.Signature, f.Body + " ", at, RefusedSignature},
		"another key":       {strings.Repeat("0", 64), f.Timestamp, f.Signature, f.Body, at, RefusedSignature},
		"no signature":      {secret, f.Timestamp, "", f.Body, at, RefusedSignature},
		"too old":           {secret, f.Timestamp, f.Signature, f.Body, at.Add(Tolerance + time.Second), RefusedTime},
		"too far ahead":     {secret, f.Timestamp, f.Signature, f.Body, at.Add(-Tolerance - time.Second), RefusedTime},
		"a time not a time": {secret, "soon", Sign(secret, "soon", []byte(f.Body)), f.Body, at, RefusedInvalidArgument},
	}
	for name, c := range cases {
		err := Check(c.secret, c.timestamp, c.signature, []byte(c.body), c.now)
		refused, ok := err.(*ErrRefused)
		if !ok || refused.Why != c.why {
			t.Errorf("%s: %v, want refused for %s", name, err, c.why)
		}
	}
}

// handler is a hook handler over the keys held, at a fixed moment, counting what it heard.
func handler(keys []string, at time.Time) (*Handler, *int) {
	heard := 0
	return &Handler{
		Keys:  &Keyed{Keys: func() []string { return keys }},
		Heard: func() { heard++ },
		Log:   slog.New(slog.NewTextHandler(io.Discard, nil)),
		Now:   func() time.Time { return at },
	}, &heard
}

func send(h http.Handler, method, path string, body []byte, timestamp, signature string) int {
	request := httptest.NewRequest(method, path, bytes.NewReader(body))
	request.Header.Set(TimestampHeader, timestamp)
	request.Header.Set(SignatureHeader, signature)
	recorder := httptest.NewRecorder()
	h.ServeHTTP(recorder, request)
	return recorder.Code
}

func TestAHookThatPassesIsAnswered204AndHeardAndEveryOtherIsRefusedWithNothingHeard(t *testing.T) {
	f := readFixture(t)
	at, _ := time.Parse(TimestampFormat, f.Timestamp)
	h, heard := handler([]string{otherKey, f.Key}, at)
	big := bytes.Repeat([]byte("x"), bodyAtMost+1)
	secret, _ := Secret(f.Key)

	refused := map[string]struct {
		method, path string
		body         []byte
		signature    string
		want         int
	}{
		"a wrong signature": {http.MethodPost, Path, []byte(f.Body), strings.Repeat("a", 64), http.StatusUnauthorized},
		"another path":      {http.MethodPost, "/other", []byte(f.Body), f.Signature, http.StatusNotFound},
		"another method":    {http.MethodGet, Path, nil, f.Signature, http.StatusMethodNotAllowed},
		"a body too large":  {http.MethodPost, Path, big, Sign(secret, f.Timestamp, big), http.StatusUnauthorized},
	}
	for name, c := range refused {
		if got := send(h, c.method, c.path, c.body, f.Timestamp, c.signature); got != c.want {
			t.Errorf("%s: %d, want %d", name, got, c.want)
		}
	}
	if *heard != 0 {
		t.Fatalf("a refused hook was heard %d times", *heard)
	}
	if got := send(h, http.MethodPost, Path, []byte(f.Body), f.Timestamp, f.Signature); got != http.StatusNoContent {
		t.Fatalf("a good hook: %d", got)
	}
	if *heard != 1 {
		t.Fatalf("a good hook was heard %d times", *heard)
	}
}

// otherKey is the key of another camera held beside the fixture's.
const otherKey = "mhk_AbCdEfGh1234_0123456789abcdefghijABCDEFGHIJKL"

func TestAProgramWithNoKeyRefusesEveryHook(t *testing.T) {
	f := readFixture(t)
	at, _ := time.Parse(TimestampFormat, f.Timestamp)
	h, heard := handler(nil, at)
	if got := send(h, http.MethodPost, Path, []byte(f.Body), f.Timestamp, f.Signature); got != http.StatusUnauthorized || *heard != 0 {
		t.Fatalf("%d and heard %d times, want 401 and none", got, *heard)
	}
}

func TestANewKeyHasANewSecret(t *testing.T) {
	f := readFixture(t)
	key := f.Key
	keyed := &Keyed{Keys: func() []string { return []string{key} }}
	first := keyed.current()
	key = f.Key[:len(f.Key)-1] + "X"
	second := keyed.current()
	if len(first) != 1 || len(second) != 1 || first[0] == second[0] || first[0] != f.SecretByThirdTool {
		t.Fatalf("the secret did not follow the key: %v then %v", first, second)
	}
}

func TestAHookSignedForOneCameraIsTakenWhereSeveralAreHeldAndATooOldOneSaysTime(t *testing.T) {
	f := readFixture(t)
	at, _ := time.Parse(TimestampFormat, f.Timestamp)
	h, heard := handler([]string{otherKey, f.Key, "mhk_ZyXwVuTs9876_ZYXWVUTSRQponmlkjihg0123456789ab"}, at)
	if got := send(h, http.MethodPost, Path, []byte(f.Body), f.Timestamp, f.Signature); got != http.StatusNoContent || *heard != 1 {
		t.Fatalf("%d and heard %d times, want 204 and once", got, *heard)
	}
	var log bytes.Buffer
	late := &Handler{Keys: &Keyed{Keys: func() []string { return []string{otherKey, f.Key} }}, Heard: func() { t.Fatal("a late hook was heard") }, Log: slog.New(slog.NewTextHandler(&log, nil)), Now: func() time.Time { return at.Add(Tolerance + time.Second) }}
	if got := send(late, http.MethodPost, Path, []byte(f.Body), f.Timestamp, f.Signature); got != http.StatusUnauthorized || !strings.Contains(log.String(), "why=time") {
		t.Fatalf("%d, log %q: want 401 for its time", got, log.String())
	}
}
