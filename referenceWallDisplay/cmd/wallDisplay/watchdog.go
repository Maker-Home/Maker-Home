package main

import (
	"context"
	"fmt"
	"log/slog"
	"net"
	"strconv"
	"strings"
	"time"
)

// The service manager's watchdog (etc/makerhome-wall-display.service, WatchdogSec): the display tells it
// once that it is ready, when its loop runs and the page's listener answers, and then that it is alive
// at a third of the watchdog's time, only while it is well: the page's listener answering, the hook's
// listener serving, and the loop not hung. A display that stops telling it, stuck or dead, is killed and
// started again. It uses the service manager's own notify protocol, one datagram to the socket
// NOTIFY_SOCKET names, with the standard library alone. The reference reader and the camera barcode reader do
// the same, each in a module of its own: they share no code.

// notifier sends datagrams to the service manager's socket. Where the display is not run by the
// service manager there is no socket, and it sends nothing.
type notifier struct {
	socket string
}

// newNotifier is a notifier for the socket named, the value of NOTIFY_SOCKET. A name that begins @ is
// in the abstract namespace, as the protocol has it. It answers nil for no socket.
func newNotifier(socket string) *notifier {
	if socket == "" {
		return nil
	}
	if strings.HasPrefix(socket, "@") {
		socket = "\x00" + socket[1:]
	}
	return &notifier{socket: socket}
}

// ready tells the service manager the display has started. A notifier that is nil does nothing.
func (n *notifier) ready() error {
	if n == nil {
		return nil
	}
	return n.send("READY=1")
}

// alive tells the service manager the display is alive. A notifier that is nil does nothing.
func (n *notifier) alive() error {
	if n == nil {
		return nil
	}
	return n.send("WATCHDOG=1")
}

// send sends one datagram to the service manager's socket.
func (n *notifier) send(message string) error {
	connection, err := net.DialUnix("unixgram", nil, &net.UnixAddr{Name: n.socket, Net: "unixgram"})
	if err != nil {
		return fmt.Errorf("reaching the service manager's socket: %w", err)
	}
	defer connection.Close()
	if _, err := connection.Write([]byte(message)); err != nil {
		return fmt.Errorf("telling the service manager %s: %w", message, err)
	}
	return nil
}

// defaultWatchdog is the watchdog's time where the service manager names none.
const defaultWatchdog = 30 * time.Second

// watchdogTime is the watchdog's time the service manager names in WATCHDOG_USEC, in microseconds,
// and defaultWatchdog where it names none or what it names cannot be read.
func watchdogTime(usec string) time.Duration {
	n, err := strconv.ParseInt(strings.TrimSpace(usec), 10, 64)
	if err != nil || n <= 0 {
		return defaultWatchdog
	}
	return time.Duration(n) * time.Microsecond
}

// pet tells the service manager the display is alive every third of the watchdog's time while well
// says so, until the context ends. While the display is not well nothing is sent, so the service manager
// restarts it. Each change between well and not, and a failure to tell, is logged once.
func pet(ctx context.Context, n *notifier, watchdog time.Duration, well func() (bool, string), log *slog.Logger) {
	if n == nil {
		return
	}
	ticker := time.NewTicker(watchdog / 3)
	defer ticker.Stop()
	withheld, failing := false, false
	for {
		ok, why := well()
		if ok != !withheld {
			withheld = !ok
			if withheld {
				log.Error("the display is not well, so the service manager's watchdog is not told it is alive, and restarts it", "why", why)
			} else {
				log.Info("the display is well again, and the service manager's watchdog is told so")
			}
		}
		if ok {
			err := n.alive()
			if (err != nil) != failing {
				failing = err != nil
				if failing {
					log.Error("the service manager's watchdog could not be told the display is alive", "error", err)
				}
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}
