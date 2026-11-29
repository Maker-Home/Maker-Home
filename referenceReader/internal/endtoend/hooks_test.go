package endtoend

import (
	"context"
	"log/slog"
	"net"
	"testing"
	"time"

	"makerhome/referenceReader/internal/accesscheck"
	"makerhome/referenceReader/internal/core"
	"makerhome/referenceReader/internal/hooks"
	"makerhome/referenceReader/internal/standin"
	"makerhome/referenceReader/plugins"
)

// hooked starts a reader whose heartbeat is a minute, so that only a hook brings a change sooner, taking
// hooks on a port of loopback that it reports, against a stand-in that posts them or holds them back.
// more changes the reader's options further.
func hooked(t *testing.T, o standin.Options, more ...func(*rig, *core.Options)) *rig {
	t.Helper()
	const key = "benchKey"
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	port := listener.Addr().(*net.TCPAddr).Port
	heard := make(chan struct{}, 1)
	server := hooks.Server(&hooks.Handler{
		Keys: &hooks.Keyed{Key: func() (string, bool) { return key, true }},
		Heard: func() {
			select {
			case heard <- struct{}{}:
			default:
			}
		},
		Log: slog.New(slog.DiscardHandler),
	})
	go func() { _ = server.Serve(hooks.Limited(listener, 8)) }()
	t.Cleanup(func() { _ = server.Shutdown(context.Background()) })
	slow := func(r *rig, options *core.Options) {
		options.Heartbeat = time.Minute
		options.Hooks = heard
		options.Connect = func() (core.Checker, error) {
			client, err := accesscheck.New(r.web.URL, key, "", "endToEnd", r.web.Client())
			if err != nil {
				return nil, err
			}
			return client.Hooking(&accesscheck.HookPort{Port: port}), nil
		}
	}
	return start(t, o, key, "", append([]func(*rig, *core.Options){slow}, more...)...)
}

func TestAChangeAtTheStandInReachesTheReaderByItsHook(t *testing.T) {
	r := hooked(t, standin.Options{})
	r.waitForState(plugins.Ready)
	if err := r.stand.Play(unlockedScene); err != nil {
		t.Fatal(err)
	}
	began := time.Now()
	r.unlockedNow()
	if took := time.Since(began); took > 10*time.Second {
		t.Fatalf("the change took %v, as long as a heartbeat", took)
	}
}

func TestWithHooksHeldBackAChangeWaitsForTheHeartbeat(t *testing.T) {
	r := hooked(t, standin.Options{NoHooks: true})
	r.waitForState(plugins.Ready)
	if err := r.stand.Play(unlockedScene); err != nil {
		t.Fatal(err)
	}
	time.Sleep(2 * time.Second)
	if r.latch.IsOn() || r.output.last().State == plugins.Unlocked {
		t.Fatal("a change arrived with no hook and before the heartbeat")
	}
}
