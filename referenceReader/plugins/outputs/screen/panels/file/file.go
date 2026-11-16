// Package file is the screen's panel file, for working on the layouts with no panel: it writes each
// picture to a PNG file, 400 by 300 like the e-paper panel:
//
//	"panel": {"type": "file", "path": "/tmp/screen.png"}
package file

import (
	"bytes"
	"fmt"
	"image"
	"image/png"
	"os"

	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/outputs/screen"
)

func init() { screen.RegisterPanel("file", read) }

type settings struct {
	Path string `json:"path"`
}

func read(block plugins.Block) (screen.MakePanel, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Path == "" {
		problems.Add("path is missing: it is the file each picture is written to")
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(screen.PanelEnv) (screen.Panel, error) {
		return Panel{Path: s.Path, Size: image.Rect(0, 0, 400, 300)}, nil
	}, nil
}

// Panel writes each picture to one file.
type Panel struct {
	Path string
	Size image.Rectangle
}

// Bounds is the size the pictures are drawn at.
func (p Panel) Bounds() image.Rectangle { return p.Size }

// Draw writes the picture as a PNG, replacing the file in one step.
func (p Panel) Draw(picture image.Image) error {
	var encoded bytes.Buffer
	if err := png.Encode(&encoded, picture); err != nil {
		return fmt.Errorf("encoding the picture: %w", err)
	}
	if err := os.WriteFile(p.Path+".new", encoded.Bytes(), 0o644); err != nil {
		return fmt.Errorf("writing the picture: %w", err)
	}
	if err := os.Rename(p.Path+".new", p.Path); err != nil {
		return fmt.Errorf("replacing the picture: %w", err)
	}
	return nil
}
