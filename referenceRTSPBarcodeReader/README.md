# referenceRTSPBarcodeReader

A camera at the door that reads a member's badge or a class pass off a phone screen, asks the member system, opens the door, and says so through the camera's speaker.

It's one small Go program on the server host. It serves any number of cameras. Each camera is a piece of hardware on the Hardware page, with its own key and its own settings.

[`docs/design.md`](../docs/design.md) HW-18 says what it must do, and [`standards.md`](standards.md) how it's written.

## What you need

- Any RTSP camera on the building's network. Speaking needs one with an ONVIF audio back channel.
- The Reolink wired Video Doorbell is the one it was first run on. It also plays the doorbell's recorded quick replies.
- The server host, with ffmpeg and espeak-ng. The install puts both in.

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.1.0" -o bin/ ./cmd/...
```

On the server host, with the program built into `bin/` of the checkout (or copied with everything in `etc/` into one folder), run:

```sh
sudo sh etc/install.sh
```

Read it first; it's short. Run it again to update. It never overwrites the settings or a key. `journalctl -u makerhome-rtsp-barcode-reader -f` shows what it's doing.

The program restarts a camera's stuck loop by itself. systemd restarts the whole program if it stops, or stops telling systemd it's well for 30 seconds.

## Settings

`/etc/makerhome-rtsp-barcode-reader/settings.json`, from [`etc/settings.example.json`](etc/settings.example.json). Every field is optional, and `{}` works. Nothing about a camera goes here.

| Field | What it does |
|---|---|
| `server` | The server, for good. Left out, it takes the one the first key names |
| `hookPort` | The port the server tells it of a change on, 8437 if left out. 0 turns it off |
| `speechCommand` | The program that writes words as a WAV, with `{wav}` and `{text}`. espeak-ng if left out |
| `ffmpeg`, `ffprobe` | Where those programs are, if not on the PATH |

## Set a camera up

1. On the Hardware page, add a Camera barcode reader at the door's area.
2. Fill its settings: the camera type, its address, user and password, the door to open, and what it says. Frames per second and key frames only tune how much video it decodes.
3. Set it up. The page shows its key once.
4. On the host:

```sh
sudo makerhome-rtsp-barcode-reader -setUp
```

At "Key:", type the key, or the key with the server's address after it. It isn't shown as you type. The camera starts within ten seconds.

Do the same for each camera. `sudo makerhome-rtsp-barcode-reader-reset` clears every key.

## On the bench

There's no stand-in program. The tests run the whole loop against a stand-in API and a stand-in camera that shows pictures with codes in them, in [`internal/apitest`](internal/apitest). With a real camera, to check by hand:

- Hold a badge up to the camera. The door opens and the camera speaks.
- Hold up a pass that isn't good now. Nothing opens and it says the refusal.
- Change the words on the Hardware page. The next code uses them.
- Pull the camera's cable. The Hardware page shows its stream fault within half a minute.
