package main

import (
	"bytes"
	"compress/zlib"
	"fmt"
	"strings"
)

// document is a small PDF: Letter pages of text in the PDF's own Helvetica and Courier, lines and
// rectangles, and pictures of one bit a pixel. It writes nothing that changes from one run to the next,
// so the same cards make the same file.
type document struct {
	objects [][]byte
	pages   []int
	images  []int
	page    *bytes.Buffer
	err     error
}

// The page's size, in points: US Letter.
const (
	pageWide = 612
	pageHigh = 792
)

// The fonts every page names.
const (
	regular = "F1"
	bold    = "F2"
	fixed   = "F3"
)

func newDocument() *document {
	d := &document{}
	d.add(nil) // the catalogue, written last
	d.add(nil) // the list of pages, written last
	d.add([]byte("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>"))
	d.add([]byte("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>"))
	d.add([]byte("<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>"))
	return d
}

// add keeps an object and answers its number.
func (d *document) add(object []byte) int {
	d.objects = append(d.objects, object)
	return len(d.objects)
}

// newPage ends the page being drawn, if any, and starts another.
func (d *document) newPage() {
	d.endPage()
	d.page = &bytes.Buffer{}
	d.images = nil
}

func (d *document) endPage() {
	if d.page == nil {
		return
	}
	content := d.stream("", d.page.Bytes())
	var images strings.Builder
	for i, image := range d.images {
		fmt.Fprintf(&images, " /Im%d %d 0 R", i+1, image)
	}
	page := fmt.Sprintf("<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Contents %d 0 R /Resources << /Font << /%s 3 0 R /%s 4 0 R /%s 5 0 R >> /XObject <<%s >> >> >>",
		pageWide, pageHigh, content, regular, bold, fixed, images.String())
	d.pages = append(d.pages, d.add([]byte(page)))
	d.page = nil
}

// stream adds a stream, compressed, with the dictionary's other entries given.
func (d *document) stream(entries string, data []byte) int {
	var packed bytes.Buffer
	writer := zlib.NewWriter(&packed)
	if _, err := writer.Write(data); err != nil && d.err == nil {
		d.err = fmt.Errorf("compressing a stream: %w", err)
	}
	if err := writer.Close(); err != nil && d.err == nil {
		d.err = fmt.Errorf("compressing a stream: %w", err)
	}
	head := fmt.Sprintf("<< %s /Length %d /Filter /FlateDecode >>\nstream\n", entries, packed.Len())
	return d.add(append(append([]byte(head), packed.Bytes()...), []byte("\nendstream")...))
}

// text writes one line from x, with its baseline at y measured down from the top of the page.
func (d *document) text(font string, size float64, x, y float64, line string) {
	if d.err == nil {
		for _, r := range line {
			if r < 32 || r > 126 {
				d.err = fmt.Errorf("%q has a character the page cannot set: use plain ASCII", line)
				return
			}
		}
	}
	escaped := strings.NewReplacer(`\`, `\\`, `(`, `\(`, `)`, `\)`).Replace(line)
	fmt.Fprintf(d.page, "BT /%s %.1f Tf %.2f %.2f Td (%s) Tj ET\n", font, size, x, pageHigh-y, escaped)
}

// box draws a thin grey dashed rectangle, for cutting along, with its top left at x, y.
func (d *document) box(x, y, wide, high float64) {
	fmt.Fprintf(d.page, "q 0.6 G 0.5 w [3 3] 0 d %.2f %.2f %.2f %.2f re S Q\n", x, pageHigh-y-high, wide, high)
}

// rule draws a black line across, at y.
func (d *document) rule(x, y, wide float64) {
	fmt.Fprintf(d.page, "q 0 G 1 w %.2f %.2f m %.2f %.2f l S Q\n", x, pageHigh-y, x+wide, pageHigh-y)
}

// picture draws a square picture of black and white modules, true for black, with its top left at x,
// y and the side given. Each module is drawn as a sharp square.
func (d *document) picture(modules [][]bool, x, y, side float64) {
	n := len(modules)
	rowBytes := (n + 7) / 8
	data := make([]byte, 0, rowBytes*n)
	for _, row := range modules {
		packed := make([]byte, rowBytes)
		for i := range packed {
			packed[i] = 0xff
		}
		for i, black := range row {
			if black {
				packed[i/8] &^= 0x80 >> (i % 8)
			}
		}
		data = append(data, packed...)
	}
	image := d.stream(fmt.Sprintf("/Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 1 /Interpolate false", n, n), data)
	d.images = append(d.images, image)
	fmt.Fprintf(d.page, "q %.2f 0 0 %.2f %.2f %.2f cm /Im%d Do Q\n", side, side, x, pageHigh-y-side, len(d.images))
}

// bytes is the whole file.
func (d *document) bytes() ([]byte, error) {
	d.endPage()
	if d.err != nil {
		return nil, d.err
	}
	var kids strings.Builder
	for _, page := range d.pages {
		fmt.Fprintf(&kids, "%d 0 R ", page)
	}
	d.objects[0] = []byte("<< /Type /Catalog /Pages 2 0 R >>")
	d.objects[1] = []byte(fmt.Sprintf("<< /Type /Pages /Kids [%s] /Count %d >>", strings.TrimSpace(kids.String()), len(d.pages)))
	var out bytes.Buffer
	out.WriteString("%PDF-1.4\n%\xe2\xe3\xcf\xd3\n")
	offsets := make([]int, len(d.objects))
	for i, object := range d.objects {
		offsets[i] = out.Len()
		fmt.Fprintf(&out, "%d 0 obj\n", i+1)
		out.Write(object)
		out.WriteString("\nendobj\n")
	}
	start := out.Len()
	fmt.Fprintf(&out, "xref\n0 %d\n0000000000 65535 f \n", len(d.objects)+1)
	for _, offset := range offsets {
		fmt.Fprintf(&out, "%010d 00000 n \n", offset)
	}
	fmt.Fprintf(&out, "trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", len(d.objects)+1, start)
	return out.Bytes(), nil
}

// Widths of the printable ASCII characters, space to tilde, in thousandths of the size, from the
// font metrics of the PDF's standard Helvetica and Helvetica-Bold. Courier is 600 throughout.
var (
	helvetica = [95]int{
		278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
		1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
		333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
		556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
	}
	helveticaBold = [95]int{
		278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
		556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
		975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
		667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
		333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
		611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
	}
)

// width is how wide a line is set in a font and size, in points.
func width(font string, size float64, line string) float64 {
	total := 0
	for _, r := range line {
		switch {
		case font == fixed:
			total += 600
		case r < 32 || r > 126:
			total += 600
		case font == bold:
			total += helveticaBold[r-32]
		default:
			total += helvetica[r-32]
		}
	}
	return float64(total) * size / 1000
}

// wrap breaks text into lines no wider than wide, between words.
func wrap(font string, size float64, text string, wide float64) []string {
	var lines []string
	line := ""
	for _, word := range strings.Fields(text) {
		joined := strings.TrimSpace(line + " " + word)
		if line != "" && width(font, size, joined) > wide {
			lines = append(lines, line)
			joined = word
		}
		line = joined
	}
	if line != "" {
		lines = append(lines, line)
	}
	return lines
}
