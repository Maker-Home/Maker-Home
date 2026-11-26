package wifi

import (
	"slices"
	"testing"
)

func TestAWiFiCodeIsReadWithItsEscapes(t *testing.T) {
	n, err := Parse(`WIFI:T:WPA;S:Shop\;Net\: 2;P:pa\\ss\"word;H:true;;`)
	if err != nil {
		t.Fatal(err)
	}
	if n.SSID != `Shop;Net: 2` || n.Password != `pa\ss"word` || n.Security != WPA || !n.Hidden {
		t.Fatalf("read %+v", n)
	}
}

func TestAnOpenNetworkTakesNoPasswordAndNoTMeansOpen(t *testing.T) {
	for _, code := range []string{"WIFI:T:nopass;S:Guest;;", "WIFI:S:Guest;;"} {
		n, err := Parse(code)
		if err != nil || n.Security != Open || n.Password != "" {
			t.Fatalf("%s: %+v %v", code, n, err)
		}
	}
	if _, err := Parse("WIFI:T:nopass;S:Guest;P:something;;"); err == nil {
		t.Fatal("an open network with a password was taken")
	}
}

func TestACodeThatIsNotWholeOrNotGoodIsRefused(t *testing.T) {
	for _, code := range []string{
		"WIFI:T:WPA;S:Shop;P:password1;",
		"WIFI:T:WPA;S:Shop;P:short;;",
		"WIFI:T:WPA;S:;P:password1;;",
		"WIFI:T:WPA;S:Shop;S:Other;P:password1;;",
		"WIFI:T:WPA2;S:Shop;P:password1;;",
		"WIFI:T:WEP;S:Shop;P:abcd;;",
		"WIFI:T:WPA;S:Sh\nop;P:password1;;",
		"WIFI:T:WPA;S:Shop;P:password1\\",
		"wifi:T:WPA;S:Shop;P:password1;;",
	} {
		if _, err := Parse(code); err == nil {
			t.Fatalf("%q was taken", code)
		}
	}
}

func TestTheFileHandedToRootReadsBackAndRefusesWhatItDoesNotKnow(t *testing.T) {
	n := Network{SSID: "Shop", Security: WPA, Password: "password1"}
	text, err := n.Encode()
	if err != nil {
		t.Fatal(err)
	}
	back, err := Decode(text)
	if err != nil || back != n {
		t.Fatalf("read back %+v %v", back, err)
	}
	if _, err := Decode([]byte(`{"ssid":"Shop","security":"WPA","password":"password1","extra":1}`)); err == nil {
		t.Fatal("a file with a field it does not know was taken")
	}
}

func TestNmcliIsGivenTheProfileTheNameAndThePasswordAsSeparateArguments(t *testing.T) {
	got := Network{SSID: "Shop; rm -rf /", Security: WPA, Password: "pass word$1"}.AddArguments("wlan0")
	want := []string{"connection", "add", "type", "wifi", "con-name", Profile, "ifname", "wlan0", "ssid", "Shop; rm -rf /", "connection.autoconnect", "yes", "wifi-sec.key-mgmt", "wpa-psk", "wifi-sec.psk", "pass word$1"}
	if !slices.Equal(got, want) {
		t.Fatalf("got %q", got)
	}
	open := Network{SSID: "Guest", Security: Open}.AddArguments("")
	if slices.Contains(open, "wifi-sec.key-mgmt") || slices.Contains(open, "ifname") {
		t.Fatalf("an open network got %q", open)
	}
}
