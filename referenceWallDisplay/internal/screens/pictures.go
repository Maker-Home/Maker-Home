package screens

import (
	"context"
	"sync"

	"makerhome/referenceWallDisplay/internal/server"
)

// Pictures holds the pictures the page shows, by their id, so each is read from the server once: a
// picture's bytes never change under its id. The loop fills it and the page reads it, each from its own
// goroutine.
type Pictures struct {
	mu   sync.Mutex
	byID map[string]server.Picture
}

// Get is the picture of an id, where it is held.
func (p *Pictures) Get(id string) (server.Picture, bool) {
	p.mu.Lock()
	defer p.mu.Unlock()
	picture, ok := p.byID[id]
	return picture, ok
}

// Fetch holds the picture of each id, reading any it does not hold yet with read, and keeps only these
// ids. An id whose read failed is tried again at the next fetch. It answers which ids it holds.
func (p *Pictures) Fetch(ctx context.Context, ids []string, read func(context.Context, string) (server.Picture, error)) map[string]bool {
	p.mu.Lock()
	held := map[string]server.Picture{}
	var missing []string
	for _, id := range ids {
		if picture, ok := p.byID[id]; ok {
			held[id] = picture
		} else {
			missing = append(missing, id)
		}
	}
	p.mu.Unlock()
	for _, id := range missing {
		if ctx.Err() != nil {
			break
		}
		picture, err := read(ctx, id)
		if err == nil {
			held[id] = picture
		}
	}
	p.mu.Lock()
	p.byID = held
	p.mu.Unlock()
	have := make(map[string]bool, len(held))
	for id := range held {
		have[id] = true
	}
	return have
}

// Clear drops every picture.
func (p *Pictures) Clear() {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.byID = nil
}
