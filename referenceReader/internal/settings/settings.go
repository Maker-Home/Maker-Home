// Package settings reads the reader's settings file. The file says which server to call and what is
// fitted to this Pi. It holds no secret: the key is in a file of its own.
//
// The reader's own settings are read here. Each input, output and latch is a block that names its
// type, and the plugin of that type reads and checks the rest of its block. A file written with kind
// in place of type is still read. Every problem in the file,
// the reader's and the plugins', is reported together.
package settings

import (
	"encoding/json"
	"fmt"
	"os"
	"regexp"
	"strings"

	"makerhome/referenceReader/plugins"
)

// Settings is the whole file, read and checked.
type Settings struct {
	// Server is the server's address, beginning https://, which fixes the reader's server: an address
	// a scanned key carries never changes it. It is empty where the settings give none, and the reader
	// then takes the server named by the first key it is set up with.
	Server string
	// ServerCertificateFingerprint is the SHA-256 fingerprint of the certificate of the server the
	// settings fix, 64 hexadecimal characters in lower case, which every call to that server pins; empty
	// where the trust store checks it. It is given only beside Server. A server taken from a scan stands
	// over both, with the fingerprint the scan carried.
	ServerCertificateFingerprint string
	// KeyFile is the file that holds the reader's key and nothing else.
	KeyFile string
	// Device is the id of the device the reader guards. It is empty for a reader at a door.
	Device  string
	Inputs  []Part[plugins.MakeInput]
	Latch   Part[plugins.MakeLatch]
	Outputs []Part[plugins.MakeOutput]
	Timing  Timing
	// HookPort is the port the reader takes the server's hook on, on every address of the Pi: 8437 where
	// the file gives none, and 0 for none, when the reader lives by its heartbeat alone.
	HookPort int
}

// Part is one block of the settings, read by its plugin and ready to be made.
type Part[M any] struct {
	Type string
	Make M
}

// file is the settings file as it is written. The blocks are left for their plugins. setUpLink is read
// and not used: the reader no longer shows a code of its own, and a settings file that still names it
// is read as it is, so a reader's file doesn't need changing.
type file struct {
	Server    string            `json:"server"`
	Pin       string            `json:"serverCertificateFingerprint"`
	KeyFile   string            `json:"keyFile"`
	Device    string            `json:"device"`
	SetUpLink string            `json:"setUpLink"`
	Inputs    []json.RawMessage `json:"inputs"`
	Latch     json.RawMessage   `json:"latch"`
	Outputs   []json.RawMessage `json:"outputs"`
	Timing    Timing            `json:"timing"`
	HookPort  *int              `json:"hookPort"`
}

// fingerprintForm is the SHA-256 fingerprint of a certificate: 64 hexadecimal characters.
var fingerprintForm = regexp.MustCompile(`^[0-9A-Fa-f]{64}$`)

// DefaultHookPort is the port the reader takes the server's hook on where the settings give none.
const DefaultHookPort = 8437

// LongestCallTimeout is the longest callTimeout, in seconds. The loop tells the service manager's
// watchdog it is alive before each call, so one call must end well within the watchdog's 30 seconds.
const LongestCallTimeout = 20

// Timing is how long things take, in seconds. A value left out takes the default.
type Timing struct {
	Heartbeat   int `json:"heartbeat"`
	Misses      int `json:"misses"`
	RefusedFor  int `json:"refusedFor"`
	RepeatGuard int `json:"repeatGuard"`
	KeyCheck    int `json:"keyCheck"`
	CallTimeout int `json:"callTimeout"`
	OpenFor     int `json:"openFor"`
	// UpdateCheck is how often the reader asks the server which version to run.
	UpdateCheck int `json:"updateCheck"`
}

// Read reads and checks the settings file.
func Read(path string) (Settings, error) {
	opened, err := os.Open(path)
	if err != nil {
		return Settings{}, fmt.Errorf("opening the settings: %w", err)
	}
	defer opened.Close()
	decoder := json.NewDecoder(opened)
	decoder.DisallowUnknownFields()
	var f file
	if err := decoder.Decode(&f); err != nil {
		return Settings{}, fmt.Errorf("reading the settings in %s: %w", path, err)
	}
	s, problems := f.read()
	if err := problems.Err(); err != nil {
		return Settings{}, fmt.Errorf("the settings in %s: %w", path, err)
	}
	return s, nil
}

func (f file) read() (Settings, plugins.Problems) {
	s := Settings{Server: f.Server, ServerCertificateFingerprint: strings.ToLower(f.Pin), KeyFile: f.KeyFile, Device: f.Device, Timing: f.Timing.withDefaults(), HookPort: DefaultHookPort}
	if f.HookPort != nil {
		s.HookPort = *f.HookPort
	}
	problems := plugins.Problems(plugins.Faults())
	if f.Server != "" && !strings.HasPrefix(f.Server, "https://") {
		problems.Add("server must begin https://")
	}
	if f.Pin != "" && !fingerprintForm.MatchString(f.Pin) {
		problems.Add("serverCertificateFingerprint is 64 hexadecimal characters, the SHA-256 of the server's certificate")
	}
	if f.Pin != "" && f.Server == "" {
		problems.Add("serverCertificateFingerprint is given only beside server")
	}
	if f.KeyFile == "" {
		problems.Add("keyFile is missing")
	}
	if s.HookPort != 0 && (s.HookPort < 1024 || s.HookPort > 65535) {
		problems.Add("hookPort is %d, and must be 0 for none or from 1024 to 65535", s.HookPort)
	}
	if len(f.Inputs) == 0 {
		problems.Add("there is no input")
	}
	if s.Timing.CallTimeout > LongestCallTimeout {
		problems.Add("timing.callTimeout is %d seconds, and must be at most %d, so that one call always ends well within the 30 seconds the service manager's watchdog gives the reader", s.Timing.CallTimeout, LongestCallTimeout)
	}
	for _, raw := range f.Inputs {
		if part, ok := read("input", raw, plugins.FindInput, &problems); ok {
			s.Inputs = append(s.Inputs, part)
		}
	}
	if part, ok := read("latch", f.Latch, plugins.FindLatch, &problems); ok {
		s.Latch = part
	}
	for _, raw := range f.Outputs {
		if part, ok := read("output", raw, plugins.FindOutput, &problems); ok {
			s.Outputs = append(s.Outputs, part)
		}
	}
	return s, problems
}

// read hands one block to the plugin of its type. A problem is added to problems in words that say
// which block it is in.
func read[R ~func(plugins.Block) (M, error), M any](what string, raw json.RawMessage, find func(string) (R, error), problems *plugins.Problems) (Part[M], bool) {
	block, err := plugins.ParseBlock(raw)
	if err != nil {
		problems.AddFrom("the "+what, err)
		return Part[M]{}, false
	}
	readBlock, err := find(block.Type)
	if err != nil {
		problems.Add("%v", err)
		return Part[M]{}, false
	}
	made, err := readBlock(block)
	if err != nil {
		problems.AddFrom("the "+what+" "+block.Type, err)
		return Part[M]{}, false
	}
	return Part[M]{Type: block.Type, Make: made}, true
}

func (t Timing) withDefaults() Timing {
	set := func(value *int, fallback int) {
		if *value <= 0 {
			*value = fallback
		}
	}
	set(&t.Heartbeat, 60)
	set(&t.Misses, 2)
	set(&t.RefusedFor, 5)
	set(&t.RepeatGuard, 2)
	set(&t.KeyCheck, 10)
	set(&t.CallTimeout, 5)
	set(&t.OpenFor, 5)
	set(&t.UpdateCheck, 300)
	return t
}
