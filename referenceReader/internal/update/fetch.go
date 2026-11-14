package update

import (
	"context"
	"crypto/ed25519"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"time"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/release"
)

// Source is the server, as the reader's half of an update reaches it.
type Source interface {
	// Wanted is the version the server names for this reader, and empty where it names none.
	Wanted(ctx context.Context) (string, error)
	// Statement is a version's signed statement.
	Statement(ctx context.Context, version string) ([]byte, error)
	// Program is a version's program from the byte offset given. fromStart is set where the server
	// sent the whole file instead.
	Program(ctx context.Context, version string, offset int64) (body io.ReadCloser, fromStart bool, err error)
}

// The fault codes an update reports.
const (
	FaultFailed   = "updateFailed"
	FaultWentBack = "updateWentBack"
)

// Fetcher is the reader's half of an update.
type Fetcher struct {
	// Running is the version of the reader that is running.
	Running string
	// Folder is the reader's own folder for what it fetches, which the swap takes from.
	Folder string
	// Own is the swap's folder, where the reader reads what the swap last did.
	Own       string
	PublicKey ed25519.PublicKey
	// Source is the server, and is nil while the reader has no key.
	Source func() (Source, error)
	// DownloadFor is the longest one try at fetching the program may take.
	DownloadFor time.Duration
	Log         *slog.Logger
	// Now is the clock, which a test sets.
	Now func() time.Time

	// skip is a version that was refused or put back, which is not fetched again while the server
	// names it.
	skip string
	// fault is the update's fault, while there is one.
	fault   *core.Fault
	lastErr string
	// askAfter is when a server that answered it does not offer updates is asked again.
	askAfter time.Time
}

// handedFile names the version the reader last handed to the swap. A reader that starts again on
// another version knows the swap did not keep it, even where it cannot read what the swap did.
const handedFile = "handed"

// Start reads what the swap last did, so a release refused or put back is reported and not fetched
// again, and removes anything fetched before that the swap did not take.
func (f *Fetcher) Start() *core.Fault {
	for _, name := range []string{FetchedProgram, FetchedStatement} {
		_ = os.Remove(filepath.Join(f.Folder, name))
	}
	handed := ""
	if text, err := os.ReadFile(filepath.Join(f.Folder, handedFile)); err == nil {
		handed = strings.TrimSpace(string(text))
	}
	outcome := ReadOutcome(f.Own)
	switch {
	case outcome.What == "wentBack":
		f.skip = outcome.Version
		f.fault = &core.Fault{Code: FaultWentBack, Part: "update", Text: fmt.Sprintf("The update to %s did not reach the server in its time, so %s was put back", outcome.Version, orUnknown(outcome.From))}
		f.Log.Error("the last update was put back", "version", outcome.Version, "putBack", outcome.From)
	case outcome.What == "refused":
		f.skip = outcome.Version
		f.fault = &core.Fault{Code: FaultFailed, Part: "update", Text: fmt.Sprintf("The update to %s was refused: %s", orUnknown(outcome.Version), outcome.Why)}
		f.Log.Error("the last update was refused by the swap", "version", outcome.Version, "why", outcome.Why)
	case handed != "" && handed != f.Running && outcome.Version != handed:
		f.skip = handed
		f.fault = &core.Fault{Code: FaultFailed, Part: "update", Text: fmt.Sprintf("The update to %s was not put in place, and %s is still running", handed, f.Running)}
		f.Log.Error("the last update was not put in place, and is not fetched again while the server names it", "version", handed)
	case outcome.What == "installed" && outcome.Version == f.Running:
		f.Log.Info("this version came by an update and is kept", "version", outcome.Version, "previous", outcome.From)
	case outcome.What == "trying" && outcome.Version == f.Running:
		f.Log.Info("this version came by an update and is on trial until it reaches the server", "version", outcome.Version, "previous", outcome.From)
	}
	return f.fault
}

// Check asks the server which version to run and, where it is another, fetches and checks it. It
// answers whether an update is ready for the swap, and the update's fault, nil when there is none.
func (f *Fetcher) Check(ctx context.Context) (bool, *core.Fault) {
	now := time.Now()
	if f.Now != nil {
		now = f.Now()
	}
	if now.Before(f.askAfter) {
		return false, f.fault
	}
	source, err := f.Source()
	if err != nil {
		return false, f.fault
	}
	wanted, err := source.Wanted(ctx)
	if errors.Is(err, core.ErrNotOffered) {
		f.askAfter = now.Add(core.NotOfferedFor)
		f.Log.Info("the server does not offer updates, and is asked again in an hour", "error", err)
		return false, f.fault
	}
	if err != nil {
		f.quietly("the server could not be asked which version to run", err)
		return false, f.fault
	}
	f.lastErr = ""
	switch wanted {
	case "", f.Running:
		f.fault, f.skip = nil, ""
		return false, nil
	case f.skip:
		return false, f.fault
	}
	ready, why, again := f.fetch(ctx, source, wanted)
	if ready {
		f.fault = nil
		f.Log.Info("an update is fetched and checked, and is put in place when nothing is open", "version", wanted)
		return true, nil
	}
	if !again {
		f.skip = wanted
	}
	f.fault = &core.Fault{Code: FaultFailed, Part: "update", Text: fmt.Sprintf("The update to %s %s", wanted, why)}
	f.Log.Error("an update was not installed", "version", wanted, "why", why, "triedAgain", again)
	return false, f.fault
}

// fetch fetches and checks one version. Where it is not ready it answers why, in words that follow
// "The update to 0.3.0", and whether it is worth trying again.
func (f *Fetcher) fetch(ctx context.Context, source Source, version string) (ready bool, why string, again bool) {
	if !release.Numbered(version) {
		return false, "is refused: its version is not numbers with dots", false
	}
	text, err := source.Statement(ctx, version)
	if err != nil {
		return false, "could not be fetched, and is tried again later: " + err.Error(), true
	}
	statement, err := release.Read(text, f.PublicKey)
	if errors.Is(err, release.ErrSignature) {
		return false, "is refused: " + err.Error(), false
	}
	if err != nil {
		return false, "was cut short or cannot be read, and is tried again later: " + err.Error(), true
	}
	if statement.Version != version {
		return false, "is refused: its statement is for " + statement.Version, false
	}
	if err := statement.Replaces(f.Running); err != nil {
		return false, "is refused: " + err.Error(), false
	}
	if err := os.MkdirAll(f.Folder, 0o700); err != nil {
		return false, "could not be saved: " + err.Error(), true
	}
	part := filepath.Join(f.Folder, FetchedProgram+".part")
	if err := f.download(ctx, source, version, part, statement.Size); err != nil {
		return false, "was cut short, and is tried again later: " + err.Error(), true
	}
	program, err := os.Open(part)
	if err != nil {
		return false, "could not be read back: " + err.Error(), true
	}
	err = statement.Matches(program)
	program.Close()
	if err != nil {
		_ = os.Remove(part)
		return false, "did not match its statement, and is fetched again later: " + err.Error(), true
	}
	if err := os.WriteFile(filepath.Join(f.Folder, FetchedStatement), text, 0o600); err != nil {
		return false, "could not be saved: " + err.Error(), true
	}
	if err := os.Rename(part, filepath.Join(f.Folder, FetchedProgram)); err != nil {
		return false, "could not be saved: " + err.Error(), true
	}
	if err := os.WriteFile(filepath.Join(f.Folder, handedFile), []byte(version+"\n"), 0o600); err != nil {
		return false, "could not be saved: " + err.Error(), true
	}
	return true, "", false
}

// download fetches the program into the part file, going on from what an earlier try left there, so a
// weak network gets a little further each time. It writes no more than the statement's size.
func (f *Fetcher) download(ctx context.Context, source Source, version, part string, size int64) error {
	file, err := os.OpenFile(part, os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return fmt.Errorf("opening %s: %w", part, err)
	}
	defer file.Close()
	have, err := file.Seek(0, io.SeekEnd)
	if err != nil {
		return fmt.Errorf("reading %s: %w", part, err)
	}
	if have >= size {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, f.DownloadFor)
	defer cancel()
	body, fromStart, err := source.Program(ctx, version, have)
	if err != nil {
		return err
	}
	defer body.Close()
	if fromStart {
		if err := file.Truncate(0); err != nil {
			return fmt.Errorf("starting %s again: %w", part, err)
		}
		if _, err := file.Seek(0, io.SeekStart); err != nil {
			return fmt.Errorf("starting %s again: %w", part, err)
		}
		have = 0
	}
	written, err := io.Copy(file, io.LimitReader(body, size-have))
	if err != nil {
		return fmt.Errorf("after %d of %d bytes: %w", have+written, size, err)
	}
	if have+written < size {
		return fmt.Errorf("the server sent %d of %d bytes", have+written, size)
	}
	return nil
}

// quietly logs a failure only when it differs from the one before, so a server that has no updates to
// give does not fill the journal.
func (f *Fetcher) quietly(what string, err error) {
	if err.Error() != f.lastErr {
		f.Log.Info(what, "error", err)
		f.lastErr = err.Error()
	}
}

// Run checks for an update now and then every so often until one is ready or the context ends. It
// tells the loop each change of the update's fault, and once, that an update is ready.
func (f *Fetcher) Run(ctx context.Context, every time.Duration, faults chan<- core.FaultChange, ready chan<- struct{}) {
	tell := func(was, now *core.Fault) {
		if was == nil && now == nil || was != nil && now != nil && *was == *now {
			return
		}
		change := core.FaultChange{Down: now != nil}
		if now != nil {
			change.Fault = *now
		} else {
			change.Fault = *was
		}
		if was != nil && now != nil && (was.Code != now.Code) {
			select {
			case faults <- core.FaultChange{Fault: *was}:
			case <-ctx.Done():
				return
			}
		}
		select {
		case faults <- change:
		case <-ctx.Done():
		}
	}
	// What the swap last did is reported only once the server has said which version it names, so
	// that a fault the server no longer cares about is not reported for a moment at each start.
	f.Start()
	var fault *core.Fault
	for {
		isReady, now := f.Check(ctx)
		tell(fault, now)
		fault = now
		if isReady {
			select {
			case ready <- struct{}{}:
			case <-ctx.Done():
			}
			return
		}
		select {
		case <-ctx.Done():
			return
		case <-time.After(every):
		}
	}
}

func orUnknown(version string) string {
	if version == "" {
		return "the version before"
	}
	return version
}
