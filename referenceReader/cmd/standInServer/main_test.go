package main

import (
	"log/slog"
	"strings"
	"testing"
)

func TestTheSceneFlagStartsInThatScene(t *testing.T) {
	run, err := read([]string{"-scene", "laserOutOfService", "-pages", ":8080"})
	if err != nil {
		t.Fatal(err)
	}
	stand, err := run.serve(slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	if playing := stand.Playing(); playing.Name != "laserOutOfService" || playing.OutOfService == "" || !playing.Device {
		t.Fatalf("it plays %+v", playing)
	}
}

func TestTheOtherFlagsStillSayWhatIsPlayedWithNoScene(t *testing.T) {
	run, err := read([]string{"-plays", "device", "-ending", "onOnly", "-seconds", "60", "-outOfService", "Lens cracked"})
	if err != nil {
		t.Fatal(err)
	}
	stand, err := run.serve(slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	playing := stand.Playing()
	if playing.Name != "started" || !playing.Device || playing.OnAndOff || playing.Seconds != 60 || playing.OutOfService != "Lens cracked" || playing.Screen.Layout != "device" {
		t.Fatalf("it plays %+v", playing)
	}
}

func TestASceneAndAFlagThatSaysWhatIsPlayedAreRefusedTogether(t *testing.T) {
	_, err := read([]string{"-scene", "frontDoor", "-plays", "device", "-class"})
	if err == nil || !strings.Contains(err.Error(), "leave out -class -plays") {
		t.Fatalf("answered %v", err)
	}
}

func TestAnUnknownSceneIsRefusedPlainly(t *testing.T) {
	_, err := read([]string{"-scene", "backDoor"})
	if err == nil || !strings.Contains(err.Error(), `there is no scene "backDoor": the scenes are frontDoor, laserFree`) {
		t.Fatalf("answered %v", err)
	}
}
