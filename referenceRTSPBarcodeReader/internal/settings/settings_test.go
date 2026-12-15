package settings

import (
	"os"
	"path/filepath"
	"slices"
	"testing"
)

func write(t *testing.T, text string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "settings.json")
	if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestEmptySettingsTakeEveryDefault(t *testing.T) {
	s, err := Read(write(t, "{}"))
	if err != nil {
		t.Fatal(err)
	}
	if s.Server != "" || s.HookPort != DefaultHookPort || !slices.Equal(s.SpeechCommand, DefaultSpeechCommand) || s.FFmpeg != "ffmpeg" || s.FFprobe != "ffprobe" {
		t.Fatalf("defaults %+v", s)
	}
}

func TestEverySettingIsRead(t *testing.T) {
	s, err := Read(write(t, `{"server": "https://members.example.org:8443", "hookPort": 0, "speechCommand": ["/usr/bin/say-it", "--out", "{wav}", "--", "{text}"], "ffmpeg": "/opt/ffmpeg/bin/ffmpeg", "ffprobe": "/opt/ffmpeg/bin/ffprobe"}`))
	if err != nil {
		t.Fatal(err)
	}
	if s.Server != "https://members.example.org:8443" || s.HookPort != 0 || s.SpeechCommand[0] != "/usr/bin/say-it" || s.FFmpeg != "/opt/ffmpeg/bin/ffmpeg" || s.FFprobe != "/opt/ffmpeg/bin/ffprobe" {
		t.Fatalf("read %+v", s)
	}
}

func TestSettingsThatWouldNotWorkAreRefused(t *testing.T) {
	for name, text := range map[string]string{
		"an unknown word":                `{"camera": "door"}`,
		"a server not https":             `{"server": "http://members.example.org"}`,
		"a hook port too low":            `{"hookPort": 80}`,
		"a speech command with no words": `{"speechCommand": ["espeak-ng", "-w", "{wav}"]}`,
		"a speech command twice {text}":  `{"speechCommand": ["espeak-ng", "{wav}", "{text}", "{text}"]}`,
		"a placeholder for the program":  `{"speechCommand": ["{text}", "{wav}", "-x"]}`,
		"a placeholder inside a word":    `{"speechCommand": ["espeak-ng", "-w{wav}", "{text}"]}`,
		"a program with a space":         `{"ffmpeg": " ffmpeg"}`,
		"more after the settings":        `{} {}`,
	} {
		if _, err := Read(write(t, text)); err == nil {
			t.Errorf("%s: taken", name)
		}
	}
}

func TestTheServersFingerprintMayBeFixedBesideItAsSixtyFourHexadecimalCharacters(t *testing.T) {
	const pin = "0123456789ABCDEF0123456789abcdef0123456789abcdef0123456789abcdef"
	s, err := Read(write(t, `{"server":"https://192.0.2.1","serverCertificateFingerprint":"`+pin+`"}`))
	if err != nil || s.ServerCertificateFingerprint != "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef" {
		t.Fatalf("a fingerprint beside the server: %q, %v", s.ServerCertificateFingerprint, err)
	}
	for _, text := range []string{
		`{"server":"https://192.0.2.1","serverCertificateFingerprint":"` + pin[2:] + `"}`,
		`{"serverCertificateFingerprint":"` + pin + `"}`,
	} {
		if _, err := Read(write(t, text)); err == nil {
			t.Errorf("settings of %d characters were read", len(text))
		}
	}
}
