package apitest

import (
	"context"
	"errors"
	"fmt"
	"image"
	"image/draw"
	"image/png"
	"os"
	"path/filepath"
	"runtime"
	"sync"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
)

// StandInType is the name the stand-in camera type registers under.
const StandInType = "standIn"

// Badge is the badge in testdata/badge.png: a member's phone badge, 168 characters, as a phone shows it.
const Badge = "mb.v1.ijA4VS6V9GcECYwCxpYL07P1uXwppiIyPt0EHjJcqvfMRKxJQvxPcJCgWn4B5TTvDrqIdy5zJ_oKWVqXUaHa1coPnNrqQzO4FYF0g0bCa_i7vy2mhZCT-yTRZNBEhpPEM1teVQjs2JVxZOArJkKb7oY2jR3h4TqlJq"

// Pass is the session pass in testdata/pass.png, a QR code, and testdata/passDataMatrix.png, a Data
// Matrix.
const Pass = "pass_7KQ2M9X4TB3W"

// Said is what a stand-in camera was told to speak: a quick reply by its number, or sound of so many
// samples at a rate.
type Said struct {
	Address    string
	QuickReply int
	Samples    int
	Rate       int
}

// Cameras is the stand-in camera type's cameras, by their address: what each shows, and what each was
// told to speak. A camera that shows nothing shows testdata/nothing.png.
type Cameras struct {
	mu       sync.Mutex
	showing  map[string]cameras.Frame
	failing  map[string]bool
	opened   map[string]cameras.Settings
	said     []Said
	sayFails bool
}

// StandIn is the stand-in camera type's one set of cameras, which the type registered under
// StandInType reads.
var StandIn = &Cameras{showing: map[string]cameras.Frame{}, failing: map[string]bool{}, opened: map[string]cameras.Settings{}}

func init() {
	cameras.Register(cameras.Profile{
		Name:              StandInType,
		DefaultStreamPath: "/standIn",
		Open:              StandIn.open,
		Speaker:           func(settings cameras.Settings) cameras.Speaker { return speaker{settings.Address} },
	})
}

// Show has the camera at an address show a picture of testdata, from now on.
func (c *Cameras) Show(address, picture string) {
	frame := Picture(picture)
	c.mu.Lock()
	defer c.mu.Unlock()
	c.showing[address] = frame
}

// Fail has the camera at an address refuse to open, and lose its stream where it is open, or work
// again.
func (c *Cameras) Fail(address string, failing bool) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.failing[address] = failing
}

// SayFails has every stand-in camera refuse to speak, or speak again.
func (c *Cameras) SayFails(fails bool) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.sayFails = fails
}

// Opened is what the camera at an address was last opened with, and false where it never was.
func (c *Cameras) Opened(address string) (cameras.Settings, bool) {
	c.mu.Lock()
	defer c.mu.Unlock()
	settings, ok := c.opened[address]
	return settings, ok
}

// Said is a copy of what the cameras were told to speak.
func (c *Cameras) Said() []Said {
	c.mu.Lock()
	defer c.mu.Unlock()
	return append([]Said(nil), c.said...)
}

// Reset forgets every camera.
func (c *Cameras) Reset() {
	c.mu.Lock()
	defer c.mu.Unlock()
	clear(c.showing)
	clear(c.failing)
	clear(c.opened)
	c.said = nil
	c.sayFails = false
}

func (c *Cameras) open(ctx context.Context, settings cameras.Settings) (cameras.Stream, error) {
	if _, err := cameras.StreamURL(settings, "/standIn"); err != nil {
		return nil, err
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.failing[settings.Address] {
		return nil, errors.New("the stand-in camera does not answer")
	}
	c.opened[settings.Address] = settings
	return &stream{cameras: c, address: settings.Address}, nil
}

// stream gives the picture its camera shows, ten frames a second.
type stream struct {
	cameras *Cameras
	address string
}

func (s *stream) Next(ctx context.Context) (cameras.Frame, error) {
	select {
	case <-ctx.Done():
		return cameras.Frame{}, ctx.Err()
	case <-time.After(100 * time.Millisecond):
	}
	s.cameras.mu.Lock()
	failing := s.cameras.failing[s.address]
	frame, ok := s.cameras.showing[s.address]
	s.cameras.mu.Unlock()
	if failing {
		return cameras.Frame{}, errors.New("the stand-in camera's stream was lost")
	}
	if !ok {
		frame = Picture("nothing.png")
	}
	return frame, nil
}

func (s *stream) Close() error { return nil }

// speaker records what its camera was told to speak.
type speaker struct{ address string }

func (s speaker) QuickReply(ctx context.Context, number int) error {
	return StandIn.record(Said{Address: s.address, QuickReply: number})
}

func (s speaker) Say(ctx context.Context, pcm []int16, rate int) error {
	return StandIn.record(Said{Address: s.address, QuickReply: -1, Samples: len(pcm), Rate: rate})
}

func (c *Cameras) record(said Said) error {
	c.mu.Lock()
	defer c.mu.Unlock()
	if c.sayFails {
		return errors.New("the stand-in camera does not take sound")
	}
	c.said = append(c.said, said)
	return nil
}

// Picture is a picture of testdata as a frame, in grayscale. A picture that cannot be read is a mistake
// in the tests, and stops them.
func Picture(name string) cameras.Frame {
	_, here, _, _ := runtime.Caller(0)
	file, err := os.Open(filepath.Join(filepath.Dir(here), "testdata", name))
	if err != nil {
		panic(fmt.Sprintf("reading the picture %s: %v", name, err))
	}
	defer file.Close()
	picture, err := png.Decode(file)
	if err != nil {
		panic(fmt.Sprintf("reading the picture %s: %v", name, err))
	}
	gray := image.NewGray(picture.Bounds())
	draw.Draw(gray, gray.Bounds(), picture, picture.Bounds().Min, draw.Src)
	return cameras.Frame{Width: gray.Bounds().Dx(), Height: gray.Bounds().Dy(), Pixels: gray.Pix}
}
