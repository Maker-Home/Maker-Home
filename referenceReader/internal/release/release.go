// Package release is what a signed release of the reader is: the program file and a statement about
// it, signed with Ed25519 by whoever holds the release key. The reader, the step that swaps the
// program, the tool that signs and the stand-in server all read statements here.
//
// A statement is a few lines of text, and the signature covers every byte before its last line:
//
//	makerhome-reader release
//	version 0.3.0
//	size 11848235
//	sha256 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08
//	backFrom 0.4.0
//	signature 3q2+7w...
//
// backFrom is there only for a release that is older than one already out: it allows this release to
// replace that one version, and no other. A statement without it never replaces a newer version.
package release

import (
	"bytes"
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"encoding/pem"
	"errors"
	"fmt"
	"io"
	"strconv"
	"strings"
)

// firstLine names what a statement is about, so a statement for something else is never read as one.
const firstLine = "makerhome-reader release"

// Largest is the largest program a statement may name. It keeps a download, and the copy the swap
// makes, from filling the Pi's card.
const Largest = 64 << 20

// Statement is what the release key's holder signed about one program file.
type Statement struct {
	Version string
	Size    int64
	SHA256  [sha256.Size]byte
	// BackFrom is the one newer version this release may replace, and empty for a release that only
	// moves forward.
	BackFrom string
}

// ErrSignature is a statement whose signature the release key did not make.
var ErrSignature = errors.New("its signature does not match the release key")

// body is the signed part of the statement.
func (s Statement) body() []byte {
	var b bytes.Buffer
	fmt.Fprintf(&b, "%s\nversion %s\nsize %d\nsha256 %s\n", firstLine, s.Version, s.Size, hex.EncodeToString(s.SHA256[:]))
	if s.BackFrom != "" {
		fmt.Fprintf(&b, "backFrom %s\n", s.BackFrom)
	}
	return b.Bytes()
}

// Sign writes the statement for a program and signs it.
func Sign(program io.Reader, version, backFrom string, key ed25519.PrivateKey) ([]byte, error) {
	if !Numbered(version) {
		return nil, fmt.Errorf("the version %q is not numbers with dots, such as 0.3.0", version)
	}
	if backFrom != "" && (!Numbered(backFrom) || Compare(backFrom, version) <= 0) {
		return nil, fmt.Errorf("backFrom %q must be a version newer than %s", backFrom, version)
	}
	sum := sha256.New()
	size, err := io.Copy(sum, io.LimitReader(program, Largest+1))
	if err != nil {
		return nil, fmt.Errorf("reading the program: %w", err)
	}
	if size > Largest {
		return nil, fmt.Errorf("the program is larger than %d bytes", Largest)
	}
	s := Statement{Version: version, Size: size, BackFrom: backFrom}
	copy(s.SHA256[:], sum.Sum(nil))
	body := s.body()
	signature := ed25519.Sign(key, body)
	return append(body, []byte("signature "+base64.StdEncoding.EncodeToString(signature)+"\n")...), nil
}

// Read reads a statement and checks its signature against the release key. A statement that is not
// whole, or that the key did not sign, is refused.
func Read(text []byte, key ed25519.PublicKey) (Statement, error) {
	if len(key) != ed25519.PublicKeySize {
		return Statement{}, errors.New("there is no release key to check it with")
	}
	if len(text) > 4096 {
		return Statement{}, errors.New("the statement is too long to be one")
	}
	at := bytes.LastIndex(text, []byte("\nsignature "))
	if at < 0 {
		return Statement{}, errors.New("the statement has no signature: it may have been cut short")
	}
	body, last := text[:at+1], strings.TrimSpace(string(text[at+1:]))
	signature, err := base64.StdEncoding.DecodeString(strings.TrimPrefix(last, "signature "))
	if err != nil || len(signature) != ed25519.SignatureSize {
		return Statement{}, errors.New("the statement's signature cannot be read: it may have been cut short")
	}
	if !ed25519.Verify(key, body, signature) {
		return Statement{}, ErrSignature
	}
	s, err := parse(body)
	if err != nil {
		return Statement{}, err
	}
	if !bytes.Equal(s.body(), body) {
		return Statement{}, errors.New("the statement is not written the one way a statement is")
	}
	return s, nil
}

func parse(body []byte) (Statement, error) {
	lines := strings.Split(strings.TrimSuffix(string(body), "\n"), "\n")
	if len(lines) < 4 || lines[0] != firstLine {
		return Statement{}, errors.New("this is not a statement about a reader's release")
	}
	var s Statement
	for _, line := range lines[1:] {
		word, value, _ := strings.Cut(line, " ")
		switch word {
		case "version":
			s.Version = value
		case "size":
			size, err := strconv.ParseInt(value, 10, 64)
			if err != nil || size <= 0 || size > Largest {
				return Statement{}, fmt.Errorf("the statement's size %q cannot be right", value)
			}
			s.Size = size
		case "sha256":
			sum, err := hex.DecodeString(value)
			if err != nil || len(sum) != sha256.Size {
				return Statement{}, fmt.Errorf("the statement's sha256 %q cannot be read", value)
			}
			copy(s.SHA256[:], sum)
		case "backFrom":
			s.BackFrom = value
		default:
			return Statement{}, fmt.Errorf("the statement has a line it should not: %q", word)
		}
	}
	if !Numbered(s.Version) || (s.BackFrom != "" && !Numbered(s.BackFrom)) {
		return Statement{}, errors.New("the statement's version is not numbers with dots")
	}
	return s, nil
}

// Matches checks that a program is the one the statement names, whole: its length, then its sha256.
func (s Statement) Matches(program io.Reader) error {
	sum := sha256.New()
	size, err := io.Copy(sum, io.LimitReader(program, s.Size+1))
	if err != nil {
		return fmt.Errorf("reading the program: %w", err)
	}
	if size != s.Size {
		return fmt.Errorf("the program is %d bytes and the statement says %d: it was cut short or is another file", size, s.Size)
	}
	if !bytes.Equal(sum.Sum(nil), s.SHA256[:]) {
		return errors.New("the program is not the one the statement names")
	}
	return nil
}

// Replaces says whether this release may replace the version running. A release replaces an older
// version, or a version that is not numbered, such as a build for a bench. It replaces a newer one only
// when its statement names that exact version in backFrom. It never replaces itself.
func (s Statement) Replaces(running string) error {
	switch {
	case !Numbered(running):
		return nil
	case Compare(s.Version, running) > 0:
		return nil
	case Compare(s.Version, running) == 0:
		return fmt.Errorf("%s is the version already running", s.Version)
	case s.BackFrom == running:
		return nil
	}
	return fmt.Errorf("%s is older than %s, and its statement does not allow it to replace %s", s.Version, running, running)
}

// Numbered says whether a version is numbers with dots, such as 0.3.0, at most 32 characters so that
// the User-Agent carries it whole: the only kind that is signed.
func Numbered(version string) bool {
	if version == "" || len(version) > 32 {
		return false
	}
	for _, part := range strings.Split(version, ".") {
		if part == "" || strings.Trim(part, "0123456789") != "" {
			return false
		}
	}
	return true
}

// Compare orders two numbered versions part by part: -1, 0 or 1.
func Compare(a, b string) int {
	as, bs := strings.Split(a, "."), strings.Split(b, ".")
	for i := 0; i < max(len(as), len(bs)); i++ {
		x, y := 0, 0
		if i < len(as) {
			x, _ = strconv.Atoi(as[i])
		}
		if i < len(bs) {
			y, _ = strconv.Atoi(bs[i])
		}
		if x != y {
			if x < y {
				return -1
			}
			return 1
		}
	}
	return 0
}

// The release key's files are PEM. The private key never goes on a reader.
const (
	publicType  = "MAKERHOME READER RELEASE PUBLIC KEY"
	privateType = "MAKERHOME READER RELEASE PRIVATE KEY"
)

// EncodePublic and EncodePrivate write a key as PEM.
func EncodePublic(key ed25519.PublicKey) []byte {
	return pem.EncodeToMemory(&pem.Block{Type: publicType, Bytes: key})
}

func EncodePrivate(key ed25519.PrivateKey) []byte {
	return pem.EncodeToMemory(&pem.Block{Type: privateType, Bytes: key.Seed()})
}

// PublicKey reads the release key's public half.
func PublicKey(text []byte) (ed25519.PublicKey, error) {
	block, _ := pem.Decode(text)
	if block == nil || block.Type != publicType || len(block.Bytes) != ed25519.PublicKeySize {
		return nil, errors.New("this is not a reader release's public key")
	}
	return ed25519.PublicKey(block.Bytes), nil
}

// PrivateKey reads the release key's private half.
func PrivateKey(text []byte) (ed25519.PrivateKey, error) {
	block, _ := pem.Decode(text)
	if block == nil || block.Type != privateType || len(block.Bytes) != ed25519.SeedSize {
		return nil, errors.New("this is not a reader release's private key")
	}
	return ed25519.NewKeyFromSeed(block.Bytes), nil
}
