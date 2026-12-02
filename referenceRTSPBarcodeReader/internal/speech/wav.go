package speech

import (
	"encoding/binary"
	"errors"
	"fmt"
	"io"
)

// Sound is sound read from a WAV file: 16-bit samples, mono, at a rate in hertz.
type Sound struct {
	Samples []int16
	Rate    int
}

// ReadWAV reads a WAV file of 16-bit PCM, mono or with more channels, which are mixed to one. A file
// written while it was still being made may give its data's length as zero or too long, and its data is
// then read to the end.
func ReadWAV(r io.Reader) (Sound, error) {
	var riff [12]byte
	if _, err := io.ReadFull(r, riff[:]); err != nil || string(riff[0:4]) != "RIFF" || string(riff[8:12]) != "WAVE" {
		return Sound{}, errors.New("the speech command's sound is not a WAV file")
	}
	var channels, bits int
	var rate int
	for {
		var head [8]byte
		if _, err := io.ReadFull(r, head[:]); err != nil {
			return Sound{}, errors.New("the speech command's sound has no data")
		}
		id, size := string(head[0:4]), binary.LittleEndian.Uint32(head[4:8])
		switch id {
		case "fmt ":
			if size < 16 || size > 1024 {
				return Sound{}, errors.New("the speech command's sound has a format it cannot read")
			}
			format := make([]byte, size+size%2)
			if _, err := io.ReadFull(r, format); err != nil {
				return Sound{}, fmt.Errorf("reading the sound's format: %w", err)
			}
			tag := binary.LittleEndian.Uint16(format[0:2])
			channels = int(binary.LittleEndian.Uint16(format[2:4]))
			rate = int(binary.LittleEndian.Uint32(format[4:8]))
			bits = int(binary.LittleEndian.Uint16(format[14:16]))
			if tag != 1 && tag != 0xfffe || bits != 16 || channels < 1 || channels > 8 || rate < 4000 || rate > 192000 {
				return Sound{}, errors.New("the speech command's sound is not 16-bit PCM")
			}
		case "data":
			if channels == 0 {
				return Sound{}, errors.New("the speech command's sound has its data before its format")
			}
			data, err := io.ReadAll(r)
			if err != nil {
				return Sound{}, fmt.Errorf("reading the sound: %w", err)
			}
			if size != 0 && int64(size) < int64(len(data)) {
				data = data[:size]
			}
			frame := 2 * channels
			samples := make([]int16, len(data)/frame)
			for i := range samples {
				sum := 0
				for c := 0; c < channels; c++ {
					sum += int(int16(binary.LittleEndian.Uint16(data[i*frame+2*c:])))
				}
				samples[i] = int16(sum / channels)
			}
			return Sound{Samples: samples, Rate: rate}, nil
		default:
			if _, err := io.CopyN(io.Discard, r, int64(size)+int64(size%2)); err != nil {
				return Sound{}, errors.New("the speech command's sound has no data")
			}
		}
	}
}

// Resample makes sound at one rate sound at another. Going down, each new sample is the mean of the old
// ones it stands for, which keeps the sound above the new rate's limit from folding back as noise; going
// up, it is drawn on a straight line between the two old samples around it.
func Resample(samples []int16, from, to int) []int16 {
	if from == to || len(samples) == 0 {
		return append([]int16(nil), samples...)
	}
	count := int(int64(len(samples)) * int64(to) / int64(from))
	out := make([]int16, count)
	step := float64(from) / float64(to)
	for i := range out {
		start := float64(i) * step
		if from > to {
			first, last := int(start), int(start+step)
			if last <= first {
				last = first + 1
			}
			if last > len(samples) {
				last = len(samples)
			}
			sum := 0
			for _, sample := range samples[first:last] {
				sum += int(sample)
			}
			out[i] = int16(sum / (last - first))
			continue
		}
		before := int(start)
		after := min(before+1, len(samples)-1)
		part := start - float64(before)
		out[i] = int16(float64(samples[before])*(1-part) + float64(samples[after])*part)
	}
	return out
}
