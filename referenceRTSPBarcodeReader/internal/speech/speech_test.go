package speech

import (
	"bytes"
	"context"
	"encoding/binary"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"testing"
)

// muLawDecoded and aLawDecoded are G.711's decoders as ITU-T G.711 has them, written apart from the
// encoders so that each checks the other.
func muLawDecoded(code byte) int {
	code = ^code
	exponent, mantissa := int(code>>4)&7, int(code&0x0f)
	value := ((mantissa << 3) + muBias) << exponent
	value -= muBias
	if code&0x80 != 0 {
		return -value
	}
	return value
}

func aLawDecoded(code byte) int {
	code ^= 0x55
	exponent, mantissa := int(code>>4)&7, int(code&0x0f)
	value := mantissa<<4 + 8
	if exponent > 0 {
		value = (value + 0x100) << (exponent - 1)
	}
	if code&0x80 == 0 {
		return -value
	}
	return value
}

func TestTheG711EncodersGiveTheStandardsCodes(t *testing.T) {
	for _, c := range []struct {
		sample int16
		mu, a  byte
	}{{0, 0xff, 0xd5}, {32767, 0x80, 0xaa}, {-32768, 0x00, 0x2a}, {1000, 0xce, 0xfa}, {-1000, 0x4e, 0x7a}} {
		if got := MuLaw([]int16{c.sample})[0]; got != c.mu {
			t.Errorf("mu-law of %d: %#x, want %#x", c.sample, got, c.mu)
		}
		if got := ALaw([]int16{c.sample})[0]; got != c.a {
			t.Errorf("A-law of %d: %#x, want %#x", c.sample, got, c.a)
		}
	}
}

func TestEverySampleComesBackWithinItsStep(t *testing.T) {
	for sample := -32768; sample <= 32767; sample++ {
		magnitude := max(sample, -sample)
		// Each law's step grows with the magnitude: a sixteenth of it, and at least the smallest step.
		muStep, aStep := max(magnitude/16, 8)+muBias/4, max(magnitude/16, 16)
		if got := muLawDecoded(MuLaw([]int16{int16(sample)})[0]); abs(got-sample) > muStep && magnitude < muClip {
			t.Fatalf("mu-law of %d comes back as %d", sample, got)
		}
		if got := aLawDecoded(ALaw([]int16{int16(sample)})[0]); abs(got-sample) > aStep {
			t.Fatalf("A-law of %d comes back as %d", sample, got)
		}
	}
}

func abs(n int) int { return max(n, -n) }

// wavOf writes a WAV file of 16-bit samples, interleaved over channels.
func wavOf(samples []int16, rate, channels int) []byte {
	var b bytes.Buffer
	data := len(samples) * 2
	b.WriteString("RIFF")
	binary.Write(&b, binary.LittleEndian, uint32(36+data+8+4))
	b.WriteString("WAVE")
	b.WriteString("LIST")
	binary.Write(&b, binary.LittleEndian, uint32(4))
	b.WriteString("INFO")
	b.WriteString("fmt ")
	for _, v := range []any{uint32(16), uint16(1), uint16(channels), uint32(rate), uint32(rate * 2 * channels), uint16(2 * channels), uint16(16)} {
		binary.Write(&b, binary.LittleEndian, v)
	}
	b.WriteString("data")
	binary.Write(&b, binary.LittleEndian, uint32(data))
	binary.Write(&b, binary.LittleEndian, samples)
	return b.Bytes()
}

func TestAStereoWAVIsReadAsMonoAndMadeEightKilohertz(t *testing.T) {
	// 22050 Hz, the rate espeak-ng writes, of a second of stereo: left 1000, right 3000.
	samples := make([]int16, 2*22050)
	for i := 0; i < len(samples); i += 2 {
		samples[i], samples[i+1] = 1000, 3000
	}
	sound, err := ReadWAV(bytes.NewReader(wavOf(samples, 22050, 2)))
	if err != nil {
		t.Fatal(err)
	}
	if sound.Rate != 22050 || len(sound.Samples) != 22050 || sound.Samples[100] != 2000 {
		t.Fatalf("read %d samples at %d, the 100th %d", len(sound.Samples), sound.Rate, sound.Samples[100])
	}
	resampled := Resample(sound.Samples, sound.Rate, Rate)
	if len(resampled) != Rate || resampled[Rate/2] != 2000 {
		t.Fatalf("resampled to %d samples, the middle %d", len(resampled), resampled[Rate/2])
	}
}

func TestAFileThatIsNotSixteenBitPCMIsRefused(t *testing.T) {
	for name, file := range map[string][]byte{
		"not a WAV":  []byte("hello, not a sound at all"),
		"eight bits": bytes.Replace(wavOf([]int16{1, 2}, 8000, 1), []byte{2, 0, 16, 0, 'd'}, []byte{2, 0, 8, 0, 'd'}, 1),
	} {
		if _, err := ReadWAV(bytes.NewReader(file)); err == nil {
			t.Errorf("%s: read", name)
		}
	}
}

// fakeEngine writes a script that stands in for a speech engine: it writes a WAV of one second at 16
// kHz to the file after -w, and keeps the words it was given beside it.
func fakeEngine(t *testing.T) (command []string, said string) {
	t.Helper()
	if runtime.GOOS == "windows" {
		t.Skip("the stand-in engine is a shell script")
	}
	folder := t.TempDir()
	sound := filepath.Join(folder, "second.wav")
	if err := os.WriteFile(sound, wavOf(make([]int16, 16000), 16000, 1), 0o600); err != nil {
		t.Fatal(err)
	}
	said = filepath.Join(folder, "said")
	script := filepath.Join(folder, "engine")
	text := "#!/bin/sh\nwhile [ $# -gt 0 ]; do case \"$1\" in -w) cp " + sound + " \"$2\"; shift 2;; *) printf '%s' \"$1\" > " + said + "; shift;; esac; done\n"
	if err := os.WriteFile(script, []byte(text), 0o700); err != nil {
		t.Fatal(err)
	}
	return []string{script, "-w", "{wav}", "{text}"}, said
}

func TestTheCommandSpeaksTheWordsAsOneArgumentAndTheSoundComesBackAtEightKilohertz(t *testing.T) {
	command, said := fakeEngine(t)
	pcm, err := Maker{Command: command, Folder: t.TempDir()}.Make(context.Background(), "Welcome; rm -rf / $(reboot)\nback")
	if err != nil {
		t.Fatal(err)
	}
	if len(pcm) != Rate {
		t.Fatalf("%d samples, want a second at 8 kHz", len(pcm))
	}
	got, _ := os.ReadFile(said)
	if string(got) != "Welcome; rm -rf / $(reboot) back" {
		t.Fatalf("the command was given %q", got)
	}
	if _, err := (Maker{Command: command}).Make(context.Background(), "-w /etc/passwd"); err != nil {
		t.Fatal(err)
	}
	if got, _ := os.ReadFile(said); !strings.HasPrefix(string(got), " -w") {
		t.Fatalf("words that begin with a dash were given as %q", got)
	}
}

func TestACommandThatFailsSaysSoWithoutTheWords(t *testing.T) {
	_, err := Maker{Command: []string{"/bin/false", "{wav}", "{text}"}}.Make(context.Background(), "Secret words")
	if err == nil || strings.Contains(err.Error(), "Secret") {
		t.Fatalf("%v", err)
	}
}
