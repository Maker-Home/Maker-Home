// Package keyboardscanner is the input keyboardScanner: a scanner that acts as a keyboard, for a
// scanner with no serial mode. It takes the keyboard for itself, so that a scan is typed into nothing
// else on the Pi, and turns key presses back into text by the United States layout, which is what a
// scanner types in unless it has been set otherwise. Its settings name the keyboard by its lasting path
// under /dev/input/by-id:
//
//	{"type": "keyboardScanner", "path": "/dev/input/by-id/usb-Barcode_Scanner-event-kbd"}
package keyboardscanner

import (
	"context"
	"encoding/binary"
	"fmt"
	"io"
	"os"

	"golang.org/x/sys/unix"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterInput("keyboardScanner", read) }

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
		problems.Add("path is missing: it is the scanner's keyboard under /dev/input/by-id")
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(plugins.Env) (plugins.Input, error) { return Input{Path: s.Path}, nil }, nil
}

// Input is one scanner, named by its lasting path under /dev/input/by-id.
type Input struct {
	Path string
}

// Name names the input in the log.
func (i Input) Name() string { return "keyboardScanner " + i.Path }

const (
	eventSize   = 24
	typeKey     = 1
	keyEnter    = 28
	keyPadEnter = 96
	keyShiftL   = 42
	keyShiftR   = 54
	// takeKeyboard is the kernel's request to give one program a keyboard's keys and no other.
	takeKeyboard = 0x40044590
)

// plain and shifted give the character for each key code. A zero is a key that types nothing.
const (
	plain   = "\x00\x001234567890-=\x00\x00qwertyuiop[]\x00\x00asdfghjkl;'`\x00\\zxcvbnm,./\x00\x00\x00 "
	shifted = "\x00\x00!@#$%^&*()_+\x00\x00QWERTYUIOP{}\x00\x00ASDFGHJKL:\"~\x00|ZXCVBNM<>?\x00\x00\x00 "
)

// Run opens the keyboard and reports each code until the context ends or the keyboard fails.
func (i Input) Run(ctx context.Context, events chan<- plugins.Event) error {
	device, err := os.OpenFile(i.Path, os.O_RDONLY, 0)
	if err != nil {
		return fmt.Errorf("opening the scanner's keyboard: %w", err)
	}
	defer device.Close()
	if err := unix.IoctlSetInt(int(device.Fd()), takeKeyboard, 1); err != nil {
		return fmt.Errorf("taking the scanner's keyboard: %w", err)
	}
	stop := context.AfterFunc(ctx, func() { device.Close() })
	defer stop()
	return Read(ctx, device, events)
}

// Read turns key events into codes. It is apart from Run so that a test can feed it.
func Read(ctx context.Context, from io.Reader, events chan<- plugins.Event) error {
	raw := make([]byte, eventSize)
	var code []byte
	shift := false
	for {
		if _, err := io.ReadFull(from, raw); err != nil {
			if ctx.Err() != nil {
				return ctx.Err()
			}
			return fmt.Errorf("reading the scanner: %w", err)
		}
		eventType := binary.LittleEndian.Uint16(raw[16:])
		key := int(binary.LittleEndian.Uint16(raw[18:]))
		value := binary.LittleEndian.Uint32(raw[20:])
		if eventType != typeKey {
			continue
		}
		if key == keyShiftL || key == keyShiftR {
			shift = value != 0
			continue
		}
		if value != 1 {
			continue
		}
		if key == keyEnter || key == keyPadEnter {
			if len(code) == 0 {
				continue
			}
			select {
			case events <- plugins.Event{Credential: string(code)}:
			case <-ctx.Done():
				return ctx.Err()
			}
			code = nil
			continue
		}
		layout := plain
		if shift {
			layout = shifted
		}
		if key < len(layout) && layout[key] != 0 {
			code = append(code, layout[key])
		}
	}
}
