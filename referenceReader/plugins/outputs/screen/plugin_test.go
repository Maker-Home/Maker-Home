package screen_test

import (
	"encoding/json"
	"image/png"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"makerhome/referenceReader/plugins"
	"makerhome/referenceReader/plugins/outputs/screen"
	_ "makerhome/referenceReader/plugins/outputs/screen/panels/file"
)

func readScreen(t *testing.T, text string) (plugins.MakeOutput, error) {
	t.Helper()
	block, err := plugins.ParseBlock(json.RawMessage(text))
	if err != nil {
		t.Fatal(err)
	}
	read, err := plugins.FindOutput("screen")
	if err != nil {
		t.Fatal(err)
	}
	return read(block)
}

func TestAScreenWithAFilePanelDrawsToTheFile(t *testing.T) {
	path := filepath.Join(t.TempDir(), "screen.png")
	makeOutput, err := readScreen(t, `{"type":"screen","heading":"Welcome","colours":"blackAndWhite","panel":{"type":"file","path":"`+path+`"}}`)
	if err != nil {
		t.Fatal(err)
	}
	output, err := makeOutput(plugins.Env{})
	if err != nil {
		t.Fatal(err)
	}
	if err := output.Show(plugins.Status{State: plugins.Ready}); err != nil {
		t.Fatal(err)
	}
	file, err := os.Open(path)
	if err != nil {
		t.Fatal(err)
	}
	defer file.Close()
	picture, err := png.Decode(file)
	if err != nil {
		t.Fatal(err)
	}
	if size := picture.Bounds().Size(); size.X != 400 || size.Y != 300 {
		t.Fatalf("the picture is %v", size)
	}
}

func TestAScreenRefusesWhatItsPanelRefuses(t *testing.T) {
	for text, want := range map[string]string{
		`{"type":"screen"}`:                                                     "the panel: it is missing",
		`{"type":"screen","panel":{"type":"slate"}}`:                            `"slate" is not a type of panel`,
		`{"type":"screen","panel":{"type":"file"}}`:                             "the panel file: path is missing",
		`{"type":"screen","panel":{"type":"file","path":"p","quickDraws":5}}`:   `the panel file: "quickDraws" is not one of its settings`,
		`{"type":"screen","colours":"grey","panel":{"type":"file","path":"p"}}`: `"grey" is not a choice of colours`,
	} {
		_, err := readScreen(t, text)
		if err == nil || !strings.Contains(err.Error(), want) {
			t.Errorf("%s: got %v, want %q", text, err, want)
		}
	}
}

func TestAPanelIsAddedByRegisteringIt(t *testing.T) {
	screen.RegisterPanel("testSlate", func(plugins.Block) (screen.MakePanel, error) { return nil, nil })
	if _, err := readScreen(t, `{"type":"screen","panel":{"type":"testSlate"}}`); err != nil {
		t.Fatal(err)
	}
}
