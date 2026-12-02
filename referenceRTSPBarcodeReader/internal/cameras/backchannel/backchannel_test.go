package backchannel

import (
	"context"
	"net"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/bluenviron/gortsplib/v5"
	"github.com/bluenviron/gortsplib/v5/pkg/base"
	"github.com/bluenviron/gortsplib/v5/pkg/description"
	"github.com/bluenviron/gortsplib/v5/pkg/format"

	"makerhome/referenceRTSPBarcodeReader/internal/cameras"
)

// camera is an RTSP server on the loopback address that offers a back channel in one law, as a camera
// does, and keeps what it was asked and what came.
type camera struct {
	server  *gortsplib.Server
	stream  *gortsplib.ServerStream
	mu      sync.Mutex
	require []string
	paths   []string
	inbound uint64
	closed  int
}

func (c *camera) OnDescribe(ctx *gortsplib.ServerHandlerOnDescribeCtx) (*base.Response, *gortsplib.ServerStream, error) {
	c.mu.Lock()
	c.require = append(c.require, strings.Join(ctx.Request.Header["Require"], ","))
	c.paths = append(c.paths, ctx.Path)
	c.mu.Unlock()
	return &base.Response{StatusCode: base.StatusOK}, c.stream, nil
}

func (c *camera) OnSetup(*gortsplib.ServerHandlerOnSetupCtx) (*base.Response, *gortsplib.ServerStream, error) {
	return &base.Response{StatusCode: base.StatusOK}, c.stream, nil
}

func (c *camera) OnPlay(*gortsplib.ServerHandlerOnPlayCtx) (*base.Response, error) {
	return &base.Response{StatusCode: base.StatusOK}, nil
}

func (c *camera) OnSessionClose(ctx *gortsplib.ServerHandlerOnSessionCloseCtx) {
	c.mu.Lock()
	defer c.mu.Unlock()
	c.inbound += ctx.Session.Stats().InboundBytes
	c.closed++
}

// start starts a camera that offers its video and its back channel, in A-law alone, and answers its
// address.
func start(t *testing.T) (*camera, string) {
	t.Helper()
	free, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	address := free.Addr().String()
	_ = free.Close()
	c := &camera{}
	c.server = &gortsplib.Server{Handler: c, RTSPAddress: address}
	if err := c.server.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(c.server.Close)
	aLaw := &format.G711{PayloadTyp: 8, MULaw: false, SampleRate: 8000, ChannelCount: 1}
	video := &format.H264{PayloadTyp: 96, PacketizationMode: 1}
	c.stream = &gortsplib.ServerStream{Server: c.server, Desc: &description.Session{Medias: []*description.Media{
		{Type: description.MediaTypeVideo, Formats: []format.Format{video}},
		{Type: description.MediaTypeAudio, IsBackChannel: true, Formats: []format.Format{aLaw}},
	}}}
	if err := c.stream.Initialize(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(c.stream.Close)
	return c, address
}

func TestTheSoundGoesByTheBackChannelInTheLawTheCameraTakesWhichIsRemembered(t *testing.T) {
	c, address := start(t)
	speaker := &Speaker{Settings: cameras.Settings{Address: address, User: "admin", Password: "camera-password-1"}, DefaultPath: "/live", Prefer: []Law{MuLaw, ALaw}}
	// A fifth of a second: ten packets of 20 ms.
	pcm := make([]int16, 1600)
	if err := speaker.Say(context.Background(), pcm, 8000); err != nil {
		t.Fatal(err)
	}
	if got := speaker.order(); got[0] != ALaw {
		t.Fatalf("the law the camera took was not remembered: %v", got)
	}
	deadline := time.Now().Add(2 * time.Second)
	for {
		c.mu.Lock()
		closed, inbound, require, paths := c.closed, c.inbound, c.require, c.paths
		c.mu.Unlock()
		if closed > 0 || time.Now().After(deadline) {
			if closed == 0 || inbound < 1600 {
				t.Fatalf("the camera's session closed %d times with %d bytes in, want the sound's 1600", closed, inbound)
			}
			for _, asked := range require {
				if asked != "www.onvif.org/ver20/backchannel" {
					t.Fatalf("DESCRIBE required %q", asked)
				}
			}
			if len(paths) != 2 || paths[0] != "live" && paths[0] != "/live" {
				t.Fatalf("described %v: want the path twice, once for each law", paths)
			}
			return
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func TestACameraThatIsNotThereSaysSoWithoutItsPassword(t *testing.T) {
	speaker := &Speaker{Settings: cameras.Settings{Address: "127.0.0.1:1", User: "admin", Password: "camera-password-1"}, DefaultPath: "/live"}
	err := speaker.Say(context.Background(), make([]int16, 160), 8000)
	if err == nil || strings.Contains(err.Error(), "camera-password-1") || strings.Contains(err.Error(), "rtsp://") {
		t.Fatalf("%v", err)
	}
}

func TestAQuickReplyIsNoneOfTheBackChannels(t *testing.T) {
	if err := (&Speaker{}).QuickReply(context.Background(), 1); err != cameras.ErrNoQuickReplies {
		t.Fatalf("%v", err)
	}
}
