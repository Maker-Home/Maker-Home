package reolinkdoorbell

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/http/httptest"
	"net/url"
	"strconv"
	"strings"
	"sync"
	"testing"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
)

// doorbell is a stand-in for the doorbell's API: it takes the one user and password, gives a token, and
// keeps each command it was sent.
type doorbell struct {
	mu       sync.Mutex
	commands []string
	played   []float64
}

func (d *doorbell) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	body, _ := io.ReadAll(r.Body)
	var sent []struct {
		Cmd   string         `json:"cmd"`
		Param map[string]any `json:"param"`
	}
	_ = json.Unmarshal(body, &sent)
	d.mu.Lock()
	defer d.mu.Unlock()
	name := r.URL.Query().Get("cmd")
	d.commands = append(d.commands, name)
	refuse := func(code int) {
		_, _ = w.Write([]byte(`[{"cmd":"` + name + `","code":1,"error":{"detail":"refused","rspCode":` + strconv.Itoa(code) + `}}]`))
	}
	switch {
	case r.URL.Path != "/cgi-bin/api.cgi" || len(sent) != 1 || sent[0].Cmd != name:
		refuse(-1)
	case name == "Login":
		user, _ := sent[0].Param["User"].(map[string]any)
		if user["userName"] != "admin" || user["password"] != "camera-password-1" {
			refuse(-7)
			return
		}
		_, _ = w.Write([]byte(`[{"cmd":"Login","code":0,"value":{"Token":{"leaseTime":3600,"name":"tok3n"}}}]`))
	case r.URL.Query().Get("token") != "tok3n":
		refuse(-6)
	case name == "QuickReplyPlay":
		id, _ := sent[0].Param["id"].(float64)
		d.played = append(d.played, id)
		_, _ = w.Write([]byte(`[{"cmd":"QuickReplyPlay","code":0,"value":{"rspCode":200}}]`))
	default:
		_, _ = w.Write([]byte(`[{"cmd":"` + name + `","code":0,"value":{"rspCode":200}}]`))
	}
}

func TestAQuickReplyLogsInPlaysItsNumberAndLogsOut(t *testing.T) {
	bell := &doorbell{}
	server := httptest.NewTLSServer(bell)
	defer server.Close()
	speaker := speakerAt(server, &Speaker{Settings: cameras.Settings{User: "admin", Password: "camera-password-1"}, Schemes: []string{"https"}})
	if err := speaker.QuickReply(context.Background(), 3); err != nil {
		t.Fatal(err)
	}
	bell.mu.Lock()
	defer bell.mu.Unlock()
	if strings.Join(bell.commands, ",") != "Login,QuickReplyPlay,Logout" || len(bell.played) != 1 || bell.played[0] != 3 {
		t.Fatalf("sent %v, played %v", bell.commands, bell.played)
	}
}

func TestAWrongPasswordIsRefusedAndSaysNoPassword(t *testing.T) {
	server := httptest.NewTLSServer(&doorbell{})
	defer server.Close()
	speaker := speakerAt(server, &Speaker{Settings: cameras.Settings{User: "admin", Password: "wrong-password-2"}, Schemes: []string{"https"}})
	err := speaker.QuickReply(context.Background(), 1)
	if err == nil || !strings.Contains(err.Error(), "-7") || strings.Contains(err.Error(), "wrong-password-2") {
		t.Fatalf("%v", err)
	}
}

func TestADoorbellThatDoesNotAnswerHTTPSIsCalledOverHTTPAndThatIsRemembered(t *testing.T) {
	bell := &doorbell{}
	server := httptest.NewServer(bell)
	defer server.Close()
	speaker := speakerAt(server, &Speaker{Settings: cameras.Settings{User: "admin", Password: "camera-password-1"}})
	if err := speaker.QuickReply(context.Background(), 2); err != nil {
		t.Fatal(err)
	}
	if got := speaker.schemes(); got[0] != "http" {
		t.Fatalf("the scheme that answered was not remembered: %v", got)
	}
}

// speakerAt points a speaker at a stand-in by a transport that sends every call to it, since the
// doorbell's API is at its host's usual port.
func speakerAt(server *httptest.Server, speaker *Speaker) *Speaker {
	address, _ := url.Parse(server.URL)
	speaker.Settings.Address = "doorbell.lan"
	transport := server.Client().Transport.(*http.Transport).Clone()
	// As the doorbell's own client, its certificate, made for no name, is not checked.
	transport.TLSClientConfig = &tls.Config{InsecureSkipVerify: true}
	dial := transport.DialContext
	if dial == nil {
		dial = (&net.Dialer{}).DialContext
	}
	plain := address.Scheme == "http"
	transport.DialContext = func(ctx context.Context, network, _ string) (net.Conn, error) {
		return dial(ctx, network, address.Host)
	}
	if plain {
		// A plain stand-in answers no TLS: a call over https fails as a doorbell without HTTPS does.
		transport.DialTLSContext = func(ctx context.Context, network, _ string) (net.Conn, error) {
			return nil, &net.OpError{Op: "dial", Net: network, Err: io.EOF}
		}
	}
	speaker.Client = &http.Client{Transport: transport}
	return speaker
}
