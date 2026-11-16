package plugins

import (
	"fmt"
	"slices"
	"strings"
	"sync"
)

// Registry is one list of plugins, each under its type. R is what a plugin registers: the function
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

// Register adds a plugin under its type. It is called from a plugin's init function, where nothing can
// be returned, so a mistake is kept and reported by Find and Faults: the reader then does not start.
func (r *Registry[R]) Register(name string, read R) {
	r.mu.Lock()
	defer r.mu.Unlock()
	if name == "" {
		r.faults = append(r.faults, fmt.Sprintf("a plugin was registered with no type, as a type of %s", r.what))
		return
	}
	if _, taken := r.reads[name]; taken {
		r.twice[name] = true
		r.faults = append(r.faults, fmt.Sprintf("two plugins are registered as the %s %q", r.what, name))
		return
	}
	r.reads[name] = read
}

// Find finds the plugin of a type. A type that is not known is refused with the types that are.
func (r *Registry[R]) Find(name string) (R, error) {
	r.mu.Lock()
	defer r.mu.Unlock()
	var none R
	if r.twice[name] {
		return none, fmt.Errorf("two plugins are registered as the %s %q, and the reader cannot tell which is meant", r.what, name)
	}
	read, ok := r.reads[name]
	if !ok {
		return none, fmt.Errorf("%q is not a type of %s: the types are %s", name, r.what, strings.Join(r.types(), ", "))
	}
	return read, nil
}

// Types is every type registered, in order.
func (r *Registry[R]) Types() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return r.types()
}

func (r *Registry[R]) types() []string {
	types := make([]string, 0, len(r.reads))
	for name := range r.reads {
		types = append(types, name)
	}
	slices.Sort(types)
	return types
}

// Faults is every mistake made in registering.
func (r *Registry[R]) Faults() []string {
	r.mu.Lock()
	defer r.mu.Unlock()
	return slices.Clone(r.faults)
}
