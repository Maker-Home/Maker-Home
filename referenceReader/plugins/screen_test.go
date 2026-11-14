package plugins

import (
	"bytes"
	"fmt"
	"log/slog"
	"strings"
	"testing"
	"unicode/utf8"
)

func TestTextIsCleanedOfControlCharactersAndCut(t *testing.T) {
	for in, want := range map[string]string{
		"Laser\x00 Basics":         "Laser Basics",
		"  two\n\tlines\r\n ":      "two lines",
		"\x1b[31mred\x1b[0m":       "[31mred [0m",
		"right‮to left":            "right to left",
		"​zero width":              "zero width",
		"plain words":              "plain words",
		"bad \xff byte":            "bad byte",
		strings.Repeat("a", 500):   strings.Repeat("a", LongestText),
		strings.Repeat("ab ", 200): strings.TrimSpace(strings.Repeat("ab ", 200)[:LongestText]),
	} {
		got := Clean(in)
		if got != want {
			t.Errorf("Clean(%q) = %q, want %q", in, got, want)
		}
		if utf8.RuneCountInString(got) > LongestText {
			t.Errorf("Clean(%q) is %d long", in, utf8.RuneCountInString(got))
		}
	}
}

func TestAScreenKeepsItsValuesInOrderWithinItsLimits(t *testing.T) {
	var values []Value
	for i := range MostValues + 5 {
		values = append(values, Value{Name: fmt.Sprintf("v%d", i), Lines: []string{"one", "", "two\x00"}})
	}
	values = append([]Value{{Name: "bad name", Lines: []string{"x"}}, {Name: "empty", Lines: []string{" "}}, {Name: "v0", Lines: []string{"first"}}}, values...)
	screen := NewScreen("welcome", values)
	got := screen.Values()
	if len(got) != MostValues || got[0].Name != "v0" || got[0].Lines[0] != "first" || got[1].Name != "v1" {
		t.Fatalf("kept %v", got)
	}
	if screen.Text("v1") != "one two" || screen.Text("missing") != "" || screen.Lines("missing") != nil {
		t.Fatalf("text %q", screen.Text("v1"))
	}
	long := NewScreen("welcome", []Value{{Name: "note", Lines: strings.Split(strings.Repeat("x,", 30), ",")}})
	if len(long.Lines("note")) != MostLines {
		t.Fatalf("a list kept %d lines", len(long.Lines("note")))
	}
}

func TestALayoutNameThatIsNotAPlainWordBecomesThePlainLayout(t *testing.T) {
	for _, layout := range []string{"", "../etc", "two words", "ünicode", strings.Repeat("x", 41)} {
		if got := NewScreen(layout, nil).Layout; got != Plain {
			t.Errorf("%q became %q", layout, got)
		}
	}
	if got := NewScreen("classInSession", nil).Layout; got != "classInSession" {
		t.Fatalf("got %q", got)
	}
}

func TestAScreenIsComparableAndNeverPrintsItsValues(t *testing.T) {
	a := NewScreen("welcome", []Value{{Name: "title", Lines: []string{"Sam R."}}})
	b := NewScreen("welcome", []Value{{Name: "title", Lines: []string{"Sam R."}}})
	if a != b || (Status{Screen: a}) != (Status{Screen: b}) {
		t.Fatal("two screens with the same values differ")
	}
	var logged bytes.Buffer
	slog.New(slog.NewTextHandler(&logged, nil)).Info("state", "screen", a)
	for _, printed := range []string{fmt.Sprint(a), fmt.Sprintf("%+v", Status{Screen: a}), logged.String()} {
		if strings.Contains(printed, "Sam") {
			t.Fatalf("a value was printed: %s", printed)
		}
	}
}
