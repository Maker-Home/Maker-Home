package screen

import (
	"encoding/json"
	"fmt"
	"log/slog"
	"slices"

	"makerhome/referenceReader/plugins"
)

// The screen's settings are the words of the waiting screen, used until the server sends one and
// whenever it sends none, whether it draws each answer, its colours, and its panel, which is a block of
// its own with the panel's kind and the panel's own settings:
//
//	{
//	  "kind": "screen",
//	  "heading": "Welcome", "place": "Front Door", "link": "https://example.org",
//	  "note": "Classes", "note2": "Scan for class info", "note3": "and docs",
//	  "showAnswers": false,
//	  "colours": "all",
//	  "panel": {"kind": "inky", "quickDraws": 30, "quietSeconds": 60}
//	}
//
// Link is drawn as a QR code, and the note is up to three lines, each a value of one line. ShowAnswers is for a panel that draws fast, and for a bench. Colours is
// all, to draw in red, black and white, or blackAndWhite, which draws what would be red in black.
func init() { plugins.RegisterOutput("screen", read) }

// A panel is added to the screen the way a plugin is added to the reader: its own folder under
// panels/, which registers it here under its kind, and one line in the list of plugins built in.
var panels = plugins.NewRegistry[ReadPanel]("panel")

// PanelEnv is what the screen hands a panel as the panel is made.
type PanelEnv struct {
	// BlackAndWhite is set when the screen draws without red, so a panel that can draw faster without
	// red does.
	BlackAndWhite bool
	Log           *slog.Logger
}

// MakePanel opens the panel a block of settings names.
type MakePanel func(PanelEnv) (Panel, error)

// ReadPanel reads a panel's block of the settings and checks it. It opens nothing.
type ReadPanel func(plugins.Block) (MakePanel, error)

// RegisterPanel adds a panel under its kind. A panel calls it from its init function.
func RegisterPanel(kind string, read ReadPanel) { panels.Register(kind, read) }

type settings struct {
	Heading     string          `json:"heading"`
	Place       string          `json:"place"`
	Link        string          `json:"link"`
	Note        string          `json:"note"`
	Note2       string          `json:"note2"`
	Note3       string          `json:"note3"`
	ShowAnswers bool            `json:"showAnswers"`
	Colours     string          `json:"colours"`
	Panel       json.RawMessage `json:"panel"`
}

func read(block plugins.Block) (plugins.MakeOutput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Colours != "" && s.Colours != "all" && s.Colours != "blackAndWhite" {
		problems.Add("%q is not a choice of colours: it is all or blackAndWhite", s.Colours)
	}
	makePanel := readPanel(s.Panel, &problems)
	for _, fault := range slices.Concat(panels.Faults(), waitingLayouts.Faults(), answerLayouts.Faults()) {
		problems.Add("%s", fault)
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	words := Words{Heading: s.Heading, Place: s.Place, Link: s.Link, Note: s.Note, Note2: s.Note2, Note3: s.Note3}
	blackAndWhite := s.Colours == "blackAndWhite"
	return func(env plugins.Env) (plugins.Output, error) {
		panel, err := makePanel(PanelEnv{BlackAndWhite: blackAndWhite, Log: env.Log})
		if err != nil {
			return nil, fmt.Errorf("opening the screen's panel: %w", err)
		}
		return &Output{Panel: panel, Words: words, ShowAnswers: s.ShowAnswers, BlackAndWhite: blackAndWhite, Log: env.Log}, nil
	}, nil
}

func readPanel(raw json.RawMessage, problems *plugins.Problems) MakePanel {
	block, err := plugins.ParseBlock(raw)
	if err != nil {
		problems.AddFrom("the panel", err)
		return nil
	}
	read, err := panels.Find(block.Kind)
	if err != nil {
		problems.Add("%v", err)
		return nil
	}
	makePanel, err := read(block)
	if err != nil {
		problems.AddFrom("the panel "+block.Kind, err)
		return nil
	}
	return makePanel
}
