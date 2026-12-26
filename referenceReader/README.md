# referenceReader

The reader at a door or a machine for MakerHome. You scan a credential, such as a badge, and it asks the member system's access check and switches a relay on the answer. It's one pure Go program for a Raspberry Pi.

## Parts

- A Raspberry Pi 3 Model B
- A USB 2D scanner, set to serial mode if it has one (keyboard mode works too)
- A relay board on a GPIO pin, for the door strike or the machine's enable line
- Optional: Pimoroni's Inky wHAT e-paper panel, an LED, a buzzer, and a push button for Done at a machine
- Optional: a card reader with a Wiegand output, such as HID's MiniProx 5365 ([`docs/wiegand.md`](docs/wiegand.md) has the wiring)

Pick the relay's pin with care. From power on until the reader drives it, GPIO0 to GPIO8 are pulled high and GPIO9 to GPIO27 low, so a relay that switches on when its pin is high belongs on a free pin from GPIO9 up, such as GPIO16, and one that switches on when its pin is low on GPIO4, 5 or 6. The reader won't start with a pin that would click the relay on while the Pi boots. The Inky wHAT takes SPI0 (GPIO7 to 11), GPIO17, 22 and 27, and I2C (GPIO2 and 3). [`docs/README.md`](docs/README.md) cites where the pulls come from.

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.3.0" -o bin/ ./cmd/...
```

Give each build a version of numbers with dots, higher than the last; updates are ordered by it. On the server host `mh update` builds it again into the checkout's `bin/` whenever this folder changes, stamped with the commit, so a release, which takes a numbered version, is still built by hand. Copy `bin/reader`, `bin/update`, `bin/wifi` and everything in `etc/` into one folder on the Pi, add your `settings.json`, the reader's `key` if it doesn't have one yet, and `release.pub` if it will be updated from the server, and run:

```sh
sudo sh install.sh
```

Read it first; it's short. It makes a user for the reader, installs the program and its helpers with their services, puts the settings where the reader can read them and the key where only it can, turns SPI and I2C on, and starts the service. Run it again to update by hand: it never overwrites the settings or the key already on the Pi. `journalctl -u makerhome-reader -f` shows what the reader is doing.

It also switches on the Pi's hardware watchdog, so a Pi that hangs restarts within 15 seconds, and the service has one of its own: a reader that says nothing for 30 seconds is killed and started again. After every stop the service switches the latch off once more, so a door kept unlocked doesn't stay unlocked while the reader is down.

## Settings

Start from [`etc/settings.example.json`](etc/settings.example.json). Each input, output and latch is a block with a `type`, and the rest of the block is that plugin's own.

| Type | Is a | Does |
|---|---|---|
| `serialScanner` | input | Reads a scanner in serial mode |
| `keyboardScanner` | input | Reads a scanner in keyboard mode, and keeps its keys from the rest of the Pi |
| `typedLines` | input | Takes each line typed at the terminal as a scan, and `/done` as a press of Done |
| `doneButton` | input | A push button on a pin that ends a session at a machine |
| `wiegand` | input | A card reader or keypad on two pins, by Wiegand |
| `pin` | latch | Switches a relay |
| `standIn` | latch | Switches nothing and logs |
| `screen` | output | Draws the state on an `inky` or `file` panel, in a layout the server names |
| `pin` | output | Drives a light or a buzzer |
| `log` | output | Logs each change of state |

`server` may be left out: the reader then takes the server named by the first key it's shown and keeps it until it's reset. `timing.updateCheck` is how often, in seconds, it looks for an update (300). `timing.callTimeout` is how long one call to the server may take (5, at most 20). The panel's own settings, and how long each kind of draw takes, are in [`docs/panel.md`](docs/panel.md).

## What the screen shows

The server picks a layout and sends its words. While the reader waits it shows `welcome`, `classInSession` or `device`; an answer is shown with `allowed` or `refused`; a refusal puts the reason in large words and what to do under it, with a QR code to sign up where the waiting screen had one. At a machine a scan opens a session, which the server owns: scanning again gives more time or ends it, Done ends it, and so does the reader when its time runs out or the tool goes out of service. Until the server sends a waiting screen the words in the screen's settings are used. [`docs/screens`](docs/screens/README.md) has a picture of every screen.

## Setting a reader up

An admin sets the reader up on the server's Hardware page, which makes its key and shows it once as text and as a QR code. Hold it up to the reader's scanner. The reader checks it with the server, saves it where only its own user can read it, and shows its waiting screen. The code carries the server's address after the key, and can carry a Wi-Fi network too: type the network's name and password on the Hardware page and a Pi with no keyboard joins it from the same scan.

For the first hour after the Pi starts, a scanned key is taken whatever the reader holds, so a reader is set up again, or moved to another server, by turning the Pi off and on and scanning. After that hour a reader whose key works won't take another, and says so on its screen. A key that isn't taken is never ignored: the screen says why. `sudo makerhome-reader-reset` clears the saved key and server at any time.

## Updates from the server

An admin uploads a release on the Hardware page and presses **Install update**. The reader fetches the program and a statement the server signs, checks the signature against `/etc/makerhome-reader/release.pub`, waits until the latch is off, and swaps it in; the new one is on trial until it gets an answer from the server, and goes back otherwise. Make the public key once on the server and save what it prints as `release.pub` beside `install.sh`:

```sh
./mh hardware make-release-key --type=reader
```

For the stand-in, `signRelease` signs releases with a key of your own. [HW-15](../docs/requirements/access.md) says what the server does.

## Hearing from the server, and telling it

The reader asks the server for its state about once a minute. When something changes, the server also posts a small signed message to the reader on port 8437 (`hookPort`; 0 turns it off), and the reader asks for its state straight away. When the state says the door is kept unlocked, the reader asks the access check whether to hold it, holds the relay on that answer alone and asks again every 15 seconds, so Unlock reaches the relay in about two seconds and the server keeps one line of it in the access record. The reader tells the server about its faults: a latch that didn't switch, an output that failed, an input that isn't answering, an update refused. [HW-7](../docs/requirements/access.md) says what the server does.

## On the bench

`standInServer` answers in the member system's place and plays scenes, from the front door to a laser that needs a class. [`docs/bench.md`](docs/bench.md) has its flags, the scenes and cards, and how to switch a bench Pi between the stand-in and the real server; [`docs/benchChecklist.md`](docs/benchChecklist.md) is the list to work through with a reader in front of you.

## Next

[`plugins/README.md`](plugins/README.md) shows how to add hardware. [`standards.md`](standards.md) has the rules for the code, and [`docs/reference/accessDecision.md`](../docs/reference/accessDecision.md) says what a reader must do. Three things the reader does on its own, which the server has not adopted, are question 114 there.
