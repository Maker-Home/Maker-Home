package settings_test

import (
	"os"
	"path/filepath"
	"strings"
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
	if s.Server != "" || s.Port != 8480 || s.OrganizationName != "" {
		t.Fatalf("read %+v", s)
	}
}

func TestEverySettingIsRead(t *testing.T) {
	s, err := settings.Read(write(t, `{"server": "https://members.example.org", "port": 9000, "organizationName": "The organization"}`))
	if err != nil {
		t.Fatal(err)
	}
	if s.Server != "https://members.example.org" || s.Port != 9000 || s.OrganizationName != "The organization" {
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
		`{"organizationName": "` + strings.Repeat("a", 101) + `"}`,
		`{"organizationName": "two\nlines"}`,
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
