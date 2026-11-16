# Plugins

A plugin connects one type of hardware to the reader. Inputs read credentials, outputs show the person what the reader is doing, and the latch is what gets switched. Each plugin is a folder under `inputs/`, `outputs/` or `latches/`, and it registers itself under its type, the name the settings file calls it by. These are the reader's plugins and have nothing to do with the server's plugins in the rest of MakerHome.

`plugins.go` has the three interfaces and the types they pass around. `block.go` has the helpers for reading a plugin's block of the settings. The loop never knows which plugins are fitted.

## An example: writing the state to a file

Say you want a program on the Pi to know what the reader is doing. Make `outputs/statefile/statefile.go`:

```go
// Package statefile is the output stateFile: it writes the name of each state to a file.
//
//	{"type": "stateFile", "path": "/run/makerhome-reader/state"}
package statefile

import (
	"fmt"
	"os"

	"makerhome/referenceReader/plugins"
)

func init() { plugins.RegisterOutput("stateFile", read) }

type settings struct {
	Path string `json:"path"`
}

// read checks the block and opens nothing. The reader reads every block before it makes any.
func read(block plugins.Block) (plugins.MakeOutput, error) {
	var s settings
	if err := block.Decode(&s); err != nil {
		return nil, err
	}
	var problems plugins.Problems
	if s.Path == "" {
		problems.Add("path is missing: it is the file the state is written to")
	}
	if err := problems.Err(); err != nil {
		return nil, err
	}
	return func(plugins.Env) (plugins.Output, error) { return Output{path: s.Path}, nil }, nil
}

// Output writes the state to one file.
type Output struct{ path string }

// Name names the output in the log.
func (Output) Name() string { return "stateFile" }

// Show writes the state's name, such as ready or refused.
func (o Output) Show(status plugins.Status) error {
	if err := os.WriteFile(o.path, []byte(status.State.String()+"\n"), 0o644); err != nil {
		return fmt.Errorf("writing the state to %s: %w", o.path, err)
	}
	return nil
}
```

Add its line to `builtin/builtin.go`:

```go
	_ "makerhome/referenceReader/plugins/outputs/statefile"
```

Then put it in the settings file's `outputs` list:

```json
{"type": "stateFile", "path": "/run/makerhome-reader/state"}
```

`block.Decode` refuses any word your structure doesn't have, so a misspelled setting is caught when the reader starts. Report every problem with the block through `plugins.Problems` and the reader will list them all at once, along with the problems in every other block. Give `read` a test with a good block and a bad one; the other plugins' tests show how.

An input works the same way with `RegisterInput`: its `Run` sends a `plugins.Event` for each scan and returns when its context ends. A latch uses `RegisterLatch` and must be off as soon as it's made. The screen keeps its own list of panels, and a new panel registers with `screen.RegisterPanel` from a folder under `outputs/screen/panels/`.

## Adding a screen layout

The screen draws each status in a layout, and the server picks the layout by name. To add one, write a function that draws the body under the heading bar and register it from an `init`, in `outputs/screen/` or a folder of its own:

```go
func init() { screen.RegisterLayout("closedToday", closedToday) }

// closedToday shows why the space is closed and when it opens.
func closedToday(page *screen.Page, content screen.Content) {
	y := page.Lines(screen.Bold, content.Text("why"), 1.0/7, 1.0/12, page.Top())
	page.Lines(screen.Regular, content.Text("opens"), 1.0/10, 1.0/15, y+page.Gap())
}
```

The server then sends `{"layout": "closedToday", "values": {"why": "Closed for cleaning", "opens": "Open again at 6 pm"}}` as the hardware's screen in the read of who is calling. Each value is one line, never a list: a layout that shows several lines reads several values, as `welcome` reads `note`, `note2` and `note3`. `RegisterLayout` is for the waiting screen; a layout for an allowed or refused answer uses `RegisterAnswerLayout` and draws `content.Line1` and `content.Line2`. Sizes are a share of the panel's height. Draw in black and only through the page, which keeps text inside the body and never touches the red heading bar, so a change to your layout can still be drawn quickly. A value you weren't sent is blank, and one you don't read is ignored. Add your layout to `everyScreen` in `screen_test.go` and the tests check its colours, its red pixels and that its text never overlaps or runs off.

## What a plugin must never do

A plugin never switches the latch on by itself. Only the loop does that, and only when the server says yes. A plugin never keeps, logs or shows a credential: pass it on exactly as scanned, less its line ending. And it never blocks forever. `Run` must return when its context ends, and `Show` can be slow (the e-paper panel takes half a minute) but must return.

If an output can't be opened, the reader logs it, reports it to the server as a fault, and runs without it. If an input or the latch can't be made, the reader doesn't start.

An output that can show the reader's own one-time code, as the screen can, says so with `ShowsCode() bool` (`plugins.CodeShower`). A reader with none doesn't offer that code. It's still set up by scanning the code the server shows, or with a key loaded by hand.

Keep to pure Go so the reader stays one file built on another machine. Pins and buses are opened through `internal/pins`. A driver for one part belongs to that part's plugin and nobody else imports it. The rest of the rules are in [`../standards.md`](../standards.md).
