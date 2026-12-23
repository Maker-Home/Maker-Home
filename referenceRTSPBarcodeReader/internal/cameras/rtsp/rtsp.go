// Package rtsp is the camera type for any RTSP camera. Its video is read by ffmpeg, the host's program,
// run as a child process: ffprobe first gives the frame's size, then ffmpeg gives four grayscale frames a
// second, whole, on its standard output. It speaks by the ONVIF audio backchannel in G.711 mu-law, and
// holds no recorded messages.
package rtsp

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
	"makerhome/referenceRTSPBarcodeReader/internal/cameras/backchannel"
)

// Name is the camera type's name, as the setting cameraType names it.
const Name = "rtsp"

// DefaultStreamPath is the path where the settings give none: the root of the camera's RTSP server,
// which many cameras answer with their main stream.
const DefaultStreamPath = "/"

// FramesPerSecond is how many frames a second are read where the setting framesPerSecond is empty or
// outside MostFramesPerSecond. A code held up to the camera is read within a
// quarter of a second, and the host decodes little.
const FramesPerSecond = 4

// MostFramesPerSecond is the most frames a second the setting may ask for.
const MostFramesPerSecond = 10

// probeTimeout is the longest ffprobe may take to say the frame's size.
const probeTimeout = 15 * time.Second

// waitDelay is how long a killed child's output may stay open before it is let go.
const waitDelay = 2 * time.Second

// largest is the most pixels a frame may have: a 4K frame.
const largest = 3840 * 2160

func init() {
	cameras.Register(cameras.Profile{
		Name:              Name,
		DefaultStreamPath: DefaultStreamPath,
		Open: func(ctx context.Context, settings cameras.Settings) (cameras.Stream, error) {
			return Open(ctx, settings, DefaultStreamPath)
		},
		Speaker: func(settings cameras.Settings) cameras.Speaker {
			return &backchannel.Speaker{Settings: settings, DefaultPath: DefaultStreamPath, Prefer: []backchannel.Law{backchannel.MuLaw, backchannel.ALaw}}
		},
	})
}

// ProbeArgs are ffprobe's arguments, which ask the size of the stream's first video.
func ProbeArgs(address string) []string {
	return []string{"-v", "error", "-rtsp_transport", "tcp", "-select_streams", "v:0", "-show_entries", "stream=width,height", "-of", "csv=p=0", address}
}

// ReadArgs are ffmpeg's arguments, which read the stream's video as grayscale frames, whole, at fps
// frames a second, FramesPerSecond where fps is outside 1 to MostFramesPerSecond, with no sound. With
// keyFramesOnly, ffmpeg decodes the key frames alone (-skip_frame nokey, before the input) and each is
// read as it comes, with no fps filter. The stream is live, so ffmpeg is told not to buffer it and not to
// study it before decoding (nobuffer, low_delay, no analysis window, the smallest probe): the SDP already
// says what the video is, and without them the first frame of a slow stream came after the loop's wait.
func ReadArgs(address string, fps int, keyFramesOnly bool) []string {
	args := []string{"-nostdin", "-loglevel", "error", "-rtsp_transport", "tcp", "-fflags", "nobuffer", "-flags", "low_delay", "-analyzeduration", "0", "-probesize", "32"}
	filter := "format=gray"
	if keyFramesOnly {
		args = append(args, "-skip_frame", "nokey")
	} else {
		if fps < 1 || fps > MostFramesPerSecond {
			fps = FramesPerSecond
		}
		filter = "fps=" + strconv.Itoa(fps) + "," + filter
	}
	return append(args, "-i", address, "-an", "-vf", filter, "-f", "rawvideo", "pipe:1")
}

// Open opens a camera's stream at the settings' path, or at defaultPath where they give none. The
// stream's address holds the password: it goes to the child processes alone, and is taken out of
// anything they say before it is kept.
func Open(ctx context.Context, settings cameras.Settings, defaultPath string) (cameras.Stream, error) {
	address, err := cameras.StreamURL(settings, defaultPath)
	if err != nil {
		return nil, err
	}
	text := address.String()
	width, height, err := probe(ctx, settings.Tools.FFprobe, text, settings.Password)
	if err != nil {
		return nil, err
	}
	child, cancel := context.WithCancel(context.Background())
	command := exec.CommandContext(child, settings.Tools.FFmpeg, ReadArgs(text, settings.FramesPerSecond, settings.KeyFramesOnly)...)
	// Close cancels the context, which kills ffmpeg; one whose output is held open is let go after
	// waitDelay more, so a hung ffmpeg never holds the loop.
	command.WaitDelay = waitDelay
	said := &tail{secret: settings.Password}
	command.Stderr = said
	out, err := command.StdoutPipe()
	if err != nil {
		cancel()
		return nil, fmt.Errorf("opening ffmpeg's output: %w", err)
	}
	if err := command.Start(); err != nil {
		cancel()
		return nil, fmt.Errorf("starting ffmpeg: %w", err)
	}
	s := &stream{width: width, height: height, frames: make(chan []byte, 1), cancel: cancel, done: make(chan struct{}), out: out}
	go s.read(bufio.NewReaderSize(out, width*height), command, said)
	return s, nil
}

// probe runs ffprobe for the size of the stream's frames.
func probe(ctx context.Context, program, address, password string) (int, int, error) {
	ctx, cancel := context.WithTimeout(ctx, probeTimeout)
	defer cancel()
	command := exec.CommandContext(ctx, program, ProbeArgs(address)...)
	command.WaitDelay = waitDelay
	said := &tail{secret: password}
	command.Stderr = said
	out, err := command.Output()
	if err != nil {
		return 0, 0, fmt.Errorf("ffprobe could not read the camera's stream: %w%s", err, said.last())
	}
	width, height, err := size(string(out))
	if err != nil {
		return 0, 0, err
	}
	return width, height, nil
}

// size reads ffprobe's answer: the width and the height, a comma between.
func size(answer string) (int, int, error) {
	line, _, _ := strings.Cut(strings.TrimSpace(answer), "\n")
	w, h, ok := strings.Cut(strings.TrimSpace(line), ",")
	width, errW := strconv.Atoi(w)
	height, errH := strconv.Atoi(strings.TrimRight(h, ","))
	if !ok || errW != nil || errH != nil || width < 16 || height < 16 || width*height > largest {
		return 0, 0, errors.New("ffprobe did not say the size of the camera's video")
	}
	return width, height, nil
}

// stream is ffmpeg reading the camera, frame by frame.
type stream struct {
	width, height int
	frames        chan []byte
	cancel        context.CancelFunc
	done          chan struct{}
	out           io.Closer

	mu  sync.Mutex
	err error
}

// read reads whole frames from ffmpeg until it ends, keeping only the newest one that is untaken.
func (s *stream) read(out io.Reader, command *exec.Cmd, said *tail) {
	defer close(s.done)
	for {
		frame := make([]byte, s.width*s.height)
		if _, err := io.ReadFull(out, frame); err != nil {
			waited := command.Wait()
			s.mu.Lock()
			s.err = fmt.Errorf("ffmpeg stopped giving frames: %w%s", errors.Join(waited, err), said.last())
			s.mu.Unlock()
			return
		}
		select {
		case <-s.frames:
		default:
		}
		s.frames <- frame
	}
}

func (s *stream) Next(ctx context.Context) (cameras.Frame, error) {
	select {
	case frame := <-s.frames:
		return cameras.Frame{Width: s.width, Height: s.height, Pixels: frame}, nil
	case <-s.done:
		s.mu.Lock()
		defer s.mu.Unlock()
		return cameras.Frame{}, s.err
	case <-ctx.Done():
		return cameras.Frame{}, errors.New("the camera gave no frame in time")
	}
}

// Close kills ffmpeg and waits for its reader to end. Where its output is still held open after
// waitDelay, by a child of its own, the output is closed here, so Close always returns.
func (s *stream) Close() error {
	s.cancel()
	select {
	case <-s.done:
	case <-time.After(waitDelay):
		_ = s.out.Close()
		<-s.done
	}
	return nil
}

// tail keeps the last line a child process wrote on its error output, with any stream address and the
// password taken out, so it can be logged.
type tail struct {
	secret string
	mu     sync.Mutex
	line   []byte
}

// addresses is an RTSP address, which may carry a user and a password.
var addresses = regexp.MustCompile(`rtsps?://\S*`)

func (t *tail) Write(p []byte) (int, error) {
	t.mu.Lock()
	defer t.mu.Unlock()
	t.line = append(t.line, p...)
	if i := bytes.LastIndexByte(bytes.TrimRight(t.line, "\n"), '\n'); i >= 0 {
		t.line = t.line[i+1:]
	}
	if len(t.line) > 300 {
		t.line = t.line[len(t.line)-300:]
	}
	return len(p), nil
}

// last is the last line, cleaned, after ": ", or nothing where there is none.
func (t *tail) last() string {
	t.mu.Lock()
	defer t.mu.Unlock()
	return Scrub(string(t.line), t.secret)
}

// Scrub is a line a child process wrote, fit to log: one line, every RTSP address made "the camera's
// stream", and the password, where there is one, taken out wherever it is. It is empty, or begins ": ".
func Scrub(line, password string) string {
	line = strings.TrimSpace(strings.ReplaceAll(line, "\n", " "))
	line = addresses.ReplaceAllString(line, "the camera's stream")
	if password != "" {
		line = strings.ReplaceAll(line, password, "(the password)")
	}
	if line == "" {
		return ""
	}
	return ": " + line
}
