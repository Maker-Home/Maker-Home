package release

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"strings"
	"testing"
)

func keys(t *testing.T) (ed25519.PublicKey, ed25519.PrivateKey) {
	t.Helper()
	public, private, err := ed25519.GenerateKey(rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	return public, private
}

func TestASignedStatementIsReadAndNamesItsProgramWhole(t *testing.T) {
	public, private := keys(t)
	program := []byte("the program")
	text, err := Sign(bytes.NewReader(program), "0.3.0", "", private)
	if err != nil {
		t.Fatal(err)
	}
	s, err := Read(text, public)
	if err != nil || s.Version != "0.3.0" || s.Size != int64(len(program)) {
		t.Fatalf("%+v %v", s, err)
	}
	if err := s.Matches(bytes.NewReader(program)); err != nil {
		t.Fatal(err)
	}
	if err := s.Matches(bytes.NewReader(program[:5])); err == nil || !strings.Contains(err.Error(), "cut short") {
		t.Fatalf("a program cut short was taken: %v", err)
	}
	if err := s.Matches(bytes.NewReader([]byte("the progrAm"))); err == nil {
		t.Fatal("another program of the same length was taken")
	}
}

func TestAStatementTheKeyDidNotSignOrThatWasChangedIsRefused(t *testing.T) {
	public, private := keys(t)
	_, other := keys(t)
	text, _ := Sign(strings.NewReader("p"), "0.3.0", "", private)
	if _, err := Read(text, public); err != nil {
		t.Fatal(err)
	}
	signedByOther, _ := Sign(strings.NewReader("p"), "0.3.0", "", other)
	if _, err := Read(signedByOther, public); !errors.Is(err, ErrSignature) {
		t.Fatalf("another key's statement: %v", err)
	}
	changed := bytes.Replace(text, []byte("version 0.3.0"), []byte("version 0.9.0"), 1)
	if _, err := Read(changed, public); !errors.Is(err, ErrSignature) {
		t.Fatalf("a changed version: %v", err)
	}
	if _, err := Read(text[:len(text)-20], public); err == nil {
		t.Fatal("a statement cut short was read")
	}
	if _, err := Read(nil, public); err == nil {
		t.Fatal("nothing was read as a statement")
	}
}

func TestAnOlderReleaseReplacesOnlyTheOneVersionItsStatementNames(t *testing.T) {
	for _, c := range []struct {
		version, backFrom, running string
		replaces                   bool
	}{
		{"0.3.0", "", "0.2.9", true},
		{"0.10.0", "", "0.9.0", true},
		{"0.3.0", "", "dev", true},
		{"0.3.0", "", "0.3.0", false},
		{"0.3.0", "", "0.4.0", false},
		{"0.3.0", "0.4.0", "0.4.0", true},
		{"0.3.0", "0.4.0", "0.5.0", false},
	} {
		s := Statement{Version: c.version, BackFrom: c.backFrom}
		if err := s.Replaces(c.running); (err == nil) != c.replaces {
			t.Errorf("%s back from %q over %s: %v", c.version, c.backFrom, c.running, err)
		}
	}
}

func TestOnlyANumberedVersionIsSignedAndBackFromMustBeNewer(t *testing.T) {
	_, private := keys(t)
	for _, version := range []string{"dev", "e3ff466e", "1..2", "", "v1.2"} {
		if _, err := Sign(strings.NewReader("p"), version, "", private); err == nil {
			t.Errorf("%q was signed", version)
		}
	}
	if _, err := Sign(strings.NewReader("p"), "0.3.0", "0.2.0", private); err == nil {
		t.Error("a backFrom older than the release was signed")
	}
}

func TestTheKeysFilesAreReadBack(t *testing.T) {
	public, private := keys(t)
	readPublic, err := PublicKey(EncodePublic(public))
	if err != nil || !readPublic.Equal(public) {
		t.Fatal(err)
	}
	readPrivate, err := PrivateKey(EncodePrivate(private))
	if err != nil || !readPrivate.Equal(private) {
		t.Fatal(err)
	}
	if _, err := PublicKey(EncodePrivate(private)); err == nil {
		t.Fatal("a private key was read as the public one")
	}
}
