package accesscheck

import (
	"context"
	"crypto/sha256"
	"crypto/subtle"
	"crypto/tls"
	"crypto/x509"
	"encoding/hex"
	"errors"
	"net/http"
	"sync"
)

// Pinning the server's certificate (docs/design.md HW-4). A reader set up by a key that carried the
// fingerprint of its server's certificate pins it: a call to that server trusts the certificate whose
// SHA-256 is that fingerprint, and nothing else about it is checked, not its name, its dates or who
// signed it. This is the pattern Go's crypto/tls documents for a certificate checked by the program
// itself: the default check is turned off for that connection alone, and VerifyPeerCertificate makes the
// program's own. A call with no fingerprint is checked against the trust store, as Go checks it by
// default.

// errNotPinned is a server whose certificate is not the one the reader pins. It is read as
// core.ErrNotTrusted.
var errNotPinned = errors.New("the server's certificate is not the one pinned")

// pinKey is the key a call's fingerprint travels under in its request's context, to Transport.
type pinKey struct{}

// withPin is a context whose calls pin the fingerprint, or the context as it is for none.
func withPin(ctx context.Context, fingerprint string) context.Context {
	if fingerprint == "" {
		return ctx
	}
	return context.WithValue(ctx, pinKey{}, fingerprint)
}

// pinOf is the fingerprint a request's context pins, and empty for none.
func pinOf(ctx context.Context) string {
	fingerprint, _ := ctx.Value(pinKey{}).(string)
	return fingerprint
}

// Transport is the reader's HTTPS transport: Go's default one, which checks the server's certificate
// against the trust store, for a call that pins nothing, and for a call that pins a fingerprint a copy of
// it whose connections trust only the certificate of that fingerprint. Each fingerprint's copy is made
// once and kept, so its connections are kept open as the default one's are. Its zero value is ready.
type Transport struct {
	mu     sync.Mutex
	pinned map[string]*http.Transport
}

// RoundTrip sends one request over the transport its context's fingerprint names.
func (t *Transport) RoundTrip(request *http.Request) (*http.Response, error) {
	fingerprint := pinOf(request.Context())
	if fingerprint == "" {
		return http.DefaultTransport.RoundTrip(request)
	}
	return t.pinning(fingerprint).RoundTrip(request)
}

// pinning is the transport that pins a fingerprint, made the first time it is asked.
func (t *Transport) pinning(fingerprint string) *http.Transport {
	t.mu.Lock()
	defer t.mu.Unlock()
	if made, ok := t.pinned[fingerprint]; ok {
		return made
	}
	made := http.DefaultTransport.(*http.Transport).Clone()
	made.TLSClientConfig = PinnedTLS(fingerprint)
	if t.pinned == nil {
		t.pinned = map[string]*http.Transport{}
	}
	t.pinned[fingerprint] = made
	return made
}

// PinnedTLS is the TLS setting of a connection that pins a fingerprint, 64 hexadecimal characters: the
// certificate the server presents first is trusted when its SHA-256 is the fingerprint, and refused
// otherwise, as is a fingerprint that cannot be read. The default check of the chain, the name and the
// dates is off for this connection alone, since the fingerprint is the whole trust. No session cache is
// set, so every handshake is a full one and is checked.
func PinnedTLS(fingerprint string) *tls.Config {
	want, err := hex.DecodeString(fingerprint)
	if err != nil || len(want) != sha256.Size {
		want = nil
	}
	return &tls.Config{
		MinVersion:         tls.VersionTLS12,
		InsecureSkipVerify: true,
		VerifyPeerCertificate: func(presented [][]byte, _ [][]*x509.Certificate) error {
			if want == nil || len(presented) == 0 || !samePin(presented[0], want) {
				return errNotPinned
			}
			return nil
		},
	}
}

// samePin says whether a certificate's DER bytes have the SHA-256 given.
func samePin(certificate, want []byte) bool {
	sum := sha256.Sum256(certificate)
	return subtle.ConstantTimeCompare(sum[:], want) == 1
}

// pinHeld checks, after an answer, that a call that pins a fingerprint was answered over a connection
// whose certificate is that one: a guard for a client whose transport is not Transport, which would
// otherwise have checked the trust store alone. An answer that fails it is closed and read as a server
// not trusted.
func (c *Client) pinHeld(response *http.Response) error {
	if c.pin == "" {
		return nil
	}
	want, err := hex.DecodeString(c.pin)
	if err == nil && response.TLS != nil && len(response.TLS.PeerCertificates) > 0 && samePin(response.TLS.PeerCertificates[0].Raw, want) {
		return nil
	}
	_ = response.Body.Close()
	return clockOr(errNotPinned)
}

// Pinned is the client with every call pinning the fingerprint of the server's certificate given, 64
// hexadecimal characters, or checking the trust store where it is empty. The client's HTTP transport
// pins it where it is a Transport; another is refused after the answer, by pinHeld.
func (c *Client) Pinned(fingerprint string) *Client {
	c.pin = fingerprint
	return c
}
