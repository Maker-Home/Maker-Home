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

// version is the reader's version, set when it is built with -ldflags "-X main.version=...". The
// reader sends it to the server on every call.
var version = "dev"

func main() {
	path := flag.String("settings", "/etc/makerhome-reader/settings.json", "the settings file; the release key, release.pub, is beside it")
	state := flag.String("state", "/var/lib/makerhome-reader", "the reader's own folder, for the key a set-up code brings and what an update fetches")
	swap := flag.String("swap", "/var/lib/makerhome-update", "the folder of the step that swaps the program, which the reader only reads")
	showVersion := flag.Bool("version", false, "print the version and stop")
	flag.Parse()
	if *showVersion {
		fmt.Println(version)
		return
	}
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))
	if err := run(*path, *state, *swap, log); err != nil {
		log.Error("the reader could not start", "error", err)
		os.Exit(1)
	}
}

func run(path, state, swap string, log *slog.Logger) error {
	s, err := settings.Read(path)
	if err != nil {
		return err
	}
	env := plugins.Env{Log: log, Terminal: os.Stdin}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	faults := make(chan core.FaultChange, 32)
	// The latch is made first, so that it is off as soon as it can be.
	theLatch, err := s.Latch.Make(env)
	if err != nil {
		return fmt.Errorf("making the latch %s: %w", s.Latch.Kind, err)
	}
	var inputs []plugins.Input
	for _, wanted := range s.Inputs {
		input, err := wanted.Make(env)
		if err != nil {
			return fmt.Errorf("making the input %s: %w", wanted.Kind, err)
		}
		inputs = append(inputs, input)
	}
	// An output that cannot be opened, such as a panel that does not answer, is tried again every
	// half minute, and the reader runs without it meanwhile: only the latch and an input are needed.
	var outputs []plugins.Output
	for _, wanted := range s.Outputs {
		output, err := wanted.Make(env)
		if err != nil {
			log.Error("an output could not be opened, and is tried again every 30 seconds", "kind", wanted.Kind, "error", err)
			output = core.Retry(ctx, wanted.Kind, func() (plugins.Output, error) { return wanted.Make(env) }, 30*time.Second, faults, log)
		}
		outputs = append(outputs, output)
	}

	seconds := func(n int) time.Duration { return time.Duration(n) * time.Second }
	client := &http.Client{Timeout: seconds(s.Timing.CallTimeout), Transport: &healthy{next: http.DefaultTransport, mark: filepath.Join(state, "healthy"), log: log}}
	keys := &keys{files: []string{s.KeyFile, filepath.Join(state, "key")}, saved: filepath.Join(state, "key")}
	enroler, err := accesscheck.NewEnroler(s.Server, version, client)
	if err != nil {
		return err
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
			key, err := keys.current()
			if err != nil {
				return nil, err
			}
			return accesscheck.New(s.Server, key, s.Device, version, client)
		},
		TakeCode:    enroler,
		Enrol:       enroler,
		CanShowCode: func() bool { return showsCode(outputs) },
		SaveKey:     keys.save,
		SetUpLink:   s.SetUpLink,
		KeyRefused:  keys.refused,
	}

	ready := make(chan struct{}, 1)
	if fetcher := newFetcher(filepath.Join(filepath.Dir(path), "release.pub"), state, swap, s, client, keys, log); fetcher != nil {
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
func newFetcher(publicKeyPath, state, swap string, s settings.Settings, client *http.Client, keys *keys, log *slog.Logger) *update.Fetcher {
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
			key, err := keys.current()
			if err != nil {
				return nil, err
			}
			return accesscheck.New(s.Server, key, s.Device, version, client)
		},
	}
}

// keys finds the reader's key. It looks first in the settings' key file, which a person loads by
// hand, then in the key a set-up code brought, which the reader saved in its own folder. A key the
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

// save writes the key a set-up code brought where only the reader's user can read it, in one step.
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

// showsCode says whether any output can show a one-time code now.
func showsCode(outputs []plugins.Output) bool {
	for _, output := range outputs {
		if shower, ok := output.(plugins.CodeShower); ok && shower.ShowsCode() {
			return true
		}
	}
	return false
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
