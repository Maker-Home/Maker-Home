// Package builtin is the list of the plugins built into the reader. Each line brings in one plugin,
// which registers itself under its type as the reader starts. To add a plugin, write its folder under
// plugins/ and add its line here.
package builtin

import (
	_ "makerhome/referenceReader/plugins/inputs/donebutton"
	_ "makerhome/referenceReader/plugins/inputs/keyboardscanner"
	_ "makerhome/referenceReader/plugins/inputs/serialscanner"
	_ "makerhome/referenceReader/plugins/inputs/typedlines"
	_ "makerhome/referenceReader/plugins/inputs/wiegand"
	_ "makerhome/referenceReader/plugins/latches/pin"
	_ "makerhome/referenceReader/plugins/latches/standin"
	_ "makerhome/referenceReader/plugins/outputs/log"
	_ "makerhome/referenceReader/plugins/outputs/pin"
	_ "makerhome/referenceReader/plugins/outputs/screen"
	_ "makerhome/referenceReader/plugins/outputs/screen/panels/file"
	_ "makerhome/referenceReader/plugins/outputs/screen/panels/inky"
)
