package main

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io/fs"
	"log/slog"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/wifi"
)

// wireStore gives the loop what the reader keeps in its own folder: the server and key it calls with,
// always as one pair, the server it belongs to, how a scanned key is checked and saved, what is done
// with a key the server refused, and the computer's uptime, by which the first hour is measured. The
// release each state read names is kept in the order given, which the update reads. Every call pins the
// fingerprint kept with its server, where one is.
func wireStore(o *core.Options, h home, k *keys, device string, client *http.Client, order *accesscheck.ReleaseOrder, port *accesscheck.HookPort, log *slog.Logger) {
	o.Connect = func() (core.Checker, error) {
		server, key, pin, err := pair(h, k)
		if err != nil {
			return nil, err
		}
		checker, err := accesscheck.New(server, key, device, version, client)
		if err != nil {
			return nil, err
		}
		return checker.Pinned(pin).Keeping(order).Hooking(port), nil
	}
	o.Server = h.server
	o.ServerPin = h.pin
	o.TakeKey = accesscheck.Keys{Device: device, Version: version, HTTP: client}
	o.SaveKey = func(key, server, pin string, firstHour bool) error {
		return saveKey(h, k, key, server, pin, firstHour, log)
	}
	o.KeyRefused = k.refused
	o.Uptime = func() (time.Duration, error) { return uptimeIn(procUptime) }
}

// pair is the server to call, the key to call it with and the fingerprint the call pins, empty for none,
// read together under the lock every write of them takes, so a call never pairs a new key with an old
// server. The server is read once, and where it
// comes from is that same read's, so a key refused meanwhile cannot pair one moment's server with
// another's key. A key is offered only for the server it belongs to: where the server is one taken in a
// first hour, the key loaded by hand, which belongs to the settings' server, is never offered.
func pair(h home, k *keys) (string, string, string, error) {
	k.pairing.Lock()
	defer k.pairing.Unlock()
	found, from, pin := h.locate()
	server, key, err := keyFor(h, k, found, from)
	if err != nil {
		return "", "", "", err
	}
	return server, key, pin, nil
}

// keyFor is the server found and the key to call it with, given where the server comes from.
func keyFor(h home, k *keys, found, from string) (string, string, error) {
	server, err := h.connectTo(found)
	if err != nil {
		return "", "", err
	}
	key, err := k.current(from == fromTaken)
	if err != nil {
		return "", "", err
	}
	return server, key, nil
}

// The files in the reader's own folder that a scanned key brings: the key, and the server it learned
// or took. A reset clears these two and nothing else.
const (
	keyFile    = "key"
	serverFile = "server"
)

// Where the reader's server comes from, as find answers it.
const (
	fromNone     = ""
	fromTaken    = "taken"
	fromSettings = "settings"
	fromLearned  = "learned"
)

// procUptime is where the computer's uptime is read: the seconds since it started, by the kernel's own
// count, which no setting of the clock moves.
const procUptime = "/proc/uptime"

// uptimeIn reads the computer's uptime from a file of the form of procUptime: the seconds since it
// started, then a space and more. Anything else is an error, and the first hour is then closed.
func uptimeIn(path string) (time.Duration, error) {
	text, err := os.ReadFile(path)
	if err != nil {
		return 0, fmt.Errorf("reading the computer's uptime: %w", err)
	}
	fields := strings.Fields(string(text))
	if len(fields) == 0 {
		return 0, errors.New("reading the computer's uptime: the file is empty")
	}
	seconds, err := strconv.ParseFloat(fields[0], 64)
	if err != nil || !(seconds >= 0 && seconds <= 1e9) {
		return 0, fmt.Errorf("reading the computer's uptime: %q is not a number of seconds", fields[0])
	}
	return time.Duration(seconds * float64(time.Second)), nil
}

// kept is what the server file holds, one line each and each optional, each server followed by the
// fingerprint of its certificate the reader pins, where the key it came with carried one:
//
//	https://learned.example.org [<fingerprint>]                the server learned by a reader that belonged to none
//	taken https://taken.example.org [<fingerprint>]            the server a key scanned in a first hour named
//	pending https://next.example.org <token> [<fingerprint>]   a server taken in a first hour whose key may not be saved yet
//
// A server taken in a first hour is written as pending, with a token, before its key is saved, and the
// key is saved with the same token after it. The pending server is the reader's only while the saved
// key carries its token, so a crash between the two writes leaves the old key with the old server, and
// one after them the new key with the new server: both or neither. Once the key is saved the pending
// server is settled as taken.
type kept struct {
	learned, taken, pending, token   string
	learnedPin, takenPin, pendingPin string
}

// tokenForm is a token: 32 hexadecimal digits, random, which names one key taken and nothing else.
var tokenForm = regexp.MustCompile(`^[0-9a-f]{32}$`)

// readKept reads the server file. A file that is not there holds nothing. One that cannot be read, or
// holds anything else, is an error.
func readKept(path string) (kept, error) {
	text, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) {
		return kept{}, nil
	}
	if err != nil {
		return kept{}, fmt.Errorf("reading the server the reader keeps: %w", err)
	}
	var k kept
	for _, line := range strings.Split(strings.TrimSpace(string(text)), "\n") {
		fields := strings.Fields(line)
		address := func(at int) (string, error) {
			return core.ServerAddress(fields[at])
		}
		// A server's line may end with its fingerprint, one field past its own.
		pinned := func(at int, pin *string) error {
			if len(fields) <= at {
				return nil
			}
			read, err := core.Fingerprint(fields[at])
			*pin = read
			return err
		}
		switch {
		case len(fields) == 0:
			continue
		case len(fields) <= 2 && fields[0] != "taken" && fields[0] != "pending" && k.learned == "":
			k.learned, err = address(0)
			err = errors.Join(err, pinned(1, &k.learnedPin))
		case len(fields) <= 3 && len(fields) >= 2 && fields[0] == "taken" && k.taken == "":
			k.taken, err = address(1)
			err = errors.Join(err, pinned(2, &k.takenPin))
		case len(fields) <= 4 && len(fields) >= 3 && fields[0] == "pending" && k.pending == "" && tokenForm.MatchString(fields[2]):
			k.pending, err = address(1)
			k.token = fields[2]
			err = errors.Join(err, pinned(3, &k.pendingPin))
		default:
			err = errors.New("a line is not a server the reader keeps")
		}
		if err != nil {
			return kept{}, fmt.Errorf("reading the server the reader keeps: %w", err)
		}
	}
	return k, nil
}

// text is the server file's text for what is kept.
func (k kept) text() string {
	var b strings.Builder
	line := func(fields ...string) {
		if fields[len(fields)-1] == "" {
			fields = fields[:len(fields)-1]
		}
		b.WriteString(strings.Join(fields, " ") + "\n")
	}
	if k.learned != "" {
		line(k.learned, k.learnedPin)
	}
	if k.taken != "" {
		line("taken", k.taken, k.takenPin)
	}
	if k.pending != "" {
		line("pending", k.pending, k.token, k.pendingPin)
	}
	return b.String()
}

// home is whose reader this is: the server fixed in its settings with the fingerprint they fix for it,
// and what its own folder keeps, the server file and the mark on the key it saved.
type home struct {
	fixed    string
	fixedPin string
	file     string
	keyFile  string
}

// find is the reader's server and where it comes from, in this order, the one place the order is
// decided: a server taken in a first hour, else the one fixed in the settings, else the one it
// learned, else none. A server taken whose key is not saved yet counts only once its key is. A server
// file that cannot be read gives the settings' server, and where the settings fix none,
// core.ServerUnreadable.
func (h home) find() (string, string) {
	server, from, _ := h.locate()
	return server, from
}

// locate is find, with the fingerprint pinned for the server found, kept with it, and empty for none.
func (h home) locate() (string, string, string) {
	k, err := readKept(h.file)
	switch {
	case err != nil && h.fixed != "":
		return h.fixed, fromSettings, h.fixedPin
	case err != nil:
		return core.ServerUnreadable, fromNone, ""
	case k.pending != "" && h.keyFile != "" && markOf(h.keyFile) == k.token:
		return k.pending, fromTaken, k.pendingPin
	case k.taken != "":
		return k.taken, fromTaken, k.takenPin
	case h.fixed != "":
		return h.fixed, fromSettings, h.fixedPin
	case k.learned != "":
		return k.learned, fromLearned, k.learnedPin
	}
	return "", fromNone, ""
}

// server is the reader's server, empty for none, and core.ServerUnreadable where the one it keeps
// cannot be read.
func (h home) server() string {
	server, _ := h.find()
	return server
}

// pin is the fingerprint pinned for the reader's server, and empty for none.
func (h home) pin() string {
	_, _, pin := h.locate()
	return pin
}

// connectTo is the server found to call, or why there is none.
func (h home) connectTo(server string) (string, error) {
	switch server {
	case "":
		return "", core.ErrNoServer
	case core.ServerUnreadable:
		return "", fmt.Errorf("the server the reader keeps, in %s, cannot be read: reset it at the reader", h.file)
	default:
		return server, nil
	}
}

// learn keeps the server a scanned key named at a reader that belonged to none, with the fingerprint
// pinned for it, empty for none.
func (h home) learn(server, pin string) error {
	if _, err := core.ServerAddress(server); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	return h.write(kept{learned: server, learnedPin: pin})
}

// pend keeps a server taken in a first hour as pending, with the token its key will be saved with and
// the fingerprint pinned for it. What else the file holds stays, so the old server is the reader's
// until the key is saved.
func (h home) pend(server, pin, token string) error {
	if _, err := core.ServerAddress(server); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	k, err := readKept(h.file)
	if err != nil {
		k = kept{}
	}
	k.pending, k.token, k.pendingPin = server, token, pin
	return h.write(k)
}

// settle makes a pending server whose key is saved the taken one, and drops a pending server whose key
// never was.
func (h home) settle() error {
	k, err := readKept(h.file)
	if err != nil || k.pending == "" {
		return nil
	}
	if markOf(h.keyFile) == k.token {
		k.taken, k.takenPin = k.pending, k.pendingPin
	}
	k.pending, k.token, k.pendingPin = "", "", ""
	return h.write(k)
}

// write writes the server file in one step, readable by the reader's user alone.
func (h home) write(k kept) error {
	if err := os.MkdirAll(filepath.Dir(h.file), 0o700); err != nil {
		return fmt.Errorf("making the reader's folder: %w", err)
	}
	next := h.file + ".new"
	_ = os.Remove(next)
	if err := writeSynced(next, k.text(), 0o600); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	if err := os.Rename(next, h.file); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	return syncFolder(filepath.Dir(h.file))
}

// syncFolder syncs a folder to the disk, so a rename in it is kept, and kept in order with the next,
// across a power cut.
func syncFolder(path string) error {
	folder, err := os.Open(path)
	if err != nil {
		return fmt.Errorf("opening the folder to sync it: %w", err)
	}
	defer folder.Close()
	if err := folder.Sync(); err != nil {
		return fmt.Errorf("syncing the folder: %w", err)
	}
	return nil
}

// writeSynced writes a new file and syncs it to the disk before it is closed.
func writeSynced(path, text string, mode os.FileMode) error {
	file, err := os.OpenFile(path, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	if _, err := file.WriteString(text); err != nil {
		file.Close()
		return err
	}
	if err := file.Sync(); err != nil {
		file.Close()
		return err
	}
	return file.Close()
}

// saveWifi hands a Wi-Fi network to root: it writes the network to the Pending file in the reader's
// own folder, readable by the reader alone, in one step, so root never reads half of one. The path unit
// makerhome-wifi.path sees the file and starts the step that joins it, which removes the file.
func saveWifi(state string, network wifi.Network) error {
	text, err := network.Encode()
	if err != nil {
		return fmt.Errorf("handing over the Wi-Fi network: %w", err)
	}
	path := filepath.Join(state, wifi.Pending)
	next := path + ".new"
	if err := os.Remove(next); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("clearing a Wi-Fi network half handed over: %w", err)
	}
	if err := writeSynced(next, string(text), 0o600); err != nil {
		return fmt.Errorf("writing the Wi-Fi network: %w", err)
	}
	if err := os.Rename(next, path); err != nil {
		return fmt.Errorf("handing over the Wi-Fi network: %w", err)
	}
	return syncFolder(state)
}

// saveKey saves a key the server took, with the server it is to be used at where that changes, and the
// fingerprint pinned for that server, kept with it and empty for none.
//
// After the first hour, the server a reader that belonged to none learns is saved before the key, so a
// key is never kept with no server to use it at.
//
// In the first hour, a pending server left by a crash is settled first. The new server is then written
// as pending with a new token, the key is saved with that token in one step, which is the moment both
// change, and the server is settled as taken. A failure to settle is logged and changes nothing: the
// pending server is the key's while the key carries its token.
func saveKey(h home, k *keys, key, server, pin string, firstHour bool, log *slog.Logger) error {
	k.pairing.Lock()
	defer k.pairing.Unlock()
	if !firstHour {
		if server != "" {
			if err := h.learn(server, pin); err != nil {
				return err
			}
		}
		return k.save(key, "")
	}
	if err := h.settle(); err != nil {
		return err
	}
	random := make([]byte, 16)
	if _, err := rand.Read(random); err != nil {
		return fmt.Errorf("making a token for the key: %w", err)
	}
	token := hex.EncodeToString(random)
	if server != "" {
		if err := h.pend(server, pin, token); err != nil {
			return err
		}
	}
	if err := k.save(key, token); err != nil {
		return err
	}
	if server != "" {
		if err := h.settle(); err != nil {
			log.Error("the server taken with the key could not be settled, and is used while the key is", "error", err)
		}
	}
	return nil
}

// readKeyFile reads a key file: the key on its first line and, for a key taken in a first hour, a
// second line, taken and its token.
func readKeyFile(path string) (key, mark string, err error) {
	text, err := os.ReadFile(path)
	if err != nil {
		return "", "", err
	}
	first, rest, _ := strings.Cut(strings.TrimSpace(string(text)), "\n")
	if fields := strings.Fields(rest); len(fields) == 2 && fields[0] == "taken" && tokenForm.MatchString(fields[1]) {
		mark = fields[1]
	}
	return strings.TrimSpace(first), mark, nil
}

// markOf is the token a saved key carries, and empty where it carries none or there is none.
func markOf(path string) string {
	_, mark, err := readKeyFile(path)
	if err != nil {
		return ""
	}
	return mark
}

// keys finds the reader's key. It looks first in the settings' key file, which a person loads by
// hand, then in the key the reader took from a scan, which it saved in its own folder, except that a
// key taken in a first hour comes before the one loaded by hand. The key loaded by hand belongs to the
// settings' server, and is never offered for a server taken in a first hour. A key the server refused
// is not given again: a saved one is removed, and one loaded by hand is passed over until the file
// holds another. pairing is held while the server and key are written or read as a pair.
type keys struct {
	files  []string
	byHand string
	saved  string

	pairing sync.Mutex

	mu      sync.Mutex
	refuse  map[[sha256.Size]byte]bool
	last    [sha256.Size]byte
	lastWas string
}

// current is the key to call with. taken is set where the server is one taken in a first hour, and
// the key loaded by hand is then passed over.
func (k *keys) current(taken bool) (string, error) {
	k.mu.Lock()
	defer k.mu.Unlock()
	files := k.files
	if markOf(k.saved) != "" {
		files = append([]string{k.saved}, files...)
	}
	for _, path := range files {
		if taken && k.byHand != "" && path == k.byHand {
			continue
		}
		key, _, err := readKeyFile(path)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			return "", fmt.Errorf("reading the key in %s: %w", path, err)
		}
		sum := sha256.Sum256([]byte(key))
		if key == "" || k.refuse[sum] {
			continue
		}
		k.last, k.lastWas = sum, path
		return key, nil
	}
	return "", core.ErrNoKey
}

func (k *keys) refused() {
	k.mu.Lock()
	defer k.mu.Unlock()
	if k.refuse == nil {
		k.refuse = map[[sha256.Size]byte]bool{}
	}
	k.refuse[k.last] = true
	if k.lastWas == k.saved {
		_ = os.Remove(k.saved)
	}
}

// save writes the key the reader took from a scan where only the reader's user can read it, in one
// step, with the token of a key taken in a first hour, or none. The server has just taken it, so it is
// no longer passed over as refused.
func (k *keys) save(key, token string) error {
	if err := os.MkdirAll(filepath.Dir(k.saved), 0o700); err != nil {
		return fmt.Errorf("making the reader's folder: %w", err)
	}
	text := key + "\n"
	if token != "" {
		text += "taken " + token + "\n"
	}
	next := k.saved + ".new"
	_ = os.Remove(next)
	if err := writeSynced(next, text, 0o400); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	if err := os.Rename(next, k.saved); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	if err := syncFolder(filepath.Dir(k.saved)); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	k.mu.Lock()
	delete(k.refuse, sha256.Sum256([]byte(key)))
	k.mu.Unlock()
	return nil
}
