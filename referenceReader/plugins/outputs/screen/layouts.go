package screen

import (
	"cmp"
	"image"
	"image/draw"
	"strings"
	"time"

	qrcode "github.com/skip2/go-qrcode"
	"golang.org/x/image/font"
	"golang.org/x/image/font/opentype"

	"makerhome/referenceReader/plugins"
)

// Layout draws the body of a screen, below the heading bar, on a page. It draws in black only and
// never outside the page's body, so that a change of layout changes no red pixel. It is given every
// value the server sent and reads only the ones it knows; a value it is not sent is blank.
type Layout func(page *Page, content Content)

// A layout is added to the screen the way a panel is: it registers itself here under its name, from
// its own folder or from this one. The server names a layout by that name. A layout for the waiting
// screen draws values, and one for an answer draws the answer's two lines, so each is kept in a list
// of its own, and a name from the wrong list is drawn with the plain layout.
var (
	waitingLayouts = plugins.NewRegistry[Layout]("waiting layout")
	answerLayouts  = plugins.NewRegistry[Layout]("answer layout")
)

// RegisterLayout adds a layout for the waiting screen under its name. A layout calls it from its init
// function.
func RegisterLayout(name string, layout Layout) { waitingLayouts.Register(name, layout) }

// RegisterAnswerLayout adds a layout for an allowed or refused answer under its name.
func RegisterAnswerLayout(name string, layout Layout) { answerLayouts.Register(name, layout) }

func init() {
	RegisterLayout("welcome", welcome)
	RegisterLayout(plugins.Plain, plain)
	RegisterLayout("classInSession", classInSession)
	RegisterLayout("device", device)
	RegisterAnswerLayout(plugins.Plain, plain)
	RegisterAnswerLayout("allowed", allowed)
	RegisterAnswerLayout("refused", refused)
}

// Content is what a layout is given to draw.
type Content struct {
	State plugins.State
	// Line1 and Line2 are an answer's two lines, or the reader's own words for a state of its own.
	Line1, Line2 string
	// Screen holds the values of the server's waiting screen, or of the settings' when it sent none.
	Screen plugins.Screen
	// Until is when a session ends, and is zero otherwise.
	Until time.Time
	// Place is the settings' place, for the foot of the reader's own screens. Named is the name of the
	// place the server says the reader is at, which a waiting screen shows where its values name no
	// place.
	Place, Named string
	// Address is where a reader that is not set up can have its key loaded by hand, for the foot of
	// its screen. Code and Link are the one-time code of its own it shows, the second way to set it
	// up, and its link. Link and LinkNote are also, for a refusal for a missing certification at a
	// device, the link to sign up for the class and its note.
	Code, Link, LinkNote, Address string
}

// ClassNote is the line under a device's QR code where the server sends no linkNote.
const ClassNote = "Scan to sign up for the class"

// Text is one value as a line, and blank when it was not sent.
func (c Content) Text(name string) string { return c.Screen.Text(name) }

// Notes is the note's lines: the values note, note2 and note3, each one line, leaving out those not
// sent.
func (c Content) Notes() []string {
	var notes []string
	for _, name := range []string{"note", "note2", "note3"} {
		if text := c.Text(name); text != "" {
			notes = append(notes, text)
		}
	}
	return notes
}

// Style is a face of the screen's one font.
type Style int

const (
	Regular Style = iota
	Bold
)

func (s Style) font() *opentype.Font {
	if s == Bold {
		return bold
	}
	return regular
}

// Page is where a layout draws: the picture, the body below the heading bar, and the margin kept at
// each side. Sizes are given as a share of the panel's height, so a layout suits any panel.
type Page struct {
	Image  *image.RGBA
	Body   image.Rectangle
	Margin int

	// floor is how far down text may go; a foot raises it.
	floor int
	// placed is the box of each line written, which a test reads.
	placed []placed
}

func (p *Page) size(share float64) float64 { return share * float64(p.Image.Bounds().Dy()) }

func (p *Page) bottom() int {
	if p.floor == 0 {
		return p.Body.Max.Y - p.Margin/2
	}
	return p.floor
}

// Top is where a layout's first line begins.
func (p *Page) Top() int { return p.Body.Min.Y + p.Image.Bounds().Dy()/16 }

// Gap is a space between parts of a layout.
func (p *Page) Gap() int { return p.Image.Bounds().Dy() / 25 }

// Lines writes text centred from the top given, in the largest size from largest down to smallest at
// which it fits on one line, and below that wrapped onto two and cut short if need be. A line with no
// room left is not drawn. It answers where the next part may begin.
func (p *Page) Lines(style Style, text string, largest, smallest float64, top int) int {
	if text == "" {
		return top
	}
	f, lines := fit(style.font(), text, p.size(largest), p.size(smallest), p.Body.Dx()-2*p.Margin)
	return p.stack(f, lines, top, p.Body.Min.X+p.Margin, p.Body.Max.X-p.Margin)
}

func (p *Page) stack(f font.Face, lines []string, top, left, right int) int {
	metrics := f.Metrics()
	y := top
	for _, line := range lines {
		baseline := y + metrics.Ascent.Ceil()
		if baseline+metrics.Descent.Ceil() > p.bottom() {
			break
		}
		at := place(f, line, left, right, baseline)
		write(p.Image, f, black, at.x, at.y, at.text)
		p.placed = append(p.placed, at)
		y = baseline + metrics.Descent.Ceil() + p.Image.Bounds().Dy()/75
	}
	return y
}

// Boxed writes text as Lines does inside a black frame, for the line a person is to act on.
func (p *Page) Boxed(style Style, text string, largest, smallest float64, top int) int {
	if text == "" {
		return top
	}
	pad := p.Margin / 2
	left, right := p.Body.Min.X+p.Margin, p.Body.Max.X-p.Margin
	f, lines := fit(style.font(), text, p.size(largest), p.size(smallest), right-left-4*pad)
	start := len(p.placed)
	end := p.stack(f, lines, top+pad, left+2*pad, right-2*pad)
	if len(p.placed) == start {
		return top
	}
	frame := image.Rect(left, top, right, end+pad/2)
	for _, side := range []image.Rectangle{
		image.Rect(frame.Min.X, frame.Min.Y, frame.Max.X, frame.Min.Y+3),
		image.Rect(frame.Min.X, frame.Max.Y-3, frame.Max.X, frame.Max.Y),
		image.Rect(frame.Min.X, frame.Min.Y, frame.Min.X+3, frame.Max.Y),
		image.Rect(frame.Max.X-3, frame.Min.Y, frame.Max.X, frame.Max.Y),
	} {
		fill(p.Image, side, black)
	}
	return frame.Max.Y + p.Gap()
}

// Write writes one line from x on the baseline given, shrunk until it is no wider than width.
func (p *Page) Write(style Style, text string, share float64, x, baseline, width int) {
	if text == "" {
		return
	}
	f := fitted(style.font(), p.size(share), text, width)
	if baseline+f.Metrics().Descent.Ceil() > p.bottom() {
		return
	}
	text = cut(f, text, width)
	at := place(f, text, x, x+wide(f, text), baseline)
	write(p.Image, f, black, at.x, at.y, at.text)
	p.placed = append(p.placed, at)
}

// Foot writes a line at the foot of the body, and keeps every later line above it.
func (p *Page) Foot(text string) {
	if text == "" {
		return
	}
	width := p.Body.Dx() - 2*p.Margin
	f := fitted(regular, p.size(1.0/14), text, width)
	text = cut(f, text, width)
	baseline := p.Body.Max.Y - p.Margin
	at := place(f, text, p.Body.Min.X+p.Margin, p.Body.Max.X-p.Margin, baseline)
	write(p.Image, f, black, at.x, at.y, at.text)
	p.placed = append(p.placed, at)
	p.floor = at.boundary.Min.Y - p.Gap()
}

// Rule draws a line across the body, and answers where the next part may begin.
func (p *Page) Rule(y int) int {
	fill(p.Image, image.Rect(p.Body.Min.X+p.Margin, y, p.Body.Max.X-p.Margin, y+2), black)
	return y + 2
}

// Code draws a link as a QR code in a square of the side given, and answers whether it did. Only a
// link that begins https:// or http:// is drawn.
func (p *Page) Code(link string, x, y, side int) bool {
	if link == "" || !(strings.HasPrefix(link, "https://") || strings.HasPrefix(link, "http://")) || side <= 0 {
		return false
	}
	code, err := qrcode.New(link, qrcode.Medium)
	if err != nil {
		return false
	}
	code.DisableBorder = true
	draw.Draw(p.Image, image.Rect(x, y, x+side, y+side), code.Image(side), image.Point{}, draw.Src)
	return true
}

// welcome is the waiting screen: the place, a rule, the link as a QR code, and the note beside it.
func welcome(p *Page, c Content) {
	h := p.Image.Bounds().Dy()
	width := p.Body.Dx() - 2*p.Margin
	if where := cmp.Or(c.Text("place"), c.Named); where != "" {
		f := fitted(regular, p.size(1.0/11), where, width)
		where = cut(f, where, width)
		at := place(f, where, p.Body.Min.X, p.Body.Max.X, p.Body.Min.Y+h/7)
		write(p.Image, f, black, at.x, at.y, at.text)
		p.placed = append(p.placed, at)
	}
	ruleY := p.Body.Min.Y + h/5
	p.Rule(ruleY)
	top := ruleY + p.Margin
	left := p.Body.Min.X + p.Margin
	side := p.Body.Max.Y - top - p.Margin
	if p.Code(c.Text("link"), left, top, side) {
		left += side + p.Margin
	}
	step := h / 12
	for i, line := range c.Notes() {
		style, share := Regular, 1.0/17
		if i == 0 {
			style, share = Bold, 1.0/15
		}
		p.Write(style, line, share, left, top+step*(i+1), p.Body.Max.X-p.Margin-left)
	}
}

// plain is the plain layout, message: line 1 large and line 2 under it, or where there are no lines,
// each value the server sent in its order, the first large. It draws every screen of the reader's own,
// with the place at the foot, or for a reader not set up the address its key can be loaded at, and
// every screen whose layout the reader does not know.
func plain(p *Page, c Content) {
	if c.State != plugins.Allowed && c.State != plugins.Refused && c.State != plugins.SessionEnded && c.State != plugins.Ready {
		p.Foot(cmp.Or(c.Address, c.Place))
	}
	y := p.Top()
	if c.Line1 != "" || c.Line2 != "" {
		y = p.Lines(Bold, c.Line1, 1.0/7, 1.0/12, y)
		y += p.Gap()
		y = p.Lines(Regular, c.Line2, 1.0/10, 1.0/15, y)
	} else {
		for i, value := range c.Screen.Values() {
			text := value.Text
			if i == 0 {
				y = p.Lines(Bold, text, 1.0/7, 1.0/12, y) + p.Gap()
				continue
			}
			y = p.Lines(Regular, text, 1.0/12, 1.0/16, y)
		}
	}
	if c.State == plugins.OutOfService {
		p.Lines(Regular, "This clears by itself when it is back in service", 1.0/16, 1.0/18, y+p.Gap())
	}
}

// allowed is an allowed answer: line 1 large, line 2 under it, and for a session the clock time it
// ends, so that the screen is not drawn again each minute.
func allowed(p *Page, c Content) {
	y := p.Lines(Bold, c.Line1, 1.0/7, 1.0/12, p.Top())
	y = p.Lines(Regular, c.Line2, 1.0/10, 1.0/15, y+p.Gap())
	if !c.Until.IsZero() {
		p.Lines(Bold, "Until "+c.Until.Local().Format("15:04"), 1.0/9, 1.0/12, y+p.Gap())
	}
}

// refused is a refusal: why in a few large words, then what to do about it, framed and large, so it
// reads as the thing to do and not as small print. For a missing certification the class is the
// largest thing after the reason. Where it comes with the device's link to sign up for the class, the
// link is a QR code at the left with its note at the foot, and the two lines are beside it.
func refused(p *Page, c Content) {
	if column := p.withCode(c.Link, cmp.Or(c.LinkNote, ClassNote)); column != nil {
		y := column.Lines(Bold, c.Line1, 1.0/9, 1.0/14, column.Body.Min.Y)
		column.Boxed(Bold, c.Line2, 1.0/11, 1.0/16, y+p.Gap())
		p.placed = append(p.placed, column.placed...)
		return
	}
	y := p.Lines(Bold, c.Line1, 1.0/7, 1.0/11, p.Top())
	p.Boxed(Bold, c.Line2, 1.0/9, 1.0/14, y+p.Gap())
}

// withCode draws a link as a QR code at the left of the body, below the top, with a note at the foot
// across the body, and answers the column beside the code for the rest of the layout. It answers nil,
// and draws nothing, for no link or one that is not a web address.
func (p *Page) withCode(link, note string) *Page {
	if link == "" || !(strings.HasPrefix(link, "https://") || strings.HasPrefix(link, "http://")) {
		return nil
	}
	p.Foot(note)
	top := p.Top()
	left := p.Body.Min.X + p.Margin
	side := min(p.bottom()-top, (p.Body.Dx()-2*p.Margin)/3)
	if side <= 0 || !p.Code(link, left, top, side) {
		return nil
	}
	return &Page{Image: p.Image, Body: image.Rect(left+side, top, p.Body.Max.X, p.bottom()), Margin: p.Margin, floor: p.bottom()}
}

// classInSession is the waiting screen while a class is on: its title large, a line under it, and a
// note below.
func classInSession(p *Page, c Content) {
	y := p.Lines(Bold, c.Text("title"), 1.0/8, 1.0/12, p.Top())
	y = p.Lines(Regular, c.Text("line"), 1.0/11, 1.0/15, y+p.Gap())
	for _, line := range c.Notes() {
		y = p.Lines(Regular, line, 1.0/15, 1.0/18, y)
	}
}

// device is the waiting screen of a device: its name, whether it is free or in use, framed, and what
// is needed to use it. Where the server sends a link, to sign up for the class it needs, the link is a
// QR code at the left with its note, linkNote or ClassNote, at the foot, and the rest is beside it.
func device(p *Page, c Content) {
	if column := p.withCode(c.Text("link"), cmp.Or(c.Text("linkNote"), ClassNote)); column != nil {
		y := column.Lines(Bold, c.Text("name"), 1.0/10, 1.0/14, column.Body.Min.Y)
		y = column.Boxed(Bold, c.Text("state"), 1.0/12, 1.0/16, y+p.Gap())
		y = column.Lines(Regular, c.Text("needs"), 1.0/13, 1.0/17, y)
		for _, line := range c.Notes() {
			y = column.Lines(Regular, line, 1.0/16, 1.0/19, y)
		}
		p.placed = append(p.placed, column.placed...)
		return
	}
	y := p.Lines(Bold, c.Text("name"), 1.0/8, 1.0/12, p.Top())
	y = p.Boxed(Bold, c.Text("state"), 1.0/10, 1.0/14, y+p.Gap())
	y = p.Lines(Regular, c.Text("needs"), 1.0/11, 1.0/15, y)
	for _, line := range c.Notes() {
		y = p.Lines(Regular, line, 1.0/15, 1.0/18, y)
	}
}

// StewardNote is the line beside the QR code of a reader's own one-time code, the second way to set it
// up.
const StewardNote = "Or a steward scans this"

// setUpCode is the reader's own screen while it is not set up and offers a one-time code of its own:
// "Not set up" and how to set it up by the code the server shows, as on the plain screen, then under
// them, smaller, the second way: the link as a QR code at the left, and beside it StewardNote, the code,
// and at the foot the Pi's address for loading a key by hand. It is drawn in black only, and is never a
// layout the server can name.
func setUpCode(p *Page, c Content) {
	y := p.Lines(Bold, c.Line1, 1.0/10, 1.0/13, p.Top()-p.Gap()/2)
	y = p.Lines(Regular, c.Line2, 1.0/15, 1.0/17, y+p.Gap()/3)
	top := y + p.Gap()/3
	left := p.Body.Min.X + p.Margin
	side := min(p.Body.Max.Y-p.Margin/2-top, (p.Body.Dx()-2*p.Margin)*2/5)
	if side > 0 && p.Code(c.Link, left, top, side) {
		left += side + p.Margin/2
	}
	column := &Page{Image: p.Image, Body: image.Rect(left, top, p.Body.Max.X-p.Margin/2, p.Body.Max.Y), Margin: p.Margin / 2}
	column.Foot(c.Address)
	at := column.Lines(Regular, StewardNote, 1.0/17, 1.0/19, column.Body.Min.Y+p.Gap()/2)
	column.Lines(Bold, c.Code, 1.0/9, 1.0/14, at+p.Gap()/2)
	p.placed = append(p.placed, column.placed...)
}
