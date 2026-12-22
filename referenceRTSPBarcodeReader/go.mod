module makerhome/referenceRTSPBarcodeReader

go 1.26.0

toolchain go1.27.5

require (
	// An RTSP client in pure Go that speaks the ONVIF audio backchannel, to speak through a camera.
	github.com/bluenviron/gortsplib/v5 v5.7.1
	// 2D barcode decoding in pure Go, to read a badge or a class pass in a camera's frame.
	github.com/makiuchi-d/gozxing v0.1.1
)

require (
	github.com/bluenviron/mediacommon/v2 v2.10.1 // indirect
	github.com/google/uuid v1.6.0 // indirect
	github.com/gorilla/websocket v1.5.3 // indirect
	github.com/pion/logging v0.2.4 // indirect
	github.com/pion/randutil v0.1.0 // indirect
	github.com/pion/rtcp v1.2.20 // indirect
	github.com/pion/rtp v1.10.6 // indirect
	github.com/pion/sdp/v3 v3.0.20 // indirect
	github.com/pion/srtp/v3 v3.1.3 // indirect
	github.com/pion/transport/v5 v5.1.1 // indirect
	golang.org/x/net v0.63.0 // indirect
	golang.org/x/sys v0.50.0 // indirect
	golang.org/x/text v0.44.0 // indirect
	golang.org/x/xerrors v0.0.0-20200804184101-5ec99f83aff1 // indirect
)
