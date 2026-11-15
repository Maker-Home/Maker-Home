// The card page: demoCards.pdf, a QR code for each card a presenter scans at a reader in a
// demonstration or playing against the stand-in server, grouped and labelled with what it does and what the reader's screen then says.
// The cards are internal/standin's, so the page follows them. Make it again after a change to them:
//
//	go generate ./internal/standin
//
// which runs this with -out pointing at referenceReader/demoCards.pdf. A test fails while the page in
// the repository is not the one the cards make.
package main

import (
	"flag"
	"fmt"
	"log/slog"
	"os"

	qrcode "github.com/skip2/go-qrcode"

	"makerhome/referenceReader/internal/standin"
)

func main() {
	out := flag.String("out", "demoCards.pdf", "where to write the card page")
	flag.Parse()
	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	page, err := cardPage(standin.Cards())
	if err != nil {
		log.Error("the card page could not be made", "error", err)
		os.Exit(1)
	}
	if err := os.WriteFile(*out, page, 0o644); err != nil {
		log.Error("the card page could not be saved", "error", fmt.Errorf("writing %s: %w", *out, err))
		os.Exit(1)
	}
	log.Info("the card page is made", "file", *out, "cards", len(standin.Cards()))
}

// introduction is the first page's words under its title.
const introduction = "Scan these at a reader in a demonstration, or at a reader whose server is the stand-in server. Print on Letter paper at full size, and cut along the grey lines. " +
	"Under each code is what the reader's screen should then say. The screen draws an answer only where its settings have showAnswers set to true; " +
	"elsewhere the light and the buzzer give the answer. " +
	"In a demonstration the reader answers every card itself and unlocks nothing, and a scene card only says that the demonstration is chosen at the server."

// about says what each group of cards is for.
var about = map[string]string{
	standin.GroupScenes:  "For a bench: scan one to change what the stand-in server plays for real. The screen names the scene at once, and shows it within about 10 seconds. In a demonstration they change nothing.",
	standin.GroupPeople:  "Ordinary badges. What each gets depends on the scene or demonstration playing.",
	standin.GroupServer:  "Each is refused with the server's own two lines, everywhere.",
	standin.GroupReader:  "The server sends only its reason, and the reader words it itself.",
	standin.GroupCallers: "The server refuses the reader itself, rather than the person. Each clears by itself.",
}

// The page's measures, in points.
const (
	margin  = 36.0
	columns = 3
	cell    = (pageWide - 2*margin) / columns
	pad     = 8.0
	qrSide  = 100.0
	inside  = cell - 2*pad
)

// card is one card as it is set: its code and its lines of text, each with its font and size.
type card struct {
	scan  string
	lines []setLine
}

type setLine struct {
	font string
	size float64
	text string
}

func (c card) high() float64 {
	high := pad + qrSide + 4
	for _, line := range c.lines {
		high += line.size * 1.25
	}
	return high + pad
}

func set(c standin.Card) card {
	var lines []setLine
	add := func(font string, size float64, text string) {
		for _, line := range wrap(font, size, text, inside) {
			lines = append(lines, setLine{font, size, line})
		}
	}
	add(bold, 10, c.Label)
	add(fixed, 8.5, c.Scan)
	says := fmt.Sprintf("Screen: %q", c.Line1)
	if c.Line2 != "" {
		says += fmt.Sprintf(", %q", c.Line2)
	}
	add(regular, 8.5, says)
	if c.Group == standin.GroupScenes {
		add(regular, 8, "Then: "+c.Does)
	} else if c.Does != "" {
		add(regular, 8, c.Does)
	}
	if c.After != "" {
		add(regular, 8, fmt.Sprintf("Shown here in the scene %s, after %s.", c.Scene, c.After))
	} else if c.Group == standin.GroupPeople {
		add(regular, 8, fmt.Sprintf("Shown here in the scene %s.", c.Scene))
	}
	return card{scan: c.Scan, lines: lines}
}

// cardPage sets every card, group by group, three to a row, and starts a page where a row or a
// group's heading does not fit.
func cardPage(cards []standin.Card) ([]byte, error) {
	d := newDocument()
	d.newPage()
	y := margin + 20.0
	d.text(bold, 20, margin, y, "Demonstration cards")
	y += 8
	for _, line := range wrap(regular, 10, introduction, pageWide-2*margin) {
		y += 13
		d.text(regular, 10, margin, y, line)
	}
	y += 16

	var groups []string
	byGroup := map[string][]standin.Card{}
	for _, c := range cards {
		if _, seen := byGroup[c.Group]; !seen {
			groups = append(groups, c.Group)
		}
		byGroup[c.Group] = append(byGroup[c.Group], c)
	}
	for _, group := range groups {
		heading := wrap(regular, 9.5, about[group], pageWide-2*margin)
		headingHigh := 20 + 12*float64(len(heading)) + 6
		members := byGroup[group]
		for start := 0; start < len(members); start += columns {
			row := make([]card, 0, columns)
			high := 0.0
			for _, c := range members[start:min(start+columns, len(members))] {
				made := set(c)
				row = append(row, made)
				high = max(high, made.high())
			}
			needs := high
			if start == 0 {
				needs += headingHigh
			}
			if y+needs > pageHigh-margin {
				d.newPage()
				y = margin
			}
			if start == 0 {
				y += 16
				d.text(bold, 14, margin, y, group)
				d.rule(margin, y+4, pageWide-2*margin)
				y += 4
				for _, line := range heading {
					y += 12
					d.text(regular, 9.5, margin, y, line)
				}
				y += 6
			}
			for i, c := range row {
				x := margin + float64(i)*cell
				d.box(x, y, cell, high)
				code, err := qrcode.New(c.scan, qrcode.Medium)
				if err != nil {
					return nil, fmt.Errorf("making the code for %s: %w", c.scan, err)
				}
				d.picture(code.Bitmap(), x+(cell-qrSide)/2, y+pad, qrSide)
				at := y + pad + qrSide + 4
				for _, line := range c.lines {
					at += line.size * 1.25
					d.text(line.font, line.size, x+pad, at-line.size*0.25, line.text)
				}
			}
			y += high
		}
	}
	return d.bytes()
}
