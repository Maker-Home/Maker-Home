// Package cameras is what a camera type rests on: the stream of frames a camera gives, what speaks
// through it, and the list the camera types register in by name. A camera type is a profile, a folder of
// its own under this one that says how that type's stream is opened and how it speaks. Nothing outside a
// profile names a camera's maker: the loop finds a profile by the camera type the server's settings name.
package cameras

import (
	"context"
	"errors"
	"fmt"
	"net"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"sync"
)

// Frame is one frame of a camera's video in grayscale: a byte for each pixel, row by row.
type Frame struct {
	Width  int
	Height int
	Pixels []byte
}

// Stream is a camera's video, opened. Next answers the next frame, waiting for it as long as the
// context allows and not longer, and an error once the stream is lost. Close ends it and whatever reads it.
type Stream interface {
	Next(ctx context.Context) (Frame, error)
	Close() error
}

// Speaker speaks through a camera. QuickReply plays a message recorded on the camera by its number, and
// answers ErrNoQuickReplies where the type has none. Say speaks sound: 16-bit samples, mono, at a rate in
// hertz.
type Speaker interface {
	QuickReply(ctx context.Context, number int) error
	Say(ctx context.Context, pcm []int16, rate int) error
}

// ErrNoQuickReplies is a camera type that holds no recorded messages.
var ErrNoQuickReplies = errors.New("this camera type has no recorded messages")

// Tools are the host's programs a profile may run as child processes, for video alone.
type Tools struct {
	FFmpeg  string
	FFprobe string
}

// Settings are what a profile opens a camera with: its address on the building's network, a host name
// or an IP address with a port where it is not the usual one, its user and password, which a profile
// holds in memory and never logs, and the path of its stream, empty for the type's usual one.
type Settings struct {
	Address    string
	User       string
	Password   string
	StreamPath string
	// FramesPerSecond is how many frames a second are read, the profile's own where it is 0.
	// KeyFramesOnly decodes the stream's key frames alone, each read as it comes.
	FramesPerSecond int
	KeyFramesOnly   bool
	Tools           Tools
}

// Profile is a camera type: its name, as the setting cameraType names it, the path of its usual stream,
// how its stream is opened, and what speaks through it. Speaker is made once for each camera with its
// settings, and may remember what the camera took.
type Profile struct {
	Name              string
	DefaultStreamPath string
	Open              func(ctx context.Context, settings Settings) (Stream, error)
	Speaker           func(settings Settings) Speaker
}

var (
	mu       sync.Mutex
	profiles = map[string]Profile{}
)

// Register adds a camera type to the list, from its profile's init. A name taken twice is a mistake in
// the program, and stops it.
func Register(profile Profile) {
	mu.Lock()
	defer mu.Unlock()
	if _, taken := profiles[profile.Name]; taken || profile.Name == "" {
		panic(fmt.Sprintf("the camera type %q is registered twice, or has no name", profile.Name))
	}
	profiles[profile.Name] = profile
}

// Find is the camera type by its name, and false where none is registered under it.
func Find(name string) (Profile, bool) {
	mu.Lock()
	defer mu.Unlock()
	profile, ok := profiles[name]
	return profile, ok
}

// Names are the camera types registered, in order.
func Names() []string {
	mu.Lock()
	defer mu.Unlock()
	var names []string
	for name := range profiles {
		names = append(names, name)
	}
	sort.Strings(names)
	return names
}

// HostPort is the camera's address with its port, the given port where the address carries one. An
// IPv6 address is taken with or without brackets.
func HostPort(address string, port int) (string, error) {
	address = strings.TrimSpace(address)
	if address == "" {
		return "", errors.New("the camera has no address")
	}
	if host, given, err := net.SplitHostPort(address); err == nil {
		number, err := strconv.Atoi(given)
		if err != nil || number < 1 || number > 65535 || host == "" {
			return "", errors.New("the camera's port is a number from 1 to 65535")
		}
		return net.JoinHostPort(host, given), nil
	}
	return net.JoinHostPort(strings.Trim(address, "[]"), strconv.Itoa(port)), nil
}

// RTSPPort is the usual port of a camera's RTSP stream.
const RTSPPort = 554

// StreamURL is the address of a camera's RTSP stream, with its user and password in it where it has
// them. It holds a credential, so it is handed only to what opens the stream, and never logged.
func StreamURL(settings Settings, defaultPath string) (*url.URL, error) {
	host, err := HostPort(settings.Address, RTSPPort)
	if err != nil {
		return nil, err
	}
	path := settings.StreamPath
	if path == "" {
		path = defaultPath
	}
	if !strings.HasPrefix(path, "/") || strings.ContainsAny(path, " \t\r\n?#") {
		return nil, errors.New("the camera's stream path begins with a slash and holds no space, query or fragment")
	}
	address := &url.URL{Scheme: "rtsp", Host: host, Path: path}
	if settings.User != "" {
		address.User = url.UserPassword(settings.User, settings.Password)
	}
	return address, nil
}
