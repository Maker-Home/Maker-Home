# referenceRTSPBarcodeReader

A camera at the door that reads a member's badge or a session pass off a phone screen, asks the member system, opens the door, and says so through the camera's speaker.

It's one small Go program on the server host. It serves any number of cameras. Each camera is a piece of hardware on the Hardware page, with its own key and its own settings.

[HW-18](../docs/requirements/access.md) says what it must do, and [`standards.md`](standards.md) how it's written.

## What you need

- Any RTSP camera on the building's network. Speaking needs one with an ONVIF audio back channel.
- The Reolink wired Video Doorbell is the one it was first run on. It also plays the doorbell's recorded quick replies.
- The server host, with ffmpeg, espeak-ng and Go. The install step below names them.

## Build and install

It runs as a user service of the service account, `makerhome`, from the checkout's `bin/`. As root, once:

```sh
apt-get install -y --no-install-recommends ffmpeg espeak-ng
loginctl enable-linger makerhome
```

Go is installed as [`production/README.md`](../production/README.md), What the host needs, says. Then, as the account:

```sh
sudo -iu makerhome sh /opt/makerhome/referenceRTSPBarcodeReader/etc/install.sh
```

Read it first; it's short. It builds the program into `bin/` if it isn't there, writes the service and starts it. It never overwrites the settings or a key. `mh update` builds the program again whenever this folder changes, and restarts the service. `journalctl --user -u makerhome-rtsp-barcode-reader -f`, as the account, shows what it's doing.

To build it by hand:

```sh
go test ./...
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.1.0" -o bin/ ./cmd/...
```

The program restarts a camera's stuck loop by itself. systemd restarts the whole program if it stops, or stops telling systemd it's well for 30 seconds.

## Settings

`~/.config/makerhome-rtsp-barcode-reader/settings.json` of the account, from [`etc/settings.example.json`](etc/settings.example.json). Every field is optional, and `{}` works. Nothing about a camera goes here.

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
4. On the host, as the account:

```sh
sudo -iu makerhome /opt/makerhome/referenceRTSPBarcodeReader/bin/rtspBarcodeReader -setUp
```

At "Key:", type the line the Hardware page shows: the key, the server's address and, where there is one, the server certificate fingerprint, which the program pins. It isn't shown as you type. The camera starts within ten seconds.

A key typed without a fingerprint is checked against the host's own trust store. For such a key, where the server's certificate is self-signed, add it there once:

```sh
sudo install -m 0644 /etc/makerhome/certificates/server.crt /usr/local/share/ca-certificates/makerhome-server.crt && sudo update-ca-certificates
```

Do the same for each camera. `sudo -iu makerhome sh /opt/makerhome/referenceRTSPBarcodeReader/etc/makerhome-rtsp-barcode-reader-reset` clears every key.

## On the bench

There's no stand-in program. The tests run the whole loop against a stand-in API and a stand-in camera that shows pictures with codes in them, in [`internal/apitest`](internal/apitest). With a real camera, to check by hand:

- Hold a badge up to the camera. The door opens and the camera speaks.
- Hold up a pass that isn't good now. Nothing opens and it says the refusal.
- Change the words on the Hardware page. The next code uses them.
- Run it as its user service once: ffmpeg reads the video and espeak-ng speaks under the unit's system call filter.
- Pull the camera's cable. The Hardware page shows its stream fault within half a minute.

## What a real door showed

Tried at a door with a video doorbell's camera as the stream. In daylight it read a phone's badge and opened the door. At night the camera's own exposure and white balance, set for the dark lot, washed a phone screen held to it out to a white patch on both of its streams, and nothing decoded. The program and the stream were fine, so it stays as it is, built and tested, and is not used at that door. It is worth trying with a different camera, or a different RTSP source, that holds its exposure at night.
