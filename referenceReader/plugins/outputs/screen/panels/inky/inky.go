// Package inky is the screen's panel inky: Pimoroni's Inky wHAT, the 400 by 300 e-paper panel in red,
// black and white on the Pi's SPI pins. The panel's controller is a Solomon Systech SSD1619A (its
// manual is in docs/), and the bytes sent to it follow Pimoroni's own library for this panel.
//
// A picture is drawn one of three ways. With red uses Pimoroni's red table and takes the longest. Black
// and white uses Pimoroni's black table, flashes the whole panel the same way, and is several times
// faster; it is used for any full draw of a picture with no red in it. Quick drives only the pixels that
// change between black and white, with no flash, and leaves every red pixel at rest, so it is used only
// when the red of the picture is the same as the red on the panel. Each quick draw leaves a little of
// the picture before it behind, which a full draw clears: Settle makes one, and Draw makes one itself
// after a set number of quick draws in a row.
//
// DrawClearing is Draw for the way back from an answer, when nobody is waiting: a quick draw then
// clears the pixels that turn white the way the options' Clearing says, which takes longer.
//
// Every draw resets the panel, sends the whole picture, starts the update and watches the panel's busy
// line until it drops. Only then is the panel put to sleep. A draw never returns while the panel is
// still drawing: the controller's manual says an update must not be interrupted, and a panel put to
// sleep keeps its busy line high, so the line means nothing after that.
package inky

import (
	"bytes"
	"errors"
	"fmt"
	"image"
	"image/color"
	"time"

	"periph.io/x/conn/v3"
	"periph.io/x/conn/v3/gpio"
	"periph.io/x/conn/v3/i2c/i2creg"
	"periph.io/x/conn/v3/physic"
	"periph.io/x/conn/v3/spi"
	"periph.io/x/conn/v3/spi/spireg"

	"makerhome/referenceReader/internal/pins"
)

// The pins the panel's board uses beside the SPI port, and the address of its identity chip on I2C bus 1.
const (
	pinCommand   = "GPIO22"
	pinReset     = "GPIO27"
	pinBusy      = "GPIO17"
	identityChip = 0x50
)

const (
	width  = 400
	height = 300
	// rowBytes is one row of the picture in RAM, a bit to a pixel with the leftmost in the top bit.
	rowBytes = width / 8
)

// How long the panel is waited for. A draw with red takes about half a minute, so the limit for an
// update is generous.
const (
	longestReset  = 5 * time.Second
	longestUpdate = 3 * time.Minute
	// longestRise is how long the busy line may take to rise once an update is started. A line that never
	// rises is a fault, and is not taken for a finished update.
	longestRise = 500 * time.Millisecond
	pollEvery   = 5 * time.Millisecond
)

// Way is how one picture is drawn.
type Way int

// The three ways a picture is drawn.
const (
	WithRed Way = iota
	BlackAndWhite
	Quick
)

func (w Way) String() string {
	switch w {
	case WithRed:
		return "with red"
	case BlackAndWhite:
		return "black and white"
	case Quick:
		return "quick"
	}
	return fmt.Sprintf("way %d", int(w))
}

// Options say how Draw draws.
type Options struct {
	// BlackAndWhite draws every picture without red. What is red in a picture is drawn black.
	BlackAndWhite bool
	// QuickDraws is how many quick draws may follow a full one before Draw makes the next full draw
	// itself. Zero draws every picture in full.
	QuickDraws int
	// Clearing is how DrawClearing clears what turns white in a quick draw.
	Clearing Clearing
}

func (o Options) check() error {
	if o.QuickDraws < 0 {
		return errors.New("the number of quick draws cannot be below zero")
	}
	return nil
}

// Clearing is how a quick draw on the way back from an answer clears the pixels that turn white.
type Clearing int

// The ways to clear. ClearShake is the default.
const (
	// ClearShake shakes each pixel that turns white, black and white three times, before driving it
	// white. One update, about 0.4 seconds longer than a quick draw.
	ClearShake Clearing = iota
	// ClearNone draws as any quick draw does.
	ClearNone
	// ClearLonger drives each pixel that turns white half as long again. One update, about 0.8 seconds
	// longer.
	ClearLonger
	// ClearTwice makes two quick updates: the first turns white what turns white and draws nothing
	// black, and the second draws what turns black and drives the cleared pixels white a second time.
	// About twice as long.
	ClearTwice
)

// Clearings are the ways to clear by their names in the settings.
var Clearings = map[string]Clearing{"shake": ClearShake, "none": ClearNone, "longer": ClearLonger, "twice": ClearTwice}

func (c Clearing) String() string {
	for name, clearing := range Clearings {
		if clearing == c {
			return name
		}
	}
	return fmt.Sprintf("clearing %d", int(c))
}

// The hardware the panel is reached through, kept small so that the bytes can be tested with stand-ins.
type (
	port interface {
		Tx(w, r []byte) error
	}
	outPin interface {
		Out(level gpio.Level) error
	}
	inPin interface {
		In(pull gpio.Pull, edge gpio.Edge) error
		Read() gpio.Level
	}
	identityBus interface {
		Tx(address uint16, w, r []byte) error
	}
)

// Panel is one panel.
type Panel struct {
	port    port
	chunk   int
	command outPin
	reset   outPin
	busy    inPin
	options Options
	sleep   func(time.Duration)
	now     func() time.Time

	// shown and shownRed are the two RAMs of the picture on the panel, or nil when that is not known. A
	// quick draw needs them.
	shown, shownRed []byte
	// quickSince counts the quick draws since the last full one.
	quickSince int
}

// Open reads the panel's identity chip, refuses a panel it does not know, and readies the panel's port
// and pins.
func Open(options Options) (*Panel, error) {
	if err := options.check(); err != nil {
		return nil, err
	}
	if err := pins.Start(); err != nil {
		return nil, err
	}
	bus, err := i2creg.Open("1")
	if err != nil {
		return nil, fmt.Errorf("opening the bus the panel's identity chip is on: %w", err)
	}
	defer bus.Close()
	if err := identify(bus); err != nil {
		return nil, err
	}
	opened, err := spireg.Open("SPI0.0")
	if err != nil {
		return nil, fmt.Errorf("opening the panel's port: %w", err)
	}
	// Pimoroni's library drives the panel at this speed.
	connection, err := opened.Connect(488*physic.KiloHertz, spi.Mode0, 8)
	if err != nil {
		opened.Close()
		return nil, fmt.Errorf("connecting to the panel's port: %w", err)
	}
	chunk := 4096
	if limits, ok := connection.(conn.Limits); ok && limits.MaxTxSize() > 0 {
		chunk = limits.MaxTxSize()
	}
	command, err := pins.Open(pinCommand)
	if err != nil {
		return nil, err
	}
	reset, err := pins.Open(pinReset)
	if err != nil {
		return nil, err
	}
	busy, err := pins.Open(pinBusy)
	if err != nil {
		return nil, err
	}
	if err := busy.In(gpio.Float, gpio.NoEdge); err != nil {
		return nil, fmt.Errorf("setting up the panel's busy line: %w", err)
	}
	return newPanel(connection, chunk, command, reset, busy, options), nil
}

func newPanel(p port, chunk int, command, reset outPin, busy inPin, options Options) *Panel {
	return &Panel{port: p, chunk: chunk, command: command, reset: reset, busy: busy, options: options, sleep: time.Sleep, now: time.Now}
}

// identify reads the identity chip: the width and height, little-endian, then the colour, the board's
// version and the display variant. Pimoroni's library draws variants 7 and 8 as this driver does.
func identify(bus identityBus) error {
	data := make([]byte, 7)
	if err := bus.Tx(identityChip, []byte{0, 0}, data); err != nil {
		return fmt.Errorf("reading the panel's identity chip: %w", err)
	}
	w, h := int(data[0])|int(data[1])<<8, int(data[2])|int(data[3])<<8
	colour, variant := data[4], data[6]
	if w != width || h != height || colour != 2 || (variant != 7 && variant != 8) {
		return fmt.Errorf("the panel is not one this driver knows: its identity chip says %d by %d, colour %d, display variant %d, and this driver draws only the red Inky wHAT, 400 by 300, colour 2, display variant 7 or 8", w, h, colour, variant)
	}
	return nil
}

// Bounds is the panel's size.
func (*Panel) Bounds() image.Rectangle { return image.Rect(0, 0, width, height) }

// Draw draws the picture the way the options say, and returns when the panel has finished.
func (p *Panel) Draw(picture image.Image) error {
	if err := p.fits(picture); err != nil {
		return err
	}
	blackAndWhite, red := split(picture, !p.options.BlackAndWhite)
	_, err := p.drawRAM(blackAndWhite, red, p.next(red))
	return err
}

// next is the way a picture with the given red is drawn: quick while quick draws are allowed, the
// picture on the panel is known, and no red pixel changes; in full otherwise.
func (p *Panel) next(red []byte) Way {
	switch {
	case p.shown != nil && p.quickSince < p.options.QuickDraws && bytes.Equal(red, p.shownRed):
		return Quick
	case hasRed(red):
		return WithRed
	}
	return BlackAndWhite
}

// Settle draws the picture on the panel in full if quick draws have left anything of the pictures
// before it, and does nothing otherwise.
func (p *Panel) Settle() error {
	if p.shown == nil || p.quickSince == 0 {
		return nil
	}
	way := BlackAndWhite
	if hasRed(p.shownRed) {
		way = WithRed
	}
	_, err := p.drawRAM(p.shown, p.shownRed, way)
	return err
}

// DrawClearing draws the picture as Draw does, but a quick draw clears the pixels that turn white the
// way the options say.
func (p *Panel) DrawClearing(picture image.Image) error {
	_, err := p.DrawReturn(picture, p.options.Clearing)
	return err
}

// DrawReturn draws the picture as Draw does, clearing the given way if the draw is quick, and returns
// how long the panel was busy in all.
func (p *Panel) DrawReturn(picture image.Image, clearing Clearing) (time.Duration, error) {
	if err := p.fits(picture); err != nil {
		return 0, err
	}
	blackAndWhite, red := split(picture, !p.options.BlackAndWhite)
	way := p.next(red)
	if way != Quick {
		return p.drawRAM(blackAndWhite, red, way)
	}
	switch clearing {
	case ClearShake:
		return p.quick(blackAndWhite, red, unchanged(p.shown, blackAndWhite), shakenTable)
	case ClearLonger:
		return p.quick(blackAndWhite, red, unchanged(p.shown, blackAndWhite), longerTable)
	case ClearTwice:
		before := p.shown
		// The first update turns white every pixel that is white in either picture.
		cleared := make([]byte, len(before))
		for i := range cleared {
			cleared[i] = before[i] | blackAndWhite[i]
		}
		first, err := p.quick(cleared, red, unchanged(before, cleared), quickTable)
		if err != nil {
			return first, err
		}
		// The second marks to stay only what neither update changes, so what the first cleared is
		// driven white again. A red pixel is white in both and stays.
		stays := unchanged(cleared, blackAndWhite)
		for i := range stays {
			stays[i] &^= cleared[i] &^ before[i]
		}
		second, err := p.quick(blackAndWhite, red, stays, quickTable)
		return first + second, err
	}
	return p.quick(blackAndWhite, red, unchanged(p.shown, blackAndWhite), quickTable)
}

// DrawWay draws the picture one given way and returns how long the panel was busy, from the update
// command to its busy line dropping. Black and white draws red as black. A quick draw needs the picture
// on the panel to be known and to have the same red as this one.
func (p *Panel) DrawWay(picture image.Image, way Way) (time.Duration, error) {
	if err := p.fits(picture); err != nil {
		return 0, err
	}
	blackAndWhite, red := split(picture, way != BlackAndWhite)
	return p.drawRAM(blackAndWhite, red, way)
}

func (p *Panel) fits(picture image.Image) error {
	if picture.Bounds().Size() != p.Bounds().Size() {
		return fmt.Errorf("the picture is %v and the panel is %v", picture.Bounds().Size(), p.Bounds().Size())
	}
	return nil
}

func (p *Panel) drawRAM(blackAndWhite, red []byte, way Way) (time.Duration, error) {
	switch way {
	case Quick:
		if p.shown == nil {
			return 0, errors.New("a quick draw needs the picture on the panel to be known")
		}
		return p.quick(blackAndWhite, red, unchanged(p.shown, blackAndWhite), quickTable)
	case BlackAndWhite:
		if hasRed(red) {
			return 0, errors.New("a black-and-white draw cannot draw red")
		}
		return p.full(blackAndWhite, red, blackTable, false)
	}
	return p.full(blackAndWhite, red, redTable, true)
}

// full draws both RAMs as they are, with a table that flashes the whole panel.
func (p *Panel) full(blackAndWhite, red, table []byte, withRed bool) (time.Duration, error) {
	way := BlackAndWhite
	if withRed {
		way = WithRed
	}
	// Until the draw is known to have finished, the picture on the panel is not known.
	p.shown, p.shownRed = nil, nil
	busy, err := p.update(table, borderWhite, withRed, blackAndWhite, red)
	if err != nil {
		return busy, fmt.Errorf("drawing %s: %w", way, err)
	}
	p.shown, p.shownRed, p.quickSince = blackAndWhite, red, 0
	return busy, nil
}

// quick draws the black-and-white RAM with a quick table, leaving at rest each pixel that stays marks.
func (p *Panel) quick(blackAndWhite, red, stays, table []byte) (time.Duration, error) {
	if p.shown == nil {
		return 0, errors.New("a quick draw needs the picture on the panel to be known")
	}
	if !bytes.Equal(red, p.shownRed) {
		return 0, errors.New("a quick draw cannot change a red pixel")
	}
	p.shown, p.shownRed = nil, nil
	busy, err := p.update(table, borderRest, false, blackAndWhite, stays)
	if err != nil {
		return busy, fmt.Errorf("drawing %s: %w", Quick, err)
	}
	p.shown, p.shownRed = blackAndWhite, red
	p.quickSince++
	return busy, nil
}

func hasRed(red []byte) bool {
	for _, b := range red {
		if b != 0 {
			return true
		}
	}
	return false
}

// split packs a picture into the panel's two RAMs. In the black-and-white RAM a set bit is white; in the
// red RAM a set bit is red, and a red pixel is white in the other. Without red, red is drawn black.
func split(picture image.Image, withRed bool) (blackAndWhite, red []byte) {
	blackAndWhite = make([]byte, rowBytes*height)
	red = make([]byte, rowBytes*height)
	origin := picture.Bounds().Min
	for y := 0; y < height; y++ {
		for x := 0; x < width; x++ {
			at, bit := y*rowBytes+x/8, byte(0x80)>>(x%8)
			switch colourOf(picture.At(origin.X+x, origin.Y+y)) {
			case white:
				blackAndWhite[at] |= bit
			case redInk:
				if withRed {
					blackAndWhite[at] |= bit
					red[at] |= bit
				}
			}
		}
	}
	return blackAndWhite, red
}

type ink int

const (
	black ink = iota
	white
	redInk
)

func colourOf(c color.Color) ink {
	r, g, b, _ := c.RGBA()
	switch {
	case r >= 0x8000 && g >= 0x8000 && b >= 0x8000:
		return white
	case r >= 0x8000:
		return redInk
	}
	return black
}

// unchanged is the red RAM for a quick draw: a set bit for each pixel that stays as it is. A red pixel
// is white in the black-and-white RAM, so one that stays red is marked to stay.
func unchanged(before, after []byte) []byte {
	same := make([]byte, len(after))
	for i := range after {
		same[i] = ^(before[i] ^ after[i])
	}
	return same
}

// Border settings for command 0x3C. A full draw drives the border as a white pixel, as Pimoroni's library
// does by default. A quick draw holds the border at rest, since the quick table drives a white pixel
// only when it changes.
const (
	borderWhite = 0b00110001
	borderRest  = 0b01000000
)

// step is one command to the panel and its data.
type step struct {
	command byte
	data    []byte
}

// update sends one draw with the given table and border, in the order Pimoroni's library sends it, and waits for it to finish.
func (p *Panel) update(table []byte, border byte, withRed bool, blackAndWhite, second []byte) (time.Duration, error) {
	if err := p.wake(); err != nil {
		return 0, err
	}
	rows := []byte{byte(height & 0xff), byte(height >> 8)}
	steps := []step{
		{0x74, []byte{0x54}},                   // analog block control
		{0x7E, []byte{0x3B}},                   // digital block control
		{0x01, []byte{rows[0], rows[1], 0x00}}, // gate setting: the number of rows
		{0x03, []byte{0x17}},                   // gate driving voltage
		{0x04, []byte{0x41, 0xAC, 0x32}},       // source driving voltage
		{0x3A, []byte{0x07}},                   // dummy line period
		{0x3B, []byte{0x04}},                   // gate line width: with the line above, about 148 frames a second
		{0x11, []byte{0x03}},                   // data entry: x then y, both increasing
		{0x2C, []byte{0x3C}},                   // VCOM
		{0x3C, []byte{0x00}},                   // border
		{0x3C, []byte{border}},                 // border
	}
	if withRed {
		// Pimoroni's library lowers the source voltages for red on this panel.
		steps = append(steps, step{0x04, []byte{0x30, 0xAC, 0x22}})
	}
	steps = append(steps, []step{
		{0x32, table},
		{0x44, []byte{0x00, rowBytes - 1}},           // RAM x start and end, in bytes
		{0x45, []byte{0x00, 0x00, rows[0], rows[1]}}, // RAM y start and end, in rows
		{0x4E, []byte{0x00}},                         // RAM x pointer
		{0x4F, []byte{0x00, 0x00}},                   // RAM y pointer
		{0x24, blackAndWhite},                        // black-and-white RAM
		{0x4E, []byte{0x00}},                         // RAM x pointer
		{0x4F, []byte{0x00, 0x00}},                   // RAM y pointer
		{0x26, second},                               // red RAM
		{0x22, []byte{0xC7}},                         // the update sequence: clock, analog, display, off
	}...)
	for _, step := range steps {
		if err := p.send(step.command, step.data); err != nil {
			return 0, err
		}
	}
	if err := p.send(0x20, nil); err != nil {
		return 0, err
	}
	started := p.now()
	if err := p.waitForUpdate(started); err != nil {
		return p.now().Sub(started), err
	}
	busy := p.now().Sub(started)
	if err := p.send(0x10, []byte{0x01}); err != nil {
		return busy, fmt.Errorf("putting the panel to sleep: %w", err)
	}
	return busy, nil
}

// wake resets the panel, which also wakes it from sleep, and waits for its soft reset to finish.
func (p *Panel) wake() error {
	if err := p.reset.Out(gpio.Low); err != nil {
		return fmt.Errorf("resetting the panel: %w", err)
	}
	p.sleep(100 * time.Millisecond)
	if err := p.reset.Out(gpio.High); err != nil {
		return fmt.Errorf("resetting the panel: %w", err)
	}
	p.sleep(100 * time.Millisecond)
	if err := p.send(0x12, nil); err != nil {
		return err
	}
	started := p.now()
	for p.busy.Read() == gpio.High {
		if p.now().Sub(started) > longestReset {
			return fmt.Errorf("the panel was still busy %s after its reset", longestReset)
		}
		p.sleep(pollEvery)
	}
	return nil
}

// waitForUpdate waits for the busy line to rise and then to drop.
func (p *Panel) waitForUpdate(started time.Time) error {
	for p.busy.Read() == gpio.Low {
		if p.now().Sub(started) > longestRise {
			return fmt.Errorf("the panel's busy line did not rise within %s of the update command", longestRise)
		}
		p.sleep(pollEvery)
	}
	for p.busy.Read() == gpio.High {
		if p.now().Sub(started) > longestUpdate {
			return fmt.Errorf("the panel was still busy %s after the update command", longestUpdate)
		}
		p.sleep(pollEvery)
	}
	return nil
}

// send sends a command, with the command pin low, then its data, with the pin high, in pieces no larger
// than the port takes at once.
func (p *Panel) send(command byte, data []byte) error {
	if err := p.command.Out(gpio.Low); err != nil {
		return fmt.Errorf("sending command %#02x to the panel: %w", command, err)
	}
	if err := p.port.Tx([]byte{command}, nil); err != nil {
		return fmt.Errorf("sending command %#02x to the panel: %w", command, err)
	}
	if len(data) == 0 {
		return nil
	}
	if err := p.command.Out(gpio.High); err != nil {
		return fmt.Errorf("sending the data of command %#02x to the panel: %w", command, err)
	}
	for start := 0; start < len(data); start += p.chunk {
		if err := p.port.Tx(data[start:min(start+p.chunk, len(data))], nil); err != nil {
			return fmt.Errorf("sending the data of command %#02x to the panel: %w", command, err)
		}
	}
	return nil
}
