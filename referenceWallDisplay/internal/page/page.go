// Package page serves the wall display's page to the kiosk browser on the same device: on the loopback
// address alone, to a request that names the program's own address as its Host, GET and HEAD only, and
// only the program's own paths. Every answer carries the same headers, which allow nothing inline,
// nothing from another host, no form and no frame.
package page

import (
	"embed"
	"log/slog"
	"net"
	"net/http"
	"strconv"
	"strings"
)

//go:embed assets
var assets embed.FS

// The headers every answer carries.
var headers = map[string]string{
	"Content-Security-Policy": "default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
	"Referrer-Policy":         "no-referrer",
	"X-Content-Type-Options":  "nosniff",
	"Cache-Control":           "no-store",
}

// The files built into the program, by their path, with their type.
var files = map[string]string{
	"/assets/page.css": "text/css; charset=utf-8",
	"/assets/page.js":  "text/javascript; charset=utf-8",
	"/assets/fonts/manrope-latin-wght-normal.woff2": "font/woff2",
}

// Drawer is what draws the page: the whole current screen, and a number that rises whenever it would
// draw something else.
type Drawer interface {
	Draw() ([]byte, uint64, error)
	Version() uint64
	// Picture is a picture the page shows, by its address on the page: its type and bytes, and whether
	// it is held.
	Picture(path string) (string, []byte, bool)
}

// Listen opens the page's listener, on the loopback address alone.
func Listen(port int) (net.Listener, error) {
	return net.Listen("tcp", net.JoinHostPort("127.0.0.1", strconv.Itoa(port)))
}

// Handler serves the page for the program listening on port.
func Handler(drawer Drawer, port int, log *slog.Logger) http.Handler {
	own := []string{"127.0.0.1:" + strconv.Itoa(port), "localhost:" + strconv.Itoa(port)}
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		for name, value := range headers {
			w.Header().Set(name, value)
		}
		// A page of another site that a name pointed at the loopback address is refused.
		if !strings.EqualFold(r.Host, own[0]) && !strings.EqualFold(r.Host, own[1]) {
			http.Error(w, "Misdirected request", http.StatusMisdirectedRequest)
			return
		}
		_, isFile := files[r.URL.Path]
		isPicture := strings.HasPrefix(r.URL.Path, "/pictures/") || strings.HasPrefix(r.URL.Path, "/logo/")
		if r.URL.Path != "/" && r.URL.Path != "/version" && !isFile && !isPicture {
			http.NotFound(w, r)
			return
		}
		if r.Method != http.MethodGet && r.Method != http.MethodHead {
			w.Header().Set("Allow", "GET, HEAD")
			http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
			return
		}
		switch {
		case r.URL.Path == "/":
			page, _, err := drawer.Draw()
			if err != nil {
				log.Error("the page could not be drawn", "error", err)
				http.Error(w, "The page could not be drawn", http.StatusInternalServerError)
				return
			}
			w.Header().Set("Content-Type", "text/html; charset=utf-8")
			_, _ = w.Write(page)
		case r.URL.Path == "/version":
			w.Header().Set("Content-Type", "text/plain; charset=utf-8")
			_, _ = w.Write([]byte(strconv.FormatUint(drawer.Version(), 10)))
		case isPicture:
			kind, body, held := drawer.Picture(r.URL.Path)
			if !held {
				http.NotFound(w, r)
				return
			}
			w.Header().Set("Content-Type", kind)
			_, _ = w.Write(body)
		default:
			body, err := assets.ReadFile(strings.TrimPrefix(r.URL.Path, "/"))
			if err != nil {
				http.NotFound(w, r)
				return
			}
			w.Header().Set("Content-Type", files[r.URL.Path])
			_, _ = w.Write(body)
		}
	})
}
