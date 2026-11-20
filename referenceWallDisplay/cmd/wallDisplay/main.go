// The wall display: it holds the hardware's key, reads the server every half of its pace, and serves
// the screen the Hardware page chose as a page on the loopback address, which a kiosk browser on the
// same device shows. With -setUp it takes a set-up code from standard input; with -reset it clears
// what a set-up code brought.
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
	"syscall"
	"time"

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

func main() {
	path := flag.String("settings", "/etc/makerhome-wall-display/settings.json", "the settings file")
	state := flag.String("state", "/var/lib/makerhome-wall-display", "the program's own folder, for the key a set-up code brings and the server it names")
	setUpFlag := flag.Bool("setUp", false, "read a set-up code from standard input, hand it to the server, save the key it gives, and stop")
	reset := flag.Bool("reset", false, "clear the key a set-up code brought and the server it named, say what was cleared, and stop; run it as root with the service stopped")
	showVersion := flag.Bool("version", false, "print the version and stop")
	flag.Parse()
	switch {
	case *showVersion:
		fmt.Println(version)
	case *reset:
		if err := resetDisplay(*state, os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, "reset:", err)
			os.Exit(1)
		}
	case *setUpFlag:
		s, err := settings.Read(*path)
		if err != nil {
			fmt.Fprintln(os.Stderr, "Not set up:", err)
			os.Exit(1)
		}
		fmt.Fprint(os.Stdout, "Set-up code: ")
		line, err := readQuietly(os.Stdin)
		fmt.Fprintln(os.Stdout)
		if err != nil {
			fmt.Fprintln(os.Stderr, "Not set up: no code was read.")
			os.Exit(1)
		}
		if !setUp(line, s, *state, &http.Client{Timeout: callTimeout}, os.Stdout) {
			os.Exit(1)
		}
	default:
		log := slog.New(slog.NewTextHandler(os.Stdout, nil))
		if err := run(*path, *state, log); err != nil {
			log.Error("the wall display could not start", "error", err)
			os.Exit(1)
		}
	}
}

// run reads the settings, opens the page's listener and runs the loop until it is told to stop.
func run(path, state string, log *slog.Logger) error {
	s, err := settings.Read(path)
	if err != nil {
		return err
	}
	listener, err := page.Listen(s.Port)
	if err != nil {
		return fmt.Errorf("opening the page's listener: %w", err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	board := &screens.Board{Organization: s.OrganizationName}
	web := &http.Server{Handler: page.Handler(board, s.Port, log), ReadHeaderTimeout: 5 * time.Second, ReadTimeout: 10 * time.Second, WriteTimeout: 10 * time.Second}
	go func() {
		if err := web.Serve(listener); err != nil && !errors.Is(err, http.ErrServerClosed) {
			log.Error("the page's listener stopped", "error", err)
			stop()
		}
	}()
	home := home{fixed: s.Server, state: state}
	client := &http.Client{Timeout: callTimeout}
	loop := &screens.Loop{
		Board: board,
		Log:   log,
		Connect: func() (screens.Caller, error) {
			server, key, err := home.current()
			if err != nil {
				return nil, err
			}
			return newClient(server, key, client)
		},
		KeyRefused: func() {
			if err := home.forgetKey(); err != nil {
				log.Error("the key the server refused could not be removed", "error", err)
			}
		},
		Address: address,
	}
	log.Info("the wall display has started", "version", version, "page", "http://"+listener.Addr().String()+"/")
	loop.Run(ctx)
	shutdown, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	_ = web.Shutdown(shutdown)
	log.Info("the wall display has stopped")
	return nil
}

// newClient is the server's client with the display's key.
func newClient(address, key string, client *http.Client) (screens.Caller, error) {
	return server.New(address, key, version, client)
}

// The files in the program's own folder that a set-up code brings: its key, and the server the code
// named where the settings fix none. A reset clears these two and nothing else.
const (
	keyFile    = "key"
	serverFile = "server"
)

// home is the display's server and key: the server fixed in its settings, or else the one the first
// set-up code named, and the key a set-up code brought, both in its own folder.
type home struct {
	fixed string
	state string
}

// server is the display's server, empty for none.
func (h home) server() (string, error) {
	if h.fixed != "" {
		return h.fixed, nil
	}
	text, err := os.ReadFile(filepath.Join(h.state, serverFile))
	if errors.Is(err, fs.ErrNotExist) {
		return "", nil
	}
	if err != nil {
		return "", fmt.Errorf("reading the server it was set up with: %w", err)
	}
	address, err := server.ServerAddress(strings.TrimSpace(string(text)))
	if err != nil {
		return "", fmt.Errorf("the server it was set up with cannot be read: reset it at the display: %w", err)
	}
	return address, nil
}

// key is the key a set-up code brought, empty for none.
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

// current is the server and the key to call with, or server.ErrNoKey or server.ErrNoServer.
func (h home) current() (string, string, error) {
	key, err := h.key()
	if err != nil {
		return "", "", err
	}
	if key == "" {
		return "", "", server.ErrNoKey
	}
	address, err := h.server()
	if err != nil {
		return "", "", err
	}
	if address == "" {
		return "", "", server.ErrNoServer
	}
	return address, key, nil
}

// forgetKey removes the saved key, which the server no longer takes. The server stays.
func (h home) forgetKey() error {
	if err := os.Remove(filepath.Join(h.state, keyFile)); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("removing the key: %w", err)
	}
	return nil
}

// save keeps what a set-up code brought: the server it named, where there is one to learn, and then
// the key, so a key is never kept with no server to use it at. Each is written in one step, readable by
// the program's user alone: the server mode 0600 and the key mode 0400.
func (h home) save(key, learned string) error {
	if err := os.MkdirAll(h.state, 0o700); err != nil {
		return fmt.Errorf("making the program's folder: %w", err)
	}
	if learned != "" {
		if err := h.write(serverFile, learned, 0o600); err != nil {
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

// The words set-up prints. A code is never among them.
const (
	saidAlreadySetUp = "Already set up. Revoke it on the Hardware page first."
	saidNotACode     = "That is not a set-up code. Type the code as the Hardware page shows it."
	saidCodeNotGood  = "That code is not good. Ask for a new set-up code."
	saidNoServer     = "That code does not say which server. Type the code with the server's address after it, as the Hardware page shows it."
	saidWrongServer  = "That code is for another server. Reset the display to move it to another server."
	saidNotTrusted   = "The server's certificate is not trusted, so the code was not sent. Check the server's address."
	saidClockNotSet  = "The clock is not set yet. Wait a minute, then try again."
	saidOverLimit    = "Too many tries. Wait a minute, then try again."
	saidOffNetwork   = "The server does not take set-up codes from this network. Check that the display is on the building's own network."
	saidNotTaken     = "The server did not take the code. Ask for a new set-up code."
	saidNotReached   = "The server could not be reached. Check the network, then try again."
	saidNotSaved     = "The key could not be saved. Run it as root, with sudo."
	saidRedirected   = "The server answered from another address, so the code was not sent again. Check the server's address."
	saidNotRoot      = "The display's folder could not be read. Run it as root, with sudo."
)

// setUp hands a set-up code to the server, once, and saves the key it gives. line is what was typed:
// the code alone, or the code, one space and the server's address. It prints what happened, and
// answers whether the display is now set up. It hands in the code alone, never the address, and the
// code is never printed, logged or kept.
func setUp(line string, s settings.Settings, state string, client *http.Client, out io.Writer) bool {
	say := func(words string) bool { fmt.Fprintln(out, words); return false }
	home := home{fixed: s.Server, state: state}
	switch key, err := home.key(); {
	case err != nil:
		// The folder or the key cannot be read: the command was not run as root.
		return say(saidNotRoot)
	case key != "":
		return say(saidAlreadySetUp)
	}
	code, named, err := server.ReadCode(strings.TrimSpace(line))
	if err != nil {
		return say(saidNotACode)
	}
	own, err := home.server()
	switch {
	case errors.Is(err, fs.ErrPermission):
		return say(saidNotRoot)
	case err != nil:
		return say(saidWrongServer)
	}
	learned := ""
	switch {
	case own != "" && named != "" && !server.SameServer(own, named):
		return say(saidWrongServer)
	case own == "" && named == "":
		return say(saidNoServer)
	case own == "":
		own, learned = named, named
	}
	ctx, cancel := context.WithTimeout(context.Background(), callTimeout)
	defer cancel()
	key, name, err := server.TakeCode(ctx, own, code, version, client)
	if err != nil {
		return say(refusedWords(err))
	}
	if err := home.save(key, learned); err != nil {
		return say(saidNotSaved)
	}
	if name == "" {
		name = "a wall display"
	}
	fmt.Fprintf(out, "Set up as %s.\n", name)
	return true
}

// refusedWords is what a set-up code the server did not take prints.
func refusedWords(err error) string {
	var status *server.StatusError
	switch {
	case errors.Is(err, server.ErrCodeGone):
		return saidCodeNotGood
	case errors.Is(err, server.ErrAlreadySetUp):
		return saidAlreadySetUp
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

// resetDisplay clears the key a set-up code brought and the server it named, and nothing else: not
// the settings. It says in plain lines what it cleared, and never prints a key.
func resetDisplay(state string, out io.Writer) error {
	say := func(format string, args ...any) { fmt.Fprintf(out, "reset: "+format+"\n", args...) }
	learned, _ := home{state: state}.server()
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
		say("cleared the key a set-up code brought, %s", filepath.Join(state, keyFile))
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
		say("it had no server from a set-up code")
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
