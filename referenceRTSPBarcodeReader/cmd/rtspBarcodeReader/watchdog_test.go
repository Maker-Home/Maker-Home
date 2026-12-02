package main

import (
	"context"
	"log/slog"
	"net"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/apitest"
	"makerhome/referenceRTSPBarcodeReader/internal/loop"
	"makerhome/referenceRTSPBarcodeReader/internal/settings"
)

// listening is a socket of the service manager's kind in a folder of the test's own, and its name.
func listening(t *testing.T) (*net.UnixConn, string) {
	t.Helper()
	folder, err := os.MkdirTemp("", "notify")
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = os.RemoveAll(folder) })
	name := filepath.Join(folder, "socket")
	socket, err := net.ListenUnixgram("unixgram", &net.UnixAddr{Name: name, Net: "unixgram"})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = socket.Close() })
	return socket, name
}

// heard is every datagram the socket takes within a time.
func heard(socket *net.UnixConn, within time.Duration) []string {
	var got []string
	deadline := time.Now().Add(within)
	for {
		_ = socket.SetReadDeadline(deadline)
		buffer := make([]byte, 64)
		size, err := socket.Read(buffer)
		if err != nil {
			return got
		}
		got = append(got, string(buffer[:size]))
	}
}

func TestWithNoSocketNothingIsSent(t *testing.T) {
	n := newNotifier("")
	if n != nil || n.ready() != nil || n.alive() != nil {
		t.Fatal("a notifier with no socket sent something")
	}
	if n := newNotifier("@makerhome/notify"); n.socket != "\x00makerhome/notify" {
		t.Fatalf("an abstract socket is %q", n.socket)
	}
}

func TestTheWatchdogsTimeIsTheServiceManagers(t *testing.T) {
	for given, want := range map[string]time.Duration{"30000000": 30 * time.Second, "": defaultWatchdog, "x": defaultWatchdog, "-1": defaultWatchdog} {
		if got := watchdogTime(given); got != want {
			t.Errorf("%q: %v, want %v", given, got, want)
		}
	}
}

func TestThePetIsSentWhileWellAndWithheldWhileNot(t *testing.T) {
	socket, name := listening(t)
	var stuck atomic.Bool
	state := func() (bool, string) { return !stuck.Load(), "the loop of the camera hw0000000000000000000a is stuck" }
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go pet(ctx, newNotifier(name), 150*time.Millisecond, state, slog.New(slog.DiscardHandler))
	if got := heard(socket, 300*time.Millisecond); len(got) < 3 || strings.Join(got, ",") != strings.Repeat("WATCHDOG=1,", len(got)-1)+"WATCHDOG=1" {
		t.Fatalf("while well the service manager was sent %q", got)
	}
	stuck.Store(true)
	_ = heard(socket, 60*time.Millisecond)
	if got := heard(socket, 300*time.Millisecond); len(got) != 0 {
		t.Fatalf("while not well the service manager was sent %q", got)
	}
}

// stuckLoop is a loop whose health says no progress, as of a time past twice its pace, that ends when
// it is stopped, or never where it hangs.
func stuckLoop(key string, hangs bool) *running {
	r := &running{key: key, hooks: make(chan struct{}, 1), health: loop.NewHealth(), ended: make(chan struct{})}
	r.cancel = func() {
		if !hangs {
			select {
			case <-r.ended:
			default:
				close(r.ended)
			}
		}
	}
	return r
}

func TestAStuckLoopIsRestartedFromItsKeyAndThePetGoesOn(t *testing.T) {
	socket, name := listening(t)
	c := &cameraSet{running: map[string]*running{frontID: stuckLoop(frontKey, false)}, within: 100 * time.Millisecond, log: slog.New(slog.DiscardHandler)}
	w := &wellness{cameras: c, every: 10 * time.Second}
	w.passed()
	var started []string
	start := func(id, key string, restarted bool) *running {
		if restarted {
			started = append(started, id+" "+key)
		}
		return stuckLoop(key, false)
	}
	old := c.running[frontID]
	c.restartStuck(time.Now().Add(2*loop.DefaultEvery+time.Second), map[string]string{frontID: frontKey}, start)
	select {
	case <-old.ended:
	default:
		t.Fatal("the stuck loop was not stopped")
	}
	if len(started) != 1 || started[0] != frontID+" "+frontKey || c.running[frontID] == old {
		t.Fatalf("restarted %v", started)
	}
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go pet(ctx, newNotifier(name), 150*time.Millisecond, w.well, slog.New(slog.DiscardHandler))
	if got := heard(socket, 300*time.Millisecond); len(got) < 2 {
		t.Fatalf("after a restart the service manager was sent %q", got)
	}
}

func TestALoopWhoseRestartHangsStopsThePet(t *testing.T) {
	socket, name := listening(t)
	c := &cameraSet{running: map[string]*running{frontID: stuckLoop(frontKey, true)}, within: 50 * time.Millisecond, log: slog.New(slog.DiscardHandler)}
	w := &wellness{cameras: c, every: 10 * time.Second}
	w.passed()
	started := 0
	c.restartStuck(time.Now().Add(2*loop.DefaultEvery+time.Second), map[string]string{frontID: frontKey}, func(id, key string, restarted bool) *running {
		started++
		return stuckLoop(key, false)
	})
	if started != 0 || c.hung() != frontID {
		t.Fatalf("a loop that did not end was started again %d times, hung %q", started, c.hung())
	}
	c.match(map[string]string{frontID: frontKey}, func(id, key string, restarted bool) *running {
		t.Fatal("a hung loop was started beside itself")
		return nil
	})
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go pet(ctx, newNotifier(name), 150*time.Millisecond, w.well, slog.New(slog.DiscardHandler))
	if got := heard(socket, 300*time.Millisecond); len(got) != 0 {
		t.Fatalf("with a hung loop the service manager was sent %q", got)
	}
}

func TestAStoppedListenerOrAStoppedLookIsNotWell(t *testing.T) {
	now := time.Now()
	w := &wellness{cameras: &cameraSet{running: map[string]*running{}}, every: 10 * time.Second, now: func() time.Time { return now }}
	w.passed()
	if ok, why := w.well(); !ok {
		t.Fatalf("a fresh program is not well: %s", why)
	}
	now = now.Add(31 * time.Second)
	if ok, _ := w.well(); ok {
		t.Fatal("a program that stopped looking for its cameras is well")
	}
	w.passed()
	w.hooksDown.Store(true)
	if ok, _ := w.well(); ok {
		t.Fatal("a program whose hook listener stopped is well")
	}
}

func TestTheProgramSaysReadyOnceAndThenThatItIsAlive(t *testing.T) {
	socket, name := listening(t)
	api := standIn(t)
	apitest.StandIn.Reset()
	state := t.TempDir()
	setUpWith(t, frontKey+" "+api.URL, settings.Settings{}, state, api.Client())
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		defer close(done)
		run(ctx, settings.Settings{HookPort: freePort(t), SpeechCommand: settings.DefaultSpeechCommand}, state, api.Client(), slog.New(slog.DiscardHandler), 50*time.Millisecond, newNotifier(name), 150*time.Millisecond)
	}()
	got := heard(socket, 500*time.Millisecond)
	cancel()
	<-done
	joined := strings.Join(got, ",")
	if !strings.HasPrefix(joined, "READY=1,WATCHDOG=1") || strings.Count(joined, "READY=1") != 1 || strings.Count(joined, "WATCHDOG=1") < 3 {
		t.Fatalf("the service manager was sent %q", got)
	}
}

func TestTheUnitHasTheWatchdog(t *testing.T) {
	unit, err := os.ReadFile(filepath.Join("..", "..", "etc", "makerhome-rtsp-barcode-reader.service"))
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range []string{"Type=notify", "WatchdogSec=30", "NotifyAccess=main", "Restart=always", "RestartSec=5", "StartLimitIntervalSec=0"} {
		if !regexp.MustCompile(`(?m)^` + regexp.QuoteMeta(line) + `$`).Match(unit) {
			t.Errorf("the unit has no %s", line)
		}
	}
}
