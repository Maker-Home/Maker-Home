package main

import (
	"context"
	"net"
	"os"
	"os/signal"
	"path/filepath"
	"regexp"
	"strconv"
	"syscall"
	"testing"
	"time"

	"makerhome/referenceReader/internal/core"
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

func TestEachAliveSendsTheServiceManagerOneWatchdogDatagram(t *testing.T) {
	socket, name := listening(t)
	n := newNotifier(name)
	for range 2 {
		if err := n.alive(); err != nil {
			t.Fatal(err)
		}
		_ = socket.SetReadDeadline(time.Now().Add(time.Second))
		got := make([]byte, 64)
		size, err := socket.Read(got)
		if err != nil || string(got[:size]) != "WATCHDOG=1" {
			t.Fatalf("the service manager was sent %q: %v", got[:size], err)
		}
	}
}

func TestWithNoSocketNothingIsSent(t *testing.T) {
	n := newNotifier("")
	if n != nil {
		t.Fatal("a notifier was made with no socket")
	}
	if err := n.alive(); err != nil {
		t.Fatal(err)
	}
}

func TestAnAbstractSocketIsNamedAsTheProtocolSays(t *testing.T) {
	if n := newNotifier("@makerhome/notify"); n.socket != "\x00makerhome/notify" {
		t.Fatalf("the socket is %q", n.socket)
	}
}

func TestTheLoopsLongestWaitIsWellWithinTheWatchdog(t *testing.T) {
	unit, err := os.ReadFile(filepath.Join("..", "..", "etc", "makerhome-reader.service"))
	if err != nil {
		t.Fatal(err)
	}
	found := regexp.MustCompile(`(?m)^WatchdogSec=(\d+)$`).FindSubmatch(unit)
	if found == nil {
		t.Fatal("the reader's service has no WatchdogSec")
	}
	seconds, _ := strconv.Atoi(string(found[1]))
	if watchdog := time.Duration(seconds) * time.Second; core.LongestWait*2 >= watchdog {
		t.Fatalf("the loop may wait %v, and the watchdog gives %v", core.LongestWait, watchdog)
	}
	for _, line := range []string{"NotifyAccess=main", "ExecStopPost=-/usr/local/bin/makerhome-reader -settings /etc/makerhome-reader/settings.json -latchOff"} {
		if !regexp.MustCompile(`(?m)^` + regexp.QuoteMeta(line) + `$`).Match(unit) {
			t.Errorf("the reader's service does not say %s", line)
		}
	}
}

func TestAHangUpAndAQuitAreCaughtSoTheLatchGoesOffFirst(t *testing.T) {
	for _, sent := range []syscall.Signal{syscall.SIGHUP, syscall.SIGQUIT} {
		ctx, stop := signal.NotifyContext(context.Background(), stopSignals...)
		if err := syscall.Kill(os.Getpid(), sent); err != nil {
			t.Fatal(err)
		}
		select {
		case <-ctx.Done():
		case <-time.After(2 * time.Second):
			t.Fatalf("%v was not caught", sent)
		}
		stop()
	}
}

func TestLatchOffMakesTheLatchAndStops(t *testing.T) {
	path, _ := installed(t, `{"keyFile":"KEY","inputs":[{"type":"typedLines"}],"latch":{"type":"standIn"}}`)
	if err := switchLatchOff(path); err != nil {
		t.Fatal(err)
	}
	if err := switchLatchOff(filepath.Join(t.TempDir(), "none.json")); err == nil {
		t.Fatal("no settings were taken")
	}
}
