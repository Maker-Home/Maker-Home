// Package reolinkdoorbell is the camera type for the Reolink wired Video Doorbell. Its video is read as
// any RTSP camera's, from its sub stream by default. It plays a quick reply, a message recorded on the
// doorbell, by its number through the doorbell's own HTTP API: a login for a token, the play, and a
// logout, over HTTPS where the doorbell answers it and plain HTTP where it does not, on the building's
// network. It speaks words by the ONVIF audio backchannel, trying A-law first and then mu-law.
package reolinkdoorbell

import (
	"bytes"
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/url"
	"strings"
	"sync"
	"time"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
	"makerhome/referenceRTSPBarcodeReader/internal/cameras/backchannel"
	"makerhome/referenceRTSPBarcodeReader/internal/cameras/rtsp"
)

// Name is the camera type's name, as the setting cameraType names it.
const Name = "reolinkDoorbell"

// DefaultStreamPath is the doorbell's sub stream, which is small enough to read four times a second.
// Its main stream is /h264Preview_01_main.
const DefaultStreamPath = "/h264Preview_01_sub"

// callTimeout is the longest one call to the doorbell's API may take.
const callTimeout = 5 * time.Second

func init() {
	cameras.Register(cameras.Profile{
		Name:              Name,
		DefaultStreamPath: DefaultStreamPath,
		Open: func(ctx context.Context, settings cameras.Settings) (cameras.Stream, error) {
			return rtsp.Open(ctx, settings, DefaultStreamPath)
		},
		Speaker: func(settings cameras.Settings) cameras.Speaker {
			return &Speaker{
				Settings: settings,
				Voice:    &backchannel.Speaker{Settings: settings, DefaultPath: DefaultStreamPath, Prefer: []backchannel.Law{backchannel.ALaw, backchannel.MuLaw}},
			}
		},
	})
}

// Speaker speaks through the doorbell: quick replies by its API, words by its back channel.
type Speaker struct {
	Settings cameras.Settings
	Voice    cameras.Speaker
	// Client calls the doorbell's API, the one Speaker makes where it is nil. The doorbell's
	// certificate is its own, signed by no authority, so it is not checked: the call stays on the
	// building's network, and HTTPS still keeps the password off the wire.
	Client *http.Client
	// Schemes are the schemes tried, https then http where it is nil.
	Schemes []string

	mu       sync.Mutex
	answered string
}

// Say speaks sound by the doorbell's back channel.
func (s *Speaker) Say(ctx context.Context, pcm []int16, rate int) error {
	return s.Voice.Say(ctx, pcm, rate)
}

// QuickReply plays the doorbell's recorded message of a number: a login for a token, the play with the
// token, and a logout.
func (s *Speaker) QuickReply(ctx context.Context, number int) error {
	var failed error
	for _, scheme := range s.schemes() {
		token, err := s.login(ctx, scheme)
		var unreached *unreachedError
		if errors.As(err, &unreached) {
			failed = errors.Join(failed, err)
			continue
		}
		if err != nil {
			return err
		}
		s.mu.Lock()
		s.answered = scheme
		s.mu.Unlock()
		played := s.command(ctx, scheme, "QuickReplyPlay", token, map[string]any{"id": number, "channel": 0}, nil)
		_ = s.command(ctx, scheme, "Logout", token, map[string]any{}, nil)
		if played != nil {
			return fmt.Errorf("the doorbell did not play its message %d: %w", number, played)
		}
		return nil
	}
	return fmt.Errorf("the doorbell's API was not reached: %w", failed)
}

// schemes are the schemes to try: the one that answered last first.
func (s *Speaker) schemes() []string {
	s.mu.Lock()
	defer s.mu.Unlock()
	schemes := s.Schemes
	if schemes == nil {
		schemes = []string{"https", "http"}
	}
	if s.answered == "" {
		return schemes
	}
	ordered := []string{s.answered}
	for _, scheme := range schemes {
		if scheme != s.answered {
			ordered = append(ordered, scheme)
		}
	}
	return ordered
}

// login asks the doorbell for a token with the camera's user and password.
func (s *Speaker) login(ctx context.Context, scheme string) (string, error) {
	var value struct {
		Token struct {
			Name string `json:"name"`
		} `json:"Token"`
	}
	param := map[string]any{"User": map[string]any{"Version": "0", "userName": s.Settings.User, "password": s.Settings.Password}}
	if err := s.command(ctx, scheme, "Login", "", param, &value); err != nil {
		return "", err
	}
	if value.Token.Name == "" {
		return "", errors.New("the doorbell gave no token")
	}
	return value.Token.Name, nil
}

// unreachedError is a call that got no answer at all in a scheme, so the next scheme is tried.
type unreachedError struct{ scheme string }

func (e *unreachedError) Error() string { return "no answer over " + e.scheme }

// command sends one command of the doorbell's API, with the token where there is one, and reads its
// value into into. An error names the command and the doorbell's code, and never the address, which
// holds the token, or the password.
func (s *Speaker) command(ctx context.Context, scheme, name, token string, param map[string]any, into any) error {
	host, err := cameras.HostPort(s.Settings.Address, 0)
	if err != nil {
		return err
	}
	hostname, _, _ := net.SplitHostPort(host)
	query := url.Values{"cmd": {name}}
	if token != "" {
		query.Set("token", token)
	}
	address := url.URL{Scheme: scheme, Host: hostname, Path: "/cgi-bin/api.cgi", RawQuery: query.Encode()}
	if strings.Contains(hostname, ":") {
		address.Host = "[" + hostname + "]"
	}
	body, err := json.Marshal([]map[string]any{{"cmd": name, "action": 0, "param": param}})
	if err != nil {
		return fmt.Errorf("writing the doorbell's %s: %w", name, err)
	}
	ctx, cancel := context.WithTimeout(ctx, callTimeout)
	defer cancel()
	request, err := http.NewRequestWithContext(ctx, http.MethodPost, address.String(), bytes.NewReader(body))
	if err != nil {
		return fmt.Errorf("making the doorbell's %s", name)
	}
	request.Header.Set("Content-Type", "application/json")
	response, err := s.client().Do(request)
	if err != nil {
		return &unreachedError{scheme: scheme}
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return fmt.Errorf("the doorbell answered %s with %d", name, response.StatusCode)
	}
	var answers []struct {
		Code  int             `json:"code"`
		Value json.RawMessage `json:"value"`
		Error struct {
			Detail  string `json:"detail"`
			RspCode int    `json:"rspCode"`
		} `json:"error"`
	}
	if err := json.NewDecoder(io.LimitReader(response.Body, 1<<16)).Decode(&answers); err != nil || len(answers) == 0 {
		return fmt.Errorf("the doorbell's answer to %s could not be read", name)
	}
	if answers[0].Code != 0 {
		return fmt.Errorf("the doorbell refused %s with %d", name, answers[0].Error.RspCode)
	}
	if into != nil {
		if err := json.Unmarshal(answers[0].Value, into); err != nil {
			return fmt.Errorf("the doorbell's answer to %s could not be read", name)
		}
	}
	return nil
}

func (s *Speaker) client() *http.Client {
	if s.Client != nil {
		return s.Client
	}
	return &http.Client{
		Timeout:       callTimeout,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		Transport:     &http.Transport{TLSClientConfig: &tls.Config{InsecureSkipVerify: true}, Proxy: nil},
	}
}
