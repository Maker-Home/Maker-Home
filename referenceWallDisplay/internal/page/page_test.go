package page_test

import (
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"makerhome/referenceWallDisplay/internal/page"
)

// drawer draws a fixed page at a version a test sets.
type drawer struct{ version uint64 }

func (d *drawer) Draw() ([]byte, uint64, error) {
	return []byte("<!doctype html><title>Wall display</title>"), d.version, nil
}

func (d *drawer) Version() uint64 { return d.version }

func (d *drawer) Picture(path string) (string, []byte, bool) {
	if path == "/pictures/Kq7mZx2NvR9tLb4WpY8sHd" {
		return "image/png", []byte("png"), true
	}
	return "", nil, false
}

const port = 8480

func ask(t *testing.T, handler http.Handler, method, host, path string) *http.Response {
	t.Helper()
	request := httptest.NewRequest(method, "http://"+host+path, nil)
	request.Host = host
	recorder := httptest.NewRecorder()
	handler.ServeHTTP(recorder, request)
	return recorder.Result()
}

func handler(d *drawer) http.Handler {
	return page.Handler(d, port, slog.New(slog.DiscardHandler))
}

func body(t *testing.T, response *http.Response) string {
	t.Helper()
	text, err := io.ReadAll(response.Body)
	if err != nil {
		t.Fatal(err)
	}
	return string(text)
}

func TestEveryAnswerCarriesTheHeaders(t *testing.T) {
	h := handler(&drawer{})
	for _, each := range []struct{ method, host, path string }{
		{"GET", "127.0.0.1:8480", "/"},
		{"HEAD", "localhost:8480", "/"},
		{"GET", "127.0.0.1:8480", "/version"},
		{"GET", "127.0.0.1:8480", "/assets/page.js"},
		{"GET", "127.0.0.1:8480", "/assets/page.css"},
		{"GET", "127.0.0.1:8480", "/elsewhere"},
		{"POST", "127.0.0.1:8480", "/"},
		{"GET", "rebound.example.org:8480", "/"},
	} {
		response := ask(t, h, each.method, each.host, each.path)
		for name, value := range map[string]string{
			"Content-Security-Policy": "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
			"Referrer-Policy":         "no-referrer",
			"X-Content-Type-Options":  "nosniff",
			"Cache-Control":           "no-store",
		} {
			if got := response.Header.Get(name); got != value {
				t.Errorf("%s %s %s: %s is %q", each.method, each.host, each.path, name, got)
			}
		}
	}
}

func TestOwnPathsAreServed(t *testing.T) {
	h := handler(&drawer{version: 7})
	for path, want := range map[string]string{"/": "text/html; charset=utf-8", "/version": "text/plain; charset=utf-8", "/assets/page.js": "text/javascript; charset=utf-8", "/assets/page.css": "text/css; charset=utf-8"} {
		response := ask(t, h, "GET", "127.0.0.1:8480", path)
		if response.StatusCode != http.StatusOK || response.Header.Get("Content-Type") != want {
			t.Errorf("%s answered %d %q", path, response.StatusCode, response.Header.Get("Content-Type"))
		}
	}
	if got := body(t, ask(t, h, "GET", "127.0.0.1:8480", "/version")); got != "7" {
		t.Errorf("/version answered %q", got)
	}
	if got := body(t, ask(t, h, "GET", "LOCALHOST:8480", "/")); !strings.Contains(got, "Wall display") {
		t.Errorf("/ answered %q", got)
	}
}

func TestAnotherHostIsMisdirected(t *testing.T) {
	h := handler(&drawer{})
	for _, host := range []string{"rebound.example.org:8480", "127.0.0.1:9999", "localhost", "127.0.0.1", "192.0.2.5:8480", "[::1]:8480"} {
		if response := ask(t, h, "GET", host, "/"); response.StatusCode != http.StatusMisdirectedRequest {
			t.Errorf("%s answered %d", host, response.StatusCode)
		}
	}
}

func TestAnotherPathIsNotFound(t *testing.T) {
	h := handler(&drawer{})
	for _, path := range []string{"/index.html", "/assets/", "/assets/other.js", "/version/", "/api/v1/presences", "/assets/../version"} {
		if response := ask(t, h, "GET", "127.0.0.1:8480", path); response.StatusCode != http.StatusNotFound {
			t.Errorf("%s answered %d", path, response.StatusCode)
		}
	}
}

func TestOnlyGetAndHeadAreServed(t *testing.T) {
	h := handler(&drawer{})
	for _, method := range []string{"POST", "PUT", "DELETE", "OPTIONS", "PATCH"} {
		response := ask(t, h, method, "127.0.0.1:8480", "/")
		if response.StatusCode != http.StatusMethodNotAllowed || response.Header.Get("Allow") != "GET, HEAD" {
			t.Errorf("%s answered %d", method, response.StatusCode)
		}
	}
}

func TestTheVersionFollowsTheDrawer(t *testing.T) {
	d := &drawer{version: 1}
	h := handler(d)
	first := body(t, ask(t, h, "GET", "127.0.0.1:8480", "/version"))
	d.version = 2
	if second := body(t, ask(t, h, "GET", "127.0.0.1:8480", "/version")); second == first {
		t.Error("the version did not change")
	}
}

func TestTheListenerIsOnTheLoopbackAddressAlone(t *testing.T) {
	listener, err := page.Listen(0)
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()
	address := listener.Addr().(*net.TCPAddr)
	if !address.IP.Equal(net.IPv4(127, 0, 0, 1)) {
		t.Fatalf("listens on %v", address)
	}
}

func TestTheScriptHasNoInlineHandlerAndAsksOnlyItsOwnVersion(t *testing.T) {
	script := body(t, ask(t, handler(&drawer{}), "GET", "127.0.0.1:8480", "/assets/page.js"))
	for _, want := range []string{`fetch("/version"`, "5000", "300000", "location.reload()", "[data-names]", "Not updated since"} {
		if !strings.Contains(script, want) {
			t.Errorf("the script lacks %q", want)
		}
	}
	for _, unwanted := range []string{"http://", "https://", "eval(", "innerHTML", "MH-Integration-Key"} {
		if strings.Contains(script, unwanted) {
			t.Errorf("the script holds %q", unwanted)
		}
	}
}

func TestTheScriptClearsNamesOnAClockOfItsOwn(t *testing.T) {
	script := body(t, ask(t, handler(&drawer{}), "GET", "127.0.0.1:8480", "/assets/page.js"))
	if !strings.Contains(script, "setInterval(clear, 5000)") {
		t.Error("the clear does not run on an interval of its own")
	}
	if strings.Contains(script, ".then(clear)") || strings.Contains(script, ".finally(clear)") {
		t.Error("the clear waits for an ask to settle")
	}
	if !strings.Contains(script, "AbortSignal.timeout(4000)") {
		t.Error("an ask is never given up")
	}
}
