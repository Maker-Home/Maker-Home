// Package wiegand is the input wiegand: a card reader or keypad wired to two of the Pi's pins by
// Wiegand, the standard wiring between an access reader and a door controller. The reader holds both
// data lines high and sends each bit as a short low pulse, about 50 microseconds: a pulse on D0 is a 0
// and a pulse on D1 a 1, a millisecond or two apart. A frame ends when no pulse comes for
// frameGapMilliseconds, 25 when left out.
//
// A 26-bit frame is the standard H10301 format: an even parity bit over the first 12 bits that follow
// it, an 8-bit facility code, a 16-bit card number, and an odd parity bit over the 12 bits before it.
// A frame whose parity is wrong was misread, and is dropped. Any other length from 4 to 64 bits is
// passed on as the number its bits make. A shorter frame is noise, and a longer one is not read.
//
// number says what is sent for a 26-bit card: facilityAndCard, the default, the 24 bits of facility and
// card as one number, which is unique across facilities; or card, the 16-bit card number alone, which is
// what is printed on many cards and repeats from one facility to another. Either is sent in decimal.
//
//	{"type": "wiegand", "d0": "GPIO4", "d1": "GPIO7", "frameGapMilliseconds": 25, "number": "facilityAndCard"}
//
// Both pins are pulled up, which a reader whose outputs only pull low needs, and which does no harm to
// one whose lines are brought to 3.3 V by a divider. A reader's lines are 5 V: never wire them to the
// Pi's pins without a divider or a level shifter. Both pins are read as one request to the Pi's GPIO
// chip, so a pulse on either comes in the order it happened.
package wiegand

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"strconv"
	"time"

	"periph.io/x/conn/v3/gpio"
	"periph.io/x/host/v3/gpioioctl"

	"makerhome/referenceReader/internal/pins"
	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterInput("wiegand", read) }

// The forms a 26-bit card's number is sent in.
const (
	FacilityAndCard = "facilityAndCard"
	CardAlone       = "card"
)

type settings struct {
	D0                   string `json:"d0"`
	D1                   string `json:"d1"`
	FrameGapMilliseconds int    `json:"frameGapMilliseconds"`
	Number               string `json:"number"`
}

func read(block plugins.Block) (plugins.MakeInput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.D0 == "" {
		problems.Add("d0 is missing: it is the pin of the reader's D0 line, often its green wire, such as GPIO4")
	}
	if s.D1 == "" {
		problems.Add("d1 is missing: it is the pin of the reader's D1 line, often its white wire, such as GPIO7")
	}
	if s.D0 != "" && s.D0 == s.D1 {
		problems.Add("d0 and d1 are both %s: each line has a pin of its own", s.D0)
	}
	if s.FrameGapMilliseconds < 0 || s.FrameGapMilliseconds > 500 {
		problems.Add("frameGapMilliseconds is %d, and must be from 0 to 500", s.FrameGapMilliseconds)
	}
	if s.Number != "" && s.Number != FacilityAndCard && s.Number != CardAlone {
		problems.Add("%q is not a number for a card: it is facilityAndCard or card", s.Number)
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	if s.FrameGapMilliseconds == 0 {
		s.FrameGapMilliseconds = 25
	}
	if s.Number == "" {
		s.Number = FacilityAndCard
	}
	input := &Input{D0: s.D0, D1: s.D1, Gap: time.Duration(s.FrameGapMilliseconds) * time.Millisecond, CardAlone: s.Number == CardAlone}
	return func(env plugins.Env) (plugins.Input, error) {
		input.log = env.Log
		return input, nil
	}, nil
}

// Input is one reader on two pins.
type Input struct {
	D0, D1    string
	Gap       time.Duration
	CardAlone bool
	log       *slog.Logger
}

// Name names the input in the log.
func (i *Input) Name() string { return "wiegand " + i.D0 + " " + i.D1 }

// Run asks the Pi's GPIO chip for both pins as one set, pulled up and reporting each falling edge, and
// reports each card until the context ends or the pins fail.
func (i *Input) Run(ctx context.Context, events chan<- plugins.Event) error {
	if err := pins.Start(); err != nil {
		return err
	}
	lines, err := lineSet(i.D0, i.D1)
	if err != nil {
		return err
	}
	stop := context.AfterFunc(ctx, func() { lines.Halt() })
	defer stop()
	defer lines.Close()
	d0 := lines.ByName(i.D0)
	if d0 == nil {
		return fmt.Errorf("the card reader's pin %s is not in the set the chip gave", i.D0)
	}
	// The chip names each edge by the line number of its pin.
	zero := d0.Number()
	edges := func(timeout time.Duration) (int, error) {
		number, edge, err := lines.WaitForEdge(timeout)
		switch {
		case err != nil:
			return 0, err
		case edge != gpio.FallingEdge:
			return -1, nil
		case number == zero:
			return 0, nil
		}
		return 1, nil
	}
	return Read(ctx, edges, i.Gap, i.CardAlone, i.log, events)
}

// lineSet asks the chip that has both pins for them as one set of inputs, pulled up, with each falling
// edge reported in the order it happened.
func lineSet(d0, d1 string) (*gpioioctl.LineSet, error) {
	for _, chip := range gpioioctl.Chips {
		if chip.ByName(d0) == nil || chip.ByName(d1) == nil {
			continue
		}
		lines, err := chip.LineSet(gpioioctl.LineInput, gpio.FallingEdge, gpio.PullUp, d0, d1)
		if err != nil {
			return nil, fmt.Errorf("asking for the card reader's pins %s and %s: %w", d0, d1, err)
		}
		return lines, nil
	}
	return nil, fmt.Errorf("no GPIO chip of this Pi has both %s and %s", d0, d1)
}

// Read gathers bits into frames and reports each card. edges waits for the next pulse, up to the time
// given, and answers 0 or 1 for the line it came on, -1 for an edge that is not a pulse, or an error,
// a deadline among them, when none came. It is apart from Run so that a test can feed it.
func Read(ctx context.Context, edges func(time.Duration) (int, error), gap time.Duration, cardAlone bool, log *slog.Logger, events chan<- plugins.Event) error {
	var bits []byte
	for ctx.Err() == nil {
		wait := time.Second
		if len(bits) > 0 {
			wait = gap
		}
		bit, err := edges(wait)
		switch {
		case err == nil && bit >= 0:
			if len(bits) <= maxBits {
				bits = append(bits, byte(bit))
			}
			continue
		case err == nil:
			continue
		case errors.Is(err, context.Canceled) || ctx.Err() != nil:
			return ctx.Err()
		case !timedOut(err):
			return fmt.Errorf("reading the card reader: %w", err)
		}
		if len(bits) == 0 {
			continue
		}
		number, problem := Decode(bits, cardAlone)
		if problem != "" {
			if log != nil {
				log.Info("a card was not read", "bits", len(bits), "why", problem)
			}
			bits = nil
			continue
		}
		if log != nil {
			log.Info("a card was read", "bits", len(bits))
		}
		bits = nil
		select {
		case events <- plugins.Event{Credential: number}:
		case <-ctx.Done():
			return ctx.Err()
		}
	}
	return ctx.Err()
}

// timedOut says whether an error is a wait that ran out with no edge, which ends a frame.
func timedOut(err error) bool {
	var timeout interface{ Timeout() bool }
	return errors.As(err, &timeout) && timeout.Timeout()
}

// The lengths a frame may have. Fewer than minBits is noise; more than maxBits is not read.
const (
	minBits = 4
	maxBits = 64
)

// Decode is the number a frame of bits stands for, in decimal, or why it is not a card. A 26-bit frame
// is read as H10301 and its parity checked: its facility and card as one 24-bit number, or the card
// alone. Any other length from minBits to maxBits is the number its bits make. The number is never
// logged.
func Decode(bits []byte, cardAlone bool) (string, string) {
	switch {
	case len(bits) < minBits:
		return "", "too few bits for a card"
	case len(bits) > maxBits:
		return "", "too many bits for a card"
	case len(bits) != 26:
		return strconv.FormatUint(value(bits), 10), ""
	}
	if ones(bits[1:13])%2 != int(bits[0]) {
		return "", "the first parity bit is wrong"
	}
	if ones(bits[13:25])%2 == int(bits[25]) {
		return "", "the last parity bit is wrong"
	}
	if cardAlone {
		return strconv.FormatUint(value(bits[9:25]), 10), ""
	}
	return strconv.FormatUint(value(bits[1:25]), 10), ""
}

// value is the number bits make, the first the highest.
func value(bits []byte) uint64 {
	var n uint64
	for _, bit := range bits {
		n = n<<1 | uint64(bit)
	}
	return n
}

// ones counts the bits that are 1.
func ones(bits []byte) int {
	count := 0
	for _, bit := range bits {
		count += int(bit)
	}
	return count
}
