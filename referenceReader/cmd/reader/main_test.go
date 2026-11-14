package main

import (
	"errors"
	"os"
	"path/filepath"
	"testing"

	"makerhome/referenceReader/internal/core"
)

func TestTheKeyLoadedByHandComesFirstAndARefusedKeyIsPassedOver(t *testing.T) {
	folder := t.TempDir()
	byHand, saved := filepath.Join(folder, "etc", "key"), filepath.Join(folder, "state", "key")
	k := &keys{files: []string{byHand, saved}, saved: saved}
	if _, err := k.current(); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with no key: %v", err)
	}
	if err := k.save("from-a-code"); err != nil {
		t.Fatal(err)
	}
	info, err := os.Stat(saved)
	if err != nil || info.Mode().Perm() != 0o400 {
		t.Fatalf("the saved key's mode is %v: %v", info.Mode(), err)
	}
	if key, _ := k.current(); key != "from-a-code" {
		t.Fatalf("the saved key was not found: %q", key)
	}
	if err := os.MkdirAll(filepath.Dir(byHand), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(byHand, []byte("by-hand\n"), 0o400); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(); key != "by-hand" {
		t.Fatalf("the key loaded by hand did not come first: %q", key)
	}
	k.refused()
	if key, _ := k.current(); key != "from-a-code" {
		t.Fatalf("a refused key loaded by hand was given again: %q", key)
	}
	k.refused()
	if _, err := os.Stat(saved); err == nil {
		t.Fatal("a refused saved key was kept")
	}
	if _, err := k.current(); !errors.Is(err, core.ErrNoKey) {
		t.Fatalf("with both keys refused: %v", err)
	}
	if err := k.save("a-second-code"); err != nil {
		t.Fatal(err)
	}
	if key, _ := k.current(); key != "a-second-code" {
		t.Fatalf("a new saved key over a refused one: %q", key)
	}
}
