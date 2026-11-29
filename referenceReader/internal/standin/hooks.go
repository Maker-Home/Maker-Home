package standin

import (
	"bytes"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"net"
	"net/http"
	"strconv"
	"time"

	"makerhome/referenceReader/internal/hooks"
	"makerhome/referenceReader/internal/paths"
)

// hookTimeout is how long the stand-in waits for a reader to take its hook, as the server's three seconds.
const hookTimeout = 3 * time.Second

// hookClient posts the stand-in's hooks: plain HTTP to a reader on the bench, no redirect followed.
var hookClient = &http.Client{Timeout: hookTimeout, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}

// tell posts a signed hardware.changed to every reader that reported a port, as the server does when what
// a reader's state read says changes (docs/design.md HW-7): to the address it called from and the port it
// reported, signed with the secret worked out from the key it calls with. Nothing is sent where the
// stand-in's options hold hooks back, which shows a change arriving by the heartbeat alone. Each is posted
// once, apart from the caller, and a reader that does not take it is logged and no more.
func (s *Server) tell(changed ...string) {
	if s.o.NoHooks {
		return
	}
	s.mu.Lock()
	type target struct{ name, address, secret string }
	var targets []target
	for _, reader := range s.readers {
		if reader.hookPort > 0 && reader.secret != "" {
			targets = append(targets, target{reader.name, "http://" + net.JoinHostPort(reader.address, strconv.Itoa(reader.hookPort)) + paths.Hook, reader.secret})
		}
	}
	now := s.o.Now().UTC()
	s.mu.Unlock()
	if changed == nil {
		changed = []string{}
	}
	id := make([]byte, 11)
	_, _ = rand.Read(id)
	body, _ := json.Marshal(map[string]any{
		"id": hex.EncodeToString(id), "name": "hardware.changed", "version": 1, "happenedAt": now.Format(time.RFC3339Nano),
		"ids": map[string]string{"hardwareId": "hw_standIn"}, "changedFields": changed, "facts": nil,
	})
	timestamp := now.Format(hooks.TimestampFormat)
	for _, to := range targets {
		go func() {
			request, err := http.NewRequest(http.MethodPost, to.address, bytes.NewReader(body))
			if err != nil {
				return
			}
			request.Header.Set("Content-Type", "application/json")
			request.Header.Set(hooks.TimestampHeader, timestamp)
			request.Header.Set(hooks.SignatureHeader, hooks.Sign(to.secret, timestamp, body))
			response, err := hookClient.Do(request)
			if err != nil {
				s.o.Log.Info("a reader did not take the stand-in's hook", "reader", to.name, "error", err)
				return
			}
			_ = response.Body.Close()
			s.o.Log.Info("the stand-in told a reader of a change", "reader", to.name, "status", response.StatusCode)
		}()
	}
}
