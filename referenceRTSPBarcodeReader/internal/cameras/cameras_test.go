package cameras

import (
	"testing"
)

func TestTheStreamsAddressCarriesThePortAndTheEscapedPassword(t *testing.T) {
	cases := map[string]struct {
		settings Settings
		want     string
	}{
		"the usual port and path": {Settings{Address: "192.0.2.40", User: "admin", Password: "p@ss:word/1"}, "rtsp://admin:p%40ss%3Aword%2F1@192.0.2.40:554/usual"},
		"a port and a path":       {Settings{Address: "doorbell.lan:8554", StreamPath: "/live/1"}, "rtsp://doorbell.lan:8554/live/1"},
		"an IPv6 address":         {Settings{Address: "fd00::40"}, "rtsp://[fd00::40]:554/usual"},
	}
	for name, c := range cases {
		got, err := StreamURL(c.settings, "/usual")
		if err != nil || got.String() != c.want {
			t.Errorf("%s: %v %v, want %s", name, got, err, c.want)
		}
	}
	for name, settings := range map[string]Settings{
		"no address":       {},
		"a port too high":  {Address: "doorbell.lan:70000"},
		"a path with no /": {Address: "doorbell.lan", StreamPath: "live"},
		"a path with a ?":  {Address: "doorbell.lan", StreamPath: "/live?x=1"},
	} {
		if _, err := StreamURL(settings, "/usual"); err == nil {
			t.Errorf("%s: taken", name)
		}
	}
}
