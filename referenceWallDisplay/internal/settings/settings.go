// Package settings reads the wall display's own settings, a JSON file that holds no secret. Settings
// that would not work are refused before anything is opened.
package settings

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"

	"makerhome/referenceWallDisplay/internal/server"
)

// DefaultPort is the port the page is served on where the settings name none.
const DefaultPort = 8480

// DefaultHookPort is the port the display takes the server's hook on where the settings name none.
const DefaultHookPort = 8437

// Settings are what is set on the device.
type Settings struct {
	// Server is the display's server for good, where it is set. Left out, the display takes the
	// server named by the first key it is set up with.
	Server string
	// ServerCertificateFingerprint is the SHA-256 fingerprint of the certificate of the server the
	// settings fix, 64 hexadecimal characters in lower case, which every call to it pins; empty where the
	// trust store checks it. It is given only beside Server.
	ServerCertificateFingerprint string
	// Port is the port on the loopback address that the page is served on.
	Port int
	// HookPort is the port the display takes the server's hook on, on every address of the device: 8437
	// where the file gives none, and 0 for none, when the display lives by its heartbeat alone.
	HookPort int
	// Site is the website's address, with no slash at its end, where its pages are shown: a screen of
	// the site, Sign an agreement among them, is its hardware page. Empty where it is not set.
	Site string
}

// file is the settings file as it is written. A word it does not know is refused.
type file struct {
	Server   string `json:"server"`
	Pin      string `json:"serverCertificateFingerprint"`
	Port     *int   `json:"port"`
	HookPort *int   `json:"hookPort"`
	Site     string `json:"site"`
}

// Read reads and checks the settings file at path.
func Read(path string) (Settings, error) {
	text, err := os.ReadFile(path)
	if err != nil {
		return Settings{}, fmt.Errorf("reading the settings: %w", err)
	}
	decoder := json.NewDecoder(bytes.NewReader(text))
	decoder.DisallowUnknownFields()
	var f file
	if err := decoder.Decode(&f); err != nil {
		return Settings{}, fmt.Errorf("reading the settings in %s: %w", path, err)
	}
	if decoder.More() {
		return Settings{}, fmt.Errorf("reading the settings in %s: there is more after the settings", path)
	}
	s := Settings{Server: strings.TrimSpace(f.Server), Port: DefaultPort, HookPort: DefaultHookPort}
	if s.Server != "" {
		if _, err := server.ServerAddress(s.Server); err != nil {
			return Settings{}, fmt.Errorf("the settings' server cannot be used: %w", err)
		}
	}
	if pin := strings.TrimSpace(f.Pin); pin != "" {
		if s.Server == "" {
			return Settings{}, errors.New("the settings' serverCertificateFingerprint is given only beside server")
		}
		read, err := server.Fingerprint(pin)
		if err != nil {
			return Settings{}, fmt.Errorf("the settings' serverCertificateFingerprint is the SHA-256 of the server's certificate: %w", err)
		}
		s.ServerCertificateFingerprint = read
	}
	if site := strings.TrimSpace(f.Site); site != "" {
		if _, err := server.ServerAddress(site); err != nil {
			return Settings{}, fmt.Errorf("the settings' site is the website's address, such as https://members.example.org: %w", err)
		}
		s.Site = strings.TrimRight(site, "/")
	}
	if f.Port != nil {
		if *f.Port < 1 || *f.Port > 65535 {
			return Settings{}, errors.New("the settings' port is a number from 1 to 65535")
		}
		s.Port = *f.Port
	}
	if f.HookPort != nil {
		if *f.HookPort != 0 && (*f.HookPort < 1024 || *f.HookPort > 65535) {
			return Settings{}, errors.New("the settings' hookPort is 0 for none or a number from 1024 to 65535")
		}
		s.HookPort = *f.HookPort
	}
	if s.HookPort != 0 && s.HookPort == s.Port {
		return Settings{}, errors.New("the settings' hookPort and port are two different ports")
	}
	return s, nil
}
