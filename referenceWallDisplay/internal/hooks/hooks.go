// Package hooks is the server's hook as the display takes it (docs/design.md HW-7): the secret worked out
// from the display's key, the check of a hook's signature and its time, and the listener that takes it on
// one port. A hook carries no authority. One that passes only says that the loop should read its state,
// and everything the display then shows comes from that read. The reference reader takes the hook the
// same way, in a module of its own: the two share no code.
package hooks

import (
	"crypto/hkdf"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"strconv"
	"sync"
	"time"
)

// Info is the label that binds the secret to signing hooks, version 1.
const Info = "makerhome.hookSigning.v1"

// The headers a hook carries: when it was signed, and the signature.
const (
	TimestampHeader = "MH-Timestamp"
	SignatureHeader = "MH-Signature"
)

// TimestampFormat is how the time is written: UTC, ISO 8601, to the second.
const TimestampFormat = "2006-01-02T15:04:05Z"

// Tolerance is how far a hook's time may be from the display's own clock, either way.
const Tolerance = 300 * time.Second

// Path is the one path the display takes a hook at, on its own port: the server's call to the display, not
// the display's to the server.
const Path = "/hook"

// The listener's limits: the body and the headers, the time a request has to arrive and its answer to
// leave, and how many are served at once.
const (
	bodyAtMost    = 16 << 10
	headersAtMost = 8 << 10
	eachWay       = 5 * time.Second
	atOnce        = 8
)

// Why a hook is refused, as the log says it.
const (
	RefusedSignature       = "signature"
	RefusedTime            = "time"
	RefusedInvalidArgument = "invalidArgument"
	RefusedNoKey           = "noKey"
)

// ErrRefused is a hook that failed its check. Its text is the reason, one of the Refused words.
type ErrRefused struct{ Why string }

func (e *ErrRefused) Error() string { return "the hook is refused: " + e.Why }

// Secret is the signing secret of a key: HKDF with SHA-256 over the key's whole text, no salt and the
// label Info, 32 bytes written as 64 lower-case hexadecimal characters. Those characters, as text, are the
// HMAC key of a hook's signature.
func Secret(key string) (string, error) {
	derived, err := hkdf.Key(sha256.New, []byte(key), nil, Info, 32)
	if err != nil {
		return "", fmt.Errorf("working out the hook's secret: %w", err)
	}
	return hex.EncodeToString(derived), nil
}

// Sign is the signature of a hook: the lower-case hexadecimal HMAC-SHA-256, keyed with the secret's
// text, of the time, a full stop and the body.
func Sign(secret, timestamp string, body []byte) string {
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(timestamp + "."))
	mac.Write(body)
	return hex.EncodeToString(mac.Sum(nil))
}

// Check says whether a hook is the server's and fresh: its signature, compared in constant time, and its
// time within Tolerance of now. It answers nil, or an *ErrRefused.
func Check(secret, timestamp, signature string, body []byte, now time.Time) error {
	sent, err := hex.DecodeString(signature)
	if err != nil || len(sent) != sha256.Size {
		return &ErrRefused{Why: RefusedSignature}
	}
	want, _ := hex.DecodeString(Sign(secret, timestamp, body))
	if !hmac.Equal(sent, want) {
		return &ErrRefused{Why: RefusedSignature}
	}
	at, err := time.Parse(TimestampFormat, timestamp)
	if err != nil {
		return &ErrRefused{Why: RefusedInvalidArgument}
	}
	if gap := now.Sub(at); gap > Tolerance || gap < -Tolerance {
		return &ErrRefused{Why: RefusedTime}
	}
	return nil
}

// Keyed keeps the secret of the key the display holds now, in memory alone, worked out again whenever the
// key changes. Key answers the key, or false where the display holds none.
type Keyed struct {
	Key func() (string, bool)

	mu     sync.Mutex
	key    string
	secret string
}

// current is the secret of the key held now, and false where there is none.
func (k *Keyed) current() (string, bool) {
	key, ok := k.Key()
	if !ok || key == "" {
		return "", false
	}
	k.mu.Lock()
	defer k.mu.Unlock()
	if key != k.key {
		secret, err := Secret(key)
		if err != nil {
			return "", false
		}
		k.key, k.secret = key, secret
	}
	return k.secret, true
}

// Handler takes hooks: POST Path alone, another path 404 and another method 405, a body of bodyAtMost at
// most. A hook that passes is answered 204 and then calls Heard; one that fails is answered 401 and does
// nothing. Neither reads a field of the body, and the log never holds a body, a signature or the secret.
type Handler struct {
	Keys  *Keyed
	Heard func()
	Log   *slog.Logger
	Now   func() time.Time
}

func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.URL.Path != Path {
		http.NotFound(w, r)
		return
	}
	if r.Method != http.MethodPost {
		w.Header().Set("Allow", http.MethodPost)
		w.WriteHeader(http.StatusMethodNotAllowed)
		return
	}
	body, err := io.ReadAll(http.MaxBytesReader(w, r.Body, bodyAtMost))
	if err != nil {
		h.refuse(w, RefusedInvalidArgument)
		return
	}
	secret, ok := h.Keys.current()
	if !ok {
		h.refuse(w, RefusedNoKey)
		return
	}
	now := time.Now
	if h.Now != nil {
		now = h.Now
	}
	var refused *ErrRefused
	if err := Check(secret, r.Header.Get(TimestampHeader), r.Header.Get(SignatureHeader), body, now()); errors.As(err, &refused) {
		h.refuse(w, refused.Why)
		return
	}
	w.WriteHeader(http.StatusNoContent)
	h.Log.Info("the server's hook was heard, and the state is read")
	h.Heard()
}

func (h *Handler) refuse(w http.ResponseWriter, why string) {
	h.Log.Info("a hook was refused", "why", why)
	w.WriteHeader(http.StatusUnauthorized)
}

// Server is the listener's HTTP server for a handler: no connection kept open, and each way held to
// eachWay.
func Server(handler http.Handler) *http.Server {
	server := &http.Server{
		Handler:           handler,
		ReadTimeout:       eachWay,
		ReadHeaderTimeout: eachWay,
		WriteTimeout:      eachWay,
		MaxHeaderBytes:    headersAtMost,
	}
	server.SetKeepAlivesEnabled(false)
	return server
}

// Listen is the listener that takes hooks on a port of every address of the device, serving atOnce at
// most. Port 0 is no port, and it then answers nil.
func Listen(port int) (net.Listener, error) {
	if port == 0 {
		return nil, nil
	}
	listener, err := net.Listen("tcp", ":"+strconv.Itoa(port))
	if err != nil {
		return nil, fmt.Errorf("listening for the server's hook on port %d: %w", port, err)
	}
	return Limited(listener, atOnce), nil
}

// Limited is a listener that holds at most n connections open at once: one more waits for one to close.
func Limited(listener net.Listener, n int) net.Listener {
	return &limited{Listener: listener, slots: make(chan struct{}, n)}
}

type limited struct {
	net.Listener
	slots chan struct{}
}

func (l *limited) Accept() (net.Conn, error) {
	l.slots <- struct{}{}
	conn, err := l.Listener.Accept()
	if err != nil {
		<-l.slots
		return nil, err
	}
	return &released{Conn: conn, release: func() { <-l.slots }}, nil
}

type released struct {
	net.Conn
	once    sync.Once
	release func()
}

func (r *released) Close() error {
	err := r.Conn.Close()
	r.once.Do(r.release)
	return err
}
