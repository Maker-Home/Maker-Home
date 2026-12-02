# Sources

What the camera barcode reader is built on, outside the project: where each comes from, its version, and the parts used. No manual is copied here. "To confirm" marks what only a bench with the real camera can show.

## Reolink camera HTTP API
- Source: Reolink's "Camera HTTP API User Guide", from Reolink's support site. Version: the guide's latest edition. To confirm: that the edition matches the doorbell's firmware.
- Used: the request form `POST /cgi-bin/api.cgi?cmd=<command>&token=<token>` with a body of `[{"cmd", "action", "param"}]`, and the answer `[{"cmd", "code", "value"}]` or `[{"cmd", "code", "error": {"detail", "rspCode"}}]`. The commands are `Login` (param `User`: `Version`, `userName`, `password`, answered with `value.Token.name`), `Logout`, and `QuickReplyPlay` (param `id`, `channel`).
- To confirm: that `QuickReplyPlay` is in the guide's edition and answers on the doorbell's firmware; that it takes `channel`; whether the doorbell answers HTTPS, HTTP or both; and its sub stream path, `/h264Preview_01_sub`, and main, `/h264Preview_01_main`.

## ONVIF audio backchannel
- Source: the ONVIF Streaming Specification, from onvif.org, its section on the audio backchannel. Version: 2.x and later. To confirm: the section's number in the edition read.
- Used: `Require: www.onvif.org/ver20/backchannel` on DESCRIBE; the back channel is the media marked `a=sendonly` in the camera's SDP; the client SETUPs that track and PLAYs, then sends RTP to the camera.
- To confirm: that the doorbell accepts a second session carrying only the back channel beside the stream's, and which of PCMA and PCMU it takes.

## gortsplib
- Source: github.com/bluenviron/gortsplib, module `v5`, version v5.7.1, as `go.mod` pins it.
- Used: `Client` with `RequestBackChannels` and `Protocol` TCP; `Describe`, `Setup`, `Play`, `WritePacketRTP` and `Close`; `description.Media.IsBackChannel`; `format.G711` and its `CreateEncoder`; the example `examples/client-play-backchannel`. A back channel is marked only where the SDP also has a media that is not one, as `description.Session.Unmarshal2` does.

## gozxing
- Source: github.com/makiuchi-d/gozxing, version v0.1.1, as `go.mod` pins it.
- Used: the readers `qrcode`, `datamatrix` and `aztec`, over `NewPlanarYUVLuminanceSource` and `NewHybridBinarizer`, with no hints. The library has no reader for PDF417. Its Data Matrix detector looks out from the middle of the image.

## ffmpeg
- Source: the ffmpeg documentation, ffmpeg.org: "FFmpeg Formats Documentation", section RTSP (demuxer), and "ffprobe Documentation". Version: the one the host's packages install. To confirm: the host's version.
- Used: `-rtsp_transport tcp`; `-an`; the filter `fps=4,format=gray`; `-f rawvideo pipe:1`; `-nostdin`; `-loglevel error`. ffprobe: `-v error -select_streams v:0 -show_entries stream=width,height -of csv=p=0`.
- To confirm: that the doorbell's stream is read over TCP with the user and password in the address.

## espeak-ng
- Source: the espeak-ng documentation, github.com/espeak-ng/espeak-ng, `docs/guide.md`. Version: the one the host's packages install.
- Used: `-w <file>` writes the words as a WAV file of 16-bit PCM, mono. To confirm: its rate on the host, which the program reads from the file whatever it is.

## WAV and G.711
- WAV: the RIFF WAVE form: a `RIFF` header with `WAVE`, a `fmt ` chunk (format tag 1 for PCM, or 0xFFFE extensible; channels; sample rate; bits per sample), and a `data` chunk; chunks padded to an even length. Source: Microsoft's "Multimedia Programming Interface and Data Specifications 1.0" and its `WAVEFORMATEXTENSIBLE` documentation.
- G.711: ITU-T Recommendation G.711, "Pulse code modulation (PCM) of voice frequencies", from itu.int. Used: mu-law with bias 0x84 and clip 32635, each code inverted; A-law with each code XORed with 0x55; 8 kHz, a byte a sample. RTP payload types 0 (PCMU) and 8 (PCMA), and 20 ms a packet, from RFC 3551 sections 4.5.14 and 6.
