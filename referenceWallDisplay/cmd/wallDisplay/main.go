// The wall display: it holds the hardware's key, reads the server every half of its pace, serves the
// screens it draws itself as a page on the loopback address, and points the kiosk browser on the same
// device at that page, the site's hardware page or a web page, as the screen the Hardware page chose
// names. With -setUp it takes the key the Hardware page shows from standard input; with -reset it clears
// what set-up saved.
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
	"strings"
	"sync/atomic"
	"syscall"
	"time"
	// The time zone database, so the organization's time zone is known on a device that has none.
	_ "time/tzdata"

	"makerhome/referenceWallDisplay/internal/hooks"
	"makerhome/referenceWallDisplay/internal/kiosk"
	"makerhome/referenceWallDisplay/internal/page"
	"makerhome/referenceWallDisplay/internal/screens"
	"makerhome/referenceWallDisplay/internal/server"
	"makerhome/referenceWallDisplay/internal/settings"
)

// version is the program's version, set when it is built with -ldflags "-X main.version=...". Every
// call to the server carries it.
var version = "dev"

// callTimeout is the longest one call to the server may take.
const callTimeout = 10 * time.Second

// options are what the command line asks for. None of them is a key: a key is read from standard
// input alone.
type options struct {
	settings    string
	state       string
	run         string
	policy      string
	setUp       bool
	reset       bool
	showVersion bool
}

// errArguments is a command line that is not the program's options. It never carries what was typed,
// which may be a key.
var errArguments = errors.New("the options are -settings, -state, -run, -policy, -setUp, -reset and -version, and nothing else; set-up asks for the key")

// parseOptions reads the command line. Anything that is not one of the options is refused, and what
// was typed is never printed or put in the error, so a key typed on the command line goes nowhere.
func parseOptions(args []string, help io.Writer) (options, error) {
	var o options
	set := flag.NewFlagSet("makerhome-wall-display", flag.ContinueOnError)
	set.SetOutput(io.Discard)
	set.StringVar(&o.settings, "settings", "/etc/makerhome-wall-display/settings.json", "the settings file")
	set.StringVar(&o.state, "state", "/var/lib/makerhome-wall-display", "the program's own folder, for the key set-up saves and the server it learns")
	set.StringVar(&o.run, "run", "/run/makerhome-wall-display", "the run folder, for the address the kiosk browser is started on; empty for none")
	set.StringVar(&o.policy, "policy", "", "the browser's managed policy file the program writes, its allow-list; empty for none")
	set.BoolVar(&o.setUp, "setUp", false, "read the key, the server's address and the fingerprint of its certificate from standard input, check the key with the server, save it, and stop")
	set.BoolVar(&o.reset, "reset", false, "clear the key set-up saved and the server it learned, say what was cleared, and stop; run it as root with the service stopped")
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
		if err := resetDisplay(o.state, os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, "reset:", err)
			os.Exit(1)
		}
	case o.setUp:
		s, err := settings.Read(o.settings)
		if err != nil {
			fmt.Fprintln(os.Stderr, "Not set up:", err)
			os.Exit(1)
		}
		if !setUpFromInput(os.Stdin, s, o.state, &http.Client{Timeout: callTimeout, Transport: &server.Transport{}}, os.Stdout, os.Stderr) {
			os.Exit(1)
		}
	default:
		log := slog.New(slog.NewTextHandler(os.Stdout, nil))
		if err := run(o, log); err != nil {
			log.Error("the wall display could not start", "error", err)
			os.Exit(1)
		}
	}
}

// setUpFromInput asks for the key, reads one line from in without showing it, and takes it as setUp
// does. It answers whether the display is now set up.
func setUpFromInput(in *os.File, s settings.Settings, state string, client *http.Client, out, errs io.Writer) bool {
	fmt.Fprint(out, "Key: ")
	line, err := readQuietly(in)
	fmt.Fprintln(out)
	if err != nil {
		fmt.Fprintln(errs, "Not set up: no key was read.")
		return false
	}
	return setUp(line, s, state, client, out)
}

// run reads the settings, opens the page's listener and runs the loop until it is told to stop.
func run(o options, log *slog.Logger) error {
	state := o.state
	s, err := settings.Read(o.settings)
	if err != nil {
		return err
	}
	listener, err := page.Listen(s.Port)
	if err != nil {
		return fmt.Errorf("opening the page's listener: %w", err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	board := &screens.Board{}
	web := &http.Server{Handler: page.Handler(board, s.Port, log), ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 10 * time.Second}
	go func() {
		if err := web.Serve(listener); err != nil && !errors.Is(err, http.ErrServerClosed) {
			log.Error("the page's listener stopped", "error", err)
			stop()
		}
	}()
	home := home{fixed: s.Server, fixedPin: s.ServerCertificateFingerprint, state: state}
	// Each call pins the fingerprint kept with the server where one is, and checks the trust store where
	// none is (server.Transport).
	client := &http.Client{Timeout: callTimeout, Transport: &server.Transport{}}
	port := &server.HookPort{Port: s.HookPort}
	w := &wellness{page: func() error { return pageAnswers(s.Port) }}
	browser := &kiosk.Kiosk{Own: fmt.Sprintf("http://127.0.0.1:%d/", s.Port), PolicyFile: o.policy, Service: kiosk.ReadService, Log: log}
	if o.run != "" {
		browser.PageFile = filepath.Join(o.run, "page")
	}
	heard, err := listenForHooks(ctx, s.HookPort, home, &w.hooksDown, log)
	if err != nil {
		// A port that cannot be taken is no reason to stop: the display lives by its heartbeat, and
		// tells the server no port.
		log.Error("the display takes no hooks, and lives by its heartbeat", "error", err)
		port.Port = 0
	}
	newLoop := func(health *screens.Health) *screens.Loop {
		return &screens.Loop{
			Board:  board,
			Log:    log,
			Hooks:  heard,
			Health: health,
			Site:   s.Site,
			Kiosk:  browser,
			Connect: func() (screens.Caller, error) {
				server, key, pin, err := home.current()
				if err != nil {
					return nil, err
				}
				return newClient(server, key, pin, client, port)
			},
			KeyRefused: func() {
				if err := home.forgetKey(); err != nil {
					log.Error("the key the server refused could not be removed", "error", err)
				}
			},
			Address: address,
		}
	}
	log.Info("the wall display has started", "version", version, "page", "http://"+listener.Addr().String()+"/")
	k := &keeper{start: func(ctx context.Context, health *screens.Health) { newLoop(health).Run(ctx) }, within: restartWait, every: keepEvery, log: log}
	w.keeper = k
	kept := make(chan struct{})
	go func() { defer close(kept); k.run(ctx) }()
	n := newNotifier(os.Getenv("NOTIFY_SOCKET"))
	if n != nil {
		watchdog := watchdogTime(os.Getenv("WATCHDOG_USEC"))
		log.Info("the display tells the service manager's watchdog it is alive while it is well", "every", (watchdog / 3).String())
		go func() {
			waitForPage(ctx, w.page)
			if err := n.ready(); err != nil {
				log.Error("the service manager could not be told the display is ready", "error", err)
			}
			pet(ctx, n, watchdog, w.well, log)
		}()
	}
	<-ctx.Done()
	select {
	case <-kept:
	case <-time.After(restartWait):
		log.Error("the display's loop did not end in time")
	}
	shutdown, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	_ = web.Shutdown(shutdown)
	log.Info("the wall display has stopped")
	return nil
}

// newClient is the server's client with the display's key, pinning the fingerprint kept with the server
// where one is, and naming in each health report the port the display takes hooks on.
func newClient(address, key, pin string, client *http.Client, port *server.HookPort) (screens.Caller, error) {
	caller, err := server.New(address, key, version, client)
	if err != nil {
		return nil, err
	}
	return caller.Pinned(pin).Hooking(port), nil
}

// listenForHooks takes the server's hook on a port of every address of the device until the context
// ends (docs/design.md HW-7), and answers the channel that carries a word for each hook that passes.
// Port 0 takes none, and answers nil.
func listenForHooks(ctx context.Context, port int, h home, down *atomic.Bool, log *slog.Logger) (<-chan struct{}, error) {
	listener, err := hooks.Listen(port)
	if err != nil || listener == nil {
		return nil, err
	}
	log.Info("the display takes the server's hook", "port", port)
	return takeHooks(ctx, listener, h, down, log), nil
}

// takeHooks serves the server's hook on a listener until the context ends, each checked with the secret
// of the key the display holds now, and answers the channel that carries a word for each that passes. It
// holds one word at most, so hooks that come while one waits are one. Where the listener stops by itself,
// down is set, so the display is no longer well; down may be nil.
func takeHooks(ctx context.Context, listener net.Listener, h home, down *atomic.Bool, log *slog.Logger) <-chan struct{} {
	heard := make(chan struct{}, 1)
	web := hooks.Server(&hooks.Handler{
		Keys: &hooks.Keyed{Key: func() (string, bool) {
			_, key, _, err := h.current()
			return key, err == nil
		}},
		Heard: func() {
			select {
			case heard <- struct{}{}:
			default:
			}
		},
		Log: log,
	})
	go func() {
		<-ctx.Done()
		_ = web.Close()
	}()
	go func() {
		if err := web.Serve(listener); err != nil && !errors.Is(err, http.ErrServerClosed) {
			log.Error("the display stopped taking hooks", "error", err)
			if down != nil {
				down.Store(true)
			}
		}
	}()
	return heard
}

// The files in the program's own folder that set-up saves: the key, and the server the key named where
// the settings fix none, with the fingerprint of its certificate after one space where the key was typed
// with one. A reset clears these two and nothing else.
const (
	keyFile    = "key"
	serverFile = "server"
)

// home is the display's server and key: the server fixed in its settings with the fingerprint they fix
// for it, or else the one the first key it took named with the fingerprint typed with it, and the key
// set-up saved, both in its own folder.
type home struct {
	fixed    string
	fixedPin string
	state    string
}

// server is the display's server and the fingerprint every call to it pins, each empty for none.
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
		return "", "", fmt.Errorf("the server it was set up with cannot be read: reset it at the display: %w", err)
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

// key is the key set-up saved, empty for none.
func (h home) key() (string, error) {
	text, err := os.ReadFile(filepath.Join(h.state, keyFile))
	if errors.Is(err, fs.ErrNotExist) {
		return "", nil
	}
	if err != nil {
		return "", fmt.Errorf("reading the key: %w", err)
	}
	return strings.TrimSpace(string(text)), nil
}

// current is the server, the key to call with and the fingerprint the call pins, empty for none, or
// server.ErrNoKey or server.ErrNoServer.
func (h home) current() (string, string, string, error) {
	key, err := h.key()
	if err != nil {
		return "", "", "", err
	}
	if key == "" {
		return "", "", "", server.ErrNoKey
	}
	address, pin, err := h.server()
	if err != nil {
		return "", "", "", err
	}
	if address == "" {
		return "", "", "", server.ErrNoServer
	}
	return address, key, pin, nil
}

// forgetKey removes the saved key, which the server no longer takes. The server stays.
func (h home) forgetKey() error {
	if err := os.Remove(filepath.Join(h.state, keyFile)); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("removing the key: %w", err)
	}
	return nil
}

// save keeps what set-up took: the server the key named, where there is one to learn, with the
// fingerprint typed with it, and then the key, so a key is never kept with no server to use it at. Each
// is written in one step, readable by the program's user alone: the server mode 0600 and the key mode
// 0400.
func (h home) save(key, learned, pin string) error {
	if err := os.MkdirAll(h.state, 0o700); err != nil {
		return fmt.Errorf("making the program's folder: %w", err)
	}
	if learned != "" {
		if err := h.write(serverFile, strings.TrimSpace(learned+" "+pin), 0o600); err != nil {
			return fmt.Errorf("keeping the server: %w", err)
		}
	}
	if err := h.write(keyFile, key, 0o400); err != nil {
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
	saidAlreadySetUp  = "Already set up. Reset the display to set it up again."
	saidNotAKey       = "That is not a key. Type the key, the address and any fingerprint as the Hardware page shows them."
	saidKeyNotGood    = "Key not good. Ask for the key to be shown again on the Hardware page."
	saidNoServer      = "That key does not say which server. Type the key with the server's address after it, as the Hardware page shows them."
	saidWrongServer   = "That key is for another server. Reset the display to move it to another server."
	saidNotTrusted    = "The server's certificate is not trusted, so the key was not sent. Check the server's address."
	saidClockNotSet   = "The clock is not set yet. Wait a minute, then try again."
	saidOverLimit     = "Too many tries. Wait a minute, then try again."
	saidOffNetwork    = "Not on the building's network. Check that the display is on the building's own network."
	saidNotTaken      = "The server did not take the key. Ask for the key to be shown again on the Hardware page."
	saidNotReached    = "The server could not be reached. Check the network, then try again."
	saidHeldUnreached = "The display cannot reach its server with the key it has, so nothing was changed. Check the network, or reset the display to set it up again."
	saidNotSaved      = "The key could not be saved. Run it as root, with sudo."
	saidRedirected    = "The server answered from another address, so the key was not sent again. Check the server's address."
	saidNotRoot       = "The display's folder could not be read. Run it as root, with sudo."
)

// setUp takes a key typed at the display. line is what was typed: the key alone, or the key, one space
// and the server's address, and where the server's certificate is self-signed one more space and its
// fingerprint, which the check pins and which is kept with the server. A server named with another
// fingerprint than the display's own is another server. A display with no key, or whose key the server refuses, checks the new key
// by reading who is calling with it at its server, and saves it only where the server answers 200. A
// display whose key works, or whose key cannot reach its server, changes nothing. It prints what
// happened, and answers whether the display is now set up. The key is never printed or logged, and is
// kept only in the key file.
func setUp(line string, s settings.Settings, state string, client *http.Client, out io.Writer) bool {
	say := func(words string) bool { fmt.Fprintln(out, words); return false }
	home := home{fixed: s.Server, fixedPin: s.ServerCertificateFingerprint, state: state}
	held, err := home.key()
	if err != nil {
		// The folder or the key cannot be read: the command was not run as root.
		return say(saidNotRoot)
	}
	key, named, pin, err := server.ReadKey(strings.TrimSpace(line))
	if err != nil {
		return say(saidNotAKey)
	}
	own, ownPin, err := home.server()
	switch {
	case errors.Is(err, fs.ErrPermission):
		return say(saidNotRoot)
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
	if held != "" {
		switch _, err := checkKey(own, ownPin, held, client); {
		case err == nil:
			return say(saidAlreadySetUp)
		case !errors.Is(err, server.ErrKeyRefused):
			return say(saidHeldUnreached)
		}
	}
	hardware, err := checkKey(own, ownPin, key, client)
	if err != nil {
		return say(refusedWords(err))
	}
	if err := home.save(key, learned, ownPin); err != nil {
		return say(saidNotSaved)
	}
	name := hardware.Name
	if name == "" {
		name = "a wall display"
	}
	fmt.Fprintf(out, "Set up as %s.\n", name)
	return true
}

// checkKey reads who is calling with a key at a server, over the same checked HTTPS as every call,
// pinning the fingerprint given, or checking the trust store where it is empty. The key is sent only
// once the server's certificate is checked, so a server the device does not trust is given nothing.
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

// resetDisplay clears the key set-up saved and the server it learned, and nothing else: not
// the settings. It says in plain lines what it cleared, and never prints a key.
func resetDisplay(state string, out io.Writer) error {
	say := func(format string, args ...any) { fmt.Fprintf(out, "reset: "+format+"\n", args...) }
	learned, _, _ := home{state: state}.server()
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
	switch found, err := clear(keyFile); {
	case err != nil:
		return err
	case found:
		say("cleared the key set-up saved, %s", filepath.Join(state, keyFile))
	default:
		say("there was no key to clear")
	}
	switch found, err := clear(serverFile); {
	case err != nil:
		return err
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

// address is the device's own address on the network, which a display that is not set up shows so
// that a person can find it, and empty where it has none.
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
	return ""
}
