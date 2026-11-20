# referenceReader

The reader at a door or a machine for MakerHome. You scan a credential, such as a badge, and it asks the member system's access check and switches a relay on the answer. It's one pure Go program for a Raspberry Pi.

It speaks the real server's access check, its read of who is calling, and its set-up codes for hardware, as the server's team wrote them down, as well as everything its stand-in server plays. The read works against the server from before hardware as well as after.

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

Read it first; it's short. It makes a user for the reader with no login, installs the program, the step that swaps it on an update, the command that resets it, and their services, puts the settings where the reader's user can read them and the key where only that user can, turns SPI and I2C on, and starts the service. Run it again to update by hand: it never overwrites the settings or the key already on the Pi, and it forgets any update that was on trial. `journalctl -u makerhome-reader -f` shows what the reader is doing.

## Settings

Start from [`etc/settings.example.json`](etc/settings.example.json). Each input, output and latch is a block with a `type`, and the rest of the block is that plugin's own. A settings file written with `kind` where it now says `type` is still read as it is, so a reader's file doesn't need changing; a block that gives both, with different values, is refused. `server` may be left out. Then the reader belongs to no server until it's set up: it takes the server named by the first set-up code it's shown, and keeps it until it's reset at the reader. Where `server` is set, that's the reader's server for good, whatever a code says. `setUpLink` is optional: where a steward sets a reader up with the reader's own code, used only if the server gives no link. `timing.updateCheck` is how often, in seconds, the reader asks which version to run; it's 300 if left out.

| Type | Is a | Does |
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

The screen has named layouts, and the server picks one and sends its words, each one line. While the reader waits it shows `welcome` (heading, place, a QR code for a link, and up to three lines of note: `note`, `note2`, `note3`), `classInSession` (a title and a line), or `device` (the machine's name, free or in use, and the class it needs, with an optional `link` drawn as a QR code to sign up for the class and `linkNote` under it, "Scan to sign up for the class" if left out). An answer is shown with `allowed` or `refused`, and a scan off, which is neither, with the plain layout. A refusal puts the reason in large words and frames what to do under it, so "Not certified" is followed by "Take Laser Basics" in a box. At a device whose waiting screen has a link, "Not certified" also shows that QR code, so the person can sign up there and then. A session shows the time it ends.

At a machine, a session is the server's. The server decides what a second scan means: the same person scanning again gives more time where the tool is on only, and ends the session where it's on and off. The server answers that scan off as not allowed, with "Session ended" and how long it lasted on the screen, so it can never switch a tool on. A light or buzzer set for `sessionEnded` in its settings marks it, and one that isn't stays as it is. Anyone else is refused as in use. The reader ends a session at the server when Done is pressed, when its time runs out, and when the reader switches off for its own reason, such as the tool marked out of service. The server also ends a session by itself at its own limit. A reader that restarts mid-session forgets it, then finds it named in its state and ends it. An end it couldn't send while the server was out of reach is kept, up to 20, and sent with the moment it happened once the server answers. Until then the session runs to its own time or Done.

Until the server sends a waiting screen, the words in the screen's settings are used, and they come back whenever it sends none or an empty layout. Not set up, out of order and out of service are the reader's own screens. A layout name the reader doesn't know gets the plain `message` layout, which shows whatever lines or values came with it.

## Setting a reader up

An admin adds the reader on the server's Hardware page. The server shows a set-up code, as text and as a QR code, which works once, for ten minutes. Hold it up to the reader's scanner, on a phone or on the admin's screen. The reader hands it to the server, gets its key back, saves it in `/var/lib/makerhome-reader/key` where only its own user can read it, and shows its waiting screen. It doesn't need a screen of its own for this, so a reader with no screen is set up the same way.

The code can carry the server's address after it, like `mhs_7KQM3XWDP2HN https://members.example.org`. A reader whose settings name no server takes that one, saves it in `/var/lib/makerhome-reader/server`, and keeps it. So a fresh reader takes the first server whose code it sees: set it up before it's wired to a door, or put `server` in its settings when you install it. Only the code goes to the server, never the address, and only after the reader has checked the server's certificate.

A reader that's already set up won't take a code. It says "Already set up" and changes nothing, so nobody can walk up to a working door with a fresh code and move its reader to another record. To set one up again, revoke it on the server first, with the Revoke button on its Hardware page. Its next heartbeat is refused, it says it isn't set up, and then it takes a new code. A code the server doesn't know, or that was used or has run out, gets "Code not good, Ask for a new set-up code", and the reader goes on waiting. It never hands a code in twice by itself: if something fails, scan it again.

A code for another server gets "Wrong server". A reader holding a key that can't reach its server keeps the key, and a code there gets "Cannot reach its server, To set it up again, reset it at the reader". Both mean a reset at the Pi:

```sh
sudo makerhome-reader-reset
```

It stops the reader, clears the saved key and the server it learned, starts it again, and says what it cleared. It leaves the settings alone, so a reader with `server` in its settings stays with that server until you change them, and it tells you if a key loaded by hand in `/etc/makerhome-reader/key` is there, which the reader would use again. Nothing scanned and nothing the server sends resets a reader.

While it isn't set up, the screen says so and says to add it on the server and scan the code the server shows. The Pi's address is at the foot, for loading a key by hand into `/etc/makerhome-reader/key` instead. The reader looks there first, then at the key it saved.

There's a second way, for a reader with a screen and no keyboard: the reader shows a code of its own, and a steward opens its QR code on their phone and approves it. The real server doesn't offer it, and while it doesn't, the reader shows only the first way. Where a server does, the reader's code goes under the first way, smaller. That code is 8 letters and digits, like `K7QM-3XWD`, with I, L, O and U left out, and the reader keeps a secret it never shows, so someone who copies the code off the screen gets nothing.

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

`standInServer` answers in the member system's place. It answers the access check, the read of who is calling, ending a session and a set-up code handed in field for field as the real server does, and plays what the server doesn't have yet: classes, demonstrations, updates, health reports and the reader's own code. It holds one piece of hardware, the bench reader, and takes any key it hasn't refused as that reader's. On the Pi, `sudo sh install.sh --standin` installs it as a service too. It's for a bench only and never belongs on a reader at a real door. Its flags live in `/etc/default/makerhome-standin`:

| Flag | What it does |
|---|---|
| `-address https://localhost:8443` | The address a reader reaches the stand-in at, put after the set-up code on `/bench/hardware`. Left out, the page shows the code alone; the stand-in never guesses it |
| `-pages :8080 -setUpLink http://192.0.2.1:8080` | Serves the bench pages on a plain port, including the presenter's page at `/bench`, and puts that address in the link a reader shows with its own code |
| `-demonstration frontDoor` | Starts by telling the reader to play that demonstration, for two hours |
| `-releases folder -offers 0.4.0` | Serves releases from a folder, one folder for each version with its `program` and `statement`, and tells every reader to run that version |

The stand-in plays scenes and names demonstrations, which are different things. A scene is the stand-in acting as a real server for one place, such as the front door or the laser cutter. The reader asks it about every scan and switches its relay on the answer, so scenes are how you check the reader's real behaviour at a bench. It starts in `frontDoor`. A demonstration is the server telling the reader to act: the reader plays it by itself, asks nothing, and never switches its relay. The real server will do that too, and the stand-in plays its part.

Outside a demonstration, what you scan decides the answer. `refuse` is refused as not certified, `refuse-membershipLapsed` (or any other reason in the design) is refused with the stand-in's words for it, and `bare-membershipLapsed` is refused with no words, so the reader shows its own. `overdue` is allowed at a door with "Payment overdue", and `allow` is allowed even in a scene that refuses everyone else. `caller-overLimit` (or `caller-permissionMissing`, `caller-addressBlocked`, `caller-addressNotAllowed`, `caller-malformed`, `caller-requestTooLarge`) gets that one refusal of the caller, so you can see what the reader does with it. A phone badge is `mb.v1.<who>.<anything>`: it's allowed as any member, and refused as already used if the same text comes again; `who` as `expired` or `revoked` is refused as the server refuses those, and `newPhone` is allowed with "New phone enrolled". `scene:laserFree` plays that scene. Anything else is allowed, or refused where the scene says so. At a device, another person's scan while a session is open is refused as in use. `sudo systemctl kill -s USR1 makerhome-standin` puts it out of service, and doing it again brings it back. Out of service, a scan is refused as the server refuses it: "Out of service", and the reason cut to 20 characters.

With `-pages`, four plain pages are open to anyone on the network: `/bench` is the presenter's page (see below); `/bench/hardware` shows the set-up code that "Add hardware" made, with `-address` after it, as text and as a QR code, and the code alone for typing; `/bench/readers` lists each reader the stand-in has heard from, its version and its health, and the reader's own codes waiting to be approved; `/setUp/{code}` is the page a phone opens from a reader's own QR code, with one Approve button. A real server never lists waiting codes.

To set the bench reader up the main way: press "Add hardware" on `/bench`, which opens the code, and hold the phone up to the reader's scanner. If the reader already has a working key it says "Already set up", so press "Revoke" first. The stand-in then refuses every key it had, and takes a new one only from a code.

A phone won't trust the stand-in's home-made certificate, so on its HTTPS port it shows "Your connection is not private" and needs several taps to get past. That's why the bench pages are on a plain port too. On that one the phone's browser shows "Not secure" in the address bar and opens the page anyway. Set `-setUpLink` to the Pi's own address and the `-pages` port, so the QR code points there. The API itself is never on the plain port. The real server does this on its own signed-in pages.

The reader checks the stand-in's certificate like any other, so its authority goes in the Pi's trust store once:

```sh
sudo cp /var/lib/makerhome-standin/authority.pem /usr/local/share/ca-certificates/makerhome-standin.crt
sudo update-ca-certificates
```

To try the reader with no hardware at all, use `typedLines` and the `standIn` latch. [`docs/benchChecklist.md`](docs/benchChecklist.md) is the list to work through at a real door or machine, and has the demonstrations of updates, faults and setting up with a code.

## Giving a demonstration

A demonstration is something the server tells the reader to do. An admin opens the reader on the server's Hardware page, picks a demonstration and starts it. Within a heartbeat the reader stops checking with the server and plays it by itself: it answers every card from the demonstration's script, and never switches its relay. The screens, the lights and the buzzer are the real ones, so it looks and sounds real. Only the server's page and the reader's log say a demonstration is playing. While one plays the reader reads its state every 10 seconds, so switching to another shows within about that. When the admin ends it, or its time runs out (two hours unless the admin says otherwise, a day at most), the reader goes back to checking every scan, by itself.

With the stand-in it's the same, on its bench page:

1. Put `-pages :8080 -setUpLink http://<the Pi's address>:8080` in the stand-in's flags in `/etc/default/makerhome-standin` and `sudo systemctl restart makerhome-standin`. Set `"showAnswers": true` in the screen's settings, or answers only show on the light and the buzzer.
2. Open `http://<the Pi's address>:8080/bench` on a phone or laptop.
3. Press a demonstration's button under Demonstrations. The reader's screen changes at its next heartbeat. Going from one demonstration to another takes about ten seconds; starting one takes up to the reader's own `timing.heartbeat`, or ten seconds against the stand-in, which asks to hear from it every 20.
4. Scan cards from [`demoCards.pdf`](demoCards.pdf): `member`, then `member2` at the laser, `refuse`, and so on. Each card says what the screen should then show, and [`docs/screens`](docs/screens/README.md) has a picture of each.
5. Press another demonstration to switch, or "End the demonstration" to finish.

To start in one after a reboot, add `-demonstration frontDoor` to the flags.

| Demonstration | What it shows |
|---|---|
| `frontDoor` | Front door. The waiting screen has a QR code for the classes, and anyone scanned is let in |
| `laserFree` | Laser cutter. A scan opens a session until a set time, and scanning again or pressing Done ends it |
| `laserNeedsClass` | Laser, class needed. Every scan is refused as not certified, except `allow` |
| `printer` | 3D printer. Scanning again gives more time |
| `classInSession` | Class in session. The classroom door during Laser Basics |
| `laserOutOfService` | Laser out of service. The reader's own out of service screen, with every scan refused |

Only the server picks the demonstration. A scene card scanned in one says "Chosen at the server, Change it there" and changes nothing. That's one rule to explain, and an admin's page always shows what the reader is really playing. If the server names a demonstration this reader doesn't have, the screen says "No such demonstration", and every scan is refused; it never quietly goes back to checking. If the server stops answering, the reader keeps playing for half a minute, then says it can't reach the server.

The bench page also has the scenes, for checking the reader for real, and buttons for out of service and for refusing the reader itself. Each scene has a card too, and a scene card switches the stand-in's scene outside a demonstration.

To add a demonstration, add it to the list in [`internal/demonstration/demonstration.go`](internal/demonstration/demonstration.go). Its scene, its card, its button and its pictures follow. A scene only a stand-in plays goes in [`internal/standin/scenes.go`](internal/standin/scenes.go). Then make the card page and the pictures again:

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

The stand-in's pair is made by hand: its settings, with `"server": "https://localhost:8443"`, and a key go in `/etc/makerhome-reader/bench/standIn/` as `settings.json` and `key`. Each pair's settings must name its server, or the script refuses it: a server the reader learned from a code isn't part of a pair, and isn't used while the settings name one. The stand-in takes any key but `revoked` and `notReader`, until you cut its hardware off or hand it a set-up code: from then on it refuses every key it had.

Before it switches it saves the settings and key in use back into their own pair, so a change to the settings made in between stays with that pair. A key a code brought, in `/var/lib/makerhome-reader/key`, isn't part of either pair. The reader only uses it when `/etc/makerhome-reader/key` is missing or refused.

## Not settled in the design

Each of these is a proposal or a guess of the reader's, and the real server has none of them yet. To confirm, each one. Where the server answers one of the reader's own calls with not found, the reader leaves it alone for an hour and then tries once more.

- A waiting screen the server works out for itself for a tool or area out of service. To confirm.
- An optional `layout` in the access check's answer, naming how the answer is shown. The server hasn't built it. To confirm.
- One latch per reader, until ACC-20 says how a request names its device. Until then no call names one, and `device` in the settings is kept but not sent. To confirm.
- The health report's body: `PUT /api/v1/hardware/current/health` with `{"version": "0.3.0", "faults": [{"code": "inputDown", "part": "serialScanner", "text": "It is not answering: check its cable"}]}`, an empty list when well, answered 204. The server names the address and builds it later. The body is to confirm.
- The version to run: `GET /api/v1/hardware/current/release`, answered `{"version": "0.4.0"}`, or 204 for none. The files: `GET /api/v1/hardware/current/releases/{version}/statement` and `.../program`, the program with a `Range` from where a cut download stopped. The server hasn't named or designed these. To confirm.
- The statement's format, its Ed25519 signature, `backFrom` for going back, and where the release key's private half lives. To confirm.
- A set-up code that carries the server's address: the code, one space, and `https://` with a host name or an IP address (IPv6 in brackets) and a port or none, with no path. The reader hands the server the code alone, as now. The server's team has agreed the idea; this form is proposed and not yet built. To confirm.
- The reader's own code, the second way: `POST /api/v1/hardwareKeys/requests` with `{"code": "K7QM3XWD", "proof": "<sha256 of the reader's secret, hex>"}`, answered 201 `{"link": "https://...", "seconds": 600}`; then `POST /api/v1/hardwareKeys/requests/{code}/claim` with `{"secret": "..."}`, answered 202 while waiting, 200 `{"key": "..."}` once, and 404 for a code the server no longer holds or a secret that isn't the code's. Both are called with no key. To confirm.
- `link` and `linkNote` in a `device` waiting screen, for signing up for the class it needs. The access check's answer carries no link, so for a refusal with `certificationMissing` the reader reuses the waiting screen's. To confirm.

All the addresses the reader calls are in [`internal/paths`](internal/paths/paths.go).

## Next

[`plugins/README.md`](plugins/README.md) shows how to add hardware. [`standards.md`](standards.md) has the rules for the code, and [`docs/design.md`](../docs/design.md) sections 10.4 to 10.7 say what a reader must do.
