package screens

import (
	"context"
	"testing"
	"time"

	"makerhome/referenceWallDisplay/internal/server"
)

func TestALoopThatMakesNoProgressInTwiceItsPaceIsStuck(t *testing.T) {
	h := NewHealth()
	h.pace(30 * time.Second)
	if h.Stuck(time.Now().Add(59 * time.Second)) {
		t.Fatal("stuck within twice its pace")
	}
	if !h.Stuck(time.Now().Add(61 * time.Second)) {
		t.Fatal("not stuck after twice its pace")
	}
}

func TestEachStepIsProgressAndARateLimitsWaitIsNoStall(t *testing.T) {
	h := NewHealth()
	h.last = time.Now().Add(-time.Hour)
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()
	l := &Loop{Board: &Board{}, Health: h, Connect: func() (Caller, error) { return nil, server.ErrNoKey }}
	go l.Run(ctx)
	deadline := time.Now().Add(2 * time.Second)
	for h.Stuck(time.Now()) {
		if time.Now().After(deadline) {
			t.Fatal("a step was no progress")
		}
		time.Sleep(10 * time.Millisecond)
	}
	h.mu.Lock()
	every := h.every
	h.mu.Unlock()
	if every != FirstPace {
		t.Fatalf("the pace is %v, want the first pace", every)
	}
}
