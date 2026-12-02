package server

import (
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"net/url"
	"regexp"
	"time"
)

// Hardware is the part of the key's own state a camera uses: the hardware's id, which names its key's
// file, its name, whether it is in service, the pace the server expects to hear from it at, and its
// settings, which say how its camera is reached and what it does.
type Hardware struct {
	ID        string
	Name      string
	InService bool
	Every     time.Duration
	Settings  Settings
}

// Settings are a camera barcode reader's settings as the server holds them (docs/design.md HW-17, HW-18), read by
// their names in the hardware's settings. A text that is null or not text is empty. A number that is
// null or not a whole number is NoNumber.
type Settings struct {
	CameraType string
	Address    string
	User       string
	// Password is a secret the server answers as text to the camera's own key alone. It is kept in
	// memory, and never logged.
	Password   string
	StreamPath string
	// FramesPerSecond is how many frames a second are read, NoNumber where it is empty. DecodeFrames is
	// all, or keyFramesOnly to decode the stream's key frames alone, empty where it is not set.
	FramesPerSecond int
	DecodeFrames    string
	// Door is the id of the hardware whose door opens when a code is allowed, empty for none.
	Door        string
	OpenSeconds int

	AllowedSays       string
	AllowedQuickReply int
	AllowedSpeech     string
	RefusedSays       string
	RefusedQuickReply int
	RefusedSpeech     string
}

// DecodeKeyFramesOnly is the setting decodeFrames that decodes the stream's key frames alone; all, or
// empty, decodes every frame.
const DecodeKeyFramesOnly = "keyFramesOnly"

// NoNumber is a number setting that is empty.
const NoNumber = -1

// What a camera says, as allowedSays and refusedSays name it.
const (
	SaysNothing    = "nothing"
	SaysQuickReply = "quickReply"
	SaysSpeech     = "speech"
)

// idForm is the form an id the server gives a piece of hardware may take, since it names a file of the
// program's own folder: letters and digits, 1 to 64 of them.
var idForm = regexp.MustCompile(`^[0-9A-Za-z]{1,64}$`)

// Current reads who is calling, the heartbeat: GET /api/v1/integrationKeys/current. A hardware whose
// state is revoked or retired, a key tied to no hardware, and an id that cannot name a file are each
// answered as a refused key, since none is a camera that can be served.
func (c *Client) Current(ctx context.Context) (Hardware, error) {
	var state struct {
		HeartbeatIntervalSeconds *int            `json:"heartbeatIntervalSeconds"`
		Hardware                 json.RawMessage `json:"hardware"`
	}
	if err := c.get(ctx, pathCurrent, nil, answerLimit, &state); err != nil {
		return Hardware{}, err
	}
	var fields map[string]json.RawMessage
	if json.Unmarshal(state.Hardware, &fields) != nil || fields == nil {
		return Hardware{}, fmt.Errorf("the key stands for no hardware: %w", ErrKeyRefused)
	}
	read := func(name string, into any) { _ = json.Unmarshal(fields[name], into) }
	var found Hardware
	var hardwareState string
	read("state", &hardwareState)
	if hardwareState == "revoked" || hardwareState == "retired" {
		return Hardware{}, fmt.Errorf("the server says this camera is %s: %w", hardwareState, ErrKeyRefused)
	}
	read("id", &found.ID)
	if !idForm.MatchString(found.ID) {
		return Hardware{}, fmt.Errorf("the server gave the hardware an id that cannot name its key's file: %w", ErrKeyRefused)
	}
	read("name", &found.Name)
	found.Name = Clean(found.Name)
	inService := true
	read("inService", &inService)
	found.InService = inService
	if state.HeartbeatIntervalSeconds != nil && *state.HeartbeatIntervalSeconds > 0 {
		found.Every = time.Duration(*state.HeartbeatIntervalSeconds) * time.Second
	}
	found.Settings = settingsOf(fields["settings"])
	return found, nil
}

// settingsOf reads the hardware's settings. Each is read by itself, so nothing in them can fail the
// read: a setting that cannot be read is empty.
func settingsOf(raw json.RawMessage) Settings {
	var fields map[string]json.RawMessage
	_ = json.Unmarshal(raw, &fields)
	text := func(name string) string {
		var value string
		_ = json.Unmarshal(fields[name], &value)
		return value
	}
	number := func(name string) int {
		var value *int
		if json.Unmarshal(fields[name], &value) != nil || value == nil {
			return NoNumber
		}
		return *value
	}
	return Settings{
		CameraType:        text("cameraType"),
		Address:           text("address"),
		User:              text("user"),
		Password:          text("password"),
		StreamPath:        text("streamPath"),
		FramesPerSecond:   number("framesPerSecond"),
		DecodeFrames:      text("decodeFrames"),
		Door:              text("door"),
		OpenSeconds:       number("openSeconds"),
		AllowedSays:       text("allowedSays"),
		AllowedQuickReply: number("allowedQuickReply"),
		AllowedSpeech:     Clean(text("allowedSpeech")),
		RefusedSays:       text("refusedSays"),
		RefusedQuickReply: number("refusedQuickReply"),
		RefusedSpeech:     Clean(text("refusedSpeech")),
	}
}

// Answer is the part of the access check's answer a camera uses: whether to open, and the reason's code
// where it is refused. The two lines the answer also carries name the person, and are not read.
type Answer struct {
	Allowed bool
	Reason  string
}

// Check makes the access check for a code the camera read (docs/design.md ACC-8): POST
// /api/v1/access/check with the code as it was read and the action start. Only a 200 whose allowed is
// true is a yes.
func (c *Client) Check(ctx context.Context, credential string) (Answer, error) {
	body, err := json.Marshal(struct {
		Credential string `json:"credential"`
		Action     string `json:"action"`
	}{credential, "start"})
	if err != nil {
		return Answer{}, fmt.Errorf("writing the access check: %w", err)
	}
	var answer struct {
		Allowed bool   `json:"allowed"`
		Reason  string `json:"reason"`
	}
	if err := c.call(ctx, http.MethodPost, pathCheck, body, answerLimit, &answer); err != nil {
		return Answer{}, err
	}
	return Answer{Allowed: answer.Allowed, Reason: Clean(answer.Reason)}, nil
}

// Unlock opens a door by the unlock any admin uses (docs/design.md HW-16): POST
// /api/v1/hardware/{id}/unlock with the seconds. It replaces any unlock of that hardware that holds.
func (c *Client) Unlock(ctx context.Context, hardwareID string, seconds int) error {
	body, err := json.Marshal(struct {
		Seconds int `json:"seconds"`
	}{seconds})
	if err != nil {
		return fmt.Errorf("writing the unlock: %w", err)
	}
	return c.call(ctx, http.MethodPost, pathHardware+url.PathEscape(hardwareID)+pathUnlock, body, answerLimit, nil)
}
