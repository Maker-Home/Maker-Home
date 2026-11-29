# referenceReader

The reader at a door or a machine for MakerHome. You scan a credential, such as a badge, and it asks the member system's access check and switches a relay on the answer. It's one pure Go program for a Raspberry Pi.

It speaks the real server's access check and its read of who is calling, which also checks a key scanned to set the reader up, as the server's team wrote them down, as well as everything its stand-in server plays. The read works against the server from before hardware as well as after.

## Parts

- A Raspberry Pi 3 Model B
- A USB 2D scanner, set to serial mode if it has one (keyboard mode works too)
- A relay board on a GPIO pin, for the door strike or the machine's enable line
- Optional: Pimoroni's Inky wHAT e-paper panel, an LED, a buzzer, and a push button for Done at a machine
- Optional: a card reader with a Wiegand output, such as HID's MiniProx 5365, for the access card

Pick the relay's pin with care. From power on until the reader drives it, GPIO0 to GPIO8 are pulled high and GPIO9 to GPIO27 low, so a relay that switches on when its pin is high belongs on a free pin from GPIO9 up, such as GPIO16, and one that switches on when its pin is low on GPIO4, 5 or 6. The reader won't start with a pin that would click the relay on while the Pi boots. The Inky wHAT takes SPI0 (GPIO7 to 11), GPIO17, 22 and 27, and I2C (GPIO2 and 3); with a card reader fitted, one line in `config.txt` gives GPIO7 and GPIO9 back (see A card reader on Wiegand). [`docs/README.md`](docs/README.md) cites where the pulls come from.

## Build and install

```sh
go test ./...
GOOS=linux GOARCH=arm64 CGO_ENABLED=0 go build -ldflags "-X main.version=0.3.0" -o bin/ ./cmd/...
```

Give each build a version of numbers with dots, higher than the last; it's what updates are ordered by. Copy `bin/reader`, `bin/update`, `bin/wifi` and everything in `etc/` into one folder on the Pi, add your `settings.json`, the reader's `key` if it doesn't have one yet, and `release.pub` if it will be updated from the server, and run:

```sh
sudo sh install.sh
```

Read it first; it's short. It makes a user for the reader with no login, installs the program, the step that swaps it on an update, the step that joins a Wi-Fi network a key carries, the command that resets it, and their services, puts the settings where the reader's user can read them and the key where only that user can, turns SPI and I2C on, and starts the service. Run it again to update by hand: it never overwrites the settings or the key already on the Pi, and it forgets any update that was on trial. `journalctl -u makerhome-reader -f` shows what the reader is doing.

It also switches on the Pi's own hardware watchdog, so a Pi that hangs whole restarts within 15 seconds: `systemctl show --property RuntimeWatchdogUSec` says `15s`. The reader's service has a watchdog of its own: the reader tells it it's alive at least every 10 seconds, and a reader that says nothing for 30 seconds is killed and started again (`systemctl show makerhome-reader --property WatchdogUSec` says `30s`). After every stop, a kill included, the service switches the latch off once more with `makerhome-reader -latchOff`, so a door kept unlocked doesn't stay unlocked while the reader is down. The bench checklist says how to see both work.

## Settings

Start from [`etc/settings.example.json`](etc/settings.example.json). Each input, output and latch is a block with a `type`, and the rest of the block is that plugin's own. A settings file written with `kind` where it now says `type` is still read as it is, so a reader's file doesn't need changing; a block that gives both, with different values, is refused. `server` may be left out. Then the reader belongs to no server until it's set up: it takes the server named by the first key it's shown, and keeps it until it's reset at the reader. Where `server` is set, that's the reader's server, whatever a key says after the first hour from the Pi's start; a key scanned in that hour can name another, which then stands over it (see Setting a reader up). An older settings file that still names `setUpLink` is read as it is, and the word is not used. `timing.updateCheck` is how often, in seconds, the reader looks for an update; it's 300 if left out. `timing.callTimeout` is how long one call to the server may take, 5 seconds if left out and 20 at most, so that one call always ends well within the watchdog's 30 seconds.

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

## A card reader on Wiegand

A prox reader such as HID's MiniProx 5365 sends each card as a burst of short pulses on two wires, D0 for a 0 and D1 for a 1: Wiegand, the usual wiring between a reader and a door controller. The `wiegand` input reads them from two pins, checks the parity of a standard 26-bit card (H10301) and drops a misread one, and sends the card's number to the server's access check as it would send a badge. Nothing is decided on the Pi: the card is matched at the server like any other credential.

With the Inky wHAT on the header, everything else goes through its rear breakout (3v3, sda, scl, #4, gnd, mosi, miso, sck, ce1, 5v). This keeps the door locked from power on with no other line in `config.txt`:

| Wire | Breakout | Pin | Why |
|---|---|---|---|
| Reader D0, green | #4 | GPIO4 | Pulled high from power on, as Wiegand's lines rest |
| Reader D1, white | ce1 | GPIO7 | Pulled high from power on |
| Relay IN, for a relay that switches on when its pin is high | miso | GPIO9 | Pulled low from power on, so the relay stays off while the Pi boots |
| Reader red, relay VCC | 5v | | The MiniProx takes 5 to 16 V, about 30 mA, 110 mA at its peak |
| Reader black, relay GND | gnd | | One ground for all |

The reader's data lines are 5 V and the Pi's pins take 3.3 V. Put a divider on each at the Pi's end, 10 kΩ from the reader's wire and 20 kΩ to ground, or a level shifter. Measure first: with the reader powered and nothing else connected, a line that rests near 5 V needs the divider; one that floats or rests near 0 V is open collector, and goes straight to the pin, which the input pulls up. The reader's LED and beeper wires, brown and yellow, are not used.

GPIO7 and GPIO9 belong to SPI until `config.txt` gives them back. Keep SPI on and its first chip select, which the panel uses, and drop the second chip select and MISO, which the panel doesn't use:

```
dtparam=spi=on
dtoverlay=spi0-1cs,no_miso
```

`/boot/firmware/overlays/README` lists `no_miso` under `spi0-1cs` on the Pi's own OS. Don't use `spi0-0cs`: it takes away the chip select the panel needs.

```json
"inputs": [{"type": "wiegand", "d0": "GPIO4", "d1": "GPIO7"}],
"latch": {"type": "pin", "pin": "GPIO9", "activeLow": false}
```

`frameGapMilliseconds` is the quiet that ends a card, 25 if left out. A 26-bit card sends its facility code and then its card number in five digits, so the card written 123-4567 sends 12304567, the one form the server keeps a card's number in. Any other length, such as HID's 35- and 37-bit formats, sends the number its bits make. A card is never logged; the journal says how many bits came and, for one not read, why.

Bringing it up:

1. Measure the reader's data lines, as above, and wire the divider or not.
2. Add the overlay line, reboot, and check that the relay stays off through the boot. `pinctrl get 4,7,9` shows GPIO7 and GPIO9 as plain pins once it took.
3. Put the `wiegand` input and the relay on GPIO9 in the settings and restart the reader. `journalctl -u makerhome-reader -f` says the reader has started.
4. Tap a card. The journal says "a card was read" with `bits=26`, or why it was not. The server answers it as it answers any card: assign the card to someone first.
5. Tap an assigned card, and check that the relay clicks at once, whatever the panel is still drawing.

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

An admin sets the reader up on the server's Hardware page. The server makes the reader's key, a regular API key, and shows it once, as text and as a QR code. Hold it up to the reader's scanner, on a phone or on the admin's screen. The reader checks it with the server's read of who is calling, saves it in `/var/lib/makerhome-reader/key` where only its own user can read it, and shows its waiting screen. It doesn't need a screen of its own for this, so a reader with no screen is set up the same way. The key is never logged, shown or sent to the access check.

The QR code carries the server's address after the key, like `mhk_AbCdEfGh1234_<32 letters and digits> https://members.example.org`. A reader whose settings name no server takes that one, saves it in `/var/lib/makerhome-reader/server`, and keeps it. So a fresh reader takes the first server whose key it sees: set it up before it's wired to a door, or put `server` in its settings when you install it. The key goes only to that server, only after the reader has checked the server's certificate, and never on to an address the server redirects to.

For the first hour after the Pi starts, by its own uptime, a scanned key is taken whatever the reader holds: a working key, a server fixed in its settings, a server it learned. Nothing on the screen says so: a reader that's set up shows its usual waiting screen, so this stays something whoever sets readers up knows about. The key is checked at the server it names, or at the reader's own where it names none, and only once that server takes it are the key and the server replaced, both or neither. That server then stands over the one in the settings, which aren't rewritten. The reader locks the door while it changes over and reads its state afresh. So a reader is set up again, or moved to another server, by turning the Pi off and on and scanning. A restart of the reader's service alone, by its watchdog, an update or by hand, doesn't open the hour again, and nor does setting the clock.

### Wi-Fi from the same scan

A Pi with no keyboard can get on Wi-Fi from the key's QR code. On the page that shows the key, type the network's name and password; the code is drawn again with the standard Wi-Fi code after the address, like `mhk_… https://members.example.org WIFI:T:WPA;S:Shop Net;P:secret;;`. Leave them blank and the code is the key's alone, and the reader leaves its network as it is.

The reader can't change the Pi's network itself, so it writes the network to `/var/lib/makerhome-reader/wifi`, readable by its own user only, and checks the key. `makerhome-wifi.path` sees the file and runs `makerhome-wifi` as root, which saves it with `nmcli` as the NetworkManager profile `makerhome-wifi`, brings it up and removes the file. NetworkManager keeps the profile with its other networks and joins it again after a restart whenever it's in range; a new network replaces it, and any network you set up by hand stays. That needs Raspberry Pi OS Bookworm or later, where NetworkManager runs the network, and the Wi-Fi country set (`sudo raspi-config`, Localisation options, WLAN Country), without which the Pi keeps Wi-Fi off. `journalctl -u makerhome-wifi` shows what it did; the password is never logged.

A network is taken when its key would be checked: in the first hour, or at a reader that isn't set up. One scan does it. A Pi with no network yet can't reach the server at first, so it says "Joining Wi-Fi" and checks the key again by itself every 10 seconds once it has an address, for up to 2 minutes. It holds the key in memory only while it waits. If the network never comes up it says "Wi-Fi not joined"; scanning anything else stops the wait.

After that hour a reader whose key works won't take another. It says "Set-up is closed, Turn the reader off and on, then scan the key within an hour" and changes nothing, so nobody can walk up to a working door with a key and move its reader to another record. Replacing or revoking its key on the server works too: its next heartbeat is refused, it says it isn't set up, and then it takes the new key. It never checks a key twice by itself: if something fails, scan it again.

A key that isn't taken is never ignored. The screen says why as a refusal, for as long as any refusal shows, a buzzer set for refusals sounds, the journal gives the reason and never the key, and nothing of the reader's key or server changes:

| The screen says | When |
|---|---|
| Set-up is closed, Turn the reader off and on, then scan the key within an hour | After the first hour, at a reader whose key works |
| Wrong server, To move it, turn it off and on, then scan the key within an hour | After the first hour, a key that names another server |
| Cannot reach its server, Turn the reader off and on, then scan the key within an hour | After the first hour, at a reader whose key can't reach its server |
| Key has no server, Scan the key from the Hardware page | A key alone, at a reader that belongs to no server |
| Key not read, Scan the key again | Text that begins as a key and isn't one |
| Key not good, Ask for the key to be shown again on the Hardware page | The server refused the key (401, or its hardware revoked) |
| Key not taken, Not on the building's network: check its network | The server takes calls only from the building's network (403) |
| Key not taken, Ask for the key to be shown again, or tell an admin | Any other refusal of the call |
| Too many tries, Wait a minute, then scan the key again | Over the server's limit (429) |
| Server not reached, Scan the key again in a minute | No answer, or a failure of the server's |
| Server not reached, No network: check the cable or Wi-Fi | The Pi has no network |
| Server not trusted, Check the address, or tell an admin | A certificate the Pi doesn't trust |
| Not ready yet, Waiting for the clock: scan again in a minute | The Pi's clock isn't set yet |
| Key not taken, The server sent it elsewhere: check the address | A redirect, which is never followed |
| Key not taken, The server's answer could not be read: tell an admin | An answer the reader can't read |
| Key not saved, The reader needs a look: tell an admin | The key could not be written |
| Key not taken, This reader cannot take a key | A reader built with no way to take a key |
| Wi-Fi not read, Check the network's name and password, then scan again | A Wi-Fi code after the key that isn't whole, or a password of the wrong length for its security |
| Wi-Fi not saved, The reader needs a look: tell an admin | The network could not be written for root |
| Wi-Fi not joined, Check the network's name and password, then scan again | The network didn't come up within 2 minutes of the scan |

A reset at the Pi moves a reader too, at any time:

```sh
sudo makerhome-reader-reset
```

It stops the reader, clears the saved key and the server it learned or took, starts it again, and says what it cleared. It leaves the settings alone, so a reader with `server` in its settings goes back to that server, and it tells you if a key loaded by hand in `/etc/makerhome-reader/key` is there, which the reader would use again. Nothing scanned and nothing the server sends resets a reader.

While it isn't set up, the screen says so and says to scan the key the Hardware page shows. The Pi's address is at the foot, for loading a key by hand into `/etc/makerhome-reader/key` instead. The reader looks there first, then at the key it saved, except that a key taken in the first hour comes first.

## Updates from the server

An admin uploads a release on the server's Hardware page, the program and its version, and presses **Update** on a reader's row, or **Update all**. The reader sees the order in its state read, waits a random time of up to a minute, then fetches the program and a statement of it that the server signs, and checks the signature against `/etc/makerhome-reader/release.pub`. Then it waits until the latch is off and nothing is open, and stops. Before the service starts it again, `makerhome-update`, a small program of its own that runs as root, checks the signature again itself, keeps the old program and swaps in the new one. The new one is on trial until it gets an answer from the server. If it hasn't within 5 minutes or 3 starts, the old one goes back, with nobody there. The reader can't write its own program, and an update never replaces `makerhome-update`.

A version lower than the one running is refused, unless the statement goes back from the version running, as the server signs it when an admin orders an earlier release. A refused, cut-off or put-back update is logged, reported as a fault, and not fetched again while the server names it. The reader carries on with the version it has. On a weak network a cut download is picked up from where it stopped next time.

The public key is made once on the server, and printed again whenever it's asked for:

```sh
./mh hardware make-release-key --type=reader
```

Save the block it prints as `release.pub` beside `install.sh` when a reader is set up; `install.sh` puts it in `/etc/makerhome-reader/release.pub`. A reader never fetches it. A key made again with `--replace` means doing this again at every reader.

A reader built before the server could update it asks for its version where the server has nothing, so update it by hand once: build it, copy it with `release.pub`, and run `sudo sh install.sh`.

For the stand-in, `signRelease` signs releases with a key of your own, and never goes on a reader:

```sh
signRelease keys -out ~/releaseKeys                      # once: release.key (keep it secret) and release.pub
signRelease sign -key ~/releaseKeys/release.key -version 0.4.0 -out statement bin/reader
signRelease check -key ~/releaseKeys/release.pub -statement statement bin/reader
```

[`docs/design.md`](../docs/design.md) HW-15 says what the server does.

## Hearing from the server

The reader asks the server for its state about once a minute. That's enough to show it's alive, but too slow for an admin who presses Unlock and stands waiting at the door. So the server tells the reader when something changes: it posts a small signed message to the reader, a hook, and the reader checks it and asks for its state straight away. On the bench that's about two seconds from Unlock to the relay. The message itself decides nothing. The door still only does what the state read says.

The reader listens on port 8437 (`hookPort` in the settings; 0 turns it off) and tell the server that port with each health report. The server sends to whatever address the report came from, so nobody types an address anywhere. The signature uses a secret the reader works out from its own key, so there's nothing new to load onto the Pi. The server has to be able to reach the reader on that port, and the reader's address has to be inside the building network set on the server. If a message gets lost, the minute's heartbeat picks the change up.

[`standards.md`](standards.md) has the details under Hearing the server's hook, and [`docs/design.md`](../docs/design.md) HW-7 says what the server does.

## Its health

The server notices a reader that goes quiet, but not one that's running with a fault. So the reader tells it: when a fault begins or clears, and again with every heartbeat. It reports a latch that didn't switch, an output that failed or couldn't be opened, an input that isn't answering, and an update refused, cut off or put back. Each fault is a short code, the part it's in, and a line of plain words, never a credential or anything about a person.

## On the bench

`standInServer` answers in the member system's place. It answers the access check, the read of who is calling and ending a session field for field as the real server does, orders updates, serves their files and takes health reports as it does, and plays what the server doesn't have yet: classes and demonstrations. It holds one piece of hardware, the bench reader, and takes any key it hasn't refused as that reader's. Once the reader listens for hooks, the stand-in will send them too, whenever a press on its bench pages changes the reader's state. On the Pi, `sudo sh install.sh --standin` installs it as a service too. It's for a bench only and never belongs on a reader at a real door. Its flags live in `/etc/default/makerhome-standin`:

| Flag | What it does |
|---|---|
| `-address https://localhost:8443` | The address a reader reaches the stand-in at, put after the key on `/bench/hardware`. Left out, the page shows the key alone; the stand-in never guesses it |
| `-pages :8080` | Serves the bench pages on a plain port, including the presenter's page at `/bench` |
| `-demonstration frontDoor` | Starts by telling the reader to play that demonstration, for two hours |
| `-releases folder -offers 0.4.0` | Serves releases from a folder, one folder for each version with its `program` and `statement`, and orders every reader to run that version |

The stand-in plays scenes and names demonstrations, which are different things. A scene is the stand-in acting as a real server for one place, such as the front door or the laser cutter. The reader asks it about every scan and switches its relay on the answer, so scenes are how you check the reader's real behaviour at a bench. It starts in `frontDoor`. A demonstration is the server telling the reader to act: the reader plays it by itself, asks nothing, and never switches its relay. The real server will do that too, and the stand-in plays its part.

Outside a demonstration, what you scan decides the answer. `refuse` is refused as not certified, `refuse-membershipLapsed` (or any other reason in the design) is refused with the stand-in's words for it, and `bare-membershipLapsed` is refused with no words, so the reader shows its own. `overdue` is allowed at a door with "Payment overdue", and `allow` is allowed even in a scene that refuses everyone else. `caller-overLimit` (or `caller-permissionMissing`, `caller-addressBlocked`, `caller-addressNotAllowed`, `caller-malformed`, `caller-requestTooLarge`) gets that one refusal of the caller, so you can see what the reader does with it. A phone badge is `mb.v1.<who>.<anything>`: it's allowed as any member, and refused as already used if the same text comes again; `who` as `expired` or `revoked` is refused as the server refuses those, and `newPhone` is allowed with "New phone enrolled". `scene:laserFree` plays that scene. Anything else is allowed, or refused where the scene says so. At a device, another person's scan while a session is open is refused as in use. `sudo systemctl kill -s USR1 makerhome-standin` puts it out of service, and doing it again brings it back. Out of service, a scan is refused as the server refuses it: "Out of service", and the reason cut to 20 characters.

With `-pages`, three plain pages are open to anyone on the network: `/bench` is the presenter's page (see below); `/bench/hardware` shows the key that "Set up" made, with `-address` after it, as text and as a QR code; `/bench/readers` lists each reader the stand-in has heard from, its version and its health. The key that page shows is a stand-in's, for a bench only.

To set the bench reader up: press "Set up" on `/bench`, which makes a new key and opens it, and hold the phone up to the reader's scanner. The stand-in refuses every key it had from then on, so a reader that was working says it isn't set up, and takes the new key. "Revoke" refuses every key until you press "Set up" again.

A phone won't trust the stand-in's home-made certificate, so on its HTTPS port it shows "Your connection is not private" and needs several taps to get past. That's why the bench pages are on a plain port too. On that one the phone's browser shows "Not secure" in the address bar and opens the page anyway. The API itself is never on the plain port. The real server does this on its own signed-in pages.

The reader checks the stand-in's certificate like any other, so its authority goes in the Pi's trust store once:

```sh
sudo cp /var/lib/makerhome-standin/authority.pem /usr/local/share/ca-certificates/makerhome-standin.crt
sudo update-ca-certificates
```

To try the reader with no hardware at all, use `typedLines` and the `standIn` latch. [`docs/benchChecklist.md`](docs/benchChecklist.md) is the list to work through at a real door or machine, and has the demonstrations of updates, faults and setting up with a key.

## Giving a demonstration

A demonstration is something the server tells the reader to do. An admin opens the reader on the server's Hardware page, picks a demonstration and starts it. Within a heartbeat the reader stops checking with the server and plays it by itself: it answers every card from the demonstration's script, and never switches its relay. The screens, the lights and the buzzer are the real ones, so it looks and sounds real. Only the server's page and the reader's log say a demonstration is playing. While one plays the reader reads its state every 10 seconds, so switching to another shows within about that. When the admin ends it, or its time runs out (two hours unless the admin says otherwise, a day at most), the reader goes back to checking every scan, by itself.

With the stand-in it's the same, on its bench page:

1. Put `-pages :8080` in the stand-in's flags in `/etc/default/makerhome-standin` and `sudo systemctl restart makerhome-standin`. Set `"showAnswers": true` in the screen's settings, or answers only show on the light and the buzzer.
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

The stand-in's pair is made by hand: its settings, with `"server": "https://localhost:8443"`, and a key go in `/etc/makerhome-reader/bench/standIn/` as `settings.json` and `key`. Each pair's settings must name its server, or the script refuses it: a server the reader learned from a scanned key isn't part of a pair, and isn't used while the settings name one. A key scanned in the first hour after the Pi started stands over every pair, so the script refuses to switch until `sudo makerhome-reader-reset` has cleared it. The stand-in takes any key but `revoked` and `notReader`, until you revoke its hardware or set it up: from then on it refuses every key it had.

Before it switches it saves the settings and key in use back into their own pair, so a change to the settings made in between stays with that pair. A key the reader took from a scan, in `/var/lib/makerhome-reader/key`, isn't part of either pair. The reader only uses it when `/etc/makerhome-reader/key` is missing or refused.

## Not settled in the design

Each of these is a proposal or a guess of the reader's, and the real server has none of them yet. To confirm, each one. Where the server answers one of the reader's own calls with not found, the reader leaves it alone for an hour and then tries once more.

- A waiting screen the server works out for itself for a tool or area out of service. To confirm.
- An optional `layout` in the access check's answer, naming how the answer is shown. The server hasn't built it. To confirm.
- One latch per reader, until ACC-20 says how a request names its device. Until then no call names one, and `device` in the settings is kept but not sent. To confirm.
- The health report's body: `PUT /api/v1/hardware/current/health` with `{"version": "0.3.0", "faults": [{"code": "inputDown", "part": "serialScanner", "text": "It is not answering: check its cable"}]}`, an empty list when well, answered 204. The server names the address and builds it later. The body is to confirm.
- `link` and `linkNote` in a `device` waiting screen, for signing up for the class it needs. The access check's answer carries no link, so for a refusal with `certificationMissing` the reader reuses the waiting screen's. To confirm.

All the addresses the reader calls are in [`internal/paths`](internal/paths/paths.go).

## Next

[`plugins/README.md`](plugins/README.md) shows how to add hardware. [`standards.md`](standards.md) has the rules for the code, and [`docs/design.md`](../docs/design.md) sections 10.4 to 10.7 say what a reader must do.
