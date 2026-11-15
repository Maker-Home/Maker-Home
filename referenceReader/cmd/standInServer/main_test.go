package main

import (
	"log/slog"
	"strings"
	"testing"
)

func TestItStartsAtTheFrontDoorWithNoDemonstration(t *testing.T) {
	run, err := read([]string{"-pages", ":8080"})
	if err != nil {
		t.Fatal(err)
	}
	stand, err := run.serve(slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	if named, _ := stand.Demonstrating(); stand.Playing().Name != "frontDoor" || named != "" {
		t.Fatalf("it plays %s and names %q", stand.Playing().Name, named)
	}
}

func TestTheDemonstrationFlagStartsInThatDemonstration(t *testing.T) {
	run, err := read([]string{"-demonstration", "laserFree"})
	if err != nil {
		t.Fatal(err)
	}
	stand, err := run.serve(slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	if named, ends := stand.Demonstrating(); named != "laserFree" || ends.IsZero() {
		t.Fatalf("it names %q until %v", named, ends)
	}
}

func TestAnUnknownDemonstrationIsRefusedPlainly(t *testing.T) {
	_, err := read([]string{"-demonstration", "backDoor"})
	if err == nil || !strings.Contains(err.Error(), `there is no demonstration "backDoor": the demonstrations are frontDoor, laserFree`) {
		t.Fatalf("answered %v", err)
	}
}

func TestTheFlagsThatDescribedAScenePieceByPieceAreGone(t *testing.T) {
	for _, gone := range []string{"-scene", "-plays", "-ending", "-seconds", "-class", "-layout", "-value", "-noScreen", "-outOfService", "-refuseCaller", "-expectedEvery"} {
		if _, err := read([]string{gone, "x"}); err == nil {
			t.Errorf("%s is still taken", gone)
		}
	}
}
