package rtsp

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
)

// fakeTools writes two scripts that stand in for ffprobe and ffmpeg: ffprobe says 16,16 and ffmpeg
// writes two frames, keeping the arguments each was given, then says an error that names the stream's
// address with its password, as ffmpeg does.
func fakeTools(t *testing.T) (cameras.Tools, string) {
	t.Helper()
	folder := t.TempDir()
	args := filepath.Join(folder, "args")
	write := func(name, text string) string {
		path := filepath.Join(folder, name)
		if err := os.WriteFile(path, []byte("#!/bin/sh\n"+text), 0o700); err != nil {
			t.Fatal(err)
		}
		return path
	}
	probe := write("ffprobe", `printf '%s\n' "$@" >> `+args+"\necho 16,16\n")
	read := write("ffmpeg", `printf '%s\n' "$@" >> `+args+"\nhead -c 512 /dev/zero\necho \"[rtsp] $7: 401 Unauthorized\" >&2\nexit 1\n")
	return cameras.Tools{FFmpeg: read, FFprobe: probe}, args
}

func TestTheStreamIsReadWholeFrameByFrameAndItsLossSaysNoPassword(t *testing.T) {
	tools, args := fakeTools(t)
	settings := cameras.Settings{Address: "192.0.2.40", User: "admin", Password: "camera-password-1", StreamPath: "/h264Preview_01_sub", Tools: tools}
	stream, err := Open(context.Background(), settings, DefaultStreamPath)
	if err != nil {
		t.Fatal(err)
	}
	defer stream.Close()
	var frames int
	var lost error
	for lost == nil {
		ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		frame, err := stream.Next(ctx)
		cancel()
		if err != nil {
			lost = err
			break
		}
		if frame.Width != 16 || frame.Height != 16 || len(frame.Pixels) != 256 {
			t.Fatalf("a frame of %dx%d with %d pixels", frame.Width, frame.Height, len(frame.Pixels))
		}
		frames++
	}
	if frames < 1 || frames > 2 {
		t.Fatalf("%d frames, want the newest of two", frames)
	}
	if strings.Contains(lost.Error(), "camera-password-1") || strings.Contains(lost.Error(), "rtsp://") || !strings.Contains(lost.Error(), "401 Unauthorized") {
		t.Fatalf("the loss says %q", lost)
	}
	given, _ := os.ReadFile(args)
	address := "rtsp://admin:camera-password-1@192.0.2.40:554/h264Preview_01_sub"
	want := append(ProbeArgs(address), ReadArgs(address, 0, false)...)
	if got := strings.Split(strings.TrimSpace(string(given)), "\n"); !slices.Equal(got, want) {
		t.Fatalf("the programs were given %q, want %q", got, want)
	}
}

func TestASizeFfprobeDoesNotSayIsRefused(t *testing.T) {
	for _, answer := range []string{"", "640", "640,abc", "8,8", "100000,100000", "N/A,N/A"} {
		if _, _, err := size(answer); err == nil {
			t.Errorf("%q: taken", answer)
		}
	}
	if w, h, err := size("640,360\n"); err != nil || w != 640 || h != 360 {
		t.Fatalf("640,360: %d %d %v", w, h, err)
	}
}

func TestAProgramThatIsNotThereSaysSo(t *testing.T) {
	settings := cameras.Settings{Address: "192.0.2.40", User: "admin", Password: "camera-password-1", Tools: cameras.Tools{FFmpeg: "/nowhere/ffmpeg", FFprobe: "/nowhere/ffprobe"}}
	_, err := Open(context.Background(), settings, DefaultStreamPath)
	if err == nil || strings.Contains(err.Error(), "camera-password-1") {
		t.Fatalf("%v", err)
	}
}

func TestAHungFfmpegIsKilledAndClosingItNeverHangs(t *testing.T) {
	folder := t.TempDir()
	write := func(name, text string) string {
		path := filepath.Join(folder, name)
		if err := os.WriteFile(path, []byte("#!/bin/sh\n"+text), 0o700); err != nil {
			t.Fatal(err)
		}
		return path
	}
	// ffmpeg gives nothing, and leaves a child of its own holding its output open.
	tools := cameras.Tools{FFprobe: write("ffprobe", "echo 16,16\n"), FFmpeg: write("ffmpeg", "sleep 600 &\nsleep 600\n")}
	stream, err := Open(context.Background(), cameras.Settings{Address: "192.0.2.40", Tools: tools}, DefaultStreamPath)
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 200*time.Millisecond)
	defer cancel()
	if _, err := stream.Next(ctx); err == nil {
		t.Fatal("a hung ffmpeg gave a frame")
	}
	closed := make(chan struct{})
	go func() { _ = stream.Close(); close(closed) }()
	select {
	case <-closed:
	case <-time.After(3 * waitDelay):
		t.Fatal("closing a hung ffmpeg hung")
	}
}

func TestTheDecodingSettingsShapeFfmpegsArguments(t *testing.T) {
	const address = "rtsp://192.0.2.40:554/"
	head := []string{"-nostdin", "-loglevel", "error", "-rtsp_transport", "tcp", "-fflags", "nobuffer", "-flags", "low_delay", "-analyzeduration", "0", "-probesize", "32"}
	tail := func(filter string) []string {
		return []string{"-i", address, "-an", "-vf", filter, "-f", "rawvideo", "pipe:1"}
	}
	cases := map[string]struct {
		fps           int
		keyFramesOnly bool
		want          []string
	}{
		"empty takes the default":        {0, false, append(append([]string{}, head...), tail("fps=4,format=gray")...)},
		"two a second":                   {2, false, append(append([]string{}, head...), tail("fps=2,format=gray")...)},
		"ten, the most":                  {10, false, append(append([]string{}, head...), tail("fps=10,format=gray")...)},
		"too many takes the default":     {11, false, append(append([]string{}, head...), tail("fps=4,format=gray")...)},
		"key frames alone, as they come": {6, true, append(append(append([]string{}, head...), "-skip_frame", "nokey"), tail("format=gray")...)},
	}
	for name, c := range cases {
		if got := ReadArgs(address, c.fps, c.keyFramesOnly); !slices.Equal(got, c.want) {
			t.Errorf("%s: %q, want %q", name, got, c.want)
		}
	}
}
