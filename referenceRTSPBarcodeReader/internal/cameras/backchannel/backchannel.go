// Package backchannel speaks through a camera by the ONVIF audio backchannel: an RTSP session that asks
// for the camera's back channel (Require: www.onvif.org/ver20/backchannel), sets up that track alone,
// sends the sound as G.711 RTP at 8 kHz, 20 ms a packet, and ends with TEARDOWN. The session is a second
// one beside the stream's, and holds no video.
package backchannel

import (
	"context"
	"crypto/rand"
	"encoding/binary"
	"errors"
	"fmt"
	"sync"
	"time"

	"github.com/bluenviron/gortsplib/v5"
	"github.com/bluenviron/gortsplib/v5/pkg/base"
	"github.com/bluenviron/gortsplib/v5/pkg/description"
	"github.com/bluenviron/gortsplib/v5/pkg/format"
	"github.com/bluenviron/gortsplib/v5/pkg/liberrors"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
	"makerhome/referenceRTSPBarcodeReader/internal/speech"
)

// Law is a G.711 encoding: mu-law (PCMU) or A-law (PCMA).
type Law int

// The two laws.
const (
	MuLaw Law = iota
	ALaw
)

func (l Law) String() string {
	if l == ALaw {
		return "PCMA"
	}
	return "PCMU"
}

// packet is the samples a packet carries: 20 ms at 8 kHz.
const packet = speech.Rate / 50

// timeout is the longest a step of the session may wait for the camera.
const timeout = 5 * time.Second

// ErrNoBackChannel is a camera that offers no G.711 back channel in either law tried.
var ErrNoBackChannel = errors.New("the camera offers no G.711 audio back channel")

// Speaker speaks through one camera's back channel. Prefer is the laws to try, in order; the first the
// camera takes is remembered and tried first from then on. It plays no quick reply.
type Speaker struct {
	Settings    cameras.Settings
	DefaultPath string
	Prefer      []Law

	mu    sync.Mutex
	taken *Law
}

// QuickReply answers cameras.ErrNoQuickReplies: the back channel carries sound alone.
func (s *Speaker) QuickReply(context.Context, int) error { return cameras.ErrNoQuickReplies }

// Say sends the sound, made 8 kHz where it is not, through the back channel. Where the camera refuses
// one law, the next is tried.
func (s *Speaker) Say(ctx context.Context, pcm []int16, rate int) error {
	if rate != speech.Rate {
		pcm = speech.Resample(pcm, rate, speech.Rate)
	}
	var failed error
	for _, law := range s.order() {
		err := s.send(ctx, law, pcm)
		if err == nil {
			s.mu.Lock()
			s.taken = &law
			s.mu.Unlock()
			return nil
		}
		if ctx.Err() != nil {
			return err
		}
		failed = errors.Join(failed, fmt.Errorf("%s: %w", law, err))
	}
	return fmt.Errorf("speaking through the camera: %w", failed)
}

// order is the laws to try: the one the camera took last first, then the rest as preferred.
func (s *Speaker) order() []Law {
	s.mu.Lock()
	defer s.mu.Unlock()
	laws := append([]Law(nil), s.Prefer...)
	if len(laws) == 0 {
		laws = []Law{MuLaw}
	}
	if s.taken != nil {
		ordered := []Law{*s.taken}
		for _, law := range laws {
			if law != *s.taken {
				ordered = append(ordered, law)
			}
		}
		laws = ordered
	}
	return laws
}

// send runs one session: DESCRIBE with the back channel asked for, SETUP of its track in the law, PLAY,
// the packets at their pace, and TEARDOWN as the client closes. An error never holds the stream's
// address, which holds the password.
func (s *Speaker) send(ctx context.Context, law Law, pcm []int16) error {
	address, err := cameras.StreamURL(s.Settings, s.DefaultPath)
	if err != nil {
		return err
	}
	target, err := base.ParseURL(address.String())
	if err != nil {
		return errors.New("the camera's stream address cannot be read")
	}
	tcp := gortsplib.ProtocolTCP
	client := &gortsplib.Client{
		Scheme:              target.Scheme,
		Host:                target.Host,
		Protocol:            &tcp,
		RequestBackChannels: true,
		ReadTimeout:         timeout,
		WriteTimeout:        timeout,
		UserAgent:           "makerhome-rtsp-barcode-reader",
	}
	if err := client.Start(); err != nil {
		return errors.New("the camera's RTSP port could not be reached")
	}
	defer client.Close()
	stop := context.AfterFunc(ctx, client.Close)
	defer stop()
	session, _, err := client.Describe(target)
	if err != nil {
		return refusedAt("DESCRIBE", err)
	}
	media, g711 := find(session, law)
	if media == nil {
		return ErrNoBackChannel
	}
	if _, err := client.Setup(session.BaseURL, media, 0, 0); err != nil {
		return refusedAt("SETUP", err)
	}
	if _, err := client.Play(nil); err != nil {
		return refusedAt("PLAY", err)
	}
	encoder, err := g711.CreateEncoder()
	if err != nil {
		return fmt.Errorf("making the RTP encoder: %w", err)
	}
	var start [4]byte
	_, _ = rand.Read(start[:])
	timestamp := binary.BigEndian.Uint32(start[:])
	ticker := time.NewTicker(time.Second / 50)
	defer ticker.Stop()
	for sent := 0; sent < len(pcm); sent += packet {
		samples := pcm[sent:min(sent+packet, len(pcm))]
		payload := speech.MuLaw(samples)
		if law == ALaw {
			payload = speech.ALaw(samples)
		}
		packets, err := encoder.Encode(payload)
		if err != nil {
			return fmt.Errorf("making the RTP packets: %w", err)
		}
		for _, p := range packets {
			p.Timestamp += timestamp + uint32(sent)
			if err := client.WritePacketRTP(media, p); err != nil {
				return errors.New("the camera stopped taking sound")
			}
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-ticker.C:
		}
	}
	return nil
}

// find is the camera's back channel track that carries G.711 in the law, and nil where there is none.
func find(session *description.Session, law Law) (*description.Media, *format.G711) {
	for _, media := range session.Medias {
		if !media.IsBackChannel {
			continue
		}
		for _, offered := range media.Formats {
			if g711, ok := offered.(*format.G711); ok && g711.MULaw == (law == MuLaw) && g711.SampleRate == speech.Rate {
				return media, g711
			}
		}
	}
	return nil, nil
}

// refusedAt is the camera's refusal of a step, with its status where it gave one and never the address.
func refusedAt(step string, err error) error {
	var status liberrors.ErrClientBadStatusCode
	if errors.As(err, &status) {
		return fmt.Errorf("the camera refused %s with %d", step, status.Code)
	}
	return fmt.Errorf("the camera did not answer %s", step)
}
