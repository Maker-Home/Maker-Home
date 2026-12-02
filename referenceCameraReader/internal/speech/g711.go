package speech

// MuLaw encodes 16-bit samples as G.711 mu-law (PCMU), a byte each, as ITU-T G.711 has it.
func MuLaw(samples []int16) []byte {
	out := make([]byte, len(samples))
	for i, sample := range samples {
		out[i] = muLaw(sample)
	}
	return out
}

// ALaw encodes 16-bit samples as G.711 A-law (PCMA), a byte each, as ITU-T G.711 has it.
func ALaw(samples []int16) []byte {
	out := make([]byte, len(samples))
	for i, sample := range samples {
		out[i] = aLaw(sample)
	}
	return out
}

// muBias and muClip are mu-law's bias and the largest magnitude it carries.
const (
	muBias = 0x84
	muClip = 32635
)

func muLaw(sample int16) byte {
	value := int(sample)
	sign := 0
	if value < 0 {
		value, sign = -value, 0x80
	}
	value = min(value, muClip) + muBias
	exponent := 7
	for mask := 0x4000; value&mask == 0 && exponent > 0; mask >>= 1 {
		exponent--
	}
	mantissa := (value >> (exponent + 3)) & 0x0f
	return ^byte(sign | exponent<<4 | mantissa)
}

func aLaw(sample int16) byte {
	value := int(sample) >> 3
	sign := 0x80
	if value < 0 {
		value, sign = -value-1, 0
	}
	value = min(value, 0x0fff)
	var code int
	if value < 32 {
		code = value >> 1
	} else {
		exponent := 1
		for v := value >> 5; v > 1; v >>= 1 {
			exponent++
		}
		code = exponent<<4 | (value>>exponent)&0x0f
	}
	return byte(code|sign) ^ 0x55
}
