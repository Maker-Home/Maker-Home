// Package screen is the output that draws the reader's state as a picture and hands it to a panel. The
// layouts are the reader's, each under a name, and the words are the settings' and the server's: the
// server names a layout and sends its words, and never a picture. It draws in white, black and red
// only, since an e-paper panel has no greys, and in white and black only for a panel set to draw
// without red.
package screen

import (
	"cmp"
	"image"
	"image/color"
	"image/draw"
	"strings"

	"golang.org/x/image/font"
	"golang.org/x/image/font/gofont/gobold"
	"golang.org/x/image/font/gofont/goregular"
	"golang.org/x/image/font/opentype"
	"golang.org/x/image/math/fixed"

	"makerhome/referenceReader/plugins"
)

var (
	white = color.RGBA{255, 255, 255, 255}
	black = color.RGBA{0, 0, 0, 255}
	red   = color.RGBA{255, 0, 0, 255}
)

// Words are the words of the waiting screen from the settings, used until the server sends a waiting
// screen and whenever it sends none. Heading is also the heading bar's on every screen while the
// server's waiting screen gives none. Link is drawn as a QR code. Note, Note2 and Note3 are the
// note's lines, each one line.
type Words struct {
	Heading string
	Place   string
	Link    string
	Note    string
	Note2   string
	Note3   string
}

// screen is the settings' words as the welcome layout's values.
func (w Words) screen() plugins.Screen {
	return plugins.NewScreen("welcome", []plugins.Value{
		{Name: "heading", Text: w.Heading}, {Name: "place", Text: w.Place}, {Name: "link", Text: w.Link},
		{Name: "note", Text: w.Note}, {Name: "note2", Text: w.Note2}, {Name: "note3", Text: w.Note3},
	})
}

var (
	bold    = mustParse(gobold.TTF)
	regular = mustParse(goregular.TTF)
)

func mustParse(data []byte) *opentype.Font {
	parsed, err := opentype.Parse(data)
	if err != nil {
		panic(err)
	}
	return parsed
}

func face(f *opentype.Font, size float64) font.Face {
	made, err := opentype.NewFace(f, &opentype.FaceOptions{Size: size, DPI: 72, Hinting: font.HintingFull})
	if err != nil {
		panic(err)
	}
	return made
}

// wide is how wide text is drawn: its advance, or where a glyph reaches past it, the ink.
func wide(f font.Face, text string) int {
	bounds, advance := font.BoundString(f, text)
	return max(advance.Round(), bounds.Max.X.Ceil()) - min(0, bounds.Min.X.Floor())
}

// fitted is the largest face, from size down, in which the text is no wider than width.
func fitted(f *opentype.Font, size float64, text string, width int) font.Face {
	for ; size > 10; size -= 2 {
		made := face(f, size)
		if wide(made, text) <= width {
			return made
		}
	}
	return face(f, 10)
}

// cut shortens text that is wider than width, ending it with an ellipsis.
func cut(f font.Face, text string, width int) string {
	if wide(f, text) <= width {
		return text
	}
	runes := []rune(text)
	for len(runes) > 0 && wide(f, string(runes)+"…") > width {
		runes = runes[:len(runes)-1]
	}
	return string(runes) + "…"
}

func write(img draw.Image, f font.Face, c color.Color, x, y int, text string) {
	d := font.Drawer{Dst: img, Src: image.NewUniform(c), Face: f, Dot: fixed.P(x, y)}
	d.DrawString(text)
}

func centered(img draw.Image, f font.Face, c color.Color, left, right, y int, text string) {
	width := font.MeasureString(f, text).Round()
	write(img, f, c, left+(right-left-width)/2, y, text)
}

func fill(img draw.Image, area image.Rectangle, c color.Color) {
	draw.Draw(img, area, image.NewUniform(c), image.Point{}, draw.Src)
}

// stroke draws a thick line by stamping a square along it.
func stroke(img draw.Image, c color.Color, x0, y0, x1, y1, thick int) {
	steps := max(abs(x1-x0), abs(y1-y0), 1)
	for i := 0; i <= steps; i++ {
		x, y := x0+(x1-x0)*i/steps, y0+(y1-y0)*i/steps
		fill(img, image.Rect(x, y, x+thick, y+thick), c)
	}
}

func abs(n int) int {
	if n < 0 {
		return -n
	}
	return n
}

// mark draws the connection mark in a box of the given size: a check when the server is in reach, and
// a cross when it is not.
func mark(img draw.Image, c color.Color, x, y, size int, inReach bool) {
	if inReach {
		stroke(img, c, x, y+size/2, x+size/3, y+size-4, 4)
		stroke(img, c, x+size/3, y+size-4, x+size-4, y, 4)
		return
	}
	stroke(img, c, x, y, x+size-4, y+size-4, 4)
	stroke(img, c, x, y+size-4, x+size-4, y, 4)
}

// placed is one line of text and where it goes.
type placed struct {
	face     font.Face
	text     string
	x, y     int
	boundary image.Rectangle
}

// place centres a line between left and right on the baseline y.
func place(f font.Face, text string, left, right, y int) placed {
	width := font.MeasureString(f, text).Round()
	x := left + (right-left-width)/2
	bounds, _ := font.BoundString(f, text)
	box := image.Rect(bounds.Min.X.Floor()+x, bounds.Min.Y.Floor()+y, bounds.Max.X.Ceil()+x, bounds.Max.Y.Ceil()+y)
	return placed{face: f, text: text, x: x, y: y, boundary: box}
}

// fit sets a line in the largest size from largest down to smallest at which it fits on one line. A
// line that does not fit at smallest is wrapped onto two lines, shrinking as far as needed, and what
// will not fit on two lines at the least size is cut short.
func fit(family *opentype.Font, text string, largest, smallest float64, width int) (font.Face, []string) {
	for size := largest; size >= smallest; size -= 2 {
		made := face(family, size)
		if wide(made, text) <= width {
			return made, []string{text}
		}
	}
	const least = 12
	for size := smallest; size >= least; size -= 2 {
		made := face(family, size)
		if lines := wrap(made, text, width); len(lines) <= 2 {
			return made, lines
		}
	}
	made := face(family, least)
	lines := wrap(made, text, width)[:2]
	for wide(made, lines[1]+"…") > width && lines[1] != "" {
		runes := []rune(lines[1])
		lines[1] = string(runes[:len(runes)-1])
	}
	lines[1] += "…"
	return made, lines
}

// wrap breaks text into lines no wider than width, between words where it can, and inside a word too
// long for a line of its own.
func wrap(f font.Face, text string, width int) []string {
	fits := func(s string) bool { return wide(f, s) <= width }
	var lines []string
	line := ""
	for _, word := range strings.Fields(text) {
		joined := strings.TrimSpace(line + " " + word)
		if fits(joined) {
			line = joined
			continue
		}
		if line != "" {
			lines = append(lines, line)
		}
		line = ""
		for _, r := range word {
			if !fits(line+string(r)) && line != "" {
				lines = append(lines, line)
				line = ""
			}
			line += string(r)
		}
	}
	if line != "" || len(lines) == 0 {
		lines = append(lines, line)
	}
	return lines
}

// Render draws one status for a panel of the given size. With blackAndWhite, what would be red is black.
//
// In a demonstration the body ends above a band at the foot that marks the screen as one.
//
// Every layout shares one heading bar: the heading and the connection mark, which is drawn in black in
// a white box at the bar's end. A layout draws only the body below the bar, in black, so a change of
// layout or of state changes only the body and the mark, and never a red pixel, and a panel can draw it
// quickly.
func Render(bounds image.Rectangle, words Words, status plugins.Status, blackAndWhite bool) *image.RGBA {
	picture, _ := render(bounds, words, status, blackAndWhite)
	return picture
}

// render is Render, and answers too where each line of text went.
func render(bounds image.Rectangle, words Words, status plugins.Status, blackAndWhite bool) (*image.RGBA, []placed) {
	img := image.NewRGBA(bounds)
	fill(img, bounds, white)
	w, h := bounds.Dx(), bounds.Dy()
	bar, margin := h/5, w/25
	box := bar - 2*(bar/8)
	markSize := box * 2 / 3

	accent := color.Color(red)
	if blackAndWhite {
		accent = black
	}
	fill(img, image.Rect(0, 0, w, bar), accent)
	boxLeft, boxTop := w-margin-box, (bar-box)/2
	fill(img, image.Rect(boxLeft, boxTop, boxLeft+box, boxTop+box), white)
	inReach := status.State != plugins.NotSetUp && status.State != plugins.Unreachable
	mark(img, black, boxLeft+(box-markSize)/2, boxTop+(box-markSize)/2, markSize, inReach)
	textRight := boxLeft - margin
	headingFace := fitted(bold, float64(bar)*0.55, words.Heading, textRight-margin)
	centered(img, headingFace, white, margin, textRight, bar*2/3, cut(headingFace, words.Heading, textRight-margin))

	body := image.Rect(0, bar, w, h)
	var marked []placed
	if status.Demonstration != "" {
		body.Max.Y = h - h/10
		marked = demonstrationMark(img, image.Rect(0, body.Max.Y, w, h), margin)
	}
	layout, content := chosen(words, status)
	page := &Page{Image: img, Body: body, Margin: margin}
	layout(page, content)
	return threshold(img), append(page.placed, marked...)
}

// demonstrationMark draws the mark every screen in a demonstration carries: a black band across the
// foot of the panel, below the body, with "Demonstration" in white, or "Demo" where the panel is too
// narrow for the word. It is black and white only and far from the heading bar, so it changes no red
// pixel, and a layout draws above it, so no text can cover it.
func demonstrationMark(img draw.Image, band image.Rectangle, margin int) []placed {
	fill(img, band, black)
	width := band.Dx() - 2*margin
	text := "Demonstration"
	f := fitted(bold, float64(band.Dy())*0.7, text, width)
	if wide(f, text) > width {
		text = "Demo"
		f = fitted(bold, float64(band.Dy())*0.7, text, width)
	}
	metrics := f.Metrics()
	baseline := band.Min.Y + (band.Dy()+metrics.Ascent.Ceil()-metrics.Descent.Ceil())/2
	at := place(f, text, band.Min.X+margin, band.Max.X-margin, baseline)
	write(img, f, white, at.x, at.y, at.text)
	return []placed{at}
}

// chosen is the layout a status is drawn with and what it is given. The screens the reader shows with
// no server, such as not set up, are its own, drawn with the plain layout, and the server's screen
// never takes their place. A name no layout has, or a waiting layout named for an answer, or an answer
// layout named for the waiting screen, is drawn with the plain layout too.
func chosen(words Words, status plugins.Status) (Layout, Content) {
	content := Content{State: status.State, Line1: status.Line1, Line2: status.Line2, Until: status.Until, Place: words.Place,
		Code: status.Code, Link: status.Link, Address: status.Address}
	name, list := "", answerLayouts
	switch status.State {
	case plugins.NotSetUp:
		if status.Code != "" {
			return setUpCode, content
		}
		return plain, content
	case plugins.Ready:
		content.Screen = status.Screen
		if content.Screen.IsZero() {
			content.Screen = words.screen()
		}
		name, list = content.Screen.Layout, waitingLayouts
	case plugins.Allowed:
		name = cmp.Or(status.Screen.Layout, "allowed")
	case plugins.Refused:
		name = cmp.Or(status.Screen.Layout, "refused")
	default:
		return plain, content
	}
	layout, err := list.Find(name)
	if err != nil {
		return plain, content
	}
	return layout, content
}

// threshold makes every pixel pure white, black or red.
func threshold(img *image.RGBA) *image.RGBA {
	b := img.Bounds()
	for y := b.Min.Y; y < b.Max.Y; y++ {
		for x := b.Min.X; x < b.Max.X; x++ {
			c := img.RGBAAt(x, y)
			switch {
			case c.R > 140 && c.G < 110 && c.B < 110:
				img.SetRGBA(x, y, red)
			case int(c.R)+int(c.G)+int(c.B) > 400:
				img.SetRGBA(x, y, white)
			default:
				img.SetRGBA(x, y, black)
			}
		}
	}
	return img
}
