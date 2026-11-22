// The reader: it reads the settings, makes the plugins they name, and runs the loop until it is told
// to stop, or until an update it has fetched is ready and nothing is open. It decides nothing. The
// server's answer is the only thing that switches the latch on.
package main

import (
	"context"
	"crypto/sha256"
	"errors"
	"flag"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"path/filepath"
	"strings"
	"sync"
	"syscall"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/release"
	"makerhome/referenceReader/internal/settings"
	"makerhome/referenceReader/internal/update"
	"makerhome/referenceReader/plugins"
	_ "makerhome/referenceReader/plugins/builtin"
)

// stopSignals are the signals that end the reader, each caught so that the latch goes off first: an
// interrupt, the service manager's stop, a hang up and a quit.
var stopSignals = []os.Signal{os.Interrupt, syscall.SIGTERM, syscall.SIGHUP, syscall.SIGQUIT}

// version is the reader's version, set when it is built with -ldflags "-X main.version=...". The
// reader sends it to the server on every call.
var version = "dev"

func main() {
	path := flag.String("settings", "/etc/makerhome-reader/settings.json", "the settings file; the release key, release.pub, is beside it")
	state := flag.String("state", "/var/lib/makerhome-reader", "the reader's own folder, for the key it takes from a scan and what an update fetches")
	swap := flag.String("swap", "/var/lib/makerhome-update", "the folder of the step that swaps the program, which the reader only reads")
	showVersion := flag.Bool("version", false, "print the version and stop")
	latchOff := flag.Bool("latchOff", false, "make the latch, which switches it off, and stop; the service manager runs it after every stop of the reader, a kill included")
	reset := flag.Bool("reset", false, "clear the key the reader took from a scan and the server it learned, say what was cleared, and stop; run it as root with the reader stopped")
	flag.Parse()
	if *showVersion {
		fmt.Println(version)
		return
	}
	if *latchOff {
		if err := switchLatchOff(*path); err != nil {
			fmt.Fprintln(os.Stderr, "latchOff:", err)
			os.Exit(1)
		}
		return
	}
	if *reset {
		if err := resetReader(*path, *state, os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, "reset:", err)
			os.Exit(1)
		}
		return
	}
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))
	if err := run(*path, *state, *swap, log); err != nil {
		log.Error("the reader could not start", "error", err)
		os.Exit(1)
	}
}

// switchLatchOff makes the latch the settings name, which switches it off, and nothing else. The
// service manager runs it after the reader has stopped for any reason, so a reader that was killed,
// by its watchdog or anything else, leaves the latch off within moments and not only once it starts
// again.
func switchLatchOff(path string) error {
	s, err := settings.Read(path)
	if err != nil {
		return err
	}
	if _, err := s.Latch.Make(plugins.Env{Log: slog.New(slog.DiscardHandler), Terminal: os.Stdin}); err != nil {
		return fmt.Errorf("making the latch %s, which switches it off: %w", s.Latch.Type, err)
	}
	return nil
}

func run(path, state, swap string, log *slog.Logger) error {
	s, err := settings.Read(path)
	if err != nil {
		return err
	}
	env := plugins.Env{Log: log, Terminal: os.Stdin}
	// Each signal that would end the program is caught, so the loop puts the latch off first.
	ctx, stop := signal.NotifyContext(context.Background(), stopSignals...)
	defer stop()
	faults := make(chan core.FaultChange, 32)
	// The latch is made first, so that it is off as soon as it can be.
	theLatch, err := s.Latch.Make(env)
	if err != nil {
		return fmt.Errorf("making the latch %s: %w", s.Latch.Type, err)
	}
	var inputs []plugins.Input
	for _, wanted := range s.Inputs {
		input, err := wanted.Make(env)
		if err != nil {
			return fmt.Errorf("making the input %s: %w", wanted.Type, err)
		}
		inputs = append(inputs, input)
	}
	// An output that cannot be opened, such as a panel that does not answer, is tried again every
	// half minute, and the reader runs without it meanwhile: only the latch and an input are needed.
	var outputs []plugins.Output
	for _, wanted := range s.Outputs {
		output, err := wanted.Make(env)
		if err != nil {
			log.Error("an output could not be opened, and is tried again every 30 seconds", "type", wanted.Type, "error", err)
			output = core.Retry(ctx, wanted.Type, func() (plugins.Output, error) { return wanted.Make(env) }, 30*time.Second, faults, log)
		}
		outputs = append(outputs, output)
	}

	seconds := func(n int) time.Duration { return time.Duration(n) * time.Second }
	client := &http.Client{Timeout: seconds(s.Timing.CallTimeout), Transport: &healthy{next: http.DefaultTransport, mark: filepath.Join(state, "healthy"), log: log}}
	keys := &keys{files: []string{s.KeyFile, filepath.Join(state, keyFile)}, saved: filepath.Join(state, keyFile)}
	home := home{fixed: s.Server, file: filepath.Join(state, serverFile)}
	switch server := home.server(); {
	case s.Server != "":
		log.Info("the reader's server is fixed in its settings", "server", s.Server)
	case server == core.ServerUnreadable:
		log.Error("the server the reader learned cannot be read: reset it at the reader to set it up again", "file", home.file)
	case server != "":
		log.Info("the reader's server is the one it learned from a scanned key", "server", server)
	default:
		log.Info("the reader belongs to no server yet: it takes the server named by the first key it is shown")
	}
	options := core.Options{
		Latch:       theLatch,
		Log:         log,
		Address:     address,
		Heartbeat:   seconds(s.Timing.Heartbeat),
		Misses:      s.Timing.Misses,
		RefusedFor:  seconds(s.Timing.RefusedFor),
		RepeatGuard: seconds(s.Timing.RepeatGuard),
		KeyCheck:    seconds(s.Timing.KeyCheck),
		CallTimeout: seconds(s.Timing.CallTimeout),
		OpenFor:     seconds(s.Timing.OpenFor),
		Connect: func() (core.Checker, error) {
			server, err := home.connectTo()
			if err != nil {
				return nil, err
			}
			key, err := keys.current()
			if err != nil {
				return nil, err
			}
			return accesscheck.New(server, key, s.Device, version, client)
		},
		Server:  home.server,
		TakeKey: accesscheck.Keys{Device: s.Device, Version: version, HTTP: client},
		SaveKey: func(key, learned string) error {
			// The server is saved before the key, so a key is never kept with no server to use it at.
			if learned != "" {
				if err := home.learn(learned); err != nil {
					return err
				}
			}
			return keys.save(key)
		},
		KeyRefused: keys.refused,
	}
	if watchdog := newNotifier(os.Getenv("NOTIFY_SOCKET")); watchdog != nil {
		log.Info("the reader tells the service manager's watchdog it is alive on each pass of its loop")
		failing := false
		options.Alive = func() {
			// A failure is logged once, until it works again: the watchdog then restarts the reader.
			err := watchdog.alive()
			if (err != nil) != failing {
				failing = err != nil
				if failing {
					log.Error("the service manager's watchdog could not be told the reader is alive", "error", err)
				}
			}
		}
	}

	ready := make(chan struct{}, 1)
	if fetcher := newFetcher(filepath.Join(filepath.Dir(path), "release.pub"), state, swap, s, home, client, keys, log); fetcher != nil {
		log.Info("the reader asks the server which version to run", "every", seconds(s.Timing.UpdateCheck))
		go fetcher.Run(ctx, seconds(s.Timing.UpdateCheck), faults, ready)
	}

	log.Info("the reader has started", "version", version, "inputs", len(inputs), "outputs", len(outputs))
	core.Run(ctx, options, faults, ready, inputs, outputs, 75*time.Second)
	if ctx.Err() == nil {
		log.Info("the reader has stopped for an update, and the service manager starts it again")
		return nil
	}
	log.Info("the reader has stopped")
	return nil
}

// newFetcher makes the reader's half of an update, or nil where this Pi has no release key or no step
// to swap the program, in which case the reader is updated by hand alone.
func newFetcher(publicKeyPath, state, swap string, s settings.Settings, home home, client *http.Client, keys *keys, log *slog.Logger) *update.Fetcher {
	text, err := os.ReadFile(publicKeyPath)
	if err != nil {
		log.Info("the reader is not updated from the server: there is no release key", "file", publicKeyPath)
		return nil
	}
	publicKey, err := release.PublicKey(text)
	if err != nil {
		log.Error("the reader is not updated from the server: the release key cannot be read", "file", publicKeyPath, "error", err)
		return nil
	}
	if _, err := os.Stat(filepath.Join(swap, update.InstalledFile)); err != nil {
		log.Info("the reader is not updated from the server: the step that swaps the program is not installed", "folder", swap)
		return nil
	}
	return &update.Fetcher{
		Running: version, Folder: filepath.Join(state, "update"), Own: swap, PublicKey: publicKey,
		DownloadFor: 15 * time.Minute, Log: log,
		Source: func() (update.Source, error) {
			server, err := home.connectTo()
			if err != nil {
				return nil, err
			}
			key, err := keys.current()
			if err != nil {
				return nil, err
			}
			return accesscheck.New(server, key, s.Device, version, client)
		},
	}
}

// The files in the reader's own folder that a scanned key brings: the key, and the server it learned
// where its settings fix none. A reset clears these two and nothing else.
const (
	keyFile    = "key"
	serverFile = "server"
)

// home is whose reader this is: the server fixed in its settings, or else the one it learned from the
// first key it took, kept in its own folder, or none yet.
type home struct {
	fixed string
	file  string
}

// server is the reader's server, empty for none, and core.ServerUnreadable where the one it learned
// cannot be read.
func (h home) server() string {
	if h.fixed != "" {
		return h.fixed
	}
	text, err := os.ReadFile(h.file)
	if errors.Is(err, fs.ErrNotExist) {
		return ""
	}
	if err != nil {
		return core.ServerUnreadable
	}
	server, err := core.ServerAddress(strings.TrimSpace(string(text)))
	if err != nil {
		return core.ServerUnreadable
	}
	return server
}

// connectTo is the server to call, or why there is none.
func (h home) connectTo() (string, error) {
	switch server := h.server(); server {
	case "":
		return "", core.ErrNoServer
	case core.ServerUnreadable:
		return "", fmt.Errorf("the server the reader learned, in %s, cannot be read: reset it at the reader", h.file)
	default:
		return server, nil
	}
}

// learn keeps the server a scanned key named, in one step, readable by the reader's user alone.
func (h home) learn(server string) error {
	if _, err := core.ServerAddress(server); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	if err := os.MkdirAll(filepath.Dir(h.file), 0o700); err != nil {
		return fmt.Errorf("making the reader's folder: %w", err)
	}
	next := h.file + ".new"
	_ = os.Remove(next)
	if err := os.WriteFile(next, []byte(server+"\n"), 0o600); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	if err := os.Rename(next, h.file); err != nil {
		return fmt.Errorf("keeping the server: %w", err)
	}
	return nil
}

// resetReader clears the key the reader took from a scan and the server it learned, and nothing
// else: not the settings, a key loaded by hand, the release key or what an update fetched. It says in
// plain lines what it cleared and what it kept that would be used again, and never prints a key.
func resetReader(settingsPath, state string, out io.Writer) error {
	say := func(format string, args ...any) { fmt.Fprintf(out, "reset: "+format+"\n", args...) }
	s, err := settings.Read(settingsPath)
	if err != nil {
		say("the settings could not be read, so only the reader's own folder is cleared: %v", err)
		s.KeyFile = filepath.Join(filepath.Dir(settingsPath), "key")
	}
	learned := home{file: filepath.Join(state, serverFile)}.server()
	clear := func(name string) (bool, error) {
		found := false
		for _, path := range []string{filepath.Join(state, name), filepath.Join(state, name+".new")} {
			err := os.Remove(path)
			switch {
			case err == nil:
				found = true
			case errors.Is(err, fs.ErrNotExist):
			case errors.Is(err, fs.ErrPermission):
				return found, fmt.Errorf("%s could not be removed: run it as root, with sudo", path)
			default:
				return found, fmt.Errorf("removing %s: %w", path, err)
			}
		}
		return found, nil
	}
	if found, err := clear(keyFile); err != nil {
		return err
	} else if found {
		say("cleared the key it took from a scan, %s", filepath.Join(state, keyFile))
	} else {
		say("there was no key from a scan to clear")
	}
	switch found, err := clear(serverFile); {
	case err != nil:
		return err
	case found && learned == core.ServerUnreadable:
		say("cleared the server it had learned, which could not be read")
	case found:
		say("cleared the server it had learned, %s", learned)
	default:
		say("it had learned no server")
	}
	if s.KeyFile != "" {
		if _, err := os.Stat(s.KeyFile); err == nil {
			say("a key loaded by hand is in %s, and the reader will use it again: remove it too to set the reader up by scanning a key", s.KeyFile)
		}
	}
	if s.Server != "" {
		say("its server is fixed in %s as %s, and stays: a key that names another server is refused until that is changed or taken out", settingsPath, s.Server)
	} else {
		say("it now takes the server named by the first key it is shown")
	}
	say("kept the settings, the release key and what an update fetched")
	return nil
}

// keys finds the reader's key. It looks first in the settings' key file, which a person loads by
// hand, then in the key the reader took from a scan, which it saved in its own folder. A key the
// server refused is not given again: a saved one is removed, and one loaded by hand is passed over
// until the file holds another.
type keys struct {
	files []string
	saved string

	mu      sync.Mutex
	refuse  map[[sha256.Size]byte]bool
	last    [sha256.Size]byte
	lastWas string
}

func (k *keys) current() (string, error) {
	k.mu.Lock()
	defer k.mu.Unlock()
	for _, path := range k.files {
		text, err := os.ReadFile(path)
		if errors.Is(err, fs.ErrNotExist) {
			continue
		}
		if err != nil {
			return "", fmt.Errorf("reading the key in %s: %w", path, err)
		}
		key := strings.TrimSpace(string(text))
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

// save writes the key the reader took from a scan where only the reader's user can read it, in one step.
func (k *keys) save(key string) error {
	if err := os.MkdirAll(filepath.Dir(k.saved), 0o700); err != nil {
		return fmt.Errorf("making the reader's folder: %w", err)
	}
	next := k.saved + ".new"
	_ = os.Remove(next)
	file, err := os.OpenFile(next, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0o400)
	if err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	if _, err := file.WriteString(key + "\n"); err != nil {
		file.Close()
		return fmt.Errorf("saving the key: %w", err)
	}
	if err := file.Sync(); err != nil {
		file.Close()
		return fmt.Errorf("saving the key: %w", err)
	}
	if err := file.Close(); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	if err := os.Rename(next, k.saved); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	return nil
}

// healthy writes the reader's version to a file the first time the server answers anything, which is
// how the step that swaps the program knows a new one works.
type healthy struct {
	next http.RoundTripper
	mark string
	log  *slog.Logger
	once sync.Once
}

func (h *healthy) RoundTrip(request *http.Request) (*http.Response, error) {
	response, err := h.next.RoundTrip(request)
	if err == nil {
		h.once.Do(func() {
			if err := os.WriteFile(h.mark, []byte(version+"\n"), 0o644); err != nil {
				h.log.Error("the mark that this version reached the server could not be written", "file", h.mark, "error", err)
			}
		})
	}
	return response, err
}

// address is the Pi's own address on the network, which a reader that is not set up shows so that a
// person can find it.
func address() string {
	addresses, err := net.InterfaceAddrs()
	if err != nil {
		return ""
	}
	for _, found := range addresses {
		if network, ok := found.(*net.IPNet); ok && !network.IP.IsLoopback() && network.IP.To4() != nil {
			return network.IP.String()
		}
	}
	return core.NoNetwork
}
