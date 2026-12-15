# The reference camera barcode reader: standards

How the reference camera barcode reader is written. It is a Go program, as the reference reader and the wall display are, and `referenceReader/standards.md` holds here section by section. This file names what does not apply and states only what differs. `docs/design.md` HW-18 says what the camera barcode reader must do.

## What holds as the reader's
- **What still comes from the project**, **Go**, **Logging** and the rules under **Tests** that are not about hardware hold as written, with "the camera barcode reader" for "the reader".
- **Setting up with the server's key** holds as `referenceWallDisplay/standards.md` has it for the display, with these changes:
  - The program serves any number of cameras, each a piece of hardware with its own key. `rtspBarcodeReader -setUp`, run as the service account, takes one key at a time, the key alone, or the key, one space and the server's address and, where the server's certificate is self-signed, one more space and its fingerprint, typed on standard input, quietly, never an argument.
  - The key typed is checked first with `GET /api/v1/integrationKeys/current`, since the answer names the hardware it is for. It is saved on a 200 as `keys/<hardware id>`, mode 0400. An id that is not 1 to 64 letters and digits is refused as a key that cannot be served, so no answer of the server names a file of its choosing.
  - Where that hardware already has a key, the key held is then checked. One that works is kept and the key typed is not saved; one that cannot reach its server is kept and nothing changes; one the server refuses is replaced.
  - The first key names the program's server, where its settings fix none, with the fingerprint typed with it, which every camera's calls then pin. A key for another server, or for the same address with another fingerprint, is refused until a reset.
- **What is kept** holds, on the server host, in the service account's own folders and with the program's own name: the program runs as that account's user service, its settings are `~/.config/makerhome-rtsp-barcode-reader/settings.json`, and the keys and the server set-up learned, with the fingerprint it is pinned by after one space, are in `~/.local/state/makerhome-rtsp-barcode-reader`. The settings hold nothing about a camera: its type, address, user, password, door and words are its hardware's settings on the server (`docs/design.md` HW-17), read with its own key at each heartbeat and held in memory alone.
- **The server's refusals** hold for the calls the camera barcode reader makes. A 401, or hardware revoked or retired, ends that camera's loop and removes its key, where the file still holds it. The program looks in its folder every 10 seconds, so a camera set up again starts by itself.
- **Hearing the server's hook** holds as `referenceWallDisplay/standards.md` has it, with these changes:
  - One port serves every camera. A hook passes where it is signed with the secret of any key the program holds. The body is never read, so a hook that passes makes every camera read its state.
  - Each camera names the port in its own health report, and the server's refusal of the port is that camera's alone.
  - `internal/hooks` is a copy of the wall display's, with the camera's words and the secrets of several keys. The modules share no code, so a change to how a hook is checked is made in all three.

## The loop
- Each camera has a loop of its own, which shares nothing with another's. One camera's fault never stops another.
- The state is read at once, then every half of the key's pace and never more often than every 10 seconds, and a second after a hook at most. The health report is sent after each read, and whenever a fault begins or clears.
- A change of the camera's type, address, user, password, stream path, `framesPerSecond` or `decodeFrames` opens the stream again. A change of the door, the open time or the words applies to the next code.
- A frame is read whole for a QR code, a Data Matrix or an Aztec code, with the library's ordinary pass. Data Matrix is found only near the middle of the frame, as the library's detector looks from there out.
- The repeat rules are the reader's, with one change. The same badge is sent once in 20 seconds whatever is read between. Any other code read again within 10 seconds of its last read is ignored, and each read moves those 10 seconds on, since a camera reads a code held up to it several times a second for as long as it is held. The 20 and 10 seconds are constants in `internal/decode`, not settings.
- Only a 200 from the access check whose `allowed` is true opens the door: `POST /api/v1/hardware/{door}/unlock` with the settings' `openSeconds`, held to 5 to 60, and 10 where it is empty. A camera with no door opens nothing. A check that fails in any way opens nothing and is answered as a refusal.
- A camera out of service is still watched, so its stream's faults are still seen, and nothing it reads is checked.
- The answer is spoken after the door is opened, by the setting for it: nothing, a quick reply by its number, or words. One answer waiting to be spoken is replaced by a newer one.
- The faults are `streamLost`, `noAddress` and `cameraTypeUnknown` of the part `stream`, `speechFailed` of `speech`, and `doorNotOpened` of `door`, with the server's code. A stream that cannot be opened, or is lost, or gives no frame for 10 seconds, is opened again after 5 seconds, doubling to 30, and the fault clears with the next frame.

## From power on
- The service is `Type=notify`. The program reads its settings, opens the hook's listener, starts a loop for each camera whose key it holds, and only then tells the service manager it is ready, once, over the socket `NOTIFY_SOCKET` names.
- The program's own watchdog acts first. At each look for keys, every 10 seconds, a camera's loop that has made no progress within twice its key's pace is restarted by the program: its context ends, which kills its children, it has 10 seconds to end, and a new loop starts from its key file. That is logged with the camera's id, and the new loop reports the fault `loopRestarted` of the part `loop` in its next health report, which clears it. A state read the loop takes, a try to open its stream and a frame are each progress, so a camera whose stream is down, a fault it is handling, is not restarted.
- The service manager's watchdog is second. The program tells it that it is alive every third of the watchdog's time, from `WATCHDOG_USEC`, 30 seconds in the unit, while a loop is restarted too, and withholds it only while it is not well: the hook's listener, where it was opened, stopped serving; its own look for keys not made within three of its 10 seconds; or a loop that did not end in time when it was restarted, which is left as it is and not started again. Becoming unwell and well again is logged once each.
- A program that says nothing for 30 seconds is killed, at once where it does not die within 10 seconds, and started again 5 seconds later, however often (`Restart=always`, `StartLimitIntervalSec=0`). Where nothing names a socket, as in a test, nothing is sent.
- A child that outlives its context is killed, and one whose output a child of its own holds open is let go after 2 seconds more (`WaitDelay`), and a stream's reader closes that output itself, so a hung ffmpeg, ffprobe or speech command never holds a loop.

## Camera types
- A camera type is a folder under `internal/cameras` that registers a profile under the name the setting `cameraType` uses, and one line in `internal/cameras/builtin`. The loop and the settings do not change. Nothing outside a profile names a camera's maker.
- The generic type, `rtsp`, reads any RTSP camera and speaks by the ONVIF audio backchannel. `reolinkDoorbell` reads the Reolink wired Video Doorbell, plays its quick replies by its HTTP API and speaks as the generic type does.
- A profile's speaker is made once for each camera's settings, and keeps what the camera took: the G.711 law of its back channel, and whether its API answered over HTTPS.
- The doorbell's API is called over HTTPS where it answers and plain HTTP where it does not, both on the building's network. Its certificate is its own and is not checked.

## Child processes
- The program is pure Go. It runs two kinds of host program as children, never through a shell: ffprobe and ffmpeg, to read video, and the speech command. ffmpeg, ffprobe and `espeak-ng` are host packages, installed by `etc/install.sh`.
- ffprobe gives the size of the stream's first video, and ffmpeg grayscale frames, whole, over TCP. Two settings of the camera's hardware shape the decoding, so a tweak never needs a change of code: `framesPerSecond`, 1 to 10, is the fps filter's rate, 4 where it is empty or out of bounds; `decodeFrames` `keyFramesOnly` gives ffmpeg `-skip_frame nokey` before the input, so it decodes the key frames alone, and drops the fps filter, so each key frame is read as it comes. `all`, or empty, decodes every frame. A child is given the stream's address with the camera's user and password in it, since that is how ffmpeg takes them. What a child says on its error output is logged only as its last line, with every RTSP address and the password taken out.
- The speech command is the settings' `speechCommand`, with `{wav}` and `{text}` each one whole argument. The words are one line, cut at 200 characters, and words that begin with a dash are given after a space. It has 10 seconds. Its WAV, 16-bit PCM, is made 8 kHz mono, and encoded as G.711 mu-law or A-law in `internal/speech`. Words already spoken are kept as sound, four at most.

## What is kept on the host
- The keys, each in its own file, mode 0400, owned by the program's user. Never in the settings file, on the command line, in a log or in the repository.
- The camera's password is in memory alone. The log never holds a credential, a code read, a key, a password, a token of the doorbell's API, or an address that holds one.

## Sources
- As the reader's rule has it for an off-the-shelf part, what the program relies on from a camera's maker, a standard or a library is understood from its own documentation first. [`docs/README.md`](docs/README.md) names each source, its version and the parts used, and marks what is to confirm at a bench.

## Go
- One module, rooted at `referenceRTSPBarcodeReader/`, built for Linux on the server host. It shares no code with the reader or the wall display.
- Its dependencies, each with its reason: `github.com/makiuchi-d/gozxing`, to decode 2D codes in pure Go; `github.com/bluenviron/gortsplib/v5`, an RTSP client in pure Go that speaks the ONVIF audio backchannel. Nothing else.

## Layout

| Path | What it holds |
|---|---|
| `cmd/rtspBarcodeReader/` | The program: it reads the settings, takes the hook, and runs a loop for each camera whose key is in its folder. `-setUp` takes a key from standard input, `-reset` clears every key and the server set-up learned |
| `internal/server/` | The one caller of the API: the state read with the camera's settings, the access check, the unlock, and the health report that names the hook's port |
| `internal/hooks/` | The server's hook: the secret worked out from each key, the check of a signature and its time, and the port it is taken at |
| `internal/cameras/` | What a camera type is: a stream of frames, a speaker, a profile, and the list they register in. One folder for each type, and `backchannel/` for speaking by RTSP |
| `internal/decode/` | The 2D codes in a frame, and the repeat rules |
| `internal/speech/` | The speech command, the WAV it writes, resampling, and the G.711 encoders |
| `internal/loop/` | One camera's loop |
| `internal/settings/` | Reads the settings |
| `internal/apitest/` | A stand-in for the API and a stand-in camera type, whose frames are pictures with codes in them, for tests alone |
| `etc/` | The install script, the user service, the reset command and the example settings |
| `docs/` | The sources the program is built on, with their versions and the parts used |

## What does not apply
Pins, latches, scanners, inputs and outputs as plugins, screens and layouts, Wi-Fi from a key, the first hour, sessions at a tool, the stand-in server and updates from the server. The camera barcode reader holds no latch: a door opens by the server's unlock of the door's own hardware. It is installed by hand, and `mh update` builds it again on the host and restarts it (`docs/design.md` OPS-5).

## Tests
- `go test ./...` passes on any machine, with no camera, no ffmpeg, no speech engine and no network, against the stand-in API over TLS and the stand-in camera type. ffprobe, ffmpeg and the speech command are stood in for by short scripts, an RTSP server on the loopback address stands in for a camera's back channel, and an HTTP server for the doorbell's API.
- The watchdog has tests: ready sent once and then the pet; a stuck loop restarted from its key with the pet going on, and the pet withheld where a loop's restart hangs, the listener stopped or the look stopped; a restarted loop's fault reported once; a stream that is down still progress; the watchdog's time read; and the unit's lines. A hung ffmpeg holding its output open is closed with no hang.
- The key, the check, the unlock and the hook have the full set: set-up in each answer and with a key held, the reset, the command line, each refusal, the badge's repeat guard, the code sent byte for byte, a refused unlock reported, a key the server refuses ending only its camera, and a hook for one camera reaching every camera.
- Elsewhere a test for each behaviour: each code in its picture, each setting read, ffmpeg's arguments for each decoding setting, the stream reopened on a change, each fault, the speech command and the encoders, the back channel's law remembered, and the doorbell's quick reply.
