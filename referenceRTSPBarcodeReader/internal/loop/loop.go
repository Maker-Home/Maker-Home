// Package loop is one camera's loop: it reads the camera's state from the server at its pace and when a
// hook says so, keeps the camera's stream open as its settings say, reads each frame for a code, asks
// the access check, opens the door the settings name on a yes, and speaks the answer through the camera.
// It tells the server the camera's faults in its health report. One camera's loop shares nothing with
// another's but the program's settings, so one camera's fault never stops another.
//
// The server decides. Only a 200 from the access check whose allowed is true opens the door, by the
// unlock any admin uses, and while the server is out of reach nothing is opened. A camera out of service
// is still watched, so its faults are still seen, and nothing it reads is checked.
package loop

import (
	"context"
	"errors"
	"log/slog"
	"sort"
	"strconv"
	"sync"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
	"makerhome/referenceRTSPBarcodeReader/internal/decode"
	"makerhome/referenceRTSPBarcodeReader/internal/server"
)

// Caller is the server, called with one camera's key.
type Caller interface {
	Current(ctx context.Context) (server.Hardware, error)
	Check(ctx context.Context, credential string) (server.Answer, error)
	Unlock(ctx context.Context, hardwareID string, seconds int) error
	Report(ctx context.Context, faults []server.Fault) error
}

// Options are what a camera's loop is made from.
type Options struct {
	// Caller calls the server with this camera's key.
	Caller Caller
	// Hooks carries a word each time the server's hook passes its check, and is nil where the program
	// takes no hooks. It holds one at most.
	Hooks <-chan struct{}
	// Find is the camera type by its name, cameras.Find where it is nil.
	Find func(name string) (cameras.Profile, bool)
	// Tools are the host's programs the camera types run.
	Tools cameras.Tools
	// Speech makes the sound of words, 16-bit mono at 8 kHz.
	Speech func(ctx context.Context, words string) ([]int16, error)
	Log    *slog.Logger
	// CallTimeout is how long one call to the server may take.
	CallTimeout time.Duration
	// Retry is the first wait before a stream that cannot be opened, or was lost, is opened again, and
	// RetryMost the longest it grows to: 5 and 30 seconds where they are zero.
	Retry     time.Duration
	RetryMost time.Duration
	// Health is told of the loop's progress, and is nil where nothing watches it.
	Health *Health
	// Restarted says the program restarted this camera's loop, which had made no progress: the loop
	// reports the fault loopRestarted until a health report has carried it.
	Restarted bool
	// FrameWait is the longest the stream may give no frame before it counts as lost, 10 seconds where
	// it is zero.
	FrameWait time.Duration
}

// The paces the loop keeps.
const (
	// DefaultEvery is the pace a camera barcode reader's key is made with, where the server sends none.
	DefaultEvery = 120 * time.Second
	// fewestBetween is the shortest time between two heartbeats, and hookGap between two reads a hook asks
	// for.
	fewestBetween = 10 * time.Second
	hookGap       = time.Second
)

// The open time a setting outside its bounds is held to, and the one an empty setting takes.
const (
	fewestOpen  = 5
	mostOpen    = 60
	defaultOpen = 10
)

// The camera's faults, each for its part, as the health report carries them.
var (
	faultStreamLost    = server.Fault{Code: "streamLost", Part: "stream", Text: "The camera's video cannot be read: check its address, user and password"}
	faultNoAddress     = server.Fault{Code: "noAddress", Part: "stream", Text: "The camera has no address: set it on the Hardware page"}
	faultTypeUnknown   = server.Fault{Code: "cameraTypeUnknown", Part: "stream", Text: "This program does not know the camera type: update it, or choose rtsp"}
	faultSpeechFailed  = server.Fault{Code: "speechFailed", Part: "speech", Text: "The camera could not speak: check the speech command and the camera's audio"}
	faultLoopRestarted = server.Fault{Code: "loopRestarted", Part: "loop", Text: "The camera's loop made no progress and was restarted"}
	faultDoorNotOpened = server.Fault{Code: "doorNotOpened", Part: "door", Text: "The door did not open"}
)

// ErrKeyRefused is a loop that ended because the server no longer takes the camera's key.
var ErrKeyRefused = errors.New("the server no longer takes this camera's key")

// Run runs one camera's loop until the context ends, or the server refuses its key, when it answers
// ErrKeyRefused. The latch is the door's, on the server: nothing here holds a door open.
func Run(ctx context.Context, o Options) error {
	o = withDefaults(o)
	ctx, stop := context.WithCancel(ctx)
	defer stop()
	l := &loop{o: o, faults: &faults{changed: make(chan struct{}, 1)}, reads: make(chan read), codes: make(chan string, 1)}
	if o.Restarted {
		l.faults.set(faultLoopRestarted)
	}
	speak := make(chan speech, 1)
	var workers sync.WaitGroup
	workers.Add(2)
	go func() { defer workers.Done(); l.readState(ctx) }()
	go func() { defer workers.Done(); l.speak(ctx, speak) }()
	defer workers.Wait()
	defer stop()
	return l.run(ctx, speak)
}

func withDefaults(o Options) Options {
	if o.Find == nil {
		o.Find = cameras.Find
	}
	if o.Log == nil {
		o.Log = slog.New(slog.DiscardHandler)
	}
	if o.CallTimeout == 0 {
		o.CallTimeout = 10 * time.Second
	}
	if o.Retry == 0 {
		o.Retry = 5 * time.Second
	}
	if o.RetryMost == 0 {
		o.RetryMost = 30 * time.Second
	}
	if o.FrameWait == 0 {
		o.FrameWait = 10 * time.Second
	}
	return o
}

// loop is a camera's state, held by the one goroutine that runs it.
type loop struct {
	o      Options
	faults *faults
	reads  chan read
	codes  chan string

	hardware server.Hardware
	// known is set once the state was first read.
	known   bool
	guard   decode.Guard
	speaker cameras.Speaker

	// opened is what the stream was last opened with, and close ends it.
	opened streamSettings
	close  func()
}

// read is one state read: the hardware, or why it failed.
type read struct {
	hardware server.Hardware
	err      error
}

// streamSettings are the settings that open the stream: a change of any reopens it.
type streamSettings struct {
	cameraType, address, user, password, streamPath string
	framesPerSecond                                 int
	keyFramesOnly                                   bool
}

// speech is one answer to speak: what the settings say for it, through the speaker of the time.
type speech struct {
	says    string
	number  int
	words   string
	speaker cameras.Speaker
}

func (l *loop) run(ctx context.Context, speak chan speech) error {
	defer func() {
		if l.close != nil {
			l.close()
		}
	}()
	for {
		select {
		case <-ctx.Done():
			return nil
		case r := <-l.reads:
			l.o.Health.tick()
			if errors.Is(r.err, server.ErrKeyRefused) {
				l.o.Log.Info("the server no longer takes the camera's key, and the camera stops")
				return ErrKeyRefused
			}
			if r.err == nil {
				l.apply(ctx, r.hardware)
			}
		case code := <-l.codes:
			if err := l.check(ctx, code, speak); err != nil {
				return err
			}
		}
	}
}

// apply takes a state read: a change of what opens the stream reopens it, and every other setting
// applies at once.
func (l *loop) apply(ctx context.Context, hardware server.Hardware) {
	if !l.known || l.hardware.InService != hardware.InService {
		l.o.Log.Info("the camera's state was read", "camera", hardware.Name, "inService", hardware.InService)
	}
	l.hardware, l.known = hardware, true
	s := hardware.Settings
	keyFramesOnly := s.DecodeFrames == server.DecodeKeyFramesOnly
	wanted := streamSettings{s.CameraType, s.Address, s.User, s.Password, s.StreamPath, s.FramesPerSecond, keyFramesOnly}
	if wanted == l.opened && l.close != nil {
		return
	}
	if l.close != nil {
		l.close()
		l.close = nil
	}
	l.opened = wanted
	l.speaker = nil
	profile, ok := l.o.Find(s.CameraType)
	switch {
	case !ok:
		// The fault stands until the type changes, and the log says so once, when it begins.
		if l.faults.set(faultTypeUnknown) {
			l.o.Log.Info("the camera type is not one this program knows", "cameraType", server.Clean(s.CameraType))
		}
		return
	case s.Address == "":
		l.faults.set(faultNoAddress)
		return
	}
	l.faults.clear("stream")
	fps := s.FramesPerSecond
	if fps == server.NoNumber {
		fps = 0
	}
	settings := cameras.Settings{Address: s.Address, User: s.User, Password: s.Password, StreamPath: s.StreamPath, FramesPerSecond: fps, KeyFramesOnly: keyFramesOnly, Tools: l.o.Tools}
	if profile.Speaker != nil {
		l.speaker = profile.Speaker(settings)
	}
	streamCtx, cancel := context.WithCancel(ctx)
	done := make(chan struct{})
	go func() { defer close(done); l.watch(streamCtx, profile, settings) }()
	l.close = func() { cancel(); <-done }
}

// check asks the access check for a code read, opens the door on a yes, and speaks the answer. It
// answers ErrKeyRefused where the server refused the key.
func (l *loop) check(ctx context.Context, code string, speak chan speech) error {
	if !l.known {
		l.o.Log.Info("a code was read and ignored", "why", "notRead")
		return nil
	}
	if !l.hardware.InService {
		l.o.Log.Info("a code was read and ignored", "why", "outOfService")
		return nil
	}
	if l.guard.Repeated(time.Now(), code) {
		return nil
	}
	s := l.hardware.Settings
	call, cancel := context.WithTimeout(ctx, l.o.CallTimeout)
	answer, err := l.o.Caller.Check(call, code)
	cancel()
	switch {
	case errors.Is(err, server.ErrKeyRefused):
		l.o.Log.Info("the server no longer takes the camera's key, and the camera stops")
		return ErrKeyRefused
	case err != nil:
		// A check that is not answered opens nothing: the server is the only thing that says yes.
		l.o.Log.Info("a code was read and the check failed, so nothing opens", "error", err)
	default:
		l.o.Log.Info("a code was read and checked", "allowed", answer.Allowed, "reason", answer.Reason)
	}
	allowed := err == nil && answer.Allowed
	if allowed && s.Door != "" {
		l.unlock(ctx, s.Door, openSeconds(s.OpenSeconds))
	}
	says, number, words := s.RefusedSays, s.RefusedQuickReply, s.RefusedSpeech
	if allowed {
		says, number, words = s.AllowedSays, s.AllowedQuickReply, s.AllowedSpeech
	}
	if says == server.SaysQuickReply || says == server.SaysSpeech {
		next := speech{says: says, number: number, words: words, speaker: l.speaker}
		// The newest answer is spoken: one waiting to be spoken is replaced.
		select {
		case <-speak:
		default:
		}
		speak <- next
	}
	return nil
}

// unlock opens the door for its seconds. A refusal is the fault doorNotOpened, with the refusal's code.
func (l *loop) unlock(ctx context.Context, door string, seconds int) {
	call, cancel := context.WithTimeout(ctx, l.o.CallTimeout)
	defer cancel()
	err := l.o.Caller.Unlock(call, door, seconds)
	if err == nil {
		l.o.Log.Info("the door was opened", "door", door, "seconds", seconds)
		l.faults.clear("door")
		return
	}
	l.o.Log.Info("the door did not open", "door", door, "error", err)
	fault := faultDoorNotOpened
	var status *server.StatusError
	if errors.As(err, &status) && status.Code != "" {
		fault.Text += ": " + status.Code
	} else if errors.As(err, &status) {
		fault.Text += ": the server answered " + strconv.Itoa(status.Status)
	} else {
		fault.Text += ": the server was not reached"
	}
	l.faults.set(fault)
}

// openSeconds is the settings' open time, held to its bounds, and the default where it is empty.
func openSeconds(seconds int) int {
	if seconds == server.NoNumber {
		return defaultOpen
	}
	return min(max(seconds, fewestOpen), mostOpen)
}

// watch keeps the stream open and reads it until the context ends: each frame is read for a code, and
// a code is handed to the loop where it is not busy. A stream that cannot be opened, or is lost, is the
// fault streamLost, and is opened again after Retry, doubling to RetryMost, and after Retry again once a
// frame came.
func (l *loop) watch(ctx context.Context, profile cameras.Profile, settings cameras.Settings) {
	decoder := decode.New()
	wait := l.o.Retry
	for ctx.Err() == nil {
		l.o.Health.tick()
		stream, err := profile.Open(ctx, settings)
		if err == nil {
			framed := false
			err = l.frames(ctx, stream, decoder, func() {
				if !framed {
					framed = true
					wait = l.o.Retry
					l.faults.clear("stream")
					l.o.Log.Info("the camera's video is being read")
				}
			})
			_ = stream.Close()
		}
		if ctx.Err() != nil {
			return
		}
		// The error names what failed, never the stream's address, which holds the password.
		l.o.Log.Info("the camera's video cannot be read, and is opened again", "error", err, "in", wait.String())
		l.faults.set(faultStreamLost)
		select {
		case <-ctx.Done():
			return
		case <-time.After(wait):
		}
		wait = min(wait*2, l.o.RetryMost)
	}
}

// frames reads frames until the stream fails or the context ends, telling seen of each.
func (l *loop) frames(ctx context.Context, stream cameras.Stream, decoder *decode.Decoder, seen func()) error {
	// The first frame waits three times as long: a stream just opened connects and decodes before it gives one.
	wait := 3 * l.o.FrameWait
	for {
		next, cancel := context.WithTimeout(ctx, wait)
		frame, err := stream.Next(next)
		cancel()
		if err != nil {
			return err
		}
		wait = l.o.FrameWait
		l.o.Health.tick()
		seen()
		if code, ok := decoder.Read(frame); ok {
			select {
			case l.codes <- code:
			default:
			}
		}
	}
}

// speak speaks each answer in turn, through the camera's speaker of the time. A message recorded on the
// camera is played by its number; words are made into sound once, and kept for the next time.
func (l *loop) speak(ctx context.Context, answers chan speech) {
	made := map[string][]int16{}
	for {
		var next speech
		select {
		case <-ctx.Done():
			return
		case next = <-answers:
		}
		if next.speaker == nil {
			continue
		}
		var err error
		switch next.says {
		case server.SaysQuickReply:
			if next.number == server.NoNumber {
				continue
			}
			err = next.speaker.QuickReply(ctx, next.number)
		case server.SaysSpeech:
			if next.words == "" {
				continue
			}
			pcm, ok := made[next.words]
			if !ok {
				if pcm, err = l.o.Speech(ctx, next.words); err == nil {
					if len(made) >= 4 {
						clear(made)
					}
					made[next.words] = pcm
				}
			}
			if err == nil {
				err = next.speaker.Say(ctx, pcm, 8000)
			}
		}
		if ctx.Err() != nil {
			return
		}
		if err != nil {
			l.o.Log.Info("the camera could not speak", "error", err)
			l.faults.set(faultSpeechFailed)
		} else {
			l.faults.clear("speech")
		}
	}
}

// readState reads the camera's state at once, then every half of its pace, and soon after each hook,
// and sends the health report after each read and whenever a fault begins or clears.
func (l *loop) readState(ctx context.Context) {
	var lastRead time.Time
	every := DefaultEvery
	timer := time.NewTimer(0)
	defer timer.Stop()
	report := func() {
		call, cancel := context.WithTimeout(ctx, l.o.CallTimeout)
		defer cancel()
		sent := l.faults.list()
		err := l.o.Caller.Report(call, sent)
		if err == nil || errors.Is(err, server.ErrHookAddressRefused) {
			// A restart is told once: the report that carried it clears it.
			for _, fault := range sent {
				if fault == faultLoopRestarted {
					l.faults.clear("loop")
				}
			}
		}
		if err != nil && !errors.Is(err, server.ErrHookAddressRefused) && ctx.Err() == nil {
			l.o.Log.Info("the health report failed", "error", err)
		}
	}
	for {
		hooked := false
		select {
		case <-ctx.Done():
			return
		case <-timer.C:
		case <-l.o.Hooks:
			hooked = true
		case <-l.faults.changed:
			report()
			continue
		}
		if hooked {
			if wait := hookGap - time.Since(lastRead); wait > 0 {
				select {
				case <-ctx.Done():
					return
				case <-time.After(wait):
				}
			}
		}
		lastRead = time.Now()
		call, cancel := context.WithTimeout(ctx, l.o.CallTimeout)
		hardware, err := l.o.Caller.Current(call)
		cancel()
		if ctx.Err() != nil {
			return
		}
		next := max(every/2, fewestBetween)
		switch {
		case err == nil:
			if hardware.Every > 0 {
				every = hardware.Every
				l.o.Health.pace(every)
			}
			next = max(every/2, fewestBetween)
		case errors.Is(err, server.ErrOverLimit):
			next = max(next, server.RetryAfter(err))
			l.o.Health.pace(max(every, next))
			l.o.Log.Info("the state read was refused", "error", err)
		case !errors.Is(err, server.ErrKeyRefused):
			l.o.Log.Info("the state read failed", "error", err)
		}
		select {
		case l.reads <- read{hardware: hardware, err: err}:
		case <-ctx.Done():
			return
		}
		if errors.Is(err, server.ErrKeyRefused) {
			return
		}
		if err == nil {
			report()
		}
		if !timer.Stop() {
			select {
			case <-timer.C:
			default:
			}
		}
		timer.Reset(next)
	}
}

// faults are the camera's faults now, one for each part, shared by the goroutines of its loop. A change
// puts a word in changed, so the health report is sent.
type faults struct {
	mu      sync.Mutex
	now     map[string]server.Fault
	changed chan struct{}
}

// set makes a fault stand, and answers whether it is new: false where it stood already.
func (f *faults) set(fault server.Fault) bool {
	f.mu.Lock()
	defer f.mu.Unlock()
	if f.now == nil {
		f.now = map[string]server.Fault{}
	}
	if f.now[fault.Part] == fault {
		return false
	}
	f.now[fault.Part] = fault
	f.tell()
	return true
}

func (f *faults) clear(part string) {
	f.mu.Lock()
	defer f.mu.Unlock()
	if _, ok := f.now[part]; !ok {
		return
	}
	delete(f.now, part)
	f.tell()
}

func (f *faults) tell() {
	select {
	case f.changed <- struct{}{}:
	default:
	}
}

// list is the faults now, in the order of their parts.
func (f *faults) list() []server.Fault {
	f.mu.Lock()
	defer f.mu.Unlock()
	list := make([]server.Fault, 0, len(f.now))
	for _, fault := range f.now {
		list = append(list, fault)
	}
	sort.Slice(list, func(i, j int) bool { return list[i].Part < list[j].Part })
	return list
}

// Health is a loop's progress, for the watchdog: when it last made any, and the pace it is to make it at.
// A loop makes progress at each state read the loop takes, each try to open its stream, and each frame,
// so a camera whose stream is down still makes it, and only a loop that is stuck stops.
type Health struct {
	mu    sync.Mutex
	last  time.Time
	every time.Duration
}

// NewHealth is the health of a loop that starts now.
func NewHealth() *Health {
	return &Health{last: time.Now(), every: DefaultEvery}
}

func (h *Health) tick() {
	if h == nil {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.last = time.Now()
}

func (h *Health) pace(every time.Duration) {
	if h == nil || every <= 0 {
		return
	}
	h.mu.Lock()
	defer h.mu.Unlock()
	h.every = every
}

// Stuck says whether the loop has made no progress in twice its pace, as of now.
func (h *Health) Stuck(now time.Time) bool {
	h.mu.Lock()
	defer h.mu.Unlock()
	return now.Sub(h.last) > 2*h.every
}
