// Package decode finds a 2D barcode in a camera's frame, and holds the repeat rules the reference reader
// keeps for a scan, so a code held in front of the camera for many frames is sent once.
package decode

import (
	"strings"
	"time"

	"github.com/makiuchi-d/gozxing"
	"github.com/makiuchi-d/gozxing/aztec"
	"github.com/makiuchi-d/gozxing/datamatrix"
	"github.com/makiuchi-d/gozxing/qrcode"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
)

// LongestCredential is the most characters a code may have. A longer code, or an empty one, is no
// credential, and is never sent.
const LongestCredential = 512

// Decoder reads a frame whole for a QR code, a Data Matrix or an Aztec code, the 2D codes a phone's
// screen or a printed pass shows, looking no harder than the library's ordinary pass: a camera gives
// several frames a second, so a frame missed is read again a moment later. The library's Data Matrix
// detector looks out from the middle of the frame, so a Data Matrix is found only near it. The library
// reads no PDF417.
type Decoder struct {
	readers []gozxing.Reader
}

// New makes a Decoder.
func New() *Decoder {
	return &Decoder{readers: []gozxing.Reader{qrcode.NewQRCodeReader(), datamatrix.NewDataMatrixReader(), aztec.NewAztecReader()}}
}

// Read answers the text of the first code found in the frame, and false where there is none, or what
// is found is empty or longer than LongestCredential.
func (d *Decoder) Read(frame cameras.Frame) (string, bool) {
	if frame.Width <= 0 || frame.Height <= 0 || len(frame.Pixels) < frame.Width*frame.Height {
		return "", false
	}
	source, err := gozxing.NewPlanarYUVLuminanceSource(frame.Pixels, frame.Width, frame.Height, 0, 0, frame.Width, frame.Height, false)
	if err != nil {
		return "", false
	}
	bitmap, err := gozxing.NewBinaryBitmap(gozxing.NewHybridBinarizer(source))
	if err != nil {
		return "", false
	}
	for _, reader := range d.readers {
		result, err := reader.Decode(bitmap, nil)
		reader.Reset()
		if err != nil || result == nil {
			continue
		}
		text := result.GetText()
		if text == "" || len([]rune(text)) > LongestCredential || strings.TrimSpace(text) == "" {
			return "", false
		}
		return text, true
	}
	return "", false
}

// BadgePrefix is how a member's phone badge begins (docs/design.md 10.3), and BadgeLife how long the same
// badge, read again, is ignored. A badge's code is good for 15 seconds from when the phone made it, and
// the server refuses one sent twice, so a camera never sends the same badge twice within its life,
// whatever the first was answered. Both are the server's rule, not a setting.
const (
	BadgePrefix = "mb.v1."
	BadgeLife   = 20 * time.Second
)

// RepeatGuard is how long the same code, read again, is ignored, where it is not a badge. A camera reads
// a code held up to it several times a second for as long as it is held, so this is longer than a
// scanner's.
const RepeatGuard = 10 * time.Second

// Guard holds the repeat rules: the same badge within BadgeLife, whatever was read between, and any other
// code within RepeatGuard of the last read. It keeps only the last badge and the last code, in memory,
// and never logs them.
type Guard struct {
	lastCode   string
	lastCodeAt time.Time
	lastBadge  string
	badgeAt    time.Time
}

// Repeated says whether a code is to be ignored as a repeat. A code that is not is remembered.
func (g *Guard) Repeated(now time.Time, code string) bool {
	if g.lastBadge != "" && now.Sub(g.badgeAt) >= BadgeLife {
		g.lastBadge, g.badgeAt = "", time.Time{}
	}
	if strings.HasPrefix(code, BadgePrefix) {
		if code == g.lastBadge {
			return true
		}
		g.lastBadge, g.badgeAt = code, now
	} else if code == g.lastCode && now.Sub(g.lastCodeAt) < RepeatGuard {
		// A code held up is read again and again: each read moves the window on, so it is sent once
		// for as long as it is held, and again only once it has been gone for the guard's length.
		g.lastCodeAt = now
		return true
	}
	g.lastCode, g.lastCodeAt = code, now
	return false
}
