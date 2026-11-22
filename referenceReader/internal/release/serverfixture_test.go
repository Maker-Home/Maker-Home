package release_test

import (
	"bytes"
	"crypto/ed25519"
	"os"
	"path/filepath"
	"testing"

	"makerhome/referenceReader/internal/release"
)

// The server signs the reader's releases, and its tests hold it to the statements in this folder byte
// for byte. The statements are signRelease's own; this test holds the folder to the reader: the public
// key is the one release.key makes, and each statement is what Sign writes and what Read takes.
//
// make.sh in the folder makes its files again from release.key and program. With
// REMAKE_RELEASE_FIXTURE=1 this test writes release.pub before it checks it.
const serverFixture = "../../../server/tests/Fixtures/hardwareRelease"

const remakeFixture = "REMAKE_RELEASE_FIXTURE"

func fixtureFile(t *testing.T, name string) []byte {
	t.Helper()
	data, err := os.ReadFile(filepath.Join(serverFixture, name))
	if err != nil {
		t.Fatal(err)
	}
	return data
}

func TestTheServersFixtureIsSignedWithItsKeyAndReadByTheReader(t *testing.T) {
	private, err := release.PrivateKey(fixtureFile(t, "release.key"))
	if err != nil {
		t.Fatal(err)
	}
	if os.Getenv(remakeFixture) == "1" {
		if err := os.WriteFile(filepath.Join(serverFixture, "release.pub"), release.EncodePublic(private.Public().(ed25519.PublicKey)), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	installed := fixtureFile(t, "release.pub")
	if !bytes.Equal(installed, release.EncodePublic(private.Public().(ed25519.PublicKey))) {
		t.Fatalf("release.pub is not the public half of release.key:\n%s", installed)
	}
	public, err := release.PublicKey(installed)
	if err != nil {
		t.Fatal(err)
	}
	program := fixtureFile(t, "program")
	for _, c := range []struct {
		file, version, backFrom, replaces, refuses string
	}{
		{"forward.statement", "0.4.0", "", "0.3.0", "0.4.0"},
		{"back.statement", "0.3.0", "0.4.0", "0.4.0", "0.5.0"},
	} {
		text := fixtureFile(t, c.file)
		signed, err := release.Sign(bytes.NewReader(program), c.version, c.backFrom, private)
		if err != nil {
			t.Fatal(err)
		}
		if !bytes.Equal(text, signed) {
			t.Errorf("%s is not what Sign writes:\n%s\nSign writes:\n%s", c.file, text, signed)
		}
		s, err := release.Read(text, public)
		if err != nil {
			t.Fatalf("%s: %v", c.file, err)
		}
		if s.Version != c.version || s.BackFrom != c.backFrom {
			t.Errorf("%s names %s back from %q", c.file, s.Version, s.BackFrom)
		}
		if err := s.Matches(bytes.NewReader(program)); err != nil {
			t.Errorf("%s: %v", c.file, err)
		}
		if err := s.Replaces(c.replaces); err != nil {
			t.Errorf("%s does not replace %s: %v", c.file, c.replaces, err)
		}
		if err := s.Replaces(c.refuses); err == nil {
			t.Errorf("%s replaces %s", c.file, c.refuses)
		}
	}
}
