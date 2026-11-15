# referenceReader

The reader at a door or a machine for MakerHome. You scan a credential, such as a badge, and it asks the member system's access check and switches a relay on the answer. It's one pure Go program for a Raspberry Pi.

It speaks the first slice of the real server's access check and key state, as the server's team wrote them down, as well as everything its stand-in server plays.

## Parts

- A Raspberry Pi 3 Model B
- A USB 2D scanner, set to serial mode if it has one (keyboard mode works too)
- A relay board on a GPIO pin, for the door strike or the machine's enable line
- Optional: Pimoroni's Inky wHAT e-paper panel, an LED, a buzzer, and a push button for Done at a machine

Pick the relay's pin with care. From power on until the reader drives it, GPIO0 to GPIO8 are pulled high and GPIO9 to GPIO27 low, so a relay that switches on when its pin is high belongs on a free pin from GPIO9 up, such as GPIO16, and one that switches on when its pin is low on GPIO4, 5 or 6. The reader won't start with a pin that would click the relay on while the Pi boots. The Inky wHAT takes SPI0 (GPIO7 to 11), GPIO17, 22 and 27, and I2C (GPIO2 and 3). [`docs/README.md`](docs/README.md) cites where the pulls come from.

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.3.0" -o bin/ ./cmd/...
```

Give each build a version of numbers with dots, higher than the last; it's what updates are ordered by. Copy `bin/reader`, `bin/update` and everything in `etc/` into one folder on the Pi, add your `settings.json`, the reader's `key` if it doesn't have one yet, and `release.pub` if it will be updated from the server, and run:

```sh
sudo sh install.sh
```

Read it first; it's short. It makes a user for the reader with no login, installs the program, the step that swaps it on an update, and their services, puts the settings where the reader's user can read them and the key where only that user can, turns SPI and I2C on, and starts the service. Run it again to update by hand: it never overwrites the settings or the key already on the Pi, and it forgets any update that was on trial. `journalctl -u makerhome-reader -f` shows what the reader is doing.

## Settings

Start from [`etc/settings.example.json`](etc/settings.example.json). Each input, output and latch is a block with a `kind`, and the rest of the block is that plugin's own. `setUpLink` is optional: where a steward sets a reader up with its one-time code, used only if the server gives no link. `timing.updateCheck` is how often, in seconds, the reader asks which version to run; it's 300 if left out.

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

The screen has named layouts, and the server picks one and sends its words, each one line. While the reader waits it shows `welcome` (heading, place, a QR code for a link, and up to three lines of note: `note`, `note2`, `note3`), `classInSession` (a title and a line), or `device` (the machine's name, free or in use, and the class it needs). An answer is shown with `allowed` or `refused`. A refusal puts the reason in large words and frames what to do under it, so "Not certified" is followed by "Take Laser Basics" in a box. A session shows the time it ends.

Until the server sends a waiting screen, the words in the screen's settings are used, and they come back whenever it sends none or an empty layout. Not set up, out of order and out of service are the reader's own screens. A layout name the reader doesn't know gets the plain `message` layout, which shows whatever lines or values came with it.

## Setting a reader up

There are two ways to give a reader its key. A person can put it in `/etc/makerhome-reader/key`, as before. Or, on a reader with a screen, a steward walks up to it: with no key, the screen says "Not set up" with a short code and a QR code of a link. The steward opens the link on their phone, signed in, chooses what the reader guards and approves. Within ten seconds the reader has its key, saves it in `/var/lib/makerhome-reader/key` and shows its waiting screen. A code is good for ten minutes, or what the server says, and the reader makes a new one when it runs out. A reader whose key is refused offers a code again, so replacing a key is the same walk-up. The reader looks at the key in `/etc/makerhome-reader` first, then the one it saved.

The code is 8 letters and digits, with I, L, O and U left out so nothing reads as something else, shown as two groups of four, like `K7QM-3XWD`. That's 40 random bits: far too many to guess in the few minutes a code lives, and short enough to read out if the QR code won't scan. The reader also keeps a secret it never shows, and only it can claim the key, so someone who copies the code off the screen gets nothing.

A reader with no screen keeps to the file.

## Updates from the server

The server names the version each reader should run. The reader asks every few minutes, fetches that version's program and its signed statement into its own folder, and checks the signature against `/etc/makerhome-reader/release.pub`. Then it waits until the latch is off and nothing is open, and stops. Before the service starts it again, `makerhome-update`, a small program of its own that runs as root, checks the signature again itself, keeps the old program and swaps in the new one. The new one is on trial until it gets an answer from the server. If it hasn't within 5 minutes or 3 starts, the old one goes back, with nobody there. The reader can't write its own program, and an update never replaces `makerhome-update`.

A version lower than the one running is refused, unless its statement was signed with `-backFrom` naming the version running, which lets it replace that one version and no other. A refused, cut-off or put-back update is logged, reported as a fault, and not fetched again while the server names it. The reader carries on with the version it has. On a weak network a cut download is picked up from where it stopped next time.

Whoever builds releases signs them with `signRelease`, which never goes on a reader:

```sh
signRelease keys -out ~/releaseKeys                      # once: release.key (keep it secret) and release.pub
signRelease sign -key ~/releaseKeys/release.key -version 0.4.0 -out statement bin/reader
signRelease check -key ~/releaseKeys/release.pub -statement statement bin/reader
```

Whether the private key stays with whoever builds releases or goes on the server isn't decided. The reader's half is the same either way.

## Its health

The server notices a reader that goes quiet, but not one that's running with a fault. So the reader tells it: when a fault begins or clears, and again with every heartbeat. It reports a latch that didn't switch, an output that failed or couldn't be opened, an input that isn't answering, and an update refused, cut off or put back. Each fault is a short code, the part it's in, and a line of plain words, never a credential or anything about a person.

## On the bench

`standInServer` answers in the member system's place. It answers the access check and the key's state field for field as the real server's first slice does, and plays what the server doesn't have yet: devices with sessions, classes, out of service, updates, health reports and setting up with a code. On the Pi, `sudo sh install.sh --standin` installs it as a service too. It's for a bench only and never belongs on a reader at a real door. Its flags live in `/etc/default/makerhome-standin`:

| Flag | What it does |
|---|---|
| `-scene frontDoor` | Starts in a named scene (see below), in place of the flags that say what's played: `-plays`, `-ending`, `-seconds`, `-class`, `-layout`, `-value`, `-noScreen`, `-outOfService`, `-refuseCaller` and `-expectedEvery` |
| `-plays door` | A door, opened for 5 seconds. The default |
| `-plays device` | A machine with sessions, 300 seconds unless `-seconds` says otherwise |
| `-ending onOnly` | For a device: scanning again extends the session. The default, `onAndOff`, ends it |
| `-class` | Sends the `classInSession` waiting screen |
| `-layout name -value name=text` | Sends any layout and values, each one line |
| `-noScreen` | Sends an empty screen, so the reader shows its own settings' words |
| `-outOfService "reason"` | Starts out of service |
| `-releases folder -offers 0.4.0` | Serves releases from a folder, one folder for each version with its `program` and `statement`, and tells every reader to run that version |
| `-pages :8080 -setUpLink http://192.0.2.1:8080` | Serves the bench pages on a plain port, including the presenter's page at `/bench`, and puts that address in the link a reader shows with its code |
| `-refuseCaller code` | Refuses every call as the server refuses a caller: `permissionMissing`, `addressBlocked` or `overLimit` |
| `-expectedEvery 120` | Says the server expects to hear from the reader every 120 seconds |

What you scan decides the answer. `refuse` is refused as not certified, `refuse-membershipLapsed` (or any other reason in the design) is refused with the stand-in's words for it, and `bare-membershipLapsed` is refused with no words, so the reader shows its own. `overdue` is allowed at a door with "Payment overdue", and `allow` is allowed even in a scene that refuses everyone else. `caller-overLimit` (or `caller-permissionMissing`, `caller-addressBlocked`, `caller-malformed`, `caller-requestTooLarge`) gets that one refusal of the caller, so you can see what the reader does with it. `scene:laserFree` plays that scene. Anything else is allowed, or refused where the scene says so. At a device, another person's scan while a session is open is refused as in use. `sudo systemctl kill -s USR1 makerhome-standin` puts it out of service, and doing it again brings it back.

With `-pages`, three plain pages are open to anyone on the network: `/bench` is the presenter's page (see below), `/bench/readers` lists each reader the stand-in has heard from, its version and its health, and the codes waiting to be set up; `/setUp/{code}` is the page a phone opens from a reader's QR code, with one Approve button. A real server never lists waiting codes.

A phone won't trust the stand-in's home-made certificate, so on its HTTPS port it shows "Your connection is not private" and needs several taps to get past. That's why the bench pages are on a plain port too. On that one the phone's browser shows "Not secure" in the address bar and opens the page anyway. Set `-setUpLink` to the Pi's own address and the `-pages` port, so the QR code points there. The API itself is never on the plain port. The real server does this on its own signed-in pages.

The reader checks the stand-in's certificate like any other, so its authority goes in the Pi's trust store once:

```sh
sudo cp /var/lib/makerhome-standin/authority.pem /usr/local/share/ca-certificates/makerhome-standin.crt
sudo update-ca-certificates
```

To try the reader with no hardware at all, use `typedLines` and the `standIn` latch. [`docs/benchChecklist.md`](docs/benchChecklist.md) is the list to work through at a real door or machine, and has the demonstrations of updates, faults and setting up with a code.

## Giving a demonstration

The reader has no demonstration mode, and won't get one. For a demonstration it runs against the stand-in server as it would against the real one, and the stand-in plays a scene: a door, a machine or a class, with sample words that read like a real place. The reader sends what it scans and does what the answer says.

Put the scene and the pages in the stand-in's flags in `/etc/default/makerhome-standin`, then `sudo systemctl restart makerhome-standin`:

```sh
STANDIN_FLAGS=-scene frontDoor -pages :8080 -setUpLink http://<the Pi's address>:8080
```

Set `"showAnswers": true` in the screen's settings. Without it the panel doesn't draw answers, so a scene card's confirmation and every refusal show only on the light and the buzzer.

| Scene | What it shows |
|---|---|
| `frontDoor` | A door. The waiting screen has a QR code for the classes, and anyone scanned is let in |
| `laserFree` | A laser cutter that's free. A scan opens a session until a set time, and scanning again or pressing Done ends it |
| `laserNeedsClass` | The same machine for someone without the class: every scan is refused as not certified, except `allow` |
| `printer` | A 3D printer whose session runs on: scanning again gives more time |
| `classInSession` | The classroom door during Laser Basics |
| `laserOutOfService` | The laser out of service, on the reader's own screen, with every scan refused |
| `serverSilent` | A server that never answers: the reader says it can't reach the server and lets nobody in |
| `ownWords` | A server that sends no waiting screen, so the reader shows its own settings' words |

There are three ways to change the scene while it runs. `-scene` picks the first one. The page at `http://<the Pi's address>:8080/bench` lists the scenes with a button each and marks the one playing; it also marks the machine out of service with your own reason and back, and refuses the reader itself as blocked, too busy or not allowed to check. And a scene card: print [`demoCards.pdf`](demoCards.pdf), scan `scene:laserFree`, and the reader's screen says "Laser cutter, Scene now playing" straight away. The cards for every other answer are on the same page, each with what the screen should say, and [`docs/screens`](docs/screens/README.md) has a picture of each screen.

A switch shows within about ten seconds. The reader doesn't ask again straight after an answer, so the new waiting screen arrives with its next heartbeat. Every scene tells the reader the server wants to hear from it every 20 seconds, so it asks every 10. Then the panel draws: every scene has the same heading, so the red bar stays as it is and the draw is the quick one, about two seconds. A scene that starts from flags (no `-scene`) leaves the heartbeat at the settings' 60 seconds until the first switch.

`serverSilent` holds each call until the reader gives up on it. A scene card still gets through, so scanning `scene:frontDoor` brings it back. Refusing the reader itself from the page is different: the reader sends no scans while it's refused, so only the page can stop it.

To add a scene, add it to the list in [`internal/standin/scenes.go`](internal/standin/scenes.go). Its card, its button and its picture follow. Then make the card page and the pictures again:

```sh
go generate ./internal/standin
REMAKE_SCREENS=1 go test ./internal/endtoend -run TestTheGallery
```

### Switching the bench between servers

[`etc/bench.sh`](etc/bench.sh) points a bench Pi's reader at the stand-in or at the real server. It keeps two pairs of settings and key under `/etc/makerhome-reader/bench`, readable by root only, puts one in place and restarts the reader. It never prints a key, and it refuses to do anything if a pair is missing a file. It's for a bench only.

```sh
sudo sh bench.sh save real       # once, while the reader works against the real server
sudo sh bench.sh use standIn     # the stand-in
sudo sh bench.sh use real        # and back
sudo sh bench.sh show
```

The stand-in's pair is made by hand: its settings, with `"server": "https://localhost:8443"`, and a key go in `/etc/makerhome-reader/bench/standIn/` as `settings.json` and `key`. The stand-in takes any key but `revoked` and `notReader`.

Before it switches it saves the settings and key in use back into their own pair, so a change to the settings made in between stays with that pair. A key a one-time code brought, in `/var/lib/makerhome-reader/key`, isn't part of either pair. The reader only uses it when `/etc/makerhome-reader/key` is missing or refused.

## Not settled in the design

Each of these is a proposal of the reader's, and the real server has none of them yet. To confirm, each one. Where the server answers one of the reader's own calls with not found, the reader leaves it alone for an hour and then tries once more.

- `inService` and `outOfServiceReason` on the key's own state, where the reader reads them if they come, and a waiting screen the server works out for itself. The server adds them with devices and areas. To confirm.
- An optional `layout` in the access check's answer, naming how the answer is shown. The server hasn't built it. To confirm.
- What a second scan means during a session. The reader leaves it to the server: an answer naming the open session with seconds extends it (on only), and one with no seconds ends it (on and off, scanning off). A scan by someone else is the server's to refuse as in use. To confirm.
- A restart in the middle of a session forgets it, so the server is never told it ended. The server needs its own limit on a session, which ACC-9 gives. To confirm that it ends one by itself.
- One latch per reader, until ACC-20 says how a request names its device. Until then no call names one, and `device` in the settings is kept but not sent. To confirm.
- The health report: `PUT /api/v1/integrations/self/health` with `{"version": "0.3.0", "faults": [{"code": "inputDown", "part": "serialScanner", "text": "It is not answering: check its cable"}]}`, an empty list when well, answered 204. Any integration could use it to state its own health. To confirm.
- The version to run: `GET /api/v1/readers/release`, answered `{"version": "0.4.0"}`, or 204 for none. The files: `GET /api/v1/readers/releases/{version}/statement` and `.../program`, the program with a `Range` from where a cut download stopped. To confirm.
- The statement's format, its Ed25519 signature, `backFrom` for going back, and where the release key's private half lives. To confirm.
- Setting up with a code: `POST /api/v1/readers/enrolments` with `{"code": "K7QM3XWD", "proof": "<sha256 of the reader's secret, hex>"}`, answered 201 `{"link": "https://...", "seconds": 600}`; then `POST /api/v1/readers/enrolments/{code}/claim` with `{"secret": "..."}`, answered 202 while waiting, 200 `{"key": "..."}` once, and 404 for a code the server no longer holds or a secret that isn't the code's. Both are called with no key. To confirm.
- What the reader guards once it is set up with a code. The steward chooses it on the server, but the reader still takes its device from its settings. To confirm.

## Next

[`plugins/README.md`](plugins/README.md) shows how to add hardware. [`standards.md`](standards.md) has the rules for the code, and [`docs/design.md`](../docs/design.md) sections 10.4 to 10.7 say what a reader must do.
