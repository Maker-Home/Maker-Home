// Package serialscanner is the input serialScanner: a scanner set to act as a serial port. The scanner
// sends each code as text and ends it with a carriage return, a line feed or both. Only that ending is
// removed. Its settings name the port by its lasting path under /dev/serial/by-id:
//
//	{"kind": "serialScanner", "path": "/dev/serial/by-id/usb-Barcode_Scanner-if00"}
package serialscanner

import (
	"bufio"
	"context"
	"fmt"
	"io"
	"os"

	"golang.org/x/sys/unix"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterInput("serialScanner", read) }

type settings struct {
	Path string `json:"path"`
}

func read(block plugins.Block) (plugins.MakeInput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Path == "" {
		problems.Add("path is missing: it is the scanner's port under /dev/serial/by-id")
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(plugins.Env) (plugins.Input, error) { return Input{Path: s.Path}, nil }, nil
}

// Input is one scanner, named by its lasting path under /dev/serial/by-id.
type Input struct {
	Path string
}

// Name names the input in the log.
func (i Input) Name() string { return "serialScanner " + i.Path }

// Run opens the port and reports each code until the context ends or the port fails.
func (i Input) Run(ctx context.Context, events chan<- plugins.Event) error {
	port, err := os.OpenFile(i.Path, os.O_RDONLY|unix.O_NOCTTY, 0)
	if err != nil {
		return fmt.Errorf("opening the scanner's port: %w", err)
	}
	defer port.Close()
	if err := raw(int(port.Fd())); err != nil {
		return fmt.Errorf("setting the scanner's port: %w", err)
	}
	stop := context.AfterFunc(ctx, func() { port.Close() })
	defer stop()
	return Read(ctx, port, events)
}

// raw stops the port changing what passes through it: no echo, no line editing, no swapped endings.
func raw(fd int) error {
	state, err := unix.IoctlGetTermios(fd, unix.TCGETS)
	if err != nil {
		return err
	}
	state.Iflag &^= unix.IGNBRK | unix.BRKINT | unix.PARMRK | unix.ISTRIP | unix.INLCR | unix.IGNCR | unix.ICRNL | unix.IXON
	state.Oflag &^= unix.OPOST
	state.Lflag &^= unix.ECHO | unix.ECHONL | unix.ICANON | unix.ISIG | unix.IEXTEN
	state.Cflag &^= unix.CSIZE | unix.PARENB
	state.Cflag |= unix.CS8 | unix.CLOCAL | unix.CREAD
	state.Cc[unix.VMIN], state.Cc[unix.VTIME] = 1, 0
	return unix.IoctlSetTermios(fd, unix.TCSETS, state)
}

// Read splits what the scanner sends into codes. It is apart from Run so that a test can feed it.
func Read(ctx context.Context, from io.Reader, events chan<- plugins.Event) error {
	reader := bufio.NewReader(from)
	var code []byte
	for {
		b, err := reader.ReadByte()
		if err != nil {
			if ctx.Err() != nil {
				return ctx.Err()
			}
			return fmt.Errorf("reading the scanner: %w", err)
		}
		if b != '\r' && b != '\n' {
			code = append(code, b)
			continue
		}
		if len(code) == 0 {
			continue
		}
		select {
		case events <- plugins.Event{Credential: string(code)}:
		case <-ctx.Done():
			return ctx.Err()
		}
		code = nil
	}
}
