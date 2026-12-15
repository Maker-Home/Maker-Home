package main

import (
	"context"
	"log/slog"
	"net"
	"net/http"
	"strings"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/apitest"
	"makerhome/referenceWallDisplay/internal/hooks"
	"makerhome/referenceWallDisplay/internal/screens"
	"makerhome/referenceWallDisplay/internal/server"
)

// hooked runs a display whose heartbeat is ten minutes, so that only a hook brings a change sooner,
// taking hooks on a port of loopback that it reports, against the stand-in, which sends them.
func hooked(t *testing.T, api *apitest.API) *screens.Board {
	t.Helper()
	api.Every = 600
	h := home{fixed: api.URL, state: holding(t, typedKey, "")}
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	t.Cleanup(cancel)
	port := &server.HookPort{Port: listener.Addr().(*net.TCPAddr).Port}
	board := &screens.Board{}
	loop := &screens.Loop{
		Board: board,
		Hooks: takeHooks(ctx, hooks.Limited(listener, 8), h, nil, slog.New(slog.DiscardHandler)),
		Connect: func() (screens.Caller, error) {
			address, key, pin, err := h.current()
			if err != nil {
				return nil, err
			}
			return newClient(address, key, pin, api.Client(), port)
		},
		KeyRefused: func() {},
		Address:    func() string { return "" },
	}
	go loop.Run(ctx)
	waitFor(t, func() bool { return len(api.Sent("/api/v1/hardware/current/health")) > 0 })
	return board
}

// waitFor waits up to five seconds for a condition, well short of the heartbeat.
func waitFor(t *testing.T, done func() bool) {
	t.Helper()
	for deadline := time.Now().Add(5 * time.Second); !done(); {
		if time.Now().After(deadline) {
			t.Fatal("it did not happen before the heartbeat")
		}
		time.Sleep(20 * time.Millisecond)
	}
}

func TestAChangeAtTheStandInReachesTheDisplayByItsHook(t *testing.T) {
	api := apitest.New(typedKey)
	defer api.Close()
	board := hooked(t, api)
	api.Lock()
	api.Layout, api.Names = "whosHere", []string{"Member One"}
	api.Unlock()
	if status, err := api.Tell("screen"); err != nil || status != http.StatusNoContent {
		t.Fatalf("the display answered the hook %d, %v", status, err)
	}
	waitFor(t, func() bool {
		page, _, err := board.Draw()
		return err == nil && strings.Contains(string(page), "Member One")
	})
}

func TestAHookPortThatCannotBeTakenIsAnError(t *testing.T) {
	taken, err := net.Listen("tcp", ":0")
	if err != nil {
		t.Fatal(err)
	}
	defer taken.Close()
	if _, err := listenForHooks(context.Background(), taken.Addr().(*net.TCPAddr).Port, home{state: t.TempDir()}, nil, slog.New(slog.DiscardHandler)); err == nil {
		t.Fatal("a port already taken was taken")
	}
}
