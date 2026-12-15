// The camera barcode reader: one program on the server host for any number of cameras, each its own hardware
// with its own key. For each camera it reads the camera's settings with that camera's key, reads the
// camera's video for a 2D code, asks the access check, opens the door the settings name on a yes, and
// speaks the answer through the camera. With -setUp it takes one camera's key from standard input; with
// -reset it clears every key and the server set-up learned.
package main

import (
	"context"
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
	"sort"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
	_ "makerhome/referenceRTSPBarcodeReader/internal/cameras/builtin"
	"makerhome/referenceRTSPBarcodeReader/internal/hooks"
	"makerhome/referenceRTSPBarcodeReader/internal/loop"
	"makerhome/referenceRTSPBarcodeReader/internal/server"
	"makerhome/referenceRTSPBarcodeReader/internal/settings"
	"makerhome/referenceRTSPBarcodeReader/internal/speech"
)

// version is the program's version, set when it is built with -ldflags "-X main.version=...". Every
// call to the server carries it.
var version = "dev"

// callTimeout is the longest one call to the server may take.
const callTimeout = 10 * time.Second

// keysEvery is how often the program looks in its folder for a camera set up or taken away.
const keysEvery = 10 * time.Second

// name is the program's name on the host: its service's, and its folders' under the account's own.
const name = "makerhome-rtsp-barcode-reader"

// userFolder is one of the account's own folders by the XDG base directory rules, as its user service
// manager names them: the variable where it is set, and otherwise the folder under the account's home.
func userFolder(variable, underHome string) string {
	if folder := os.Getenv(variable); filepath.IsAbs(folder) {
		return folder
	}
	home, _ := os.UserHomeDir()
	return filepath.Join(home, underHome)
}

// options are what the command line asks for. None of them is a key: a key is read from standard
// input alone.
type options struct {
	settings    string
	state       string
	setUp       bool
	reset       bool
	showVersion bool
}

// errArguments is a command line that is not the program's options. It never carries what was typed,
// which may be a key.
var errArguments = errors.New("the options are -settings, -state, -setUp, -reset and -version, and nothing else; set-up asks for the key")

// parseOptions reads the command line. Anything that is not one of the options is refused, and what
// was typed is never printed or put in the error, so a key typed on the command line goes nowhere.
func parseOptions(args []string, help io.Writer) (options, error) {
	var o options
	set := flag.NewFlagSet(name, flag.ContinueOnError)
	set.SetOutput(io.Discard)
	set.StringVar(&o.settings, "settings", filepath.Join(userFolder("XDG_CONFIG_HOME", ".config"), name, "settings.json"), "the settings file")
	set.StringVar(&o.state, "state", filepath.Join(userFolder("XDG_STATE_HOME", ".local/state"), name), "the program's own folder, for the cameras' keys set-up saves and the server it learns")
	set.BoolVar(&o.setUp, "setUp", false, "read a camera's key, the server's address and the fingerprint of its certificate from standard input, check the key with the server, save it, and stop")
	set.BoolVar(&o.reset, "reset", false, "clear every camera's key and the server set-up learned, say what was cleared, and stop; run it as the service's account with the service stopped")
	set.BoolVar(&o.showVersion, "version", false, "print the version and stop")
	err := set.Parse(args)
	if errors.Is(err, flag.ErrHelp) {
		set.SetOutput(help)
		set.PrintDefaults()
		return options{}, err
	}
	if err != nil || set.NArg() > 0 {
		return options{}, errArguments
	}
	return o, nil
}

func main() {
	o, err := parseOptions(os.Args[1:], os.Stdout)
	if errors.Is(err, flag.ErrHelp) {
		return
	}
	if err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(2)
	}
	switch {
	case o.showVersion:
		fmt.Println(version)
	case o.reset:
		if err := reset(o.state, os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, "reset:", err)
			os.Exit(1)
		}
	case o.setUp:
		s, err := settings.Read(o.settings)
		if err != nil {
			fmt.Fprintln(os.Stderr, "Not set up:", err)
			os.Exit(1)
		}
		fmt.Print("Key: ")
		line, err := readQuietly(os.Stdin)
		fmt.Println()
		if err != nil {
			fmt.Fprintln(os.Stderr, "Not set up: no key was read.")
			os.Exit(1)
		}
		if !setUp(line, s, o.state, &http.Client{Timeout: callTimeout, Transport: &server.Transport{}}, os.Stdout) {
			os.Exit(1)
		}
	default:
		log := slog.New(slog.NewTextHandler(os.Stdout, nil))
		s, err := settings.Read(o.settings)
		if err != nil {
			log.Error("the camera barcode reader could not start", "error", err)
			os.Exit(1)
		}
		ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
		defer stop()
		log.Info("the camera barcode reader has started", "version", version, "cameraTypes", strings.Join(cameras.Names(), ","))
		n := newNotifier(os.Getenv("NOTIFY_SOCKET"))
		watchdog := watchdogTime(os.Getenv("WATCHDOG_USEC"))
		if n != nil {
			log.Info("the program tells the service manager's watchdog it is alive while it is well", "every", (watchdog / 3).String())
		}
		// Each call pins the fingerprint kept with the server where one is, and checks the trust store
		// where none is (server.Transport).
		run(ctx, s, o.state, &http.Client{Timeout: callTimeout, Transport: &server.Transport{}}, log, keysEvery, n, watchdog)
		log.Info("the camera barcode reader has stopped")
	}
}

// run serves every camera whose key is in the program's folder until the context ends: a loop for each,
// started when its key appears and stopped when it goes, and one listener for the server's hook, which
// makes every camera read its state. Once the listener and the first cameras' loops are up it tells the
// service manager it is ready, and then that it is alive while it is well (watchdog.go).
func run(ctx context.Context, s settings.Settings, state string, client *http.Client, log *slog.Logger, every time.Duration, n *notifier, watchdog time.Duration) {
	h := home{fixed: s.Server, fixedPin: s.ServerCertificateFingerprint, state: state}
	c := &cameraSet{running: map[string]*running{}, within: restartWait, log: log}
	w := &wellness{cameras: c, every: every}
	port := s.HookPort
	listener, err := hooks.Listen(port)
	if err != nil {
		// A port that cannot be taken is no reason to stop: every camera lives by its heartbeat, and
		// tells the server no port.
		log.Error("the program takes no hooks, and every camera lives by its heartbeat", "error", err)
		port = 0
	}
	if listener != nil {
		log.Info("the program takes the server's hook", "port", port)
		takeHooks(ctx, listener, h, c, w, log)
	}
	maker := speech.Maker{Command: s.SpeechCommand}
	tools := cameras.Tools{FFmpeg: s.FFmpeg, FFprobe: s.FFprobe}
	var loops sync.WaitGroup
	defer func() {
		// A loop that does not end in time is left to the process's end, and not waited for.
		if c.stopAll() {
			loops.Wait()
		}
	}()
	saidNoServer := false
	readied := false
	for {
		w.passed()
		address, pin, err := h.server()
		switch {
		case err != nil:
			log.Error("the server set-up learned cannot be read", "error", err)
		case address == "":
			if !saidNoServer {
				log.Info("no camera is set up yet: run the program with -setUp as the service's account")
				saidNoServer = true
			}
		default:
			keys, err := h.keys()
			if err != nil {
				log.Error("the cameras' keys cannot be read", "error", err)
			}
			start := func(id, key string, restarted bool) *running {
				return startCamera(ctx, &loops, id, key, address, pin, port, client, maker, tools, h, log, restarted)
			}
			c.match(keys, start)
			c.restartStuck(time.Now(), keys, start)
		}
		if !readied {
			readied = true
			if err := n.ready(); err != nil {
				log.Error("the service manager could not be told the program is ready", "error", err)
			}
			go pet(ctx, n, watchdog, w.well, log)
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(every):
		}
	}
}

// restartWait is how long a loop that is stopped has to end, before it counts as hung.
const restartWait = 10 * time.Second

// running is one camera's loop, with what it was started with.
type running struct {
	key    string
	hooks  chan struct{}
	health *loop.Health
	cancel func()
	ended  chan struct{}
	// hung is set where the loop was stopped and did not end in time. It is left as it is: only the
	// process's restart ends it.
	hung bool
}

// stopWithin stops the loop, and answers whether it ended within the time. Its children are killed as
// its context ends.
func (r *running) stopWithin(within time.Duration) bool {
	r.cancel()
	select {
	case <-r.ended:
		return true
	case <-time.After(within):
		return false
	}
}

// cameraSet is the cameras' loops, by the hardware's id.
type cameraSet struct {
	mu      sync.Mutex
	running map[string]*running
	// within is how long a stopped loop has to end.
	within time.Duration
	log    *slog.Logger
}

// stop stops a loop, and marks it hung where it does not end in time. It is called under the lock.
func (c *cameraSet) stop(id string, r *running) bool {
	if r.stopWithin(c.within) {
		return true
	}
	r.hung = true
	c.log.Error("a camera's loop did not end in time, so the program is let restart", "hardware", id)
	return false
}

// match starts a loop for each key that has none, and stops the loop of each key that is gone or
// changed, or whose loop ended. A hung loop is left as it is.
func (c *cameraSet) match(keys map[string]string, start func(id, key string, restarted bool) *running) {
	c.mu.Lock()
	defer c.mu.Unlock()
	for id, r := range c.running {
		if r.hung {
			continue
		}
		ended := false
		select {
		case <-r.ended:
			ended = true
		default:
		}
		if key, ok := keys[id]; !ok || key != r.key || ended {
			if c.stop(id, r) {
				delete(c.running, id)
			}
		}
	}
	ids := make([]string, 0, len(keys))
	for id := range keys {
		ids = append(ids, id)
	}
	sort.Strings(ids)
	for _, id := range ids {
		if _, ok := c.running[id]; !ok {
			c.running[id] = start(id, keys[id], false)
		}
	}
}

// restartStuck restarts the loop of each camera that has made no progress in twice its pace, from its
// key: it stops the loop, which kills its children, and starts it again, and the new loop reports the
// fault loopRestarted. A loop that does not end in time is marked hung and not started again, so the
// program is no longer well.
func (c *cameraSet) restartStuck(now time.Time, keys map[string]string, start func(id, key string, restarted bool) *running) {
	c.mu.Lock()
	defer c.mu.Unlock()
	for id, r := range c.running {
		if r.hung || r.health == nil || !r.health.Stuck(now) {
			continue
		}
		select {
		case <-r.ended:
			continue
		default:
		}
		c.log.Error("a camera's loop made no progress in twice its pace, and is restarted", "hardware", id)
		if !c.stop(id, r) {
			continue
		}
		delete(c.running, id)
		if key, ok := keys[id]; ok {
			c.running[id] = start(id, key, true)
		}
	}
}

// heard tells every camera a hook passed. A camera already told is told once.
func (c *cameraSet) heard() {
	c.mu.Lock()
	defer c.mu.Unlock()
	for _, r := range c.running {
		select {
		case r.hooks <- struct{}{}:
		default:
		}
	}
}

// stopAll stops every loop, and answers whether each ended in time.
func (c *cameraSet) stopAll() bool {
	c.mu.Lock()
	defer c.mu.Unlock()
	all := true
	for id, r := range c.running {
		if r.hung || !c.stop(id, r) {
			all = false
			continue
		}
		delete(c.running, id)
	}
	return all
}

// hung is the id of a camera whose loop was stopped and did not end in time, empty for none.
func (c *cameraSet) hung() string {
	c.mu.Lock()
	defer c.mu.Unlock()
	for id, r := range c.running {
		if r.hung {
			return id
		}
	}
	return ""
}

// wellness is whether the program is well, for the watchdog: the hook's listener serving where it was
// opened, the program's own look in its folder made within three of its times, and no camera's loop
// hung. A loop that is merely stuck is the program's to restart, and the program stays well meanwhile.
type wellness struct {
	cameras   *cameraSet
	every     time.Duration
	hooksDown atomic.Bool
	last      atomic.Int64
	// now is the clock, time.Now where it is nil.
	now func() time.Time
}

func (w *wellness) clock() time.Time {
	if w.now != nil {
		return w.now()
	}
	return time.Now()
}

// passed records a look in the folder.
func (w *wellness) passed() { w.last.Store(w.clock().UnixNano()) }

// well says whether the program is well, and why not where it is not.
func (w *wellness) well() (bool, string) {
	now := w.clock()
	switch {
	case w.hooksDown.Load():
		return false, "the hook's listener stopped"
	case now.Sub(time.Unix(0, w.last.Load())) > 3*w.every:
		return false, "the program stopped looking for its cameras"
	}
	if id := w.cameras.hung(); id != "" {
		return false, "the loop of the camera " + id + " did not end when it was restarted"
	}
	return true, ""
}

// startCamera starts one camera's loop, restarted where the program restarted a stuck one, its calls
// pinning the fingerprint kept with the server where one is. A loop the server refuses the key of removes
// that key, where it is still the one in the file, and ends.
func startCamera(ctx context.Context, loops *sync.WaitGroup, id, key, address, pin string, port int, client *http.Client, maker speech.Maker, tools cameras.Tools, h home, log *slog.Logger, restarted bool) *running {
	ctx, cancel := context.WithCancel(ctx)
	r := &running{key: key, hooks: make(chan struct{}, 1), health: loop.NewHealth(), cancel: cancel, ended: make(chan struct{})}
	camLog := log.With("hardware", id)
	caller, err := server.New(address, key, version, client)
	if err != nil {
		camLog.Error("the camera cannot call its server", "error", err)
		close(r.ended)
		cancel()
		return r
	}
	caller.Pinned(pin).Hooking(&server.HookPort{Port: port})
	loops.Add(1)
	go func() {
		defer loops.Done()
		defer close(r.ended)
		camLog.Info("the camera's loop has started")
		err := loop.Run(ctx, loop.Options{Caller: caller, Hooks: r.hooks, Tools: tools, Speech: maker.Make, Log: camLog, CallTimeout: callTimeout, Health: r.health, Restarted: restarted})
		if errors.Is(err, loop.ErrKeyRefused) {
			if err := h.forgetKey(id, key); err != nil {
				camLog.Error("the key the server refused could not be removed", "error", err)
			}
		}
	}()
	return r
}

// takeHooks serves the server's hook on a listener until the context ends, each checked with the secret
// of every key the program holds now, and tells every camera of each that passes.
func takeHooks(ctx context.Context, listener net.Listener, h home, c *cameraSet, w *wellness, log *slog.Logger) {
	web := hooks.Server(&hooks.Handler{
		Keys: &hooks.Keyed{Keys: func() []string {
			keys, _ := h.keys()
			list := make([]string, 0, len(keys))
			for _, key := range keys {
				list = append(list, key)
			}
			return list
		}},
		Heard: c.heard,
		Log:   log,
	})
	go func() {
		<-ctx.Done()
		_ = web.Close()
	}()
	go func() {
		if err := web.Serve(listener); err != nil && !errors.Is(err, http.ErrServerClosed) {
			log.Error("the program stopped taking hooks", "error", err)
			w.hooksDown.Store(true)
		}
	}()
}

// The files and folder in the program's own folder that set-up saves: each camera's key, by its
// hardware's id, and the server the first key named where the settings fix none, with the fingerprint of
// its certificate after one space where the key was typed with one. A reset clears these and nothing
// else.
const (
	keysFolder = "keys"
	serverFile = "server"
)

// home is the program's server and the cameras' keys: the server fixed in its settings with the
// fingerprint they fix for it, or else the one the first key it took named with the fingerprint typed
// with it, and the keys set-up saved, all in its own folder.
type home struct {
	fixed    string
	fixedPin string
	state    string
}

// server is the program's server and the fingerprint every call to it pins, each empty for none.
func (h home) server() (string, string, error) {
	if h.fixed != "" {
		return h.fixed, h.fixedPin, nil
	}
	text, err := os.ReadFile(filepath.Join(h.state, serverFile))
	if errors.Is(err, fs.ErrNotExist) {
		return "", "", nil
	}
	if err != nil {
		return "", "", fmt.Errorf("reading the server it was set up with: %w", err)
	}
	address, pin, err := learnedServer(string(text))
	if err != nil {
		return "", "", fmt.Errorf("the server it was set up with cannot be read: reset it: %w", err)
	}
	return address, pin, nil
}

// learnedServer reads the server file: the address, and the fingerprint after one space where there is
// one.
func learnedServer(text string) (string, string, error) {
	fields := strings.Fields(text)
	if len(fields) == 0 || len(fields) > 2 {
		return "", "", errors.New("the file is not a server's address")
	}
	address, err := server.ServerAddress(fields[0])
	if err != nil || len(fields) == 1 {
		return address, "", err
	}
	pin, err := server.Fingerprint(fields[1])
	return address, pin, err
}

// keys are the cameras' keys, by the hardware's id. A file that is not a key is passed over.
func (h home) keys() (map[string]string, error) {
	entries, err := os.ReadDir(filepath.Join(h.state, keysFolder))
	if errors.Is(err, fs.ErrNotExist) {
		return map[string]string{}, nil
	}
	if err != nil {
		return nil, fmt.Errorf("reading the cameras' keys: %w", err)
	}
	keys := map[string]string{}
	for _, entry := range entries {
		if !entry.Type().IsRegular() || strings.HasSuffix(entry.Name(), ".new") {
			continue
		}
		text, err := os.ReadFile(filepath.Join(h.state, keysFolder, entry.Name()))
		if err != nil {
			return keys, fmt.Errorf("reading a camera's key: %w", err)
		}
		if key, named, _, err := server.ReadKey(strings.TrimSpace(string(text))); err == nil && named == "" {
			keys[entry.Name()] = key
		}
	}
	return keys, nil
}

// forgetKey removes a camera's key, which the server no longer takes, where the file still holds it.
// The server stays.
func (h home) forgetKey(id, key string) error {
	path := filepath.Join(h.state, keysFolder, id)
	text, err := os.ReadFile(path)
	if errors.Is(err, fs.ErrNotExist) || err == nil && strings.TrimSpace(string(text)) != key {
		return nil
	}
	if err != nil {
		return fmt.Errorf("reading the key: %w", err)
	}
	if err := os.Remove(path); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("removing the key: %w", err)
	}
	return nil
}

// save keeps what set-up took: the server the key named, where there is one to learn, with the
// fingerprint typed with it, and then the camera's key under its hardware's id, so a key is never kept
// with no server to use it at. Each is written in one step, readable by the program's user alone: the
// server mode 0600 and the key 0400.
func (h home) save(id, key, learned, pin string) error {
	if err := os.MkdirAll(filepath.Join(h.state, keysFolder), 0o700); err != nil {
		return fmt.Errorf("making the folder for the keys: %w", err)
	}
	if err := ownLikeFolder(filepath.Join(h.state, keysFolder), h.state); err != nil {
		return err
	}
	if learned != "" {
		if err := h.write(serverFile, strings.TrimSpace(learned+" "+pin), 0o600); err != nil {
			return fmt.Errorf("keeping the server: %w", err)
		}
	}
	if err := h.write(filepath.Join(keysFolder, id), key, 0o400); err != nil {
		return fmt.Errorf("saving the key: %w", err)
	}
	return nil
}

// write writes one file of the program's folder in one step, owned as the folder is.
func (h home) write(name, text string, mode os.FileMode) error {
	path := filepath.Join(h.state, name)
	next := path + ".new"
	_ = os.Remove(next)
	file, err := os.OpenFile(next, os.O_WRONLY|os.O_CREATE|os.O_EXCL, mode)
	if err != nil {
		return err
	}
	if _, err := file.WriteString(text + "\n"); err != nil {
		file.Close()
		return err
	}
	if err := file.Sync(); err != nil {
		file.Close()
		return err
	}
	if err := file.Close(); err != nil {
		return err
	}
	if err := ownLikeFolder(next, h.state); err != nil {
		return err
	}
	return os.Rename(next, path)
}

// The words set-up prints. A key is never among them.
const (
	saidAlreadySetUp  = "Already set up: this camera's key works. Reset the program to set it up again."
	saidNotAKey       = "That is not a key. Type the key, the address and any fingerprint as the Hardware page shows them."
	saidKeyNotGood    = "Key not good. Ask for the key to be shown again on the Hardware page."
	saidNoServer      = "That key does not say which server. Type the key with the server's address after it, as the Hardware page shows them."
	saidWrongServer   = "That key is for another server. Reset the program to move it to another server."
	saidNotTrusted    = "The server's certificate is not trusted, so the key was not sent. Check the server's address. Where the server's certificate is self-signed, type the key with the fingerprint the Hardware page shows, or add the certificate to this host's trust store: sudo install -m 0644 /etc/makerhome/certificates/server.crt /usr/local/share/ca-certificates/makerhome-server.crt && sudo update-ca-certificates"
	saidClockNotSet   = "The clock is not set yet. Wait a minute, then try again."
	saidOverLimit     = "Too many tries. Wait a minute, then try again."
	saidOffNetwork    = "Not on the building's network. Check that the server host's address is on the building's own network."
	saidNotTaken      = "The server did not take the key. Ask for the key to be shown again on the Hardware page."
	saidNotReached    = "The server could not be reached. Check the network, then try again."
	saidHeldUnreached = "This camera's key cannot reach its server, so nothing was changed. Check the network, or reset the program to set it up again."
	saidNotSaved      = "The key could not be saved. Run it as the account the service runs as."
	saidRedirected    = "The server answered from another address, so the key was not sent again. Check the server's address."
	saidNotReadable   = "The program's folder could not be read. Run it as the account the service runs as."
)

// setUp takes one camera's key typed at the host. line is what was typed: the key alone, or the key, one
// space and the server's address, and where the server's certificate is self-signed one more space and
// its fingerprint, which the check pins and which is kept with the server. A server named with another
// fingerprint than the program's own is another server. The key is checked by reading who is calling with it at the server,
// and saved under its hardware's id only where the server answers 200. Where that camera already has a
// key that works, or one that cannot reach its server, nothing changes. It prints what happened, and
// answers whether the camera is now set up. The key is never printed or logged, and is kept only in its
// file.
func setUp(line string, s settings.Settings, state string, client *http.Client, out io.Writer) bool {
	say := func(words string) bool { fmt.Fprintln(out, words); return false }
	h := home{fixed: s.Server, fixedPin: s.ServerCertificateFingerprint, state: state}
	held, err := h.keys()
	if err != nil {
		return say(saidNotReadable)
	}
	key, named, pin, err := server.ReadKey(strings.TrimSpace(line))
	if err != nil {
		return say(saidNotAKey)
	}
	own, ownPin, err := h.server()
	switch {
	case errors.Is(err, fs.ErrPermission):
		return say(saidNotReadable)
	case err != nil:
		return say(saidWrongServer)
	}
	learned := ""
	switch {
	case own != "" && named != "" && (!server.SameServer(own, named) || pin != ownPin):
		return say(saidWrongServer)
	case own == "" && named == "":
		return say(saidNoServer)
	case own == "":
		own, ownPin, learned = named, pin, named
	}
	hardware, err := checkKey(own, ownPin, key, client)
	if err != nil {
		return say(refusedWords(err))
	}
	if old, ok := held[hardware.ID]; ok && old != key {
		switch _, err := checkKey(own, ownPin, old, client); {
		case err == nil:
			return say(saidAlreadySetUp)
		case !errors.Is(err, server.ErrKeyRefused):
			return say(saidHeldUnreached)
		}
	}
	if err := h.save(hardware.ID, key, learned, ownPin); err != nil {
		return say(saidNotSaved)
	}
	name := hardware.Name
	if name == "" {
		name = "a camera barcode reader"
	}
	fmt.Fprintf(out, "Set up as %s. It starts within ten seconds.\n", name)
	return true
}

// checkKey reads who is calling with a key at a server, over the same checked HTTPS as every call,
// pinning the fingerprint given, or checking the trust store where it is empty. The key is sent only
// once the server's certificate is checked, so a server the host does not trust is given nothing.
func checkKey(address, pin, key string, client *http.Client) (server.Hardware, error) {
	caller, err := server.New(address, key, version, client)
	if err != nil {
		return server.Hardware{}, err
	}
	ctx, cancel := context.WithTimeout(context.Background(), callTimeout)
	defer cancel()
	return caller.Pinned(pin).Current(ctx)
}

// refusedWords is what a key the server did not take prints.
func refusedWords(err error) string {
	var status *server.StatusError
	switch {
	case errors.Is(err, server.ErrKeyRefused):
		return saidKeyNotGood
	case errors.Is(err, server.ErrNotTrusted):
		return saidNotTrusted
	case errors.Is(err, server.ErrClockNotSet):
		return saidClockNotSet
	case errors.Is(err, server.ErrOverLimit):
		return saidOverLimit
	case errors.Is(err, server.ErrAddressNotAllowed):
		return saidOffNetwork
	case errors.Is(err, server.ErrRedirected):
		return saidRedirected
	case errors.As(err, &status):
		return saidNotTaken
	}
	return saidNotReached
}

// reset clears every camera's key and the server set-up learned, and nothing else: not the settings.
// It says in plain lines what it cleared, and never prints a key.
func reset(state string, out io.Writer) error {
	say := func(format string, args ...any) { fmt.Fprintf(out, "reset: "+format+"\n", args...) }
	learned, _, _ := home{state: state}.server()
	folder := filepath.Join(state, keysFolder)
	entries, err := os.ReadDir(folder)
	switch {
	case errors.Is(err, fs.ErrNotExist):
	case errors.Is(err, fs.ErrPermission):
		return fmt.Errorf("%s could not be read: run it as the account the service runs as", folder)
	case err != nil:
		return fmt.Errorf("reading %s: %w", folder, err)
	}
	cleared := 0
	for _, entry := range entries {
		path := filepath.Join(folder, entry.Name())
		if err := os.Remove(path); err != nil && !errors.Is(err, fs.ErrNotExist) {
			return fmt.Errorf("%s could not be removed: run it as the account the service runs as", path)
		}
		if !strings.HasSuffix(entry.Name(), ".new") {
			cleared++
			say("cleared the key of the camera %s", entry.Name())
		}
	}
	if cleared == 0 {
		say("there was no camera's key to clear")
	}
	found := false
	for _, path := range []string{filepath.Join(state, serverFile), filepath.Join(state, serverFile+".new")} {
		err := os.Remove(path)
		switch {
		case err == nil:
			found = true
		case errors.Is(err, fs.ErrNotExist):
		case errors.Is(err, fs.ErrPermission):
			return fmt.Errorf("%s could not be removed: run it as the account the service runs as", path)
		default:
			return fmt.Errorf("removing %s: %w", path, err)
		}
	}
	switch {
	case found && learned != "":
		say("cleared the server it was set up with, %s", learned)
	case found:
		say("cleared the server it was set up with, which could not be read")
	default:
		say("it had no server learned at set-up")
	}
	say("kept the settings")
	return nil
}
