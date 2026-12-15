// Package settings reads the camera barcode reader's own settings, a JSON file that holds no secret and nothing
// about any camera: what a camera is and does is its hardware's settings on the server. Settings that
// would not work are refused before anything is opened.
package settings

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"strings"

	"makerhome/referenceRTSPBarcodeReader/internal/server"
)

// DefaultHookPort is the port the program takes the server's hook on where the settings name none.
const DefaultHookPort = 8437

// Placeholders the speech command's arguments may carry: the WAV file to write, and the words.
const (
	WavPlaceholder  = "{wav}"
	TextPlaceholder = "{text}"
)

// DefaultSpeechCommand is the speech command where the settings name none.
var DefaultSpeechCommand = []string{"espeak-ng", "-w", WavPlaceholder, TextPlaceholder}

// Settings are what is set on the host.
type Settings struct {
	// Server is the program's server for good, where it is set. Left out, the program takes the server
	// named by the first key it is set up with.
	Server string
	// ServerCertificateFingerprint is the SHA-256 fingerprint of the certificate of the server the
	// settings fix, 64 hexadecimal characters in lower case, which every call to it pins; empty where the
	// trust store checks it. It is given only beside Server.
	ServerCertificateFingerprint string
	// HookPort is the port the program takes the server's hook on, on every address of the host: 8437
	// where the file gives none, and 0 for none, when every camera lives by its heartbeat alone.
	HookPort int
	// SpeechCommand is the program and its arguments that write the words as a WAV file. One argument is
	// {wav} and one is {text}. It is run directly, never through a shell.
	SpeechCommand []string
	// FFmpeg and FFprobe are the programs that read a camera's video, found on the PATH where the file
	// names none.
	FFmpeg  string
	FFprobe string
}

// file is the settings file as it is written. A word it does not know is refused.
type file struct {
	Server        string   `json:"server"`
	Pin           string   `json:"serverCertificateFingerprint"`
	HookPort      *int     `json:"hookPort"`
	SpeechCommand []string `json:"speechCommand"`
	FFmpeg        string   `json:"ffmpeg"`
	FFprobe       string   `json:"ffprobe"`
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
	s := Settings{
		Server:        strings.TrimSpace(f.Server),
		HookPort:      DefaultHookPort,
		SpeechCommand: DefaultSpeechCommand,
		FFmpeg:        "ffmpeg",
		FFprobe:       "ffprobe",
	}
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
	if f.HookPort != nil {
		if *f.HookPort != 0 && (*f.HookPort < 1024 || *f.HookPort > 65535) {
			return Settings{}, errors.New("the settings' hookPort is 0 for none or a number from 1024 to 65535")
		}
		s.HookPort = *f.HookPort
	}
	if f.SpeechCommand != nil {
		if err := speechCommand(f.SpeechCommand); err != nil {
			return Settings{}, err
		}
		s.SpeechCommand = f.SpeechCommand
	}
	for _, program := range []struct {
		name  string
		given string
		into  *string
	}{{"ffmpeg", f.FFmpeg, &s.FFmpeg}, {"ffprobe", f.FFprobe, &s.FFprobe}} {
		if program.given == "" {
			continue
		}
		if strings.TrimSpace(program.given) != program.given {
			return Settings{}, fmt.Errorf("the settings' %s is a program's name or path, with no space around it", program.name)
		}
		*program.into = program.given
	}
	return s, nil
}

// speechCommand checks a speech command: a program and its arguments, {wav} and {text} each one whole
// argument, once, and never the program.
func speechCommand(command []string) error {
	if len(command) < 3 || strings.TrimSpace(command[0]) == "" {
		return errors.New("the settings' speechCommand is a program and its arguments, with {wav} and {text} among them")
	}
	count := map[string]int{}
	for i, part := range command {
		if part == WavPlaceholder || part == TextPlaceholder {
			if i == 0 {
				return errors.New("the settings' speechCommand begins with the program, not {wav} or {text}")
			}
			count[part]++
		}
	}
	if count[WavPlaceholder] != 1 || count[TextPlaceholder] != 1 {
		return errors.New("the settings' speechCommand has {wav} once and {text} once, each a whole argument")
	}
	return nil
}
