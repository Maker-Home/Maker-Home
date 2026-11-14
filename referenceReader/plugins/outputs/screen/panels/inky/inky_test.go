package inky

import (
	"bytes"
	"errors"
	"image"
	"image/color"
	"image/draw"
	"strings"
	"testing"
	"time"

	"periph.io/x/conn/v3/gpio"
)

// sent is one command and its data, as the stand-in port saw them.
type sent struct {
	command byte
	data    []byte
	// afterIdle is set when the command came after the busy line was last read low.
	afterIdle bool
}

// bench is a stand-in for the panel's port and pins. Its busy line rises when an update starts and drops
// after busyReads reads, as a real panel's does. A panel put to sleep keeps the line high.
type bench struct {
	level     gpio.Level
	sent      []sent
	chunks    []int
	busyReads int
	never     bool
	noRise    bool
	left      int
	asleep    bool
	idleSeen  bool
	clock     time.Time
}

func (b *bench) Out(level gpio.Level) error { b.level = level; return nil }

func (b *bench) Tx(w, _ []byte) error {
	if b.level == gpio.Low {
		b.sent = append(b.sent, sent{command: w[0], afterIdle: b.idleSeen})
		b.idleSeen = false
		switch w[0] {
		case 0x12:
			// Only a reset reaches a panel asleep, and the driver resets before every soft reset.
			b.asleep, b.left = false, 2
		case 0x20:
			b.left = b.busyReads
			if b.noRise {
				b.left = 0
			}
		case 0x10:
			b.asleep = true
		}
		return nil
	}
	b.chunks = append(b.chunks, len(w))
	last := &b.sent[len(b.sent)-1]
	last.data = append(last.data, w...)
	return nil
}

func (*bench) In(gpio.Pull, gpio.Edge) error { return nil }

func (b *bench) Read() gpio.Level {
	if b.asleep || b.never {
		return gpio.High
	}
	if b.left > 0 {
		b.left--
		return gpio.High
	}
	b.idleSeen = true
	return gpio.Low
}

// resetPin is the reset pin, which the stand-in does not need to watch.
type resetPin struct{}

func (resetPin) Out(gpio.Level) error { return nil }

func newBench(options Options) (*Panel, *bench) {
	b := &bench{busyReads: 40, clock: time.Unix(0, 0)}
	p := newPanel(b, 4096, b, resetPin{}, b, options)
	p.sleep = func(d time.Duration) { b.clock = b.clock.Add(d) }
	p.now = func() time.Time { return b.clock }
	return p, b
}

// wake readies the stand-in for the next draw, which resets a panel put to sleep.
func (b *bench) wake() { b.asleep, b.sent, b.chunks = false, nil, nil }

func (b *bench) find(command byte) []sent {
	var found []sent
	for _, s := range b.sent {
		if s.command == command {
			found = append(found, s)
		}
	}
	return found
}

// picture is a white picture with a black square and a red bar.
func picture(square int) *image.RGBA {
	img := image.NewRGBA(image.Rect(0, 0, width, height))
	draw.Draw(img, img.Bounds(), image.NewUniform(color.White), image.Point{}, draw.Src)
	draw.Draw(img, image.Rect(0, 0, width, 20), image.NewUniform(color.RGBA{255, 0, 0, 255}), image.Point{}, draw.Src)
	draw.Draw(img, image.Rect(square, 100, square+16, 116), image.NewUniform(color.Black), image.Point{}, draw.Src)
	return img
}

type chip struct{ data []byte }

func (c chip) Tx(address uint16, w, r []byte) error {
	if address != identityChip || !bytes.Equal(w, []byte{0, 0}) {
		return errors.New("wrong address")
	}
	copy(r, c.data)
	return nil
}

func TestTheRedInkyWhatIsKnownAndAnotherPanelIsRefusedSayingWhatItIs(t *testing.T) {
	if err := identify(chip{[]byte{0x90, 0x01, 0x2C, 0x01, 2, 12, 8}}); err != nil {
		t.Fatalf("the bench panel was refused: %v", err)
	}
	err := identify(chip{[]byte{0x90, 0x01, 0x2C, 0x01, 3, 12, 2}})
	if err == nil {
		t.Fatal("a yellow wHAT was accepted")
	}
	for _, want := range []string{"400 by 300", "colour 3", "display variant 2"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("the refusal does not say %q: %v", want, err)
		}
	}
}

func TestEachWaySendsItsOwnTableAndRAM(t *testing.T) {
	for _, way := range []Way{WithRed, BlackAndWhite, Quick} {
		p, b := newBench(Options{QuickDraws: 5})
		if _, err := p.DrawWay(picture(50), WithRed); err != nil {
			t.Fatal(err)
		}
		b.wake()
		if _, err := p.DrawWay(picture(60), way); err != nil {
			t.Fatalf("%s: %v", way, err)
		}
		tables := b.find(0x32)
		if len(tables) != 1 {
			t.Fatalf("%s: %d tables were sent", way, len(tables))
		}
		want := map[Way][]byte{WithRed: redTable, BlackAndWhite: blackTable, Quick: quickTable}[way]
		if !bytes.Equal(tables[0].data, want) || len(want) != 70 {
			t.Errorf("%s: the wrong table was sent", way)
		}
		voltages := b.find(0x04)
		if (way == WithRed) != (len(voltages) == 2) {
			t.Errorf("%s: the source voltage was sent %d times", way, len(voltages))
		}
		borders := b.find(0x3C)
		wantBorder := map[Way]byte{WithRed: borderWhite, BlackAndWhite: borderWhite, Quick: borderRest}[way]
		if borders[len(borders)-1].data[0] != wantBorder {
			t.Errorf("%s: the border was %#x", way, borders[len(borders)-1].data[0])
		}

		blackAndWhite, red := b.find(0x24)[0].data, b.find(0x26)[0].data
		if len(blackAndWhite) != 15000 || len(red) != 15000 {
			t.Fatalf("%s: the RAMs were %d and %d bytes", way, len(blackAndWhite), len(red))
		}
		// The red bar is the first 20 rows, and the square is at x 60 to 75 from row 100.
		barByte, squareByte, otherSquareByte := 0, 100*rowBytes+60/8, 100*rowBytes+50/8
		switch way {
		case WithRed:
			if blackAndWhite[barByte] != 0xFF || red[barByte] != 0xFF {
				t.Errorf("with red: the bar is %#x and %#x", blackAndWhite[barByte], red[barByte])
			}
		case BlackAndWhite:
			if blackAndWhite[barByte] != 0x00 || red[barByte] != 0x00 {
				t.Errorf("black and white: the bar is not black: %#x and %#x", blackAndWhite[barByte], red[barByte])
			}
		case Quick:
			if blackAndWhite[barByte] != 0xFF || red[barByte] != 0xFF {
				t.Errorf("quick: the red bar is red before and after and must stay, and was sent %#x and %#x", blackAndWhite[barByte], red[barByte])
			}
			// The square moved from x 50 to x 60. Bytes 6 to 9 of its row changed in part; the rest stay.
			if red[squareByte+1] == 0xFF || red[otherSquareByte] == 0xFF || red[100*rowBytes+20] != 0xFF {
				t.Errorf("quick: the pixels that stay are marked wrongly: %#x %#x %#x", red[squareByte+1], red[otherSquareByte], red[100*rowBytes+20])
			}
		}
		if b.sent[len(b.sent)-1].command != 0x10 {
			t.Errorf("%s: the last command was %#x and not sleep", way, b.sent[len(b.sent)-1].command)
		}
	}
}

func TestSleepIsSentOnlyAfterTheBusyLineDrops(t *testing.T) {
	p, b := newBench(Options{})
	busy, err := p.DrawWay(picture(50), WithRed)
	if err != nil {
		t.Fatal(err)
	}
	last := len(b.sent) - 1
	if b.sent[last].command != 0x10 || b.sent[last-1].command != 0x20 || !b.sent[last].afterIdle {
		t.Fatalf("sleep was not sent after the busy line dropped: %+v", b.sent[last-1:])
	}
	if busy < 38*pollEvery || busy > 41*pollEvery {
		t.Errorf("the panel was busy for %s", busy)
	}
}

func TestADrawThatNeverFinishesIsAnErrorAndThePanelIsNotPutToSleep(t *testing.T) {
	p, b := newBench(Options{})
	b.busyReads = 1 << 30
	_, err := p.DrawWay(picture(50), BlackAndWhite)
	if err == nil || !strings.Contains(err.Error(), "still busy") {
		t.Fatalf("the error was %v", err)
	}
	if len(b.find(0x10)) != 0 {
		t.Fatal("the panel was put to sleep while it was busy")
	}
	if p.shown != nil {
		t.Fatal("a draw that failed left the picture on the panel known")
	}
}

func TestABusyLineThatNeverRisesIsAFault(t *testing.T) {
	p, b := newBench(Options{})
	b.noRise = true
	if _, err := p.DrawWay(picture(50), BlackAndWhite); err == nil || !strings.Contains(err.Error(), "did not rise") {
		t.Fatalf("the error was %v", err)
	}
	if len(b.find(0x10)) != 0 {
		t.Fatal("the panel was put to sleep")
	}
}

// way reads which way the last draw went from the table it sent.
func (b *bench) way() Way {
	table := b.find(0x32)[0].data
	switch {
	case bytes.Equal(table, redTable):
		return WithRed
	case bytes.Equal(table, quickTable):
		return Quick
	}
	return BlackAndWhite
}

func TestQuickDrawsFollowAFullOneUpToTheirCount(t *testing.T) {
	for _, blackAndWhite := range []bool{true, false} {
		p, b := newBench(Options{BlackAndWhite: blackAndWhite, QuickDraws: 2})
		var ways []Way
		for i := range 6 {
			b.wake()
			if err := p.Draw(picture(10 * i)); err != nil {
				t.Fatal(err)
			}
			ways = append(ways, b.way())
		}
		full := WithRed
		if blackAndWhite {
			full = BlackAndWhite
		}
		want := []Way{full, Quick, Quick, full, Quick, Quick}
		for i := range want {
			if ways[i] != want[i] {
				t.Fatalf("black and white %v: the draws went %v", blackAndWhite, ways)
			}
		}
	}
}

func TestAChangeOfRedIsDrawnInFullAndAPictureWithNoRedInBlackAndWhite(t *testing.T) {
	p, b := newBench(Options{QuickDraws: 5})
	_ = p.Draw(picture(0))
	b.wake()
	moved := picture(0)
	draw.Draw(moved, image.Rect(0, 20, width, 24), image.NewUniform(color.RGBA{255, 0, 0, 255}), image.Point{}, draw.Src)
	if err := p.Draw(moved); err != nil {
		t.Fatal(err)
	}
	if b.way() != WithRed {
		t.Fatalf("a change of red was drawn %s", b.way())
	}
	b.wake()
	plain := image.NewRGBA(image.Rect(0, 0, width, height))
	draw.Draw(plain, plain.Bounds(), image.NewUniform(color.White), image.Point{}, draw.Src)
	if err := p.Draw(plain); err != nil {
		t.Fatal(err)
	}
	if b.way() != BlackAndWhite {
		t.Fatalf("a picture with its red gone was drawn %s", b.way())
	}
}

func TestAQuickDrawNeedsAKnownPictureWithTheSameRed(t *testing.T) {
	p, _ := newBench(Options{QuickDraws: 2})
	if _, err := p.DrawWay(picture(0), Quick); err == nil {
		t.Fatal("a quick draw was made over a picture not known")
	}
	q, b := newBench(Options{QuickDraws: 2})
	if err := q.Draw(picture(0)); err != nil {
		t.Fatal(err)
	}
	b.wake()
	noRed := image.NewRGBA(image.Rect(0, 0, width, height))
	if _, err := q.DrawWay(noRed, Quick); err == nil || !strings.Contains(err.Error(), "red") {
		t.Fatalf("a quick draw that takes red away was not refused: %v", err)
	}
	if len(b.sent) != 0 {
		t.Fatal("a refused quick draw sent something to the panel")
	}
}

func TestSettleDrawsInFullOnlyAfterQuickDraws(t *testing.T) {
	p, b := newBench(Options{QuickDraws: 5})
	if err := p.Settle(); err != nil || len(b.sent) != 0 {
		t.Fatalf("settling a panel with nothing known drew: %v", err)
	}
	_ = p.Draw(picture(0))
	b.wake()
	if err := p.Settle(); err != nil || len(b.sent) != 0 {
		t.Fatalf("settling after a full draw drew again: %v", err)
	}
	_ = p.Draw(picture(30))
	b.wake()
	if err := p.Settle(); err != nil {
		t.Fatal(err)
	}
	if b.way() != WithRed {
		t.Fatalf("settling drew %s", b.way())
	}
	if !bytes.Equal(b.find(0x24)[0].data, p.shown) {
		t.Fatal("settling did not draw the picture on the panel")
	}
	b.wake()
	if err := p.Draw(picture(40)); err != nil || b.way() != Quick {
		t.Fatalf("the draw after settling was not quick: %v", err)
	}
}

func TestACommandIsSentWithItsPinLowAndItsDataHighInPieces(t *testing.T) {
	b := &bench{}
	p := newPanel(b, 1000, b, resetPin{}, b, Options{})
	if err := p.send(0x24, make([]byte, 2500)); err != nil {
		t.Fatal(err)
	}
	if len(b.sent) != 1 || b.sent[0].command != 0x24 || len(b.sent[0].data) != 2500 {
		t.Fatalf("sent %+v", b.sent)
	}
	if len(b.chunks) != 3 || b.chunks[0] != 1000 || b.chunks[2] != 500 {
		t.Fatalf("the data went in pieces of %v", b.chunks)
	}
}

func TestANegativeNumberOfQuickDrawsIsRefused(t *testing.T) {
	if err := (Options{QuickDraws: -1}).check(); err == nil {
		t.Fatal("a negative number of quick draws was accepted")
	}
	if err := (Options{QuickDraws: 3}).check(); err != nil {
		t.Fatal(err)
	}
}

// answerAndBack is a red picture and the same with a black block where an answer's text would be.
func answerAndBack() (lasting, answer *image.RGBA) {
	lasting, answer = picture(0), picture(0)
	draw.Draw(answer, image.Rect(40, 150, 360, 190), image.NewUniform(color.Black), image.Point{}, draw.Src)
	return lasting, answer
}

func TestEachWayToClearSendsItsTableAndLeavesRedAtRest(t *testing.T) {
	for clearing, tables := range map[Clearing][][]byte{
		ClearNone:   {quickTable},
		ClearShake:  {shakenTable},
		ClearLonger: {longerTable},
		ClearTwice:  {quickTable, quickTable},
	} {
		p, b := newBench(Options{QuickDraws: 10})
		lasting, answer := answerAndBack()
		_ = p.Draw(lasting)
		b.wake()
		_ = p.Draw(answer)
		b.wake()
		busy, err := p.DrawReturn(lasting, clearing)
		if err != nil {
			t.Fatalf("%s: %v", clearing, err)
		}
		sent := b.find(0x32)
		if len(sent) != len(tables) {
			t.Fatalf("%s: %d updates", clearing, len(sent))
		}
		for i, table := range tables {
			if len(table) != 70 || !bytes.Equal(sent[i].data, table) {
				t.Errorf("%s: update %d sent the wrong table", clearing, i)
			}
		}
		if busy <= 0 {
			t.Errorf("%s: the busy time was %s", clearing, busy)
		}
		// Every update leaves the red bar, rows 0 to 19, marked to stay and white in its picture.
		for i, stays := range b.find(0x26) {
			for at := 0; at < 20*rowBytes; at++ {
				if stays.data[at] != 0xFF || b.find(0x24)[i].data[at] != 0xFF {
					t.Fatalf("%s: update %d drives the red bar", clearing, i)
				}
			}
		}
		if !bytes.Equal(p.shown, b.find(0x24)[len(tables)-1].data) {
			t.Errorf("%s: the picture on the panel is not the lasting one", clearing)
		}
	}
}

func TestClearingTwiceTurnsTheAnswerWhiteFirstAndDrivesItWhiteAgain(t *testing.T) {
	p, b := newBench(Options{QuickDraws: 10})
	lasting, answer := answerAndBack()
	// The lasting picture has a black square at x 0 to 15 from row 100, which the answer does not.
	draw.Draw(answer, image.Rect(0, 100, 16, 116), image.NewUniform(color.White), image.Point{}, draw.Src)
	_ = p.Draw(lasting)
	b.wake()
	_ = p.Draw(answer)
	b.wake()
	if _, err := p.DrawReturn(lasting, ClearTwice); err != nil {
		t.Fatal(err)
	}
	pictures, stays := b.find(0x24), b.find(0x26)
	answerByte, squareByte := 160*rowBytes+10, 105*rowBytes
	if pictures[0].data[answerByte] != 0xFF || stays[0].data[answerByte] != 0x00 {
		t.Errorf("the first update did not turn the answer white: %#x %#x", pictures[0].data[answerByte], stays[0].data[answerByte])
	}
	if pictures[0].data[squareByte] != 0xFF || stays[0].data[squareByte] != 0xFF {
		t.Errorf("the first update drew something black: %#x %#x", pictures[0].data[squareByte], stays[0].data[squareByte])
	}
	if pictures[1].data[answerByte] != 0xFF || stays[1].data[answerByte] != 0x00 {
		t.Errorf("the second update did not drive the answer white again: %#x", stays[1].data[answerByte])
	}
	if pictures[1].data[squareByte] != 0x00 || stays[1].data[squareByte] != 0x00 {
		t.Errorf("the second update did not draw the square black: %#x %#x", pictures[1].data[squareByte], stays[1].data[squareByte])
	}
	if p.quickSince != 3 {
		t.Errorf("the two updates counted as %d quick draws with the answer", p.quickSince)
	}
}

func TestAReturnThatIsNotQuickIsDrawnInFull(t *testing.T) {
	p, b := newBench(Options{QuickDraws: 1})
	lasting, answer := answerAndBack()
	_ = p.Draw(lasting)
	b.wake()
	_ = p.Draw(answer)
	b.wake()
	if err := p.DrawClearing(lasting); err != nil {
		t.Fatal(err)
	}
	if b.way() != WithRed {
		t.Fatalf("a return past the count of quick draws was drawn %s", b.way())
	}
}
