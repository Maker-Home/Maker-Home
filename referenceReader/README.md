# referenceReader

The reader at a door or a machine for MakerHome. You scan a credential, such as a badge, and it asks the member system's access check and switches a relay on the answer. It's one pure Go program for a Raspberry Pi.

## Parts

- A Raspberry Pi 3 Model B
- A USB 2D scanner, set to serial mode if it has one (keyboard mode works too)
- A relay board on a GPIO pin, for the door strike or the machine's enable line
- Optional: Pimoroni's Inky wHAT e-paper panel, an LED, a buzzer, and a push button for Done at a machine

Pick the relay's pin with care. GPIO0 to GPIO8 are pulled high while the Pi boots, before the reader has switched them off, so a relay board that switches on when its pin is high can click on for a moment at power on. GPIO9 and above are pulled low.

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -ldflags "-X main.version=$(git describe --always --dirty)" -o bin/ ./cmd/...
```

Copy `bin/reader` and everything in `etc/` into one folder on the Pi, add your `settings.json` and the reader's `key` if it doesn't have them yet, and run:

```sh
sudo sh install.sh
```

Read it first; it's short. It makes a user for the reader with no login, installs the program and its service, puts the settings where the reader's user can read them and the key where only that user can, turns SPI and I2C on, and starts the service. Run it again to update: it never overwrites the settings or the key already on the Pi. `journalctl -u makerhome-reader -f` shows what the reader is doing.

## Settings

Start from [`etc/settings.example.json`](etc/settings.example.json). Each input, output and latch is a block with a `kind`, and the rest of the block is that plugin's own.

| Kind | Is a | Does |
|---|---|---|
| `serialScanner` | input | Reads a scanner in serial mode |
| `keyboardScanner` | input | Reads a scanner in keyboard mode, and keeps its keys from the rest of the Pi |
| `typedLines` | input | Takes each line typed at the terminal as a scan, and `/done` as a press of Done |
| `doneButton` | input | A push button on a pin that ends a session at a machine |
| `pin` | latch | Switches a relay |
| `standIn` | latch | Switches nothing and logs |
| `screen` | output | Draws the state on an `inky` or `file` panel, in a layout the server names |
| `pin` | output | Drives a light or a buzzer |
| `log` | output | Logs each change of state |

## The e-paper panel

| Draw | Busy for |
|---|---|
| With red, the whole panel flashing | 27.5 s |
| Black and white, flashing | 6.3 s |
| Quick, only the black and white pixels that change | 1.8 s |

Add about a second to each for the reset and the picture. Quick draws happen only when no red pixel changes, and they leave a faint trace that a full draw clears after `quietSeconds` of quiet or `quickDraws` quick ones in a row. `"colours": "blackAndWhite"` makes every full draw the fast kind.

On the way back from an answer to a screen that lasts, nobody is waiting, so the panel's `clearOnReturn` clears the answer's text more thoroughly. The draw that shows an answer is never slowed.

| `clearOnReturn` | What it does to each pixel that turns white | Busy for |
|---|---|---|
| `shake`, the default | Pushes it black and white three times, then drives it white | 2.2 s |
| `longer` | Drives it white half as long again | 2.6 s |
| `twice` | Turns it white in one quick draw, then drives it white again as the screen is drawn in a second | 3.6 s |
| `none` | Drives it white as any quick draw does | 1.8 s |
 Stop the reader before running `panelBench`, which times your own panel.

## What the screen shows

The screen has named layouts, and the server picks one and sends its words. While the reader waits it shows `welcome` (heading, place, a QR code for a link, a note), `classInSession` (a title and a line), or `device` (the machine's name, free or in use, and the class it needs). An answer is shown with `allowed` or `refused`. A refusal puts the reason in large words and frames what to do under it, so "Not certified" is followed by "Take Laser Basics" in a box. A session shows the time it ends.

Until the server sends a waiting screen, the words in the screen's settings are used, and they come back whenever it sends none. Not set up, out of order and out of service are the reader's own screens. A layout name the reader doesn't know gets the plain `message` layout, which shows whatever lines or values came with it.

## On the bench

Until the member system has its access check, `standInServer` answers in its place and logs the version each reader reports. On the Pi, `sudo sh install.sh --standin` installs it as a service too. It's for a bench only and never belongs on a reader at a real door. Its flags live in `/etc/default/makerhome-standin`:

| Flag | What it does |
|---|---|
| `-plays door` | A door, opened for 5 seconds. The default |
| `-plays device` | A machine with sessions, 300 seconds unless `-seconds` says otherwise |
| `-ending onOnly` | For a device: scanning again extends the session. The default, `onAndOff`, ends it |
| `-class` | Sends the `classInSession` waiting screen |
| `-layout name -value name=text` | Sends any layout and values; a `\|` splits a list |
| `-noScreen` | Sends no waiting screen, so the reader shows its own settings' words |
| `-outOfService "reason"` | Starts out of service |

What you scan decides the answer. `refuse` is refused as not certified, `refuse-ageLimit` (or any other reason) is refused with the stand-in's words for it, and `bare-ageLimit` is refused with no words, so the reader shows its own. Anything else is allowed. At a device, another person's scan while a session is open is refused as in use. `sudo systemctl kill -s USR1 makerhome-standin` puts it out of service, and doing it again brings it back.

The reader checks the stand-in's certificate like any other, so its authority goes in the Pi's trust store once:

```sh
sudo cp /var/lib/makerhome-standin/authority.pem /usr/local/share/ca-certificates/makerhome-standin.crt
sudo update-ca-certificates
```

To try the reader with no hardware at all, use `typedLines` and the `standIn` latch. [`docs/benchChecklist.md`](docs/benchChecklist.md) is the list to work through at a real door or machine.

## Not settled in the design

- The shape of `GET /api/v1/devices/{id}`. The reader reads `inService`, `outOfServiceReason` (words for why) and `screen`, a waiting screen like `{"layout": "welcome", "values": {"heading": "...", "place": "...", "link": "https://...", "note": ["...", "..."]}}`. The server hasn't built any of it but `inService`. To confirm.
- An optional `layout` in the access check's answer, naming how the answer is shown. The server hasn't built it. To confirm.
- What a reader at a door asks for. It calls `/api/v1`, takes any answer as the server in reach, and reads a `screen` there if it finds one. To confirm.
- What a second scan means during a session. The reader leaves it to the server: an answer naming the open session with seconds extends it (on only), and one with no seconds ends it (on and off, scanning off). A scan by someone else is the server's to refuse as in use. To confirm.
- A restart in the middle of a session forgets it, so the server is never told it ended. The server needs its own limit on a session, which ACC-9 gives. To confirm that it ends one by itself.
- One latch per reader, until ACC-20 says how a request names its device. To confirm.

## Next

[`plugins/README.md`](plugins/README.md) shows how to add hardware. [`standards.md`](standards.md) has the rules for the code, and [`docs/design.md`](../docs/design.md) sections 10.4 to 10.7 say what a reader must do.
