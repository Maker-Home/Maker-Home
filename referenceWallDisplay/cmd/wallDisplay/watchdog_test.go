package main

import (
	"context"
	"log/slog"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/page"
	"makerhome/referenceWallDisplay/internal/screens"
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

func TestWithNoSocketNothingIsSentAndTheProtocolsNamesAreRead(t *testing.T) {
	n := newNotifier("")
	if n != nil || n.ready() != nil || n.alive() != nil {
		t.Fatal("a notifier with no socket sent something")
	}
	if n := newNotifier("@makerhome/notify"); n.socket != "\x00makerhome/notify" {
		t.Fatalf("an abstract socket is %q", n.socket)
	}
	for given, want := range map[string]time.Duration{"30000000": 30 * time.Second, "": defaultWatchdog, "x": defaultWatchdog} {
		if got := watchdogTime(given); got != want {
			t.Errorf("%q: %v, want %v", given, got, want)
		}
	}
}

func TestReadyIsSentOnceAndThePetWhileWellAndNotWhileNot(t *testing.T) {
	socket, name := listening(t)
	n := newNotifier(name)
	if err := n.ready(); err != nil {
		t.Fatal(err)
	}
	var sick atomic.Bool
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go pet(ctx, n, 150*time.Millisecond, func() (bool, string) { return !sick.Load(), "the page's listener does not answer" }, slog.New(slog.DiscardHandler))
	got := strings.Join(heard(socket, 300*time.Millisecond), ",")
	if !strings.HasPrefix(got, "READY=1,WATCHDOG=1,WATCHDOG=1") || strings.Count(got, "READY=1") != 1 {
		t.Fatalf("the service manager was sent %q", got)
	}
	sick.Store(true)
	_ = heard(socket, 60*time.Millisecond)
	if got := heard(socket, 300*time.Millisecond); len(got) != 0 {
		t.Fatalf("while not well the service manager was sent %q", got)
	}
}

// keeperOf is a keeper whose clock is far past any pace, so every loop is stuck, counting the loops it
// starts. A loop that hangs never ends when told.
func keeperOf(hangs bool) (*keeper, *atomic.Int32) {
	starts := &atomic.Int32{}
	k := &keeper{within: 50 * time.Millisecond, every: 20 * time.Millisecond, log: slog.New(slog.DiscardHandler),
		now: func() time.Time { return time.Now().Add(time.Hour) },
		start: func(ctx context.Context, _ *screens.Health) {
			starts.Add(1)
			if hangs {
				select {}
			}
			<-ctx.Done()
		}}
	return k, starts
}

func TestAStuckLoopIsRestartedAndThePetGoesOn(t *testing.T) {
	socket, name := listening(t)
	k, starts := keeperOf(false)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	go k.run(ctx)
	w := &wellness{keeper: k}
	go pet(ctx, newNotifier(name), 150*time.Millisecond, w.well, slog.New(slog.DiscardHandler))
	got := heard(socket, 300*time.Millisecond)
	if starts.Load() < 2 || k.hung.Load() || len(got) < 2 {
		t.Fatalf("%d starts, hung %v, sent %q", starts.Load(), k.hung.Load(), got)
	}
}

func TestALoopWhoseRestartHangsStopsThePet(t *testing.T) {
	socket, name := listening(t)
	k, starts := keeperOf(true)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	ran := make(chan struct{})
	go func() { k.run(ctx); close(ran) }()
	select {
	case <-ran:
	case <-time.After(time.Second):
		t.Fatal("the keeper waited on a hung loop")
	}
	if starts.Load() != 1 || !k.hung.Load() {
		t.Fatalf("%d starts, hung %v: a hung loop is not started beside itself", starts.Load(), k.hung.Load())
	}
	w := &wellness{keeper: k}
	go pet(ctx, newNotifier(name), 150*time.Millisecond, w.well, slog.New(slog.DiscardHandler))
	if got := heard(socket, 300*time.Millisecond); len(got) != 0 {
		t.Fatalf("with a hung loop the service manager was sent %q", got)
	}
}

func TestAPageThatDoesNotAnswerOrAStoppedHookListenerIsNotWell(t *testing.T) {
	listener, err := page.Listen(0)
	if err != nil {
		t.Fatal(err)
	}
	port := listener.Addr().(*net.TCPAddr).Port
	web := &http.Server{Handler: page.Handler(&screens.Board{}, port, slog.New(slog.DiscardHandler))}
	go func() { _ = web.Serve(listener) }()
	w := &wellness{page: func() error { return pageAnswers(port) }}
	if ok, why := w.well(); !ok {
		t.Fatalf("a display whose page answers is not well: %s", why)
	}
	_ = web.Close()
	if ok, _ := w.well(); ok {
		t.Fatal("a display whose page does not answer is well")
	}
	w = &wellness{}
	w.hooksDown.Store(true)
	if ok, _ := w.well(); ok {
		t.Fatal("a display whose hook listener stopped is well")
	}
}

func TestTheUnitHasTheWatchdog(t *testing.T) {
	unit, err := os.ReadFile(filepath.Join("..", "..", "etc", "makerhome-wall-display.service"))
	if err != nil {
		t.Fatal(err)
	}
	for _, line := range []string{"Type=notify", "WatchdogSec=30", "NotifyAccess=main", "Restart=always", "RestartSec=5", "StartLimitIntervalSec=0"} {
		if !regexp.MustCompile(`(?m)^` + regexp.QuoteMeta(line) + `$`).Match(unit) {
			t.Errorf("the unit has no %s", line)
		}
	}
}
