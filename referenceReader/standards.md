# The reference reader: standards

How the reference reader is written, for the people who write it and the people who review it. The reader is a Go program, and the rest of MakerHome is not, so the rules for its code are here. `docs/codingStandards.md` points to this file and does not repeat it.

## What still comes from the project
- The rules of `CLAUDE.md` hold here: the vocabulary, no dates, no names of people, and the documents as the authority.
- These sections of `docs/codingStandards.md` hold here as written: **Hardware and network**, **Comments, documentation and voice**, and **Git**.
- What a reader must do is `docs/design.md` sections 10.4, 10.5 and 10.7. This file says how the program is built, and never what the access check answers.

## Go
- Naming, layout and formatting are Go's own. `gofmt` formats every file and `go vet` passes.
- The reader is one Go module, rooted at `referenceReader/`.
- Pure Go only, with no C. The reader is one file, built on another machine and copied to the Pi, and nothing else is installed there for it.
- A dependency is added with its reason in the change that adds it. A general library for the Pi's pins and buses is shared, and is started in one place, `internal/pins`. A driver for one part is that part's plugin's alone.
- An error is returned with what was being done when it happened, and is never dropped. Only `main` ends the program.

## Layout

| Path | What it holds |
|---|---|
| `cmd/reader/` | The reader's program: it reads the settings, makes the plugins they name and starts the loop. With `-reset` it clears what a scanned key brought, and nothing else. With `-latchOff` it makes the latch, which switches it off, and stops |
| `cmd/standInServer/` | The stand-in server, a program of its own that answers the access check as `docs/design.md` ACC-8 has it. It reads its flags and listens, and nothing more |
| `cmd/panelBench/` | The e-paper panel's test for real hardware, run by hand: it draws fixed pictures each way and prints how long each took |
| `cmd/update/` | The step that swaps the reader's program, run as root before each start and every minute: installed as `makerhome-update` |
| `cmd/wifi/` | The step that joins a Wi-Fi network a scanned key carried, run as root by a path unit when the reader leaves one: installed as `makerhome-wifi` |
| `cmd/demoCards/` | Makes `demoCards.pdf`, the page of cards a presenter scans, from the stand-in's cards. `go generate ./internal/standin` runs it |
| `cmd/signRelease/` | The tool for whoever signs releases: makes the key pair, signs a program, checks one. It never runs on a reader |
| `plugins/` | What a plugin is built on: the input, output and latch interfaces, the status and the event, the lists the plugins register in, and a block of settings |
| `plugins/builtin/` | The list of the plugins built into the reader, one line each |
| `plugins/inputs/` | Where a scanned credential comes from, one folder for each plugin: a serial scanner, a keyboard scanner, typed lines, a card reader on Wiegand |
| `plugins/outputs/` | What tells the person, one folder for each plugin: the screen, a pin for a light or a buzzer, the log |
| `plugins/outputs/screen/panels/` | What the screen draws on, one folder for each panel: the e-paper panel with the reader's own driver, and a file |
| `plugins/outputs/screen/layouts.go` | The screen's named layouts, and what a layout draws with |
| `plugins/latches/` | What is switched, one folder for each plugin: a relay pin, and a stand-in that only records |
| `internal/core/` | The loop: scan, ask, act. It knows the plugins only through `plugins/` |
| `internal/settings/` | Reads the reader's own settings and hands each block to its plugin |
| `internal/pins/` | Opens the Pi's pins by name. The one place the pin library is started |
| `internal/accesscheck/` | The one caller of the server: the access check, the read of who is calling, which also checks a scanned key, the health report and the release's files |
| `internal/paths/` | The address of every call to the server, in one place, which the caller and the stand-in share, and the path the reader takes the server's hook at |
| `internal/hooks/` | The server's hook: the secret worked out from the key, the check of a signature and its time, and the port it is taken at. Not built yet |
| `internal/release/` | What a signed release is: the statement, its signature, and the order of versions |
| `internal/update/` | An update's two halves: the reader's, which fetches and checks, and root's, which checks again and swaps |
| `internal/wifi/` | What a Wi-Fi network is: the standard Wi-Fi code read and checked, the file the reader hands it to root in, and the arguments of `nmcli` |
| `internal/demonstration/` | The named demonstrations and the script each plays, which the reader plays from and the stand-in's scenes are made of |
| `internal/standin/` | What the stand-in server answers, which its program and the tests share: its one piece of hardware, its scenes, the demonstration it names, the cards a presenter scans, and its bench pages |
| `internal/endtoend/` | The test of the whole reader against the stand-in server, with no hardware |
| `etc/` | The example settings file, the services that run the reader and the bench's stand-in on the Pi, the script that installs them, the command that resets a reader at the device, and the bench's script that swaps the reader between two servers |
| `docs/` | The vendor manual for each piece of hardware, with its source and version, and the checklist for a bench |
| `docs/screens/` | The gallery: a picture of the screen for every scene, every card and every demonstration, which a test draws again and compares |
| `demoCards.pdf` | The page of cards, made by `cmd/demoCards` and never by hand |

## The loop and its parts
- The loop is the same program at a bench, at a door and at a device. It reaches a scanner, an output, the latch and the server through four interfaces, and each has a stand-in beside the real one. Which are used is a setting.
- Inside the reader, a plugin is a folder under `plugins/` that connects one type of input, output or latch to the loop. In the rest of the MakerHome documents the word means the server's plugins, which are another thing.
- A plugin implements one interface of `plugins/` and registers itself under its type, the name the settings file calls it by. The reader makes a plugin by looking its type up. Nothing outside a plugin names its type.
- Adding a type of hardware is adding a plugin: its folder, and one line in `plugins/builtin/`. The loop, the settings and the other plugins do not change. `plugins/README.md` says how.
- A plugin owns its block of the settings file. It decodes the block itself, refuses a word it does not know, and reports every problem in plain words. It opens nothing until every block has been read.
- A plugin never switches the latch by itself, never keeps or logs a credential, and never blocks forever: an input's Run returns when its context ends, and an output's Show returns when its draw is done.
- A plugin can keep a list of its own the same way. The screen keeps one for its panels.
- A reader has any number of inputs and outputs, and one latch. Two scanners, or a scanner and a card reader, are two inputs. Several latches, for a controller with several relays, wait until `docs/design.md` ACC-20 gives the shape of a request that names its device.
- A scanner and a latch are all a reader needs. Every output is optional: a screen, lights and a buzzer are each fitted or not, and the loop does not know which.
- The loop tells the outputs what state the reader is in: not set up, ready, allowed, refused, a session ended, the server out of reach, out of service, out of order. Each output shows a state in its own way.
- An output is only ever handed a status. A status is comparable, and the loop never hands an output the same status twice.
- Every change of what is shown goes through the loop. The waiting screen the server sends comes with the heartbeat, and the loop puts it in the status.
- Words in a status are for a person and can name one or a class. An output that keeps what it is given, such as the log, writes the state and the reason's code and never the words.
- An input that fails is started again every few seconds. While one is down, a reader that is otherwise ready shows a fault, and goes on answering what its other inputs read.
- An output that cannot be opened, such as a panel that does not answer, is tried again every half minute. The reader runs without it meanwhile.
- A slow output never holds the loop. A screen that takes many seconds to draw is given the newest state when it is free, and states it missed are not drawn.
- An output that fails, or cannot be opened, is logged and left out. It never stops a scan from being answered. An input or the latch that cannot be made stops the reader from starting.
- The same credential scanned again within the settings' `repeatGuard` is ignored.
- A member's phone badge begins `mb.v1.`. The same badge scanned again within 20 seconds, its whole life, is ignored, whatever was scanned between and however the first was answered, so a badge is never sent twice. The reader keeps only the last badge, in memory, for those 20 seconds, and never logs or shows it. A different badge is sent at once. The prefix and the 20 seconds are constants in `internal/core`, not settings: they are the server's rule.
- A check is sent once. One that gets no answer within `callTimeout` is a server out of reach, and is never sent again. A scan read while a check is unanswered waits for it, and is then sent. No scan is kept to send later.
- The reader says the server is out of reach only after more than one heartbeat in a row has failed. A scan that cannot reach the server says so at once.
- A reader with no key, or whose key the server refuses, is not set up. It says how to set it up by scanning the key the server shows, shows its own network address, and looks for its key again by itself. Until a key is scanned it asks the server nothing, and nor does a reader that belongs to no server.
- A heartbeat that fails is tried again after `keyCheck` seconds, so a reader whose server or clock comes back recovers within seconds.
- Every fault the reader shows by itself says what a person can do about it.

## The server's refusals
- A 200 to the access check is a decision. Only a 200 whose `allowed` is true switches the latch on.
- A check answered with the reason `keyInDemonstration` is no refusal to show. The reader asks its state at once and enters the demonstration it finds, and answers that scan from its script. Where the state names none, the scan shows "Not checked, Scan again".
- The reader refuses an empty scan, or one over 512 characters, itself, and never sends it.
- 401 is not set up. The latch stays off.
- 403 `permissionMissing` is out of order: the reader may not ask now. It sends no check, and reads who is calling until `access.access.check` is among `permissionsHeld` again. A read without that permission is the same.
- 403 `addressBlocked` is out of order.
- 403 `addressNotAllowed` is a call from outside the building's own network. The reader keeps its key, shows out of order with words that say to check its network, sends no check, and reads who is calling at its own pace until it is answered.
- 429 `overLimit` refuses every scan and asks nothing until the seconds in `Retry-After` have passed.
- 400 `malformed` and 413 `requestTooLarge` are the reader's own fault: out of order, and logged.
- 500, 503, and no answer within `callTimeout`, are out of reach.
- A refusal is logged with its status, its code and its `MH-Request-Id`, never with a credential or the two lines.
- A server that answers the health report with not found (404, or the code `notFound`) does not offer that call. The reader logs it once, does not ask again for an hour, then tries once more, so a server that gains the call is noticed with no restart. A 404 to the access check or the read of who is calling stays a fault.
- The heartbeat is the read of who is calling, `GET /api/v1/integrationKeys/current`, with no id. Its `hardware` carries `screen`, `demonstration`, `inService` and `outOfServiceReason`. A server from before hardware sends no `hardware` and sends them at the top, so the reader reads them inside `hardware` first, and at the top where `hardware` is absent or null. It ignores every field it does not use.
- The reader also reads the names of the state read's fields that a server of an earlier form sends, and the server's own name wins where both come: `location` before `place`.
- The pace is the first that is a whole number above zero of the top-level `heartbeatIntervalSeconds`, the top-level `expectedEverySeconds`, and `hardware.heartbeat.expectedEverySeconds`. The reader asks at least twice in that time, and never more often than every 10 seconds. A reader's key is to be made with a pace of two minutes, so the reader asks once a minute: the heartbeat shows that it is alive and brings a change whose hook was lost (`docs/design.md` HW-7).
- The hardware's `type` (or `kind`), its `area` and when the key runs out (`expiresAt`, or `endsAt`) are not read.
- A `hardware` whose `state` is `revoked` (or `cutOff`) or `retired` is a refused key. Any other state, such as `online`, `offline` or `working`, or none, is a key that works, and the access check decides each scan.
- Where `hardware.location`, or else `hardware.place`, names a place and the waiting screen's values name none, the waiting screen shows the place's name.
- `hardware.inService` false is out of service, and `hardware.outOfServiceReason` says why. A missing `inService` is in service, and a null reason is none.

## Its health
- The reader tells the server its health: every fault it has now, each a short code, the part, and a short text in plain words. An empty list says it is well.
- It tells the server when a fault begins or clears, and again with every heartbeat, so a report that was lost is sent again.
- The faults are: the latch did not switch, an output failed or could not be opened, an input not answering, and an update refused, cut short or put back. Each names its part.
- A report never holds a credential, a key, or anything about a person.
- A report that fails is logged once and changes nothing else.
- With the report the reader is to say the port at which it takes the server's hook, as `hookPort` (Hearing the server's hook). Not built yet.

## Hearing the server's hook
This section is the design, and none of it is built yet. What the server sends, and why, is `docs/design.md` HW-7.
- The server tells the reader that something changed by a hook: a POST to the reader, signed, as the contract's `webhooks.hookDelivery` describes it for any receiver. The reader checks it and then makes its ordinary state read. The hook decides nothing. Everything the reader does comes from that read, as before.
- The hook's secret is worked out from the reader's key and held in memory alone: HKDF with SHA-256 from the standard library's `crypto/hkdf`, over the key's whole text, with no salt and the label `makerhome.hookSigning.v1`, 32 bytes, written as 64 lower-case hexadecimal characters. It is worked out again whenever the key changes, and a reader with no key has none.
- The signature is the lower-case hexadecimal HMAC-SHA-256 of the `MH-Timestamp` value, a full stop and the body as received, keyed with those 64 characters as text. It is compared with `MH-Signature` in constant time.
- A hook whose time is more than 300 seconds from the reader's own clock, either way, is refused, though its signature is right.
- A hook that passes is answered 204 before anything else is done. One that fails is answered 401 and does nothing. The reader reads no field of the body.
- The reader takes `POST /hook` and nothing else: another path is 404 and another method 405. A body is 16 KiB at most and the headers 8 KiB, a request has 5 seconds to arrive and its answer 5 seconds to leave, no connection is kept open, and 8 are served at once.
- It takes hooks on the port the settings give as `hookPort`, 8437 where they give none, on every address of the Pi. `hookPort` 0 is no port, and the reader then lives by its heartbeat alone.
- Taking a hook never touches the latch, the outputs or a session. It tells the loop that a state read is wanted, and the loop makes it: one read at a time, one more after it where a hook came meanwhile, and no more than one a second however many hooks come.
- A state read made for a hook is the heartbeat, and the next one is counted from it. An unlock is held only by an answered read, so no number of hooks holds a latch on or moves its deadline.
- The reader tells the server its port in each health report, as `hookPort`, and no address: the server sends to the address the report came from. A report the server refuses for that address, `addressRefused`, is logged once, shown as the fault `hookAddressRefused` of the part `hooks`, and sent again without the port, and the reader offers the port again after an hour.
- A lost hook is no fault. The heartbeat brings the change within a minute, and a door or a tool kept unlocked is still read every 15 seconds.
- The log says that a hook was heard, or refused and why: `signature`, `time` or `malformed`. It never holds a body, a signature or the secret.
- The stand-in server sends the hook as the real server does. It keeps each reader's port and the address it called from, works the secret out from the key that reader calls with, and posts a signed `hardware.changed` whenever a press on its bench pages changes what the reader's state read says. `-hooks=false` holds them back, to show a change arriving by the heartbeat.

## Setting up with the server's key
- An admin sets the reader up on the server's Hardware page, which makes the reader's key, a regular API key, and shows it once as text and as a QR code. This is the way to set a reader up by a scan.
- A key is `mhk_`, 12 letters and digits, `_`, and 32 letters and digits.
- A key as scanned is the key alone, or the key, one space and the address of the server that made it: `mhk_AbCdEfGh1234_<32 letters and digits> https://members.example.org:8443`. The address is https, a host name or an IP address (IPv4, or IPv6 in brackets), and a port or none, with nothing after it but one slash.
- The reader tells a key from a credential by that form alone, in one function. A scan that begins `mhk_` and is not of that form is neither a key nor a credential. The reader says it could not read it, and sends it nowhere.
- A reader belongs to one server. The order is decided in one function, `find` in `cmd/reader`: a server taken in a first hour, else the one its settings name as `server`, else the one it learned, else none. Where the settings name none, the reader learns the server named by the first key it takes, and saves it with the key in its own folder. From then on that is its server, across restarts.
- For the first hour after the computer starts, `core.FirstHour`, a scanned key is taken whatever the reader holds: a working key, a server fixed in its settings or one it learned. It is checked at the server the key names, or at the reader's own where it names none, as below, and only on a 200 are the key and that server saved, both or neither. That server stands over the one in the settings from then on, which are root's and are not rewritten. A key taken so also stands over a key loaded by hand, and the key loaded by hand, which belongs to the settings' server, is never offered for a taken server. The server and the key are read as one pair, under the lock their writes take. The reader then locks, whether or not its old key still worked: a session open is ended as `stopped`, told to the old server where it still holds a key for it, a demonstration is left, the latch goes off, which ends an unlock, and the state is read afresh from the new server. The latch is never switched on by taking a key.
- The hour is measured by the computer's uptime, `/proc/uptime`, the kernel's count since boot, never by the wall clock, so a clock set back or forward neither opens nor lengthens it, and a restart of the program alone, by the watchdog, an update or a crash, does not open it again. An uptime that cannot be read closes the hour. Once closed it stays closed for the life of the program. The reader logs once as it starts whether the hour is open, with its uptime and `openUntilUptime`. The length is a constant, not a setting.
- The hour is never shown. A reader that is set up shows its own waiting screen through it, so that taking a key over a working one stays known only to whoever sets readers up. A reader that is not set up shows its not-set-up screen, which says to scan the key, at any time. The hour is still read on every pass of the loop, so an uptime that cannot be read closes it the moment it happens.
- A reader that has never been set up takes the first server whose key it is shown. So a reader is set up before it is wired to a latch, or its server is fixed in its settings at install.
- Two addresses name the same server when their scheme, their host without regard to case, and their port, 443 where none is given, are the same. An IP address is compared however it is written. A path is not compared.
- After the first hour, a reader that belongs to a server uses nothing from a key that names another. It says it belongs to another server and is turned off and on, or reset at the reader, to be moved. A key that names its own server, or none, is used as below.
- A reader that belongs to no server asks the server nothing: no heartbeat and no check. It shows not set up, and a credential scanned is not sent. A key that names no server says the key does not say which server, and to scan the key from the Hardware page.
- A reader that is not set up checks a scanned key with the read of who is calling, `GET /api/v1/integrationKeys/current`, at its server, the key in `MH-Integration-Key` as on every call. The key is sent only once the server's certificate is checked, so a server the reader does not trust is given nothing, and a redirect is never followed. The reader saves the key, with the server where it learned one, only on a 200 that says the key works, then reads its state with it at once.
- After the first hour, a reader whose key works never takes a key, and nor does one in a demonstration. Where it is reaching its server, it says set-up is closed and to turn it off and on, and changes nothing. An admin can also replace or revoke its key on the server: its next read is refused, and it is not set up.
- After the first hour, a reader whose key cannot reach its server keeps the key. A fault in the network must not let any key move a working door's reader. Shown a key, it says it cannot reach its server and to turn it off and on.
- A reset at the reader, `sudo makerhome-reader-reset`, stops the reader, clears the key it took from a scan and the server it learned or took, and starts it again. It clears nothing else: not the settings, a key loaded by hand, the release key or what an update fetched. It prints what it cleared in plain lines, says where a key loaded by hand or a server fixed in the settings would be used again, and never prints a key.
- Nothing scanned and nothing the server sends resets a reader.
- A scanned key is never sent to the access check, in any state.
- A key the server refuses as no credential (401), or whose hardware it says is revoked or retired, is not good. The reader says so and to ask for the key to be shown again on the Hardware page. A 403 `addressNotAllowed` says the reader is not on the building's network. A 429, a clock not set, a server whose certificate the reader does not trust, a redirect, an answer it cannot read and no network are each said in plain words. Any other failure is said in plain words. The reader never checks a key again by itself, but for a key whose scan carried a Wi-Fi network that is not up yet (Wi-Fi from a key): a person scans again.
- A scanned key that is not taken is never ignored. It is shown as a refusal, state `refused` with `SetUp` set, for `refusedFor`, so a light or buzzer set for refusals shows it, and a screen draws it whether or not it shows answers. The log gives its reason, never the key or the scanned text, and nothing of the reader's key or server changes. The two lines are, by case: after the hour at a reader whose key works, "Set-up is closed, Turn the reader off and on, then scan the key within an hour"; a key for another server after the hour, "Wrong server, To move it, turn it off and on, then scan the key within an hour"; a key that cannot reach its server after the hour, "Cannot reach its server, Turn the reader off and on, then scan the key within an hour"; a key with no server at a reader with none, "Key has no server, Scan the key from the Hardware page"; text that begins as a key and is not one, "Key not read, Scan the key again"; a 401, "Key not good, Ask for the key to be shown again on the Hardware page"; a 403 `addressNotAllowed`, "Key not taken, Not on the building's network: check its network"; any other refusal of the call, "Key not taken, Ask for the key to be shown again, or tell an admin"; a 429, "Too many tries, Wait a minute, then scan the key again"; no answer or a failure of the server's, "Server not reached, Scan the key again in a minute", or with no network "Server not reached, No network: check the cable or Wi-Fi"; a certificate not trusted, "Server not trusted, Check the address, or tell an admin"; a clock not set, "Not ready yet, Waiting for the clock: scan again in a minute"; a redirect, "Key not taken, The server sent it elsewhere: check the address"; an answer it cannot read, "Key not taken, The server's answer could not be read: tell an admin"; a key that cannot be saved, "Key not saved, The reader needs a look: tell an admin"; a reader built with no way to take a key, "Key not taken, This reader cannot take a key". "Turn off and on" is said, never "restart", since a restart of the service alone does not open the hour.
- A scanned key is never logged or shown, as a credential is not, and is kept only in the reader's own key file. The address a key carries is logged only by itself.
- A reader with no screen is set up the same way.

## Wi-Fi from a key
- A key as scanned may end with the standard Wi-Fi code after one more space, after the address or after the key alone: `WIFI:`, the fields `T` (`WPA`, `SAE`, `WEP` or `nopass`), `S`, `P` and `H`, each a letter, a colon and a value ended by a semicolon, a value escaping `\ ; , : "` with a backslash, and one more semicolon at the end. It runs to the end of the scan, spaces and all. It rides on the key's line because a scanner sends each line as a scan of its own.
- A key with no Wi-Fi code leaves the Pi's network as it is.
- The network is used only where the key would be checked: in the first hour, or at a reader that is not set up, after every reason not to take the key has been ruled out. It is read and checked before the key is checked: a name of 1 to 32 bytes, a password of the length its security takes, and no control character. A code that does not pass shows "Wi-Fi not read" as a refusal, and the key is not checked.
- The reader never changes the Pi's network itself: its user has no power over it, and that hardening stays. It writes the network as JSON to `wifi` in its own folder, mode 0600, by a new file renamed into place, and then checks the key.
- One scan is enough. A key that then cannot reach its server, or finds no network, is held in memory alone, never written, logged or shown, and the screen says "Joining Wi-Fi, Then the key is checked: this takes up to 2 minutes", in the not-set-up state, so nothing set for refusals fires while it waits. Every 10 seconds, `core.JoinRetry`, while the Pi has an address, the reader checks the key again. A key taken is saved as from a scan. A refusal of any other kind ends the wait and is shown as the answer to a scan. After 2 minutes, `core.JoinWait`, it says "Wi-Fi not joined, Check the network's name and password, then scan again" as a refusal and forgets the key. Anything else scanned ends the wait at once. Both lengths are constants, not settings.
- `makerhome-wifi.path` starts `makerhome-wifi.service` while that file exists. The step runs as root: it opens the file never following a link, takes only a plain file of 4,096 bytes at most, removes it whatever it holds, reads it with no field it does not know, and checks the network again. It saves the network with `nmcli` as the one NetworkManager profile `makerhome-wifi`, deleting the reader's earlier one, and brings it up. `nmcli` is run with its arguments directly, never through a shell. A network out of range is still saved, and NetworkManager joins it once it is in range. A profile the Pi was given by hand is never touched.
- NetworkManager runs the network on Raspberry Pi OS from Bookworm on, and its own command line is how the Pi's documentation says to set a network up without a desktop (section 21 of `docs/design.md`). The profile is NetworkManager's, kept where it keeps every profile, readable by root alone, so the reader writes no file of the network's own and nothing has to be escaped.
- A Wi-Fi password is never logged or shown, by the reader or by the step: what `nmcli` says is logged with the password taken out. The network's name and its security are logged.
- A reset at the reader does not touch the network.
- The not set up screen says "Not set up" and to scan the key the Hardware page shows, with the address to load a key by hand at its foot. It keeps the heading bar and draws in black only.

## Updating from the server
- The server names the version a reader should run in its state read, as `hardware.release.version`, and none where `release` is null or absent. The reader looks at the last state read every `updateCheck` seconds and as it starts, and makes no call of its own for it but where it has read none.
- A release is the program and a statement: its version, size and SHA-256, signed with Ed25519 by the release key. The release key's private half is never on a reader. Its public half is `release.pub`, beside the settings, put there by the install script and never fetched from the server.
- A version is numbers with dots, such as 0.3.0, at most 32 characters.
- A version older than the one in place is refused, unless its statement names the version in place in `backFrom`. A statement that allows going back allows it from that one version only.
- The reader fetches the statement, checks its signature and version, then fetches the program, going on from where a cut download stopped. A program whose length or SHA-256 is not the statement's is never handed over.
- Once the program is checked, the reader stops when the latch is off, no session is open and no answer is on show. The service manager starts it again.
- Before each start, `makerhome-update apply` runs as root. It copies what the reader fetched into its own folder, following no link, checks the copy against the release key itself, keeps the previous program, and puts the new one in place in one step.
- A new program is on trial until it has had any answer from the server. It writes its version to a mark in its own folder when it has.
- A program that has not done so within 5 minutes or 3 starts is replaced by the previous one. `makerhome-update check`, run every minute by a timer, puts back a program that runs and never reaches the server.
- The step that swaps is a program of its own, which an update never replaces.
- A version that was refused or put back is not fetched again while the server names it.
- An update refused, cut short or put back is logged and reported as a fault. The reader keeps working on the version it has.
- The reader's program is root's, mode 0755. The reader's user can write nothing but its own folder.

## Screens and layouts
- The layouts are the reader's, and each has a name. The server sends a layout's name and its words, and never a picture.
- A layout is added the way a panel is: it registers under its name in the screen plugin. A layout for the waiting screen and a layout for an answer are kept in two lists.
- What the reader shows with no server is its own: not set up, out of reach, a fault, and out of service where the server said only that. Nothing the server sends takes their place.
- The settings' words are the welcome layout's values until the server sends a waiting screen, and whenever it sends none.
- Every value is one line of plain text, never a list. Control and formatting characters become spaces, and a text is cut at 200 characters. A screen keeps at most 8 values. A layout that shows several lines reads several values, such as `note`, `note2` and `note3`.
- An empty layout means the server set no screen, and the settings' words are shown.
- A layout name the reader does not know is drawn with the plain layout, `message`, which shows the lines or the values it was given. A value a layout does not know is ignored, and one it is not sent is blank.
- A link is drawn as a QR code only if it begins `https://` or `http://`.
- Nothing the server sends for a screen can make a call fail or the reader stop.
- Every layout shares the heading bar and the connection mark. A layout draws below the bar, in black only, so a change of layout or state changes no red pixel. The bar's heading is the one in the server's last waiting screen, or the settings' while the server sends none, so only a new heading changes red.
- A refusal shows why in a few large words and what to do framed under it. When the server sends a reason and no words, the reader shows words of its own for the reason. It never shows the reason's code.
- A session shows the clock time it ends, never a count, so the screen is not drawn again each minute.
- A device's waiting screen with a `link` shows it as a QR code at the left, with the rest beside it and `linkNote` at the foot, or "Scan to sign up for the class" where the server sends none.
- A refusal for `certificationMissing` at a device whose waiting screen has a `link` shows the same QR code and note beside the two lines. The answer carries no link, so the reader reuses the waiting screen's. No other refusal shows a link.

## From power on
In order:
1. The reader reads its settings. Settings that would not work stop it before anything is opened, and the service starts it again.
2. The latch is made, and is off. Only then is anything else opened.
3. The inputs and the outputs are made. One that cannot be opened is tried again as above.
4. The reader looks for its server and its key and, with both, asks the server for its state. Only then is the first status shown. A panel that kept its last picture with no power is drawn once, in full, with what the reader is doing, and never with a "starting" picture first, which would cost a full draw.
5. Until the Pi's clock is set from the network, the server's certificate is not yet valid. The reader shows "Starting, waiting for the clock to be set". It does not count as a refused key or a server out of reach, and the reader tries again every `keyCheck` seconds.
6. With no network, the reader says so. With no key it says how to set it up by scanning the key the server shows, with the address to load a key at. With a key the server refuses it is not set up. With the server out of reach it says so. It goes on trying each of these by itself, with no restart.
7. A restart forgets any session that was open, and every end it had not sent. The latch is off after it. Where a state read names a session the reader does not hold, it ends that session at the server as `stopped`, at the moment the program started, once for that id. Where it names the session the reader holds, or none, nothing changes.

On a stop the latch goes off, an open session is ended at the server as `stopped` with one try of `callTimeout` at most, the outputs are told the reader has stopped, and they have 75 seconds to show it. The service gives the reader 90 seconds before it is killed.

An interrupt, a stop, a hang up and a quit are each caught, and stop the reader as above. The loop tells the service manager's watchdog it is alive on each pass and before each call to the server, over the socket `NOTIFY_SOCKET` names, and waits at most 10 seconds between passes. `callTimeout` is at most 20 seconds, and settings that say more are refused, so one call always ends well within the watchdog's 30 seconds. While the outputs show that the reader has stopped, it goes on telling the watchdog every 10 seconds, so a reader that stops by itself is never killed in the middle of a draw. The service's watchdog kills a reader that says nothing for 30 seconds, and starts it again. Where nothing names a socket, as at a bench or in a test, nothing is sent. After every stop of the service, a kill included, the service runs `makerhome-reader -latchOff`, which makes the latch, so switches it off, and does nothing else. The install switches on the Pi's hardware watchdog through the service manager, which restarts a Pi that hangs whole.

## Deciding nothing
- The server's answer is the only thing that switches the latch on. No setting, flag, build, input or plugin makes the reader allow. A latch plugin switches only when the loop tells it to.
- During a session the server decides what a scan means. An allowed answer that names the open session keeps it on for its seconds from then, or the reader's own time where it gives none. A scan off is answered not allowed, with the reason `sessionEnded`, the session's id and the two lines: where that is the session the reader holds, it switches off and forgets it; otherwise the latch is left as it is. Either way the two lines are shown as a session ended, which is neither a yes nor a refusal, and nothing is sent. A refusal leaves the session as it was. An answer that is not allowed never switches the latch on, whatever else it carries.
- The reader ends a session at the server with `POST /api/v1/toolSessions/{id}/end`, its reason and the moment, in UTC to the millisecond: `done` for Done, `timeUp` for its time running out, and `stopped` where the reader switches off for its own cause: a heartbeat that says out of service, which also switches the latch off and shows out of service, entering a demonstration, the latch failing to switch, an allowed answer for another session, a session its state names that it does not hold, and a stop. `idle` is never sent: the reader has no input that says a tool is idle.
- An end answered 404, or the code `notFound`, or 400 `malformed`, is dropped and logged once with its status, its code and its `MH-Request-Id`. One answered 429 waits for its `Retry-After`. Any other failure, and no answer, keep it to send again: at most 20 are kept, in memory, the oldest dropped with a log line, and they are sent in order, one call at a time, after the server's next answer of any kind but a failure of reach.
- While the server cannot be reached, a session open before keeps the latch to its own time or Done, as it was allowed online. A new scan is refused.
- The stand-in server is a separate program and is never part of the reader. At a bench the reader's real request goes to it.
- A scene is the stand-in acting as a real server for one place. A scene card is a credential like any other: the reader sends it, and the stand-in answers it with a refusal.
- A scanned credential is sent as it was scanned, less the line ending. It is never changed, kept, logged or shown. What a person sees is the two lines the server sends back.
- The latch is off when the reader starts, when it stops, and when anything fails. A server that cannot be reached is a refusal.
- The server's state read is the only thing that unlocks a door, as its answer to a check is the only thing that opens one. The hardware in it carries `unlockedUntil`, a moment in UTC or null. The reader reads it inside `hardware` alone, so a server from before hardware never unlocks. Absent, null or a value that is not a moment is locked, and the last is logged once.
- An answered state read whose `unlockedUntil` is ahead of the reader's own clock holds the latch on, in the state `unlocked`, which shows "Unlocked" and "No scan needed". It holds until the first of: that moment by the reader's own clock; a state read that gives no moment ahead, says out of service or names a demonstration; and one heartbeat and `callTimeout` after the last answered state read. A clock that goes back past that read ends it too.
- A state read or a check that fails locks at once: no answer, a refused key, a refused call, a 429 or a clock not set. It does not wait for the misses that show the server out of reach. A failed health report or end of a session does not lock by itself, and the deadline still locks within one heartbeat and `callTimeout` of the last answered state read.
- While unlocked the heartbeat comes at least every 15 seconds. With a `callTimeout` of 5, a change reaches the door within 15 seconds and a lost server locks it within 20.
- Being unlocked is held apart from what a check opens, and the latch is on while either holds. A check's time running out, Done, a scan off or a session ending never locks a door kept unlocked, and the end of an unlock never cuts a check's or a session's own time. A scan while unlocked is sent and answered as always, and its answer is shown briefly. A refusal does not lock.
- Every path that puts the latch off for the reader's own cause ends an unlock: a start, a stop, the latch failing to switch, a refused key. Nothing of it is kept on disk, so a restart is locked until its first read.
- The log says when an unlock begins, with its end, and when and why it ends: `until`, `notSaid`, `outOfService`, `demonstration`, `noAnswer` or `stopped`.
- A reader located at a tool is to hold its latch for an unlock as one at a door does: the machine is on with nobody signed in, and the screen says Unlocked (`docs/design.md` EVT-39, HW-16). A scan there is sent and answered as always, and a session it opens runs to its own end. That is not built yet. As built, a reader located at a tool is never unlocked: where `hardware.location`, or else `hardware.place`, is of the type `tool` (or the kind `tool`), `unlockedUntil` is ignored, logged once without its value.
- A reader that cannot reach the server never unlocks, whatever it read last (`docs/design.md` ACC-11, P9).

## Demonstrations
- A demonstration is the server telling the reader to act. Its state read names one, with when it ends. The reader then plays the named demonstration from `internal/demonstration`.
- Only the server's state read starts a demonstration. No setting, flag, build or scanned code starts one.
- Only the server chooses which demonstration plays. A scene card in a demonstration changes nothing, and says the demonstration is chosen at the server.
- The latch is never switched on in a demonstration, whatever happens. A demonstration can only keep a door shut.
- A demonstration is never unlocked. Entering one locks a door kept unlocked first, and a state read that names one never unlocks, whatever its `unlockedUntil` says.
- Entering a demonstration ends any session open at the server as `stopped`, and switches the latch off.
- A scan in a demonstration is not sent to the server. The demonstration's script answers it. It is still never kept, logged or shown.
- A session in a demonstration plays as a real one does, on the screen alone: its time, Done, and scanning again.
- A demonstration's screens are the real ones. The server's page and the reader's log say a demonstration is playing. Every status the loop shows in one carries its name, for an output that wants it.
- A name the reader does not have, or cannot read, plays no demonstration. The reader shows "No such demonstration", keeps the latch off and refuses every scan. It never checks with the server under a name it does not know.
- The heartbeat goes on in a demonstration, at least every 10 seconds, so a change made on the server shows soon. When the state read names none, the reader leaves it, goes back to its own pace and asks the server for every scan again. Entering a demonstration waits for the reader's own pace.
- The reader leaves a demonstration by its own clock at the end time the server gave, and asks its state at once. An end time that has passed when the read arrives, or is more than 25 hours ahead, says the Pi's clock and the server's disagree. The reader then keeps to the server's reads to end it.
- A refused key or a refused call ends a demonstration at once. A heartbeat with no answer leaves it playing for 30 seconds from the first one. Then the reader leaves it and shows the server as out of reach.
- Lights, a buzzer and the screen show a demonstration's answers as they would real ones. The log says when a demonstration begins and ends and which, and writes its screens as a demonstration's, never as a state.
- Faults, the health report and fetching an update go on in a demonstration. The reader does not stop for an update while one plays.

## What is kept on the Pi
- One secret: the reader's key. It is in a file of its own, owned by the reader's user, mode 0400. It is never in the settings file, on the command line, in a log or in the repository.
- The reader runs as a service of its own user, `makerhome-reader`, which has no login and is never root. Its groups give it the serial port, the keyboard input, the pins, SPI and I2C, and nothing more.
- The settings file is JSON, at `/etc/makerhome-reader/settings.json`, owned by root and read by the reader's group. The folder is read-only to the reader. The settings file holds no secret: the server's address, where it fixes one, which plugins are fitted, and their pins and ports.
- A key loaded by hand is `/etc/makerhome-reader/key`. A key the reader took from a scan is `/var/lib/makerhome-reader/key`, the reader's own folder, mode 0700. A key taken in a first hour has a second line, `taken` and a random token. The reader looks first at a key taken in a first hour, then at the key loaded by hand, then at the saved one. A key the server refused is passed over: a saved one is removed, and one loaded by hand is passed over until the file holds another.
- `/var/lib/makerhome-reader/server` holds the server a scanned key named, mode 0600, a line each: the address alone, learned where the settings fix none; `taken` and the address, taken in a first hour; and `pending`, the address and a token, taken in a first hour while its key is being saved. A learned server is saved before the key, so a key is never kept with no server to use it at. A server taken in a first hour is written as pending with the token, then the key is written with the same token in one step, then the server is settled as taken. A pending server counts only while the saved key carries its token, so a crash between the writes leaves the old key with the old server, and one after them the new key with the new: both or neither. Each write syncs its file, renames it into place and syncs the folder, so the writes reach the disk in order. A key the server refused is removed, and the server stays.
- `/var/lib/makerhome-reader` also holds what an update fetches and the mark that this version reached the server. It is the only place the reader can write.
- `/var/lib/makerhome-update` is the swap's: the previous program, the version in place, a program on trial and what the swap last did. Root writes it, and the reader reads it.
- `etc/install.sh` installs and updates the reader by hand. It never overwrites a settings file or a key the Pi already has. It records the version it installed and forgets any update on trial.
- What is fitted is set on the Pi and never sent by the server. What the reader guards, and what it is called, come from the server.
- The reader calls the server over HTTPS and checks the certificate against the Pi's own trust store. Nothing turns that check off.
- Every call names the reader in its User-Agent as `makerhome-reader/<version>`, and nothing else that identifies the Pi or a person. The version is set when the reader is built, with `-ldflags "-X main.version=..."`, and is `dev` otherwise. It is letters, digits and ``!#$%&'*+-.^_`|~``, at most 32 characters: anything else becomes a dot, and what is longer is cut.
- A key travels in `MH-Integration-Key`. No call sends an `Authorization` header.
- The reader is to take calls on one port, for the server's hook, and on no other (Hearing the server's hook). As built it listens on no port.
- Nothing about a member is kept.

## Pins
- From power on until a program drives them, GPIO0 to GPIO8 are pulled high and GPIO9 to GPIO27 low. The pin latch refuses a pin whose level then would switch its relay on: an active-high relay on GPIO0 to GPIO8, or an active-low one on GPIO9 to GPIO27.

## Logging
- The reader logs to standard output, one line for each event, and the Pi's own journal keeps it.
- A line says what happened and the server's reason. It never holds a credential or the key.

## Tests
- `go test ./...` passes on any machine, with no Pi and no hardware. The loop is tested through the stand-ins.
- Each answer the access check can give has a test of what the loop then does.
- The whole reader is tested against the stand-in server's own handler, over TLS, for a door and for a device.
- Each plugin has a test that its settings are read and that a block that would not work is refused.
- A badge of 168 characters of letters, digits, dots, dashes and underscores has a test through each scanner input and to the server, byte for byte. The badge's repeat guard has tests in the loop, in a demonstration and against the stand-in.
- That the latch is off after a failure of each kind has a test of its own.
- Each refusal of the caller, each fault, an update, a cut download, a bad signature and a put back have tests against the stand-in. The swap is tested against a temporary folder.
- Setting up by a scanned key has tests in the loop and against the stand-in: a key alone, a key with an address, text that begins as a key and is not one, and a credential, each told apart; from not set up to ready and a scan let through; a key the server refuses; a key scanned at a reader whose key works and in a demonstration; a reader whose key is replaced or revoked and set up again; a reader with no server set up by a key that names one and still its server's after a restart; a fixed server ignoring the other address a key carries after the hour; a learned server refusing another server's key; a key that names no server at a reader with none; and a reader whose key cannot reach its server. The first hour has tests: a key taken over a working key and over a fixed server; none at one hour and one second; none after a restart of the program past the hour or with the wall clock set back; each failure changing nothing; the key and the server saved both or neither, a crash between the writes included; the latch off through the change; and every key not taken shown with its two lines and logged by its reason alone. Each answer of the check is drawn. A key never reaches the access check, the log or the screen, a server the reader does not trust is sent nothing, and a redirect is never followed.
- The forms of a server's address that a key may carry, and those it may not, have tests, and so does how two addresses are compared. The reset has a test against a temporary folder that it clears the saved key and the learned server and nothing else.
- The state read has tests in both forms: with `hardware`, and from a server before hardware.
- Each field of the state read that has an earlier name has a test of the earlier name alone, the server's alone, and both, where the server's wins. The whole reader is tested against the stand-in in each of its three forms of the state read: the real server's (`heartbeatInterval`, the default) and two earlier ones (`expectedEvery` and `placeAndHeartbeat`). `STANDIN_NAMES` set to one of those runs every test of `internal/endtoend` in it.
- A test for real hardware is kept apart, is run by hand at a bench, and says so in its name.
- Every card is scanned at the whole reader in its scene, and its screen's two lines are checked against the card's.
- Every card whose scene is also a demonstration is scanned at the whole reader in that demonstration, and shows its card's two lines, or for a scene card the lines that say the demonstration is chosen at the server.
- Each rule under Demonstrations has a test, in the loop and against the stand-in.
- The hook is to have tests, in `internal/hooks`, in the loop and against the stand-in: the secret and a signature checked against the values the server's own tests keep, byte for byte, one of them worked out by a third tool; a hook that passes leading to one state read; a wrong signature, a time too old and too far ahead, another path, another method and a body too large each refused with nothing read; many hooks at once leading to one read and one more; a reader with no key refusing every hook; the latch untouched by any of them, and a flood of good hooks extending no unlock; the port reported, and a refused report shown as a fault and sent again without it; and a change at the stand-in reaching the reader by its hook, and by the heartbeat with the hooks held back.
- Holding the latch at a tool is to have tests, in the loop and against the stand-in: a session opened inside an unlock; the unlock ending under an open session, with the latch kept for the session; the session ending under the unlock, with the latch kept for the unlock; out of service ending both; and silence locking.
- Each reason a session is ended with, the ends kept to send later, and a session named in the state that the reader does not hold each have a test in the loop and against the stand-in.
- Every scene, every card and every demonstration has a picture in `docs/screens`, drawn through the loop, the layouts and the file panel. A picture that differs from the one kept fails the test until it is made again with `REMAKE_SCREENS=1`.
- `demoCards.pdf` is what `cmd/demoCards` makes from the cards, byte for byte, or a test fails.
