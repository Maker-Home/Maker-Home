package plugins

import (
	"fmt"
	"slices"
	"strings"
	"sync"
)

// Registry is one list of plugins, each under its kind. R is what a plugin registers: the function
// that reads its block of the settings. The reader keeps one Registry for each of inputs, outputs and
// latches, and a plugin can keep one of its own, as the screen does for its panels.
type Registry[R any] struct {
	what string

	mu     sync.Mutex
	reads  map[string]R
	twice  map[string]bool
	faults []string
}

// NewRegistry makes an empty list. What names what is in it, such as "input", in what it reports.
func NewRegistry[R any](what string) *Registry[R] {
	return &Registry[R]{what: what, reads: map[string]R{}, twice: map[string]bool{}}
}

// Register adds a plugin under its kind. It is called from a plugin's init function, where nothing can
// be returned, so a mistake is kept and reported by Find and Faults: the reader then does not start.
func (r *Registry[R]) Register(kind string, read R) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if kind == "" {
		r.faults = append(r.faults, fmt.Sprintf("a plugin was registered with no kind, as a kind of %s", r.what))
		return
	}
	if _, taken := r.reads[kind]; taken {
		r.twice[kind] = true
		r.faults = append(r.faults, fmt.Sprintf("two plugins are registered as the %s %q", r.what, kind))
		return
	}
	r.reads[kind] = read
}

// Find finds the plugin of a kind. A kind that is not known is refused with the kinds that are.
func (r *Registry[R]) Find(kind string) (R, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	var none R
	if r.twice[kind] {
		return none, fmt.Errorf("two plugins are registered as the %s %q, and the reader cannot tell which is meant", r.what, kind)
	}
	read, ok := r.reads[kind]
	if !ok {
		return none, fmt.Errorf("%q is not a kind of %s: the kinds are %s", kind, r.what, strings.Join(r.kinds(), ", "))
	}
	return read, nil
}

// Kinds is every kind registered, in order.
func (r *Registry[R]) Kinds() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return r.kinds()
}

func (r *Registry[R]) kinds() []string {
	kinds := make([]string, 0, len(r.reads))
	for kind := range r.reads {
		kinds = append(kinds, kind)
	}
	slices.Sort(kinds)
	return kinds
}

// Faults is every mistake made in registering.
func (r *Registry[R]) Faults() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return slices.Clone(r.faults)
}
