package plugins

import (
	"log/slog"
	"strings"
	"unicode"
)

// The limits on what the server can send for a screen. What is longer is cut, and what is past a count
// is dropped, so nothing the server sends can make a status large.
const (
	// LongestText is the most characters a line of text keeps.
	LongestText = 200
	// MostValues is the most values a screen keeps.
	MostValues = 16
	// MostLines is the most lines one value keeps.
	MostLines = 8
	// longestName is the most characters a layout's or a value's name may have.
	longestName = 40
	// Plain is the layout a name the screen does not know falls back to.
	Plain = "message"
)

// Value is one named value of a screen. Most values are one line, and a list such as a note is
// several.
type Value struct {
	Name  string
	Lines []string
}

// Screen is a layout named by the server and the values that fill it in. The layouts are the reader's:
// the server sends a name and words and never a picture. A screen is plain text only, and is
// comparable, so a status that has not changed is not shown twice. Its String names the layout alone,
// since the values can name a person or a class, and a log never writes them.
type Screen struct {
	// Layout is the layout's name. It is empty when the server sent no screen.
	Layout string
	// values holds the values in the order they were sent, encoded with separators that Clean removes
	// from every text, so that the screen stays comparable.
	values string
}

const (
	betweenValues = "\x1d"
	afterName     = "\x1f"
	betweenLines  = "\x1e"
)

// NewScreen makes a screen from what the server sent. Every name and text is cleaned and cut to its
// limit. A layout name that is not a plain word becomes the plain layout's, and a value whose name is
// not one, or that has no text, is dropped.
func NewScreen(layout string, values []Value) Screen {
	screen := Screen{Layout: name(layout)}
	if screen.Layout == "" {
		screen.Layout = Plain
	}
	var encoded []string
	seen := map[string]bool{}
	for _, value := range values {
		valueName := name(value.Name)
		if valueName == "" || seen[valueName] || len(encoded) == MostValues {
			continue
		}
		var lines []string
		for _, line := range value.Lines {
			if cleaned := Clean(line); cleaned != "" && len(lines) < MostLines {
				lines = append(lines, cleaned)
			}
		}
		if len(lines) == 0 {
			continue
		}
		seen[valueName] = true
		encoded = append(encoded, valueName+afterName+strings.Join(lines, betweenLines))
	}
	screen.values = strings.Join(encoded, betweenValues)
	return screen
}

// name keeps a name that is letters and digits only, up to its limit, and is empty otherwise.
func name(text string) string {
	if text == "" || len(text) > longestName {
		return ""
	}
	for _, r := range text {
		if r > unicode.MaxASCII || !(unicode.IsLetter(r) || unicode.IsDigit(r)) {
			return ""
		}
	}
	return text
}

// Clean makes text plain: every control or formatting character becomes a space, runs of space become
// one, the ends are trimmed, and what is past LongestText characters is cut.
func Clean(text string) string {
	var b strings.Builder
	count, space := 0, false
	for _, r := range text {
		if unicode.IsControl(r) || unicode.Is(unicode.Cf, r) || unicode.IsSpace(r) || r == unicode.ReplacementChar {
			space = b.Len() > 0
			continue
		}
		if count == LongestText {
			break
		}
		if space {
			if count == LongestText-1 {
				break
			}
			b.WriteByte(' ')
			count++
			space = false
		}
		b.WriteRune(r)
		count++
	}
	return b.String()
}

// IsZero is true for a screen the server did not send.
func (s Screen) IsZero() bool { return s.Layout == "" }

// Values is every value, in the order the server sent them.
func (s Screen) Values() []Value {
	if s.values == "" {
		return nil
	}
	var values []Value
	for _, each := range strings.Split(s.values, betweenValues) {
		valueName, lines, _ := strings.Cut(each, afterName)
		values = append(values, Value{Name: valueName, Lines: strings.Split(lines, betweenLines)})
	}
	return values
}

// Lines is the lines of one value, and nil for a value that was not sent.
func (s Screen) Lines(valueName string) []string {
	for _, value := range s.Values() {
		if value.Name == valueName {
			return value.Lines
		}
	}
	return nil
}

// Text is one value as a line, its lines joined by spaces, and is blank for a value that was not
// sent.
func (s Screen) Text(valueName string) string {
	return strings.Join(s.Lines(valueName), " ")
}

// String names the layout and never the values.
func (s Screen) String() string { return s.Layout }

// LogValue names the layout and never the values.
func (s Screen) LogValue() slog.Value { return slog.StringValue(s.Layout) }
