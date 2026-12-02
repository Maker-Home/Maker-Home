// Package builtin is the list of the camera types built into the program, one line each. A camera type
// is added by its folder under internal/cameras and one line here: the loop and the settings do not
// change.
package builtin

import (
	// The generic camera type: any RTSP camera.
	_ "makerhome/referenceRTSPBarcodeReader/internal/cameras/rtsp"
	// The Reolink wired Video Doorbell.
	_ "makerhome/referenceRTSPBarcodeReader/internal/cameras/reolinkdoorbell"
)
