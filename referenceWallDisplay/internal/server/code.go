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

// setUpForm is the whole form of a set-up code, as the server makes it: mhs_ and 12 capitals and
// digits, with 0, 1, I, L, O and U left out.
var setUpForm = regexp.MustCompile(`^mhs_[2-9A-HJKMNP-TV-Z]{12}$`)

// ErrNotACode is a line that is not a set-up code in either of its forms.
var ErrNotACode = errors.New("that is not a set-up code")

// ReadCode reads a set-up code as it is typed: the code alone, or the code, one space and the address
// of the server that made it, as ServerAddress has it. It answers the code and the address, which is
// empty where the line carries none.
func ReadCode(line string) (code, server string, err error) {
	code, server, carries := strings.Cut(line, " ")
	if !setUpForm.MatchString(code) {
		return "", "", ErrNotACode
	}
	if !carries {
		return code, "", nil
	}
	if _, err := ServerAddress(server); err != nil {
		return "", "", ErrNotACode
	}
	return code, server, nil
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
