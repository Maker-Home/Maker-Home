package standin

import (
	"encoding/json"
	"testing"

	"makerhome/referenceReader/plugins"
)

func TestTheStandInIsOffWhenMadeAndRecordsEachChange(t *testing.T) {
	block, err := plugins.ParseBlock(json.RawMessage(`{"type":"standIn"}`))
	if err != nil {
		t.Fatal(err)
	}
	makeLatch, err := read(block)
	if err != nil {
		t.Fatal(err)
	}
	made, err := makeLatch(plugins.Env{})
	if err != nil {
		t.Fatal(err)
	}
	latch := made.(*Latch)
	if latch.IsOn() {
		t.Fatal("the latch was on when made")
	}
	if err := latch.Set(true); err != nil || !latch.IsOn() {
		t.Fatalf("on %v, err %v", latch.IsOn(), err)
	}
}
