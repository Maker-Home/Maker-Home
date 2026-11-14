// The reader: it reads the settings, makes the plugins they name, and runs the loop until it is told
// to stop. It decides nothing. The server's answer is the only thing that switches the latch on.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io/fs"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/settings"
	"makerhome/referenceReader/plugins"
	_ "makerhome/referenceReader/plugins/builtin"
)

// version is the reader's version, set when it is built with -ldflags "-X main.version=...". The
// reader sends it to the server on every call.
var version = "dev"

func main() {
	path := flag.String("settings", "/etc/makerhome-reader/settings.json", "the settings file")
	flag.Parse()
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))
	if err := run(*path, log); err != nil {
		log.Error("the reader could not start", "error", err)
		os.Exit(1)
	}
}

func run(path string, log *slog.Logger) error {
	s, err := settings.Read(path)
	if err != nil {
		return err
	}
	env := plugins.Env{Log: log, Terminal: os.Stdin}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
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
			output = core.Retry(ctx, wanted.Kind, func() (plugins.Output, error) { return wanted.Make(env) }, 30*time.Second, log)
		}
		outputs = append(outputs, output)
	}

	seconds := func(n int) time.Duration { return time.Duration(n) * time.Second }
	client := &http.Client{Timeout: seconds(s.Timing.CallTimeout)}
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
			key, err := os.ReadFile(s.KeyFile)
			if errors.Is(err, fs.ErrNotExist) {
				return nil, core.ErrNoKey
			}
			if err != nil {
				return nil, fmt.Errorf("reading the key: %w", err)
			}
			return accesscheck.New(s.Server, strings.TrimSpace(string(key)), s.Device, version, client)
		},
	}

	log.Info("the reader has started", "version", version, "inputs", len(inputs), "outputs", len(outputs))
	core.Run(ctx, options, inputs, outputs, 75*time.Second)
	log.Info("the reader has stopped")
	return nil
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
