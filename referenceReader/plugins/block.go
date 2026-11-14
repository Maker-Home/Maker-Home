package plugins

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
)

// Block is one plugin's block of the settings file: a JSON object with its kind and the plugin's own
// settings beside it, such as {"kind": "pin", "pin": "GPIO6"}.
type Block struct {
	Kind string
	// rest is the block without its kind, which is the plugin's alone.
	rest []byte
}

// ParseBlock reads a block's kind and keeps the rest for its plugin.
func ParseBlock(raw json.RawMessage) (Block, error) {
	if len(bytes.TrimSpace(raw)) == 0 || bytes.Equal(bytes.TrimSpace(raw), []byte("null")) {
		return Block{}, errors.New("it is missing")
	}
	var fields map[string]json.RawMessage
	if err := json.Unmarshal(raw, &fields); err != nil {
		return Block{}, fmt.Errorf("it is not an object with a kind: %w", err)
	}
	var kind string
	if err := json.Unmarshal(fields["kind"], &kind); err != nil || kind == "" {
		return Block{}, errors.New("it has no kind")
	}
	delete(fields, "kind")
	rest, err := json.Marshal(fields)
	if err != nil {
		return Block{}, fmt.Errorf("keeping its settings: %w", err)
	}
	return Block{Kind: kind, rest: rest}, nil
}

// Decode reads the block's settings into the plugin's own structure. A word the structure does not
// have is refused, so that a setting spelled wrongly is never taken for one left out. A plugin with
// no settings decodes into an empty structure.
func (b Block) Decode(into any) error {
	rest := b.rest
	if rest == nil {
		rest = []byte("{}")
	}
	decoder := json.NewDecoder(bytes.NewReader(rest))
	decoder.DisallowUnknownFields()
	err := decoder.Decode(into)
	if err == nil {
		return nil
	}
	if name, ok := strings.CutPrefix(err.Error(), "json: unknown field "); ok {
		return fmt.Errorf("%s is not one of its settings", name)
	}
	return fmt.Errorf("reading its settings: %w", err)
}

// Problems gathers what is wrong with a block, so that all of it is reported at once. As an error it is
// every problem, each in plain words.
type Problems []string

// Add notes one problem.
func (p *Problems) Add(format string, args ...any) {
	*p = append(*p, fmt.Sprintf(format, args...))
}

// AddFrom notes every problem in an error, each after the words that say where it is, such as "the
// panel inky". An error that is not Problems is one problem.
func (p *Problems) AddFrom(where string, err error) {
	var each Problems
	if !errors.As(err, &each) {
		each = Problems{err.Error()}
	}
	for _, problem := range each {
		*p = append(*p, where+": "+problem)
	}
}

// Err is nil when there is no problem, and otherwise the problems as an error.
func (p Problems) Err() error {
	if len(p) == 0 {
		return nil
	}
	return p
}

func (p Problems) Error() string { return strings.Join(p, "; ") }
