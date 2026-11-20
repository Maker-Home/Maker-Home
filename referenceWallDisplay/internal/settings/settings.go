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
	"unicode/utf8"

	"makerhome/referenceWallDisplay/internal/server"
)

// DefaultPort is the port the page is served on where the settings name none.
const DefaultPort = 8480

// Settings are what is set on the device.
type Settings struct {
	// Server is the display's server for good, where it is set. Left out, the display takes the
	// server named by the first set-up code it is set up with.
	Server string
	// Port is the port on the loopback address that the page is served on.
	Port int
	// OrganizationName is the heading bar's words, where it is set; the hardware's name otherwise.
	OrganizationName string
}

// file is the settings file as it is written. A word it does not know is refused.
type file struct {
	Server           string `json:"server"`
	Port             *int   `json:"port"`
	OrganizationName string `json:"organizationName"`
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
	s := Settings{Server: strings.TrimSpace(f.Server), Port: DefaultPort, OrganizationName: strings.TrimSpace(f.OrganizationName)}
	if s.Server != "" {
		if _, err := server.ServerAddress(s.Server); err != nil {
			return Settings{}, fmt.Errorf("the settings' server cannot be used: %w", err)
		}
	}
	if f.Port != nil {
		if *f.Port < 1 || *f.Port > 65535 {
			return Settings{}, errors.New("the settings' port is a number from 1 to 65535")
		}
		s.Port = *f.Port
	}
	if utf8.RuneCountInString(s.OrganizationName) > 100 || server.Clean(s.OrganizationName) != s.OrganizationName {
		return Settings{}, errors.New("the settings' organizationName is one line of at most 100 characters")
	}
	return s, nil
}
