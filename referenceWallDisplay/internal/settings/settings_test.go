package settings_test

import (
	"os"
	"path/filepath"
	"testing"

	"makerhome/referenceWallDisplay/internal/settings"
)

func write(t *testing.T, text string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "settings.json")
	if err := os.WriteFile(path, []byte(text), 0o600); err != nil {
		t.Fatal(err)
	}
	return path
}

func TestEmptySettingsTakeTheDefaults(t *testing.T) {
	s, err := settings.Read(write(t, "{}"))
	if err != nil {
		t.Fatal(err)
	}
	if s.Server != "" || s.Port != 8480 || s.HookPort != 8437 || s.Site != "" {
		t.Fatalf("read %+v", s)
	}
}

func TestEverySettingIsRead(t *testing.T) {
	s, err := settings.Read(write(t, `{"server": "https://members.example.org", "port": 9000, "hookPort": 9001, "site": "https://www.example.org/"}`))
	if err != nil {
		t.Fatal(err)
	}
	if s.Server != "https://members.example.org" || s.Port != 9000 || s.HookPort != 9001 || s.Site != "https://www.example.org" {
		t.Fatalf("read %+v", s)
	}
}

func TestSettingsThatWouldNotWorkAreRefused(t *testing.T) {
	for _, text := range []string{
		``,
		`{"sever": "https://members.example.org"}`,
		`{"server": "http://members.example.org"}`,
		`{"server": "https://members.example.org/path"}`,
		`{"port": 0}`,
		`{"port": 65536}`,
		`{"port": "8480"}`,
		`{"hookPort": 1023}`,
		`{"hookPort": 65536}`,
		`{"port": 9000, "hookPort": 9000}`,
		`{"site": "www.example.org"}`,
		`{"site": "http://www.example.org"}`,
		`{"site": "https://www.example.org/hardware"}`,
		`{"site": "https://someone@www.example.org"}`,
		`{"organizationName": "The organization"}`,
		`{} {}`,
	} {
		if _, err := settings.Read(write(t, text)); err == nil {
			t.Errorf("took %q", text)
		}
	}
	if _, err := settings.Read(filepath.Join(t.TempDir(), "missing.json")); err == nil {
		t.Error("took a settings file that is not there")
	}
}

func TestHookPortZeroIsNone(t *testing.T) {
	s, err := settings.Read(write(t, `{"hookPort": 0}`))
	if err != nil || s.HookPort != 0 {
		t.Fatalf("read %+v, %v", s, err)
	}
}

func TestTheServersFingerprintMayBeFixedBesideItAsSixtyFourHexadecimalCharacters(t *testing.T) {
	const pin = "0123456789ABCDEF0123456789abcdef0123456789abcdef0123456789abcdef"
	s, err := settings.Read(write(t, `{"server":"https://192.0.2.1","serverCertificateFingerprint":"`+pin+`"}`))
	if err != nil || s.ServerCertificateFingerprint != "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef" {
		t.Fatalf("a fingerprint beside the server: %q, %v", s.ServerCertificateFingerprint, err)
	}
	for _, text := range []string{
		`{"server":"https://192.0.2.1","serverCertificateFingerprint":"` + pin[2:] + `"}`,
		`{"serverCertificateFingerprint":"` + pin + `"}`,
	} {
		if _, err := settings.Read(write(t, text)); err == nil {
			t.Errorf("settings of %d characters were read", len(text))
		}
	}
}
