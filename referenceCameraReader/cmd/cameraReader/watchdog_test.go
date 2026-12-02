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

	"makerhome/referenceCameraReader/internal/apitest"
	"makerhome/referenceCameraReader/internal/loop"
	"makerhome/referenceCameraReader/internal/settings"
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

func TestAStuckLoopAStoppedListenerOrAStoppedLookIsNotWell(t *testing.T) {
	now := time.Now()
	c := &cameraSet{running: map[string]*running{"hw0000000000000000000a": {health: loop.NewHealth(), ended: make(chan struct{})}}}
	w := &wellness{cameras: c, every: 10 * time.Second, now: func() time.Time { return now }}
	w.passed()
	if ok, why := w.well(); !ok {
		t.Fatalf("a fresh program is not well: %s", why)
	}
	now = now.Add(2*loop.DefaultEvery + time.Second)
	w.passed()
	if ok, why := w.well(); ok || !strings.Contains(why, "hw0000000000000000000a") {
		t.Fatalf("a loop with no progress in twice its pace is well: %s", why)
	}
	c.running["hw0000000000000000000a"].health = loop.NewHealth()
	now = time.Now()
	w.passed()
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
	unit, err := os.ReadFile(filepath.Join("..", "..", "etc", "makerhome-camera-reader.service"))
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range []string{"Type=notify", "WatchdogSec=30", "NotifyAccess=main", "Restart=always", "RestartSec=5", "StartLimitIntervalSec=0"} {
		if !regexp.MustCompile(`(?m)^` + regexp.QuoteMeta(line) + `$`).Match(unit) {
			t.Errorf("the unit has no %s", line)
		}
	}
}
