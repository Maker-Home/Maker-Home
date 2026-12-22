package core

import (
	"errors"
	"strings"
	"testing"
	"time"

	"makerhome/referenceReader/internal/wifi"
	"makerhome/referenceReader/plugins"
)

// shopWifi is a Wi-Fi code as the Hardware page draws it after a key, with a space in its name.
const shopWifi = "WIFI:T:WPA;S:Shop Net;P:password1;;"

// wifiBench is a key bench that keeps every network handed to root.
func wifiBench(t *testing.T) (*bench, *fakeKeys, *[]wifi.Network) {
	b, taker, _, logged := keyBench(t)
	handed := &[]wifi.Network{}
	b.machine.o.SaveWifi = func(n wifi.Network) error {
		*handed = append(*handed, n)
		return nil
	}
	t.Cleanup(func() {
		if strings.Contains(logged.String(), "password1") {
			t.Fatal("the Wi-Fi password was logged")
		}
	})
	return b, taker, handed
}

func TestAKeyCarriesItsServerAndAWiFiCodeAfterOneSpaceEach(t *testing.T) {
	what, key, server, _, network := readScan(goodKey + " https://members.example.org " + shopWifi)
	if what != aKey || key != goodKey || server != "https://members.example.org" || network != shopWifi {
		t.Fatalf("read %v, server %q, network %q", what, server, network)
	}
	if what, _, server, _, network := readScan(goodKey + " " + shopWifi); what != aKey || server != "" || network != shopWifi {
		t.Fatalf("read %v, server %q, network %q", what, server, network)
	}
	if what, _, _, _, _ := readScan(goodKey + " https://members.example.org " + "NOTWIFI:x"); what != aBadKey {
		t.Fatalf("read %v", what)
	}
}

func TestAReaderBeingSetUpHandsTheNetworkToRootBeforeTheKeyIsChecked(t *testing.T) {
	b, taker, handed := wifiBench(t)
	b.start()
	b.scan(goodKey + " " + benchServer + " " + shopWifi)
	if len(*handed) != 1 || (*handed)[0].SSID != "Shop Net" || len(taker.keys) != 1 || b.state() != plugins.Ready {
		t.Fatalf("handed %d networks, checked %d keys, shown %+v", len(*handed), len(taker.keys), b.last())
	}
}

func TestAKeyWithNoWiFiCodeLeavesTheNetworkAsItIs(t *testing.T) {
	b, taker, handed := wifiBench(t)
	b.start()
	b.scan(goodKey + " " + benchServer)
	if len(*handed) != 0 || len(taker.keys) != 1 {
		t.Fatalf("handed %d networks, checked %d keys", len(*handed), len(taker.keys))
	}
}

func TestOneScanJoinsTheNetworkAndTheKeyIsCheckedAgainOnceItIsUp(t *testing.T) {
	b, taker, handed := wifiBench(t)
	taker.err = errors.New("no route to host")
	b.address = NoNetwork
	b.start()
	b.scan(goodKey + " " + benchServer + " " + shopWifi)
	if line1, _ := b.lines(); len(*handed) != 1 || line1 != "Joining Wi-Fi" || b.state() != plugins.NotSetUp || len(taker.keys) != 1 {
		t.Fatalf("handed %d networks, checked %d keys, shown %+v", len(*handed), len(taker.keys), b.last())
	}
	b.after(JoinRetry)
	if len(taker.keys) != 1 || b.last().Line1 != "Joining Wi-Fi" {
		t.Fatalf("with no address yet the key was checked %d times, shown %+v", len(taker.keys), b.last())
	}
	b.address, taker.err = "192.0.2.9", nil
	b.after(JoinRetry)
	if len(taker.keys) != 2 || b.state() != plugins.Ready || !b.hasKey {
		t.Fatalf("checked %d keys, shown %+v", len(taker.keys), b.last())
	}
	b.after(JoinWait)
	if len(taker.keys) != 2 {
		t.Fatalf("a key taken was checked again: %d", len(taker.keys))
	}
}

func TestANetworkThatNeverComesUpSaysSoAfterTwoMinutes(t *testing.T) {
	b, taker, _ := wifiBench(t)
	taker.err = errors.New("no route to host")
	b.start()
	b.scan(goodKey + " " + benchServer + " " + shopWifi)
	for range int(JoinWait / JoinRetry) {
		b.after(JoinRetry)
	}
	if line1, _ := b.lines(); line1 != "Wi-Fi not joined" || b.state() != plugins.Refused || b.hasKey {
		t.Fatalf("shown %+v", b.last())
	}
	checked := len(taker.keys)
	b.after(time.Minute)
	if len(taker.keys) != checked {
		t.Fatal("the key was checked after the wait ended")
	}
}

func TestARefusalWhileWaitingIsFinalAndAnotherScanEndsTheWait(t *testing.T) {
	b, taker, _ := wifiBench(t)
	taker.err = errors.New("no route to host")
	b.start()
	b.scan(goodKey + " " + benchServer + " " + shopWifi)
	taker.err = ErrKeyRefused
	b.after(JoinRetry)
	if b.last().Line1 != "Key not good" {
		t.Fatalf("shown %+v", b.last())
	}
	b.after(JoinRetry)
	if len(taker.keys) != 2 {
		t.Fatalf("a refused key was checked %d times", len(taker.keys))
	}

	other, otherTaker, _ := wifiBench(t)
	otherTaker.err = errors.New("no route to host")
	other.start()
	other.scan(goodKey + " " + benchServer + " " + shopWifi)
	other.scan("member")
	other.after(JoinRetry)
	if len(otherTaker.keys) != 1 {
		t.Fatalf("the wait went on after another scan: %d checks", len(otherTaker.keys))
	}
}

func TestAWiFiCodeThatCannotBeReadIsRefusedAndTheKeyIsNotChecked(t *testing.T) {
	b, taker, handed := wifiBench(t)
	b.start()
	b.scan(goodKey + " " + benchServer + " WIFI:T:WPA;S:Shop;P:short;;")
	if line1, _ := b.lines(); len(*handed) != 0 || len(taker.keys) != 0 || line1 != "Wi-Fi not read" || b.state() != plugins.Refused {
		t.Fatalf("handed %d networks, checked %d keys, shown %+v", len(*handed), len(taker.keys), b.last())
	}
}

func TestAReaderWhoseKeyWorksTakesNoNetworkAfterTheFirstHour(t *testing.T) {
	b, taker, handed := wifiBench(t)
	b.hasKey = true
	b.start()
	b.scan(goodKey + " " + benchServer + " " + shopWifi)
	if len(*handed) != 0 || len(taker.keys) != 0 || b.last().Line1 != "Set-up is closed" {
		t.Fatalf("handed %d networks, checked %d keys, shown %+v", len(*handed), len(taker.keys), b.last())
	}
}
