package update

import (
	"bytes"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"log/slog"
	"os"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/sys/unix"

	"makerhome/referenceReader/internal/release"
)

// Swap is the step that puts a new program in place, and puts the previous one back when the new one
// does not come up healthy. It runs as root, apart from the reader: the service manager runs Apply
// before each start of the reader, and a timer runs Check every minute. It is its own program, which
// an update never replaces, so a broken release cannot break the way back.
//
// It never trusts that the reader checked anything. It copies what the reader fetched into a folder of
// its own, and checks the copy against the release key before it installs it.
type Swap struct {
	// Program is the reader's program file, which only root can write.
	Program string
	// Fetched is the reader's folder for a release it has fetched: FetchedProgram and
	// FetchedStatement in it.
	Fetched string
	// Healthy is the file in which a running reader writes its version once it has had an answer
	// from the server.
	Healthy string
	// Own is the swap's own folder, which only root can write and the reader can read.
	Own string
	// PublicKey is the release key's public half.
	PublicKey ed25519.PublicKey
	// TrialFor and TrialStarts are how long, and over how many starts, a new program has to come up
	// healthy before the previous one is put back.
	TrialFor    time.Duration
	TrialStarts int
	// Restart starts the reader again, and is used by Check once it has put the previous program
	// back.
	Restart func() error
	Now     func() time.Time
	Log     *slog.Logger
}

// The names of the files in the reader's folder and in the swap's own.
const (
	FetchedProgram   = "program"
	FetchedStatement = "statement"
	// OutcomeFile is the swap's last outcome, which the reader reads as it starts.
	OutcomeFile = "outcome.json"
	// InstalledFile holds the version of the program in place, once it has come up healthy, or as
	// the install script found it.
	InstalledFile = "installed"
	previousFile  = "previous"
	trialFile     = "trial.json"
	wentBackFile  = "wentBack"
	incomingFile  = "incoming"
	lockFile      = "lock"
)

// Outcome is what the swap last did, as the reader reads it.
type Outcome struct {
	// What is trying, installed, refused or wentBack.
	What    string `json:"what"`
	Version string `json:"version"`
	// From is the version that was in place before, and for wentBack the version put back.
	From string `json:"from,omitempty"`
	// Why is the reason a release was refused, in plain words.
	Why string `json:"why,omitempty"`
}

// trial is a new program on trial: what it is, what it replaced, and how it has done so far.
type trial struct {
	Version  string    `json:"version"`
	Previous string    `json:"previous"`
	Started  time.Time `json:"started"`
	Starts   int       `json:"starts"`
}

// Apply runs before each start of the reader. A program on trial that has come up healthy is kept; one
// that has used its time or its starts is replaced by the previous program; one still on trial is
// counted one more start. With no trial, a release the reader has fetched is checked and, if it is
// good, put in place and put on trial.
func (s *Swap) Apply() error {
	unlock, err := s.lock()
	if err != nil {
		return err
	}
	defer unlock()
	t, err := s.trial()
	if err != nil {
		return err
	}
	if t != nil {
		decided, err := s.decide(t)
		if err != nil {
			return err
		}
		if !decided {
			t.Starts++
			s.Log.Info("the new program is still on trial", "version", t.Version, "start", t.Starts, "of", s.TrialStarts)
			return s.writeJSON(trialFile, t)
		}
	}
	return s.installFetched()
}

// Check runs from a timer while the reader runs. A program on trial that has come up healthy is kept,
// and one that has used its time without doing so is replaced and the reader started again, since a
// program that runs and never reaches the server would never stop by itself.
func (s *Swap) Check() error {
	unlock, err := s.lock()
	if err != nil {
		return err
	}
	t, err := s.trial()
	if err != nil || t == nil {
		unlock()
		return err
	}
	wentBack, err := s.decideAndTell(t)
	unlock()
	if err != nil || !wentBack {
		return err
	}
	if err := s.Restart(); err != nil {
		return fmt.Errorf("starting the reader again after putting its previous program back: %w", err)
	}
	return nil
}

// decide keeps a healthy program on trial or puts the previous one back, and answers whether it did
// either.
func (s *Swap) decide(t *trial) (bool, error) {
	healthy := s.healthy() == t.Version
	if !healthy && t.Starts < s.TrialStarts && s.Now().Sub(t.Started) < s.TrialFor {
		return false, nil
	}
	_, err := s.decideAndTell(t)
	return true, err
}

// decideAndTell keeps the program on trial if it has come up healthy, puts the previous one back if its
// time or starts are used, and does nothing otherwise. It answers whether it put the previous one back.
func (s *Swap) decideAndTell(t *trial) (bool, error) {
	if s.healthy() == t.Version {
		if err := s.writeFile(InstalledFile, []byte(t.Version+"\n"), 0o644); err != nil {
			return false, err
		}
		if err := s.remove(trialFile); err != nil {
			return false, err
		}
		s.Log.Info("the new program came up healthy and is kept", "version", t.Version, "previous", t.Previous)
		return false, s.writeJSON(OutcomeFile, Outcome{What: "installed", Version: t.Version, From: t.Previous})
	}
	if t.Starts < s.TrialStarts && s.Now().Sub(t.Started) < s.TrialFor {
		return false, nil
	}
	if err := s.putInPlace(filepath.Join(s.Own, previousFile)); err != nil {
		return false, fmt.Errorf("putting the previous program back: %w", err)
	}
	if err := s.writeFile(wentBackFile, []byte(t.Version+"\n"), 0o644); err != nil {
		return false, err
	}
	if err := s.remove(trialFile); err != nil {
		return false, err
	}
	s.Log.Error("the new program did not reach the server in its time, so the previous one is back", "version", t.Version, "putBack", t.Previous, "starts", t.Starts, "after", s.Now().Sub(t.Started).Round(time.Second))
	return true, s.writeJSON(OutcomeFile, Outcome{What: "wentBack", Version: t.Version, From: t.Previous})
}

// installFetched takes what the reader fetched, if anything, and puts it in place if it is good.
func (s *Swap) installFetched() error {
	statementPath, programPath := filepath.Join(s.Fetched, FetchedStatement), filepath.Join(s.Fetched, FetchedProgram)
	if !exists(statementPath) && !exists(programPath) {
		return nil
	}
	incoming := filepath.Join(s.Own, incomingFile)
	defer os.Remove(incoming)
	text, copyErr := s.take(statementPath, programPath, incoming)
	// What the reader fetched is gone either way, so a bad release is not tried at every start.
	for _, path := range []string{statementPath, programPath} {
		if err := os.Remove(path); err != nil && !errors.Is(err, fs.ErrNotExist) {
			s.Log.Error("what the reader fetched could not be removed", "file", path, "error", err)
		}
	}
	installed := s.installed()
	statement, why := s.check(text, copyErr, incoming, installed)
	if why != "" {
		s.Log.Error("the release the reader fetched is refused and not installed", "version", statement.Version, "why", why)
		return s.writeJSON(OutcomeFile, Outcome{What: "refused", Version: statement.Version, From: installed, Why: why})
	}
	if err := s.copyFile(s.Program, filepath.Join(s.Own, previousFile)); err != nil {
		return fmt.Errorf("keeping the previous program: %w", err)
	}
	if err := s.putInPlace(incoming); err != nil {
		return fmt.Errorf("putting the new program in place: %w", err)
	}
	s.Log.Info("a new program is in place and on trial", "version", statement.Version, "previous", installed, "trialFor", s.TrialFor, "starts", s.TrialStarts)
	if err := s.writeJSON(trialFile, trial{Version: statement.Version, Previous: installed, Started: s.Now(), Starts: 1}); err != nil {
		return err
	}
	return s.writeJSON(OutcomeFile, Outcome{What: "trying", Version: statement.Version, From: installed})
}

// take copies the fetched statement and program into the swap's own folder, and answers the
// statement's text. It follows no link and reads only plain files, no larger than a release can be.
func (s *Swap) take(statementPath, programPath, incoming string) ([]byte, error) {
	statement, err := openPlain(statementPath)
	if err != nil {
		return nil, err
	}
	text, err := io.ReadAll(io.LimitReader(statement, 4097))
	statement.Close()
	if err != nil {
		return nil, fmt.Errorf("reading the statement: %w", err)
	}
	program, err := openPlain(programPath)
	if err != nil {
		return text, err
	}
	defer program.Close()
	out, err := os.OpenFile(incoming, os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o700)
	if err != nil {
		return text, fmt.Errorf("making the copy: %w", err)
	}
	if _, err := io.Copy(out, io.LimitReader(program, release.Largest+1)); err != nil {
		out.Close()
		return text, fmt.Errorf("copying the program: %w", err)
	}
	if err := out.Close(); err != nil {
		return text, fmt.Errorf("copying the program: %w", err)
	}
	return text, nil
}

// check answers the statement and, where the release must not be installed, why in plain words.
func (s *Swap) check(text []byte, copyErr error, incoming, installed string) (release.Statement, string) {
	if len(s.PublicKey) != ed25519.PublicKeySize {
		return release.Statement{}, "this Pi has no release key to check it with"
	}
	statement, err := release.Read(text, s.PublicKey)
	if err != nil {
		return statement, "the statement: " + err.Error()
	}
	if copyErr != nil {
		return statement, copyErr.Error()
	}
	program, err := os.Open(incoming)
	if err != nil {
		return statement, "the copy cannot be read: " + err.Error()
	}
	defer program.Close()
	if err := statement.Matches(program); err != nil {
		return statement, err.Error()
	}
	if err := statement.Replaces(installed); err != nil {
		return statement, err.Error()
	}
	if s.wentBack() == statement.Version {
		return statement, statement.Version + " was put back once already"
	}
	return statement, ""
}

// putInPlace writes a program beside the reader's, then renames it over it in one step, so the
// reader's program is never half a file.
func (s *Swap) putInPlace(from string) error {
	next := s.Program + ".new"
	if err := s.copyFile(from, next); err != nil {
		return err
	}
	if err := os.Rename(next, s.Program); err != nil {
		return fmt.Errorf("renaming %s: %w", next, err)
	}
	return nil
}

// copyFile copies a program, synced, as root's and runnable by all.
func (s *Swap) copyFile(from, to string) error {
	in, err := os.Open(from)
	if err != nil {
		return fmt.Errorf("opening %s: %w", from, err)
	}
	defer in.Close()
	out, err := os.OpenFile(to+".part", os.O_WRONLY|os.O_CREATE|os.O_TRUNC, 0o755)
	if err != nil {
		return fmt.Errorf("making %s: %w", to, err)
	}
	if _, err := io.Copy(out, in); err != nil {
		out.Close()
		return fmt.Errorf("copying to %s: %w", to, err)
	}
	if err := out.Chmod(0o755); err != nil {
		out.Close()
		return fmt.Errorf("setting %s runnable: %w", to, err)
	}
	if err := out.Sync(); err != nil {
		out.Close()
		return fmt.Errorf("writing %s: %w", to, err)
	}
	if err := out.Close(); err != nil {
		return fmt.Errorf("writing %s: %w", to, err)
	}
	return os.Rename(to+".part", to)
}

func (s *Swap) lock() (func(), error) {
	if err := os.MkdirAll(s.Own, 0o755); err != nil {
		return nil, fmt.Errorf("making %s: %w", s.Own, err)
	}
	if err := os.Chmod(s.Own, 0o755); err != nil {
		return nil, fmt.Errorf("letting the reader read %s: %w", s.Own, err)
	}
	file, err := os.OpenFile(filepath.Join(s.Own, lockFile), os.O_RDWR|os.O_CREATE, 0o600)
	if err != nil {
		return nil, fmt.Errorf("opening the swap's lock: %w", err)
	}
	if err := unix.Flock(int(file.Fd()), unix.LOCK_EX); err != nil {
		file.Close()
		return nil, fmt.Errorf("taking the swap's lock: %w", err)
	}
	return func() { file.Close() }, nil
}

func (s *Swap) trial() (*trial, error) {
	text, err := os.ReadFile(filepath.Join(s.Own, trialFile))
	if errors.Is(err, fs.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, fmt.Errorf("reading the trial: %w", err)
	}
	var t trial
	if err := json.Unmarshal(text, &t); err != nil {
		return nil, fmt.Errorf("reading the trial: %w", err)
	}
	return &t, nil
}

// healthy is the version the running reader says has had an answer from the server.
func (s *Swap) healthy() string { return readSmall(s.Healthy) }

// installed is the version of the program in place, and empty where nothing says.
func (s *Swap) installed() string { return readSmall(filepath.Join(s.Own, InstalledFile)) }

func (s *Swap) wentBack() string { return readSmall(filepath.Join(s.Own, wentBackFile)) }

func (s *Swap) writeJSON(name string, value any) error {
	text, err := json.Marshal(value)
	if err != nil {
		return fmt.Errorf("writing %s: %w", name, err)
	}
	return s.writeFile(name, append(text, '\n'), 0o644)
}

// writeFile writes one of the swap's own files in one step, with the mode given whatever the umask,
// since the reader must read what the swap last did and the service's umask would hide it.
func (s *Swap) writeFile(name string, text []byte, mode os.FileMode) error {
	path := filepath.Join(s.Own, name)
	if err := os.WriteFile(path+".part", text, mode); err != nil {
		return fmt.Errorf("writing %s: %w", path, err)
	}
	if err := os.Chmod(path+".part", mode); err != nil {
		return fmt.Errorf("writing %s: %w", path, err)
	}
	if err := os.Rename(path+".part", path); err != nil {
		return fmt.Errorf("writing %s: %w", path, err)
	}
	return nil
}

func (s *Swap) remove(name string) error {
	if err := os.Remove(filepath.Join(s.Own, name)); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("removing %s: %w", name, err)
	}
	return nil
}

// ReadOutcome reads the swap's last outcome from its folder. It is empty where there is none.
func ReadOutcome(own string) Outcome {
	var o Outcome
	if text, err := os.ReadFile(filepath.Join(own, OutcomeFile)); err == nil {
		_ = json.Unmarshal(text, &o)
	}
	return o
}

// openPlain opens a file in the reader's folder for reading. It follows no link and opens nothing but
// a plain file, since the reader's user could put anything there.
func openPlain(path string) (*os.File, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|unix.O_NOFOLLOW|unix.O_NONBLOCK, 0)
	if err != nil {
		return nil, fmt.Errorf("opening %s: %w", filepath.Base(path), err)
	}
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() {
		file.Close()
		return nil, fmt.Errorf("%s is not a plain file", filepath.Base(path))
	}
	return file, nil
}

// readSmall reads a short line from a plain file, and is empty where there is none.
func readSmall(path string) string {
	file, err := openPlain(path)
	if err != nil {
		return ""
	}
	defer file.Close()
	text, _ := io.ReadAll(io.LimitReader(file, 64))
	return strings.TrimSpace(string(bytes.TrimRight(text, "\x00")))
}

func exists(path string) bool {
	_, err := os.Lstat(path)
	return err == nil
}

// Record is for the install script: a program installed by hand is the one in place, with the version
// given, and any trial, put back or last outcome is forgotten.
func (s *Swap) Record(version string) error {
	unlock, err := s.lock()
	if err != nil {
		return err
	}
	defer unlock()
	for _, name := range []string{trialFile, wentBackFile, OutcomeFile} {
		if err := s.remove(name); err != nil {
			return err
		}
	}
	if err := s.writeFile(InstalledFile, []byte(version+"\n"), 0o644); err != nil {
		return err
	}
	s.Log.Info("the program installed by hand is recorded", "version", version)
	return nil
}
