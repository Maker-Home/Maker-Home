package screen

import (
	"crypto/sha256"
	"fmt"
	"image"
	"log/slog"
	"sync"
	"time"

	"makerhome/referenceReader/plugins"
)

// Panel is what a picture is drawn on. Draw returns when the panel has finished showing it.
type Panel interface {
	Bounds() image.Rectangle
	Draw(picture image.Image) error
}

// Settler is a panel whose quick draws leave a little of each picture behind. Settle draws the picture
// on it again in full, if quick draws have left anything, and does nothing otherwise. QuietFor is how
// long the reader must have been quiet before the panel is settled. Zero never settles it.
type Settler interface {
	Settle() error
	QuietFor() time.Duration
}

// Clearer is a panel that can clear the picture before it more thoroughly, at some cost in time.
// DrawClearing draws like Draw but clears so. The screen uses it on the way back from an answer to a
// screen that lasts, when nobody is waiting, and never to show an answer.
type Clearer interface {
	DrawClearing(picture image.Image) error
}

// Output draws each status on one panel. A panel that takes many seconds to draw shows only the states
// that last, and leaves the answer to each scan to a light and a buzzer. A session on a device lasts,
// so it is drawn whatever ShowAnswers says.
//
// The heading bar shows the heading of the last waiting screen the server sent, or the settings'
// heading while it has sent none with a heading. It stays the same from one layout to the next, so a
// change of layout changes no red pixel.
//
// A panel that is a Settler is settled once the reader has been quiet for the panel's QuietFor: no
// status has come for that long. Show and the settling never draw at once. A status that comes while the panel settles
// waits for it, and the loop then hands the output the newest one.
type Output struct {
	Panel Panel
	Words Words
	// ShowAnswers has the screen draw each allowed and refused answer as well.
	ShowAnswers bool
	// BlackAndWhite draws every layout without red, for a panel set to draw in black and white.
	BlackAndWhite bool
	// Log is where a failure to settle is written, since no caller is waiting for it.
	Log *slog.Logger

	mu sync.Mutex
	// heading is the heading of the server's last waiting screen, and empty where it gave none.
	heading string
	drawn   [sha256.Size]byte
	// answerDrawn is set while the panel shows an answer.
	answerDrawn bool
	// shown counts the statuses shown, so that a wait for quiet that a later status has ended does
	// nothing.
	shown int
	quiet *time.Timer
}

// Name names the output in the log.
func (*Output) Name() string { return "screen" }

// ShowsCode says the screen can show a one-time code.
func (*Output) ShowsCode() bool { return true }

// Show draws the status, unless the panel already shows the same picture, and starts the wait for quiet
// again.
func (o *Output) Show(status plugins.Status) error {
	o.mu.Lock()
	defer o.mu.Unlock()
	o.shown++
	o.waitForQuiet()
	if status.State == plugins.Ready {
		o.heading = status.Screen.Text("heading")
	}
	answer := status.State == plugins.Allowed || status.State == plugins.Refused || status.State == plugins.SessionEnded
	if !o.ShowAnswers && answer && !status.Session {
		return nil
	}
	words := o.Words
	if o.heading != "" {
		words.Heading = o.heading
	}
	picture := Render(o.Panel.Bounds(), words, status, o.BlackAndWhite)
	sum := sha256.Sum256(picture.Pix)
	if sum == o.drawn {
		return nil
	}
	draw := o.Panel.Draw
	if clearer, ok := o.Panel.(Clearer); ok && o.answerDrawn && !answer {
		draw = clearer.DrawClearing
	}
	if err := draw(picture); err != nil {
		o.drawn, o.answerDrawn = [sha256.Size]byte{}, false
		return fmt.Errorf("drawing the screen: %w", err)
	}
	o.drawn, o.answerDrawn = sum, answer
	return nil
}

func (o *Output) waitForQuiet() {
	settler, ok := o.Panel.(Settler)
	if !ok || settler.QuietFor() <= 0 {
		return
	}
	if o.quiet != nil {
		o.quiet.Stop()
	}
	shown := o.shown
	o.quiet = time.AfterFunc(settler.QuietFor(), func() {
		o.mu.Lock()
		defer o.mu.Unlock()
		if o.shown != shown {
			return
		}
		if err := settler.Settle(); err != nil && o.Log != nil {
			o.Log.Error("an output failed", "output", o.Name(), "error", fmt.Errorf("settling the screen: %w", err))
		}
	})
}
