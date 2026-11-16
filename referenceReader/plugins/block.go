package plugins

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
)

// Block is one plugin's block of the settings file: a JSON object with its type and the plugin's own
// settings beside it, such as {"type": "pin", "pin": "GPIO6"}.
type Block struct {
	Type string
	// rest is the block without its type, which is the plugin's alone.
	rest []byte
}

// ParseBlock reads a block's type and keeps the rest for its plugin.
//
// A settings file written before the word was type names it kind, and is still read: type is read
// first, and kind where type is absent. A block that gives both, with different values, is refused.
func ParseBlock(raw json.RawMessage) (Block, error) {
	if len(bytes.TrimSpace(raw)) == 0 || bytes.Equal(bytes.TrimSpace(raw), []byte("null")) {
		return Block{}, errors.New("it is missing")
	}
	var fields map[string]json.RawMessage
	if err := json.Unmarshal(raw, &fields); err != nil {
		return Block{}, fmt.Errorf("it is not an object with a type: %w", err)
	}
	named, err := typeOf(fields)
	if err != nil {
		return Block{}, err
	}
	delete(fields, "type")
	delete(fields, "kind")
	rest, err := json.Marshal(fields)
	if err != nil {
		return Block{}, fmt.Errorf("keeping its settings: %w", err)
	}
	return Block{Type: named, rest: rest}, nil
}

// typeOf reads the type a block names, under type or, from a file written before, under kind.
func typeOf(fields map[string]json.RawMessage) (string, error) {
	typed, hasType, err := nameUnder(fields, "type")
	if err != nil {
		return "", err
	}
	kind, hasKind, err := nameUnder(fields, "kind")
	if err != nil {
		return "", err
	}
	switch {
	case hasType && hasKind && typed != kind:
		return "", fmt.Errorf("it gives %q as its type and %q as its kind: give its type alone", typed, kind)
	case hasType:
		return typed, nil
	case hasKind:
		return kind, nil
	}
	return "", errors.New("it has no type")
}

// nameUnder reads the name a block gives under one word, and says whether it gives one at all.
func nameUnder(fields map[string]json.RawMessage, word string) (string, bool, error) {
	raw, given := fields[word]
	if !given {
		return "", false, nil
	}
	var name string
	if err := json.Unmarshal(raw, &name); err != nil || name == "" {
		return "", true, fmt.Errorf("its %s is not a name", word)
	}
	return name, true, nil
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
