package inky

import (
	"time"

	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/outputs/screen"
)

// The panel's settings say how it draws:
//
//	"panel": {"type": "inky", "quickDraws": 30, "quietSeconds": 60, "clearOnReturn": "shake"}
//
// QuickDraws is how many quick draws may follow a full one in a row. A quick draw changes only the
// pixels that change between black and white, with no flash, and leaves a little of the picture before
// it behind, which a full draw clears. A change to red is always drawn in full. Zero or left out draws
// every picture in full. QuietSeconds is, with quick draws, how long the reader must have had no change
// of state before the panel is drawn again in full to clear what quick draws left. Left out, it is 60.
// ClearOnReturn is how a quick draw on the way back from an answer to a screen that lasts clears the
// answer's text: shake, the default, shakes each pixel that turns white before driving it white;
// longer drives it white for longer; twice clears it in one update and draws the screen in a second;
// none draws as any quick draw does. The draw that shows an answer is never slowed.
func init() { screen.RegisterPanel("inky", read) }

type settings struct {
	QuickDraws    int    `json:"quickDraws"`
	QuietSeconds  int    `json:"quietSeconds"`
	ClearOnReturn string `json:"clearOnReturn"`
}

func read(block plugins.Block) (screen.MakePanel, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	if err := s.check(); err != nil {
		return nil, err
	}
	return func(env screen.PanelEnv) (screen.Panel, error) {
		panel, err := Open(Options{BlackAndWhite: env.BlackAndWhite, QuickDraws: s.QuickDraws, Clearing: Clearings[s.ClearOnReturn]})
		if err != nil {
			return nil, err
		}
		return settling{Panel: panel, quiet: time.Duration(s.QuietSeconds) * time.Second}, nil
	}, nil
}

// check refuses settings that would not work, and fills in quietSeconds for a panel with quick draws.
func (s *settings) check() error {
	var problems plugins.Problems
	if s.QuickDraws < 0 {
		problems.Add("quickDraws cannot be below zero")
	}
	if s.QuietSeconds < 0 {
		problems.Add("quietSeconds cannot be below zero")
	}
	if s.QuietSeconds > 0 && s.QuickDraws <= 0 {
		problems.Add("quietSeconds is for a panel with quickDraws")
	}
	if _, ok := Clearings[s.ClearOnReturn]; s.ClearOnReturn != "" && !ok {
		problems.Add("%q is not a way to clear on return: it is shake, longer, twice or none", s.ClearOnReturn)
	}
	if err := problems.Err(); err != nil {
		return err
	}
	if s.QuickDraws > 0 && s.QuietSeconds == 0 {
		s.QuietSeconds = 60
	}
	if s.ClearOnReturn == "" {
		s.ClearOnReturn = "shake"
	}
	return nil
}

// settling is the panel as the screen holds it, with how long the reader must be quiet before the
// screen settles it.
type settling struct {
	*Panel
	quiet time.Duration
}

func (s settling) QuietFor() time.Duration { return s.quiet }
