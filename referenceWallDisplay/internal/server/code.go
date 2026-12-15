package server

import (
	"errors"
	"fmt"
	"net"
	"net/url"
	"regexp"
	"strconv"
	"strings"
)

// keyForm is the whole form of an integration key, as the server makes it: mhk_, 12 letters and
// digits, _, and 32 letters and digits.
var keyForm = regexp.MustCompile(`^mhk_[0-9A-Za-z]{12}_[0-9A-Za-z]{32}$`)

// ErrNotAKey is a line that is not a key in either of its forms. It never carries the line.
var ErrNotAKey = errors.New("that is not a key")

// ReadKey reads a key as it is typed: the key alone, or the key, one space and the address of the
// server that showed it, as ServerAddress has it, and after the address, where the server's certificate
// is self-signed, one more space and the certificate's SHA-256 fingerprint, as Fingerprint has it. It is
// the one place a key is told from anything else, by that form alone. It answers the key, the address
// and the fingerprint, each empty where the line carries none.
func ReadKey(line string) (key, server, pin string, err error) {
	key, rest, carries := strings.Cut(line, " ")
	if !keyForm.MatchString(key) {
		return "", "", "", ErrNotAKey
	}
	if !carries {
		return key, "", "", nil
	}
	server, rest, pinned := strings.Cut(rest, " ")
	if _, err := ServerAddress(server); err != nil {
		return "", "", "", ErrNotAKey
	}
	if pinned {
		if pin, err = Fingerprint(rest); err != nil {
			return "", "", "", ErrNotAKey
		}
	}
	return key, server, pin, nil
}

// fingerprintForm is the SHA-256 fingerprint of a certificate as a key is typed with it: 64 hexadecimal
// characters.
var fingerprintForm = regexp.MustCompile(`^[0-9A-Fa-f]{64}$`)

// Fingerprint checks the SHA-256 fingerprint of a server's certificate, as a key is typed with it or the
// settings fix it: 64 hexadecimal characters. It answers the fingerprint in lower case, or an error that
// says what is wrong with it.
func Fingerprint(text string) (string, error) {
	if !fingerprintForm.MatchString(text) {
		return "", errors.New("a certificate's fingerprint is 64 hexadecimal characters")
	}
	return strings.ToLower(text), nil
}

// ServerAddress checks the address of a server: https, a host name or an IP address (IPv4, or IPv6 in
// brackets), and a port or none, with nothing after but one slash. It answers the address as it was
// given, or an error that says what is wrong with it.
func ServerAddress(text string) (string, error) {
	if !strings.HasPrefix(strings.ToLower(text), "https://") {
		return "", errors.New("a server's address begins https://")
	}
	if strings.ContainsAny(text, "?#@ \t\\") {
		return "", errors.New("a server's address has no query, fragment, user or space")
	}
	address, err := url.Parse(text)
	if err != nil {
		return "", fmt.Errorf("reading the server's address: %w", err)
	}
	if address.Opaque != "" || address.User != nil || address.RawQuery != "" || address.ForceQuery || address.Fragment != "" {
		return "", errors.New("a server's address has no query, fragment or user")
	}
	if address.Path != "" && address.Path != "/" || address.RawPath != "" {
		return "", errors.New("a server's address has no path")
	}
	host, port := address.Hostname(), address.Port()
	if strings.HasSuffix(address.Host, ":") {
		return "", errors.New("a server's address gives no port after its colon")
	}
	if port != "" {
		number, err := strconv.Atoi(port)
		if err != nil || number < 1 || number > 65535 || strings.HasPrefix(port, "0") {
			return "", errors.New("a server's port is a number from 1 to 65535")
		}
	}
	if strings.HasPrefix(address.Host, "[") {
		if ip := net.ParseIP(host); ip == nil || !strings.Contains(host, ":") {
			return "", errors.New("only an IPv6 address goes in brackets")
		}
		return text, nil
	}
	if net.ParseIP(host) != nil || hostName(host) {
		return text, nil
	}
	return "", errors.New("a server's host is a name, an IPv4 address, or an IPv6 address in brackets")
}

// hostName says whether a host is a name: labels of letters, digits and hyphens, each 1 to 63 long and
// neither beginning nor ending with a hyphen, at most 253 in all, and the last not all digits.
func hostName(host string) bool {
	if host == "" || len(host) > 253 {
		return false
	}
	labels := strings.Split(host, ".")
	for _, label := range labels {
		if label == "" || len(label) > 63 || label[0] == '-' || label[len(label)-1] == '-' {
			return false
		}
		for _, r := range label {
			if !(r >= 'a' && r <= 'z' || r >= 'A' && r <= 'Z' || r >= '0' && r <= '9' || r == '-') {
				return false
			}
		}
	}
	return strings.Trim(labels[len(labels)-1], "0123456789") != ""
}

// SameServer says whether two addresses name the same server: the same scheme, the same host without
// regard to case, an IP address however it is written, and the same port, 443 where none is given. A
// path is not compared.
func SameServer(a, b string) bool {
	one, ok := serverOf(a)
	other, also := serverOf(b)
	return ok && also && one == other
}

// serverOf is an address's scheme, host and port, made plain to compare.
func serverOf(text string) (string, bool) {
	address, err := url.Parse(strings.TrimSpace(text))
	if err != nil || address.Host == "" {
		return "", false
	}
	scheme, host, port := strings.ToLower(address.Scheme), strings.ToLower(address.Hostname()), address.Port()
	if ip := net.ParseIP(host); ip != nil {
		host = ip.String()
	}
	if port == "" {
		port = map[string]string{"https": "443", "http": "80"}[scheme]
	}
	return scheme + "://" + net.JoinHostPort(host, port), true
}

// WebPageLength is the most characters a web page address has, as the server holds it.
const WebPageLength = 2048

// WebPage checks the address of a web page a screen names: an absolute https address with a host, no user
// or password, no space or control character, at most WebPageLength characters. The server checks the
// same before it keeps one; the display checks again, since what it starts its browser on is never
// taken on trust. It answers the address as it was given, or an error that says what is wrong with it.
func WebPage(text string) (string, error) {
	if len(text) > WebPageLength {
		return "", errors.New("a web page's address is at most 2048 characters")
	}
	for _, r := range text {
		if r <= ' ' || r == 0x7f {
			return "", errors.New("a web page's address has no space or control character")
		}
	}
	address, err := url.Parse(text)
	if err != nil {
		return "", fmt.Errorf("reading the web page's address: %w", err)
	}
	if address.Scheme != "https" || address.Host == "" || address.Opaque != "" {
		return "", errors.New("a web page's address begins https:// and has a host")
	}
	if address.User != nil {
		return "", errors.New("a web page's address has no user or password")
	}
	return text, nil
}

// Origin is the scheme, host and port of an address, with no path: https://example.org or
// https://example.org:8443. It answers empty for an address that has no host.
func Origin(text string) string {
	address, err := url.Parse(text)
	if err != nil || address.Host == "" {
		return ""
	}
	return address.Scheme + "://" + address.Host
}

// Shown is an address as a screen or a fault's line says it: its scheme, host and path, with no query or
// fragment, which may carry a token, and empty for an address that cannot be read.
func Shown(text string) string {
	address, err := url.Parse(text)
	if err != nil || address.Host == "" {
		return ""
	}
	return Clean(address.Scheme + "://" + address.Host + address.EscapedPath())
}
