// The panel bench is a test for real hardware, run by hand at a bench, and never part of the reader. It
// draws a few fixed pictures on the Inky wHAT each way the panel can draw, and prints for each how long
// the panel was busy, from the update command to its busy line dropping, and how long the whole draw
// took. Stop the reader first: it holds the panel's pins.
//
// Each round draws the ready screen in full, then pairs of quick draws: an answer, and the way back to
// the ready screen, cleared the way -clear names. It ends with the ready screen in full again to clear
// what the quick draws left behind. With -clear naming several ways, each round tries each in turn.
// With -colours all the full draws are with red, and the quick draws leave the red at rest; with
// -colours blackAndWhite every draw is black and white.
package main

import (
	"flag"
	"fmt"
	"image"
	"os"
	"strings"
	"time"

	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/outputs/screen"
	"makerhome/referenceReader/plugins/outputs/screen/panels/inky"
)

func main() {
	rounds := flag.Int("rounds", 2, "how many times to draw the whole set")
	pairs := flag.Int("pairs", 2, "how many answers and returns for each way to clear in each round")
	clear := flag.String("clear", "shake,none,longer,twice", "the ways to clear a return, by their names in the settings")
	colours := flag.String("colours", "all", "all, to keep red on the panel, or blackAndWhite")
	pause := flag.Duration("pause", 3*time.Second, "how long to leave each picture before the next")
	flag.Parse()
	if *colours != "all" && *colours != "blackAndWhite" {
		fmt.Fprintln(os.Stderr, "the panel bench failed: -colours is all or blackAndWhite")
		os.Exit(2)
	}
	var clearings []inky.Clearing
	for _, name := range strings.Split(*clear, ",") {
		clearing, ok := inky.Clearings[name]
		if !ok {
			fmt.Fprintf(os.Stderr, "the panel bench failed: %q is not a way to clear\n", name)
			os.Exit(2)
		}
		clearings = append(clearings, clearing)
	}
	if err := run(*rounds, *pairs, clearings, *colours == "blackAndWhite", *pause); err != nil {
		fmt.Fprintln(os.Stderr, "the panel bench failed:", err)
		os.Exit(1)
	}
}

func run(rounds, pairs int, clearings []inky.Clearing, blackAndWhite bool, pause time.Duration) error {
	panel, err := inky.Open(inky.Options{BlackAndWhite: blackAndWhite, QuickDraws: 1000})
	if err != nil {
		return err
	}
	words := screen.Words{Heading: "Welcome to Makerspace", Place: "Front Door", Link: "https://example.org/classes", Note: "Classes", Note2: "Scan for class info", Note3: "and docs"}
	bounds := panel.Bounds()
	render := func(status plugins.Status) image.Image { return screen.Render(bounds, words, status, blackAndWhite) }
	ready := render(plugins.Status{State: plugins.Ready})
	answers := []plugins.Status{
		{State: plugins.Allowed, Line1: "Access granted", Line2: "abcdefghijklmnopqrstuvwxyz0123456"},
		{State: plugins.Refused, Line1: "Access refused", Line2: "refuse-bench-scan"},
	}
	full := inky.WithRed
	if blackAndWhite {
		full = inky.BlackAndWhite
	}
	show := func(round int, what, name string, draw func() (time.Duration, error)) error {
		started := time.Now()
		busy, err := draw()
		if err != nil {
			return fmt.Errorf("round %d, %s %s: %w", round, what, name, err)
		}
		fmt.Printf("%d\t%s\t%s\t%.2f\t%.2f\n", round, what, name, busy.Seconds(), time.Since(started).Seconds())
		time.Sleep(pause)
		return nil
	}
	fmt.Println("round\tdraw\tpicture or clearing\tbusy seconds\twhole draw seconds")
	for round := 1; round <= rounds; round++ {
		if err := show(round, "full", "ready", func() (time.Duration, error) { return panel.DrawWay(ready, full) }); err != nil {
			return err
		}
		for _, clearing := range clearings {
			for i := range pairs {
				answer := render(answers[i%len(answers)])
				if err := show(round, "answer", answers[i%len(answers)].Line1, func() (time.Duration, error) { return panel.DrawWay(answer, inky.Quick) }); err != nil {
					return err
				}
				if err := show(round, "return", clearing.String(), func() (time.Duration, error) { return panel.DrawReturn(ready, clearing) }); err != nil {
					return err
				}
			}
		}
		if err := show(round, "full", "ready", func() (time.Duration, error) { return panel.DrawWay(ready, full) }); err != nil {
			return err
		}
	}
	return nil
}
