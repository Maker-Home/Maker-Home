package main

import (
	"log/slog"
	"testing"
)

func TestItStartsAtTheFrontDoor(t *testing.T) {
	run, err := read([]string{"-pages", ":8080"})
	if err != nil {
		t.Fatal(err)
	}
	stand, err := run.serve(slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	if stand.Playing().Name != "frontDoor" {
		t.Fatalf("it plays %s", stand.Playing().Name)
	}
}

func TestTheFlagsThatDescribedAScenePieceByPieceAreGone(t *testing.T) {
	for _, gone := range []string{"-scene", "-plays", "-ending", "-seconds", "-class", "-layout", "-value", "-noScreen", "-outOfService", "-refuseCaller", "-expectedEvery"} {
		if _, err := read([]string{gone, "x"}); err == nil {
			t.Errorf("%s is still taken", gone)
		}
	}
}

func TestTheAddressFlagIsAServersAddressAndIsNeverGuessed(t *testing.T) {
	run, err := read(nil)
	if err != nil || run.options.Address != "" {
		t.Fatalf("with no -address: %q, %v", run.options.Address, err)
	}
	run, err = read([]string{"-address", "https://localhost:8443"})
	if err != nil || run.options.Address != "https://localhost:8443" {
		t.Fatalf("with -address: %q, %v", run.options.Address, err)
	}
	for _, bad := range []string{"localhost:8443", "http://localhost:8443", "https://localhost:8443/api"} {
		if _, err := read([]string{"-address", bad}); err == nil {
			t.Errorf("-address %s was taken", bad)
		}
	}
}
