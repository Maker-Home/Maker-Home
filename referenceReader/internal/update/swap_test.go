package update

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"io"
	"log/slog"
	"os"
	"path/filepath"
	"testing"
	"time"

	"golang.org/x/sys/unix"

	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/release"
)

// pi is a Pi in a temporary folder: the reader's program, the reader's own folder and the swap's.
type pi struct {
	t       *testing.T
	swap    *Swap
	private ed25519.PrivateKey
	now     time.Time
	started int
}

func newPi(t *testing.T, running string) *pi {
	t.Helper()
	public, private, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	root := t.TempDir()
	p := &pi{t: t, private: private, now: time.Unix(5000, 0)}
	p.swap = &Swap{
		Program: filepath.Join(root, "bin", "makerhome-reader"), Fetched: filepath.Join(root, "reader", "update"),
		Healthy: filepath.Join(root, "reader", "healthy"), Own: filepath.Join(root, "swap"), PublicKey: public,
		TrialFor: 5 * time.Minute, TrialStarts: 3, Now: func() time.Time { return p.now },
		Restart: func() error { p.started++; return nil }, Log: slog.New(slog.DiscardHandler),
	}
	for _, folder := range []string{filepath.Dir(p.swap.Program), p.swap.Fetched} {
		if err := os.MkdirAll(folder, 0o755); err != nil {
			t.Fatal(err)
		}
	}
	p.write(p.swap.Program, "program "+running)
	if err := p.swap.Record(running); err != nil {
		t.Fatal(err)
	}
	return p
}

func (p *pi) write(path, text string) {
	p.t.Helper()
	if err := os.WriteFile(path, []byte(text), 0o755); err != nil {
		p.t.Fatal(err)
	}
}

// fetch puts a release in the reader's folder as the reader would, signed with the key given.
func (p *pi) fetch(version, backFrom string, key ed25519.PrivateKey, program string) {
	p.t.Helper()
	statement, err := release.Sign(bytes.NewReader([]byte(program)), version, backFrom, key)
	if err != nil {
		p.t.Fatal(err)
	}
	p.write(filepath.Join(p.swap.Fetched, FetchedStatement), string(statement))
	p.write(filepath.Join(p.swap.Fetched, FetchedProgram), program)
}

func (p *pi) program() string {
	text, err := os.ReadFile(p.swap.Program)
	if err != nil {
		p.t.Fatal(err)
	}
	return string(text)
}

func (p *pi) apply() Outcome {
	p.t.Helper()
	if err := p.swap.Apply(); err != nil {
		p.t.Fatal(err)
	}
	return ReadOutcome(p.swap.Own)
}

func (p *pi) healthy(version string) { p.write(p.swap.Healthy, version+"\n") }

func TestAGoodReleaseIsPutInPlaceOnTrialAndKeptOnceItReachesTheServer(t *testing.T) {
	p := newPi(t, "0.2.0")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "trying" || outcome.Version != "0.3.0" || outcome.From != "0.2.0" {
		t.Fatalf("outcome %+v", outcome)
	}
	if p.program() != "program 0.3.0" {
		t.Fatalf("the program is %q", p.program())
	}
	info, err := os.Stat(p.swap.Program)
	if err != nil || info.Mode().Perm() != 0o755 {
		t.Fatalf("the program's mode is %v: %v", info.Mode(), err)
	}
	if _, err := os.Stat(filepath.Join(p.swap.Fetched, FetchedProgram)); err == nil {
		t.Fatal("what the reader fetched was left behind")
	}
	p.healthy("0.3.0")
	if err := p.swap.Check(); err != nil {
		t.Fatal(err)
	}
	if outcome := ReadOutcome(p.swap.Own); outcome.What != "installed" || p.swap.installed() != "0.3.0" || p.started != 0 {
		t.Fatalf("outcome %+v, installed %q, started %d", outcome, p.swap.installed(), p.started)
	}
	if previous, _ := os.ReadFile(filepath.Join(p.swap.Own, previousFile)); string(previous) != "program 0.2.0" {
		t.Fatalf("the previous program kept is %q", previous)
	}
}

func TestTheSwapChecksTheSignatureItselfAndRefusesAnotherKeysRelease(t *testing.T) {
	p := newPi(t, "0.2.0")
	_, other, _ := ed25519.GenerateKey(rand.Reader)
	p.fetch("0.3.0", "", other, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "refused" || outcome.Why == "" {
		t.Fatalf("outcome %+v", outcome)
	}
	if p.program() != "program 0.2.0" {
		t.Fatal("a release another key signed was installed")
	}
	if _, err := os.Stat(filepath.Join(p.swap.Fetched, FetchedProgram)); err == nil {
		t.Fatal("the refused release was left to be tried again")
	}
}

func TestAProgramThatIsNotTheOneItsStatementNamesIsRefused(t *testing.T) {
	for name, program := range map[string]string{"cut short": "program 0", "changed": "program 0.9.9"} {
		p := newPi(t, "0.2.0")
		p.fetch("0.3.0", "", p.private, "program 0.3.0")
		p.write(filepath.Join(p.swap.Fetched, FetchedProgram), program)
		if outcome := p.apply(); outcome.What != "refused" || p.program() != "program 0.2.0" {
			t.Fatalf("%s: outcome %+v, program %q", name, outcome, p.program())
		}
	}
}

func TestAnOlderReleaseIsRefusedUnlessItsStatementAllowsGoingBackFromTheVersionRunning(t *testing.T) {
	p := newPi(t, "0.4.0")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "refused" || p.program() != "program 0.4.0" {
		t.Fatalf("an older release went in: %+v", outcome)
	}
	p.fetch("0.3.0", "0.5.0", p.private, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "refused" {
		t.Fatalf("a release allowed back from another version went in: %+v", outcome)
	}
	p.fetch("0.3.0", "0.4.0", p.private, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "trying" || p.program() != "program 0.3.0" {
		t.Fatalf("a release allowed back from this version was refused: %+v", outcome)
	}
}

func TestAProgramThatDoesNotReachTheServerInItsStartsIsPutBack(t *testing.T) {
	p := newPi(t, "0.2.0")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	p.apply()
	p.healthy("0.2.0")
	for start := 2; start <= 3; start++ {
		if outcome := p.apply(); outcome.What != "trying" || p.program() != "program 0.3.0" {
			t.Fatalf("start %d: %+v", start, outcome)
		}
	}
	outcome := p.apply()
	if outcome.What != "wentBack" || outcome.Version != "0.3.0" || outcome.From != "0.2.0" || p.program() != "program 0.2.0" {
		t.Fatalf("outcome %+v, program %q", outcome, p.program())
	}
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	if outcome := p.apply(); outcome.What != "refused" || p.program() != "program 0.2.0" {
		t.Fatalf("a release put back once went in again: %+v", outcome)
	}
}

func TestAProgramThatRunsItsTimeWithoutReachingTheServerIsPutBackAndTheReaderStarted(t *testing.T) {
	p := newPi(t, "0.2.0")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	p.apply()
	p.now = p.now.Add(4 * time.Minute)
	if err := p.swap.Check(); err != nil || p.started != 0 || p.program() != "program 0.3.0" {
		t.Fatalf("put back early: %v, started %d", err, p.started)
	}
	p.now = p.now.Add(2 * time.Minute)
	if err := p.swap.Check(); err != nil {
		t.Fatal(err)
	}
	if p.started != 1 || p.program() != "program 0.2.0" || ReadOutcome(p.swap.Own).What != "wentBack" {
		t.Fatalf("started %d, program %q, outcome %+v", p.started, p.program(), ReadOutcome(p.swap.Own))
	}
}

func TestTheSwapFollowsNoLinkTheReaderLeaves(t *testing.T) {
	p := newPi(t, "0.2.0")
	secret := filepath.Join(t.TempDir(), "secret")
	p.write(secret, "root's own")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	program := filepath.Join(p.swap.Fetched, FetchedProgram)
	if err := os.Remove(program); err != nil {
		t.Fatal(err)
	}
	if err := os.Symlink(secret, program); err != nil {
		t.Fatal(err)
	}
	if outcome := p.apply(); outcome.What != "refused" || p.program() != "program 0.2.0" {
		t.Fatalf("outcome %+v", outcome)
	}
	if text, _ := os.ReadFile(secret); string(text) != "root's own" {
		t.Fatal("the linked file was changed")
	}
}

func TestWithNothingFetchedAndNoTrialApplyDoesNothing(t *testing.T) {
	p := newPi(t, "0.2.0")
	if outcome := p.apply(); outcome.What != "" || p.program() != "program 0.2.0" {
		t.Fatalf("outcome %+v", outcome)
	}
}

func TestTheReaderCanReadWhatTheSwapDidWhateverTheUmask(t *testing.T) {
	old := unix.Umask(0o077)
	defer unix.Umask(old)
	p := newPi(t, "0.2.0")
	p.fetch("0.3.0", "", p.private, "program 0.3.0")
	p.apply()
	for _, name := range []string{OutcomeFile, InstalledFile, trialFile} {
		info, err := os.Stat(filepath.Join(p.swap.Own, name))
		if err != nil || info.Mode().Perm() != 0o644 {
			t.Fatalf("%s: %v %v", name, info.Mode(), err)
		}
	}
	if info, err := os.Stat(p.swap.Own); err != nil || info.Mode().Perm() != 0o755 {
		t.Fatalf("the swap's folder: %v %v", info.Mode(), err)
	}
}

func TestAReaderThatCannotReadWhatTheSwapDidDoesNotFetchTheSameVersionAgain(t *testing.T) {
	p := newPi(t, "0.2.0")
	if err := os.WriteFile(filepath.Join(p.swap.Fetched, handedFile), []byte("0.5.0\n"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(p.swap.Own, OutcomeFile), []byte("not readable"), 0o644); err != nil {
		t.Fatal(err)
	}
	f := &Fetcher{Running: "0.2.0", Folder: p.swap.Fetched, Own: p.swap.Own, Log: slog.New(slog.DiscardHandler),
		Source: func() (Source, error) { return offering("0.5.0"), nil }}
	if fault := f.Start(); fault == nil || fault.Code != FaultFailed {
		t.Fatalf("fault %+v", fault)
	}
	if ready, fault := f.Check(context.Background()); ready || fault == nil {
		t.Fatalf("the version handed over and not kept was fetched again: ready %v", ready)
	}
}

// offering is a server that names one version and has no files.
type offering string

func (o offering) Wanted(context.Context) (string, error) { return string(o), nil }
func (offering) Statement(context.Context, string) ([]byte, error) {
	return nil, errors.New("asked for a statement")
}
func (offering) Program(context.Context, string, int64) (io.ReadCloser, bool, error) {
	return nil, false, errors.New("asked for a program")
}

// notOfferedSource is a server that does not offer updates, and counts how often it is asked.
type notOfferedSource struct{ asked *int }

func (n notOfferedSource) Wanted(context.Context) (string, error) {
	*n.asked++
	return "", core.ErrNotOffered
}
func (notOfferedSource) Statement(context.Context, string) ([]byte, error) {
	return nil, errors.New("asked for a statement")
}
func (notOfferedSource) Program(context.Context, string, int64) (io.ReadCloser, bool, error) {
	return nil, false, errors.New("asked for a program")
}

func TestAServerThatDoesNotOfferUpdatesIsAskedAgainOnlyAfterAnHour(t *testing.T) {
	now, asked := time.Unix(5000, 0), 0
	f := &Fetcher{Running: "0.2.0", Folder: t.TempDir(), Own: t.TempDir(), Log: slog.New(slog.DiscardHandler),
		Now:    func() time.Time { return now },
		Source: func() (Source, error) { return notOfferedSource{&asked}, nil }}
	f.Start()
	for range 12 {
		if ready, fault := f.Check(context.Background()); ready || fault != nil {
			t.Fatalf("ready %v, fault %+v", ready, fault)
		}
		now = now.Add(5 * time.Minute)
	}
	if asked != 1 {
		t.Fatalf("asked %d times within the hour", asked)
	}
	f.Check(context.Background())
	if asked != 2 {
		t.Fatalf("not asked once more after the hour: %d", asked)
	}
}
