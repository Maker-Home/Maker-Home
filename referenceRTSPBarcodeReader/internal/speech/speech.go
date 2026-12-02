// Package speech turns words into sound a camera can play. The program has no speech engine of its own:
// a command the host provides, from the settings' speechCommand, writes the words as a WAV file. The
// sound is then made 8 kHz mono, which every camera's G.711 audio takes, and encoded as G.711 mu-law or
// A-law here, in Go.
package speech

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

// Rate is the sample rate G.711 carries, in hertz.
const Rate = 8000

// Timeout is the longest the speech command may take.
const Timeout = 10 * time.Second

// wavAtMost is the largest WAV file read: a minute of 48 kHz stereo, far more than any words take.
const wavAtMost = 48000 * 2 * 2 * 60

// Maker runs the speech command. Command is the program and its arguments, one of which is {wav} and one
// {text}. Folder is where the WAV file is written, the system's temporary folder where it is empty.
type Maker struct {
	Command []string
	Folder  string
}

// Make speaks the words: it runs the command, with the words as one argument and never through a shell,
// reads the WAV it wrote, and answers its sound at Rate, mono. The words are one line, cut at 200
// characters; words that begin with a dash are spoken after a space, so a command never reads them as an
// option.
func (m Maker) Make(ctx context.Context, words string) ([]int16, error) {
	words = oneLine(words)
	if words == "" {
		return nil, errors.New("there are no words to speak")
	}
	if strings.HasPrefix(words, "-") {
		words = " " + words
	}
	folder, err := os.MkdirTemp(m.Folder, "speech-")
	if err != nil {
		return nil, fmt.Errorf("making a folder for the speech: %w", err)
	}
	defer os.RemoveAll(folder)
	wav := filepath.Join(folder, "words.wav")
	if len(m.Command) == 0 {
		return nil, errors.New("there is no speech command")
	}
	args := make([]string, 0, len(m.Command)-1)
	for _, part := range m.Command[1:] {
		switch part {
		case "{wav}":
			part = wav
		case "{text}":
			part = words
		}
		args = append(args, part)
	}
	ctx, cancel := context.WithTimeout(ctx, Timeout)
	defer cancel()
	command := exec.CommandContext(ctx, m.Command[0], args...)
	command.Dir = folder
	// A command that outlives its time is killed, and one whose output is held open is let go after a
	// second more, so a hung command never holds the loop.
	command.WaitDelay = time.Second
	if err := command.Run(); err != nil {
		// The error names the program and how it ended, never its arguments.
		return nil, fmt.Errorf("running the speech command %s: %w", filepath.Base(m.Command[0]), err)
	}
	file, err := os.Open(wav)
	if err != nil {
		return nil, fmt.Errorf("the speech command wrote no sound: %w", err)
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, fmt.Errorf("reading the speech command's sound: %w", err)
	}
	if info.Size() > wavAtMost {
		return nil, errors.New("the speech command's sound is too long")
	}
	sound, err := ReadWAV(file)
	if err != nil {
		return nil, err
	}
	return Resample(sound.Samples, sound.Rate, Rate), nil
}

// oneLine is the words as one line: a control character becomes a space, and the words are cut at 200
// characters.
func oneLine(words string) string {
	var b strings.Builder
	count := 0
	for _, r := range words {
		if count == 200 {
			break
		}
		if r < 0x20 || r == 0x7f || r >= 0x80 && r < 0xa0 {
			r = ' '
		}
		b.WriteRune(r)
		count++
	}
	return strings.TrimSpace(b.String())
}
