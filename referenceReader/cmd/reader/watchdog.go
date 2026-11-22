package main

import (
	"fmt"
	"net"
	"strings"
)

// The service manager's watchdog (etc/makerhome-reader.service, WatchdogSec): the reader tells it
// once each pass of its loop that it is alive, with the service manager's own notify protocol, one
// datagram reading WATCHDOG=1 sent to the socket NOTIFY_SOCKET names. A reader that stops telling it,
// stalled or dead, is killed and started again, and its start puts the latch off. It is written with
// the standard library alone.

// notifier sends datagrams to the service manager's socket. Where the reader is not run by the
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

// alive tells the service manager the reader is alive. A notifier that is nil does nothing.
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
