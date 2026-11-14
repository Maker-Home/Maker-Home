// The step that swaps the reader's program, run as root and never as the reader's user. It is a
// program of its own, which an update never replaces, so a broken release cannot break the way back.
//
//	makerhome-update apply   before each start of the reader: keep, put back or put in place
//	makerhome-update check   every minute, from a timer: put back a program that has run its time
//	                         without reaching the server, and start the reader again
//	makerhome-update record  as the install script installs a program by hand: record its version and
//	                         forget any trial
//
// It checks what the reader fetched against the release key itself, and never trusts that the reader
// did. What it does is in internal/update.
package main

import (
	"flag"
	"fmt"
	"log/slog"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"

	"makerhome/referenceReader/internal/release"
	"makerhome/referenceReader/internal/update"
)

func main() {
	if len(os.Args) < 2 {
		fmt.Fprintln(os.Stderr, "usage: makerhome-update apply|check|record [flags]")
		os.Exit(2)
	}
	what := os.Args[1]
	flags := flag.NewFlagSet(what, flag.ExitOnError)
	program := flags.String("program", "/usr/local/bin/makerhome-reader", "the reader's program file")
	state := flags.String("state", "/var/lib/makerhome-reader", "the reader's own folder")
	own := flags.String("own", "/var/lib/makerhome-update", "this step's own folder")
	key := flags.String("key", "/etc/makerhome-reader/release.pub", "the release key's public half")
	trialFor := flags.Duration("trialFor", 5*time.Minute, "how long a new program has to reach the server")
	trialStarts := flags.Int("trialStarts", 3, "how many starts a new program has to reach the server in")
	service := flags.String("service", "makerhome-reader", "the reader's service, started again after a put back")
	version := flags.String("version", "", "for record: the version of the program installed by hand")
	_ = flags.Parse(os.Args[2:])
	log := slog.New(slog.NewTextHandler(os.Stdout, nil))

	swap := &update.Swap{
		Program: *program, Fetched: filepath.Join(*state, "update"), Healthy: filepath.Join(*state, "healthy"), Own: *own,
		TrialFor: *trialFor, TrialStarts: *trialStarts, Now: time.Now, Log: log,
		Restart: func() error {
			return exec.Command("systemctl", "restart", "--no-block", *service).Run()
		},
	}
	var err error
	switch what {
	case "apply", "check":
		// With no release key nothing fetched can be checked, so nothing is installed, and a program on
		// trial is still kept or put back.
		if text, readErr := os.ReadFile(*key); readErr == nil {
			if swap.PublicKey, err = release.PublicKey(text); err != nil {
				log.Error("the release key cannot be read, so no update is installed", "file", *key, "error", err)
			}
		}
		if what == "apply" {
			err = swap.Apply()
		} else {
			err = swap.Check()
		}
	case "record":
		err = swap.Record(strings.TrimSpace(*version))
	default:
		fmt.Fprintln(os.Stderr, "usage: makerhome-update apply|check|record [flags]")
		os.Exit(2)
	}
	if err != nil {
		// The reader is started whatever happens here: a failure to swap never stops it.
		log.Error("the swap failed", "step", what, "error", err)
		if what == "record" {
			os.Exit(1)
		}
	}
}
