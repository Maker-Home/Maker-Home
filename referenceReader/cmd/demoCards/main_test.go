package main

import (
	"bytes"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"makerhome/referenceReader/internal/standin"
)

func TestTheCardPageInTheRepositoryIsTheOneTheCardsMake(t *testing.T) {
	made, err := cardPage(standin.Cards())
	if err != nil {
		t.Fatal(err)
	}
	again, err := cardPage(standin.Cards())
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.Equal(made, again) {
		t.Fatal("the card page is not the same from one run to the next")
	}
	kept, err := os.ReadFile(filepath.Join("..", "..", "demoCards.pdf"))
	if err != nil || !bytes.Equal(kept, made) {
		t.Fatal("demoCards.pdf is not the page the cards make: make it again with go generate ./internal/standin")
	}
}

func TestTheCardPageIsAPDFWithACodeForEveryCard(t *testing.T) {
	made, err := cardPage(standin.Cards())
	if err != nil {
		t.Fatal(err)
	}
	if !bytes.HasPrefix(made, []byte("%PDF-1.4")) || !bytes.HasSuffix(made, []byte("%%EOF\n")) {
		t.Fatal("the page does not begin and end as a PDF")
	}
	if images := bytes.Count(made, []byte("/Subtype /Image")); images != len(standin.Cards()) {
		t.Fatalf("the page has %d codes for %d cards", images, len(standin.Cards()))
	}
}

func TestACardWithACharacterThePageCannotSetIsRefused(t *testing.T) {
	_, err := cardPage([]standin.Card{{Scan: "member", Label: "A member – any", Group: standin.GroupPeople}})
	if err == nil || !strings.Contains(err.Error(), "ASCII") {
		t.Fatalf("answered %v", err)
	}
}

func TestEveryLineFitsItsCard(t *testing.T) {
	for _, c := range standin.Cards() {
		for _, line := range set(c).lines {
			if width(line.font, line.size, line.text) > inside {
				t.Errorf("%s: %q is wider than its card", c.Scan, line.text)
			}
		}
	}
}
