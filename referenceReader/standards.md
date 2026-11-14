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
| `cmd/reader/` | The reader's program: it reads the settings, makes the plugins they name and starts the loop |
| `cmd/standInServer/` | The stand-in server, a program of its own that answers the access check as `docs/design.md` ACC-8 has it. It reads its flags and listens, and nothing more |
| `cmd/panelBench/` | The e-paper panel's test for real hardware, run by hand: it draws fixed pictures each way and prints how long each took |
| `plugins/` | What a plugin is built on: the input, output and latch interfaces, the status and the event, the lists the plugins register in, and a block of settings |
| `plugins/builtin/` | The list of the plugins built into the reader, one line each |
| `plugins/inputs/` | Where a scanned credential comes from, one folder for each plugin: a serial scanner, a keyboard scanner, typed lines |
| `plugins/outputs/` | What tells the person, one folder for each plugin: the screen, a pin for a light or a buzzer, the log |
| `plugins/outputs/screen/panels/` | What the screen draws on, one folder for each panel: the e-paper panel with the reader's own driver, and a file |
| `plugins/outputs/screen/layouts.go` | The screen's named layouts, and what a layout draws with |
| `plugins/latches/` | What is switched, one folder for each plugin: a relay pin, and a stand-in that only records |
| `internal/core/` | The loop: scan, ask, act. It knows the plugins only through `plugins/` |
| `internal/settings/` | Reads the reader's own settings and hands each block to its plugin |
| `internal/pins/` | Opens the Pi's pins by name. The one place the pin library is started |
| `internal/accesscheck/` | The one caller of the server |
| `internal/standin/` | What the stand-in server answers, which its program and the tests share |
| `internal/endtoend/` | The test of the whole reader against the stand-in server, with no hardware |
| `etc/` | The example settings file, the services that run the reader and the bench's stand-in on the Pi, and the script that installs them |
| `docs/` | The vendor manual for each piece of hardware, with its source and version, and the checklist for a bench |

## The loop and its parts
- The loop is the same program at a bench, at a door and at a device. It reaches a scanner, an output, the latch and the server through four interfaces, and each has a stand-in beside the real one. Which are used is a setting.
- Inside the reader, a plugin is a folder under `plugins/` that connects one kind of input, output or latch to the loop. In the rest of the MakerHome documents the word means the server's plugins, which are another thing.
- A plugin implements one interface of `plugins/` and registers itself under its kind, the name the settings file calls it by. The reader makes a plugin by looking its kind up. Nothing outside a plugin names its kind.
- Adding a kind of hardware is adding a plugin: its folder, and one line in `plugins/builtin/`. The loop, the settings and the other plugins do not change. `plugins/README.md` says how.
- A plugin owns its block of the settings file. It decodes the block itself, refuses a word it does not know, and reports every problem in plain words. It opens nothing until every block has been read.
- A plugin never switches the latch by itself, never keeps or logs a credential, and never blocks forever: an input's Run returns when its context ends, and an output's Show returns when its draw is done.
- A plugin can keep a list of its own the same way. The screen keeps one for its panels.
- A reader has any number of inputs and outputs, and one latch. Two scanners, or a scanner and a card reader, are two inputs. Several latches, for a controller with several relays, wait until `docs/design.md` ACC-20 gives the shape of a request that names its device.
- A scanner and a latch are all a reader needs. Every output is optional: a screen, lights and a buzzer are each fitted or not, and the loop does not know which.
- The loop tells the outputs what state the reader is in: not set up, ready, allowed, refused, the server out of reach, out of service, a fault in a part. Each output shows a state in its own way.
- An output is only ever handed a status. A status is comparable, and the loop never hands an output the same status twice.
- Every change of what is shown goes through the loop. The waiting screen the server sends comes with the heartbeat, and the loop puts it in the status.
- Words in a status are for a person and can name one or a class. An output that keeps what it is given, such as the log, writes the state and the reason's code and never the words.
- An input that fails is started again every few seconds. While one is down, a reader that is otherwise ready shows a fault, and goes on answering what its other inputs read.
- An output that cannot be opened, such as a panel that does not answer, is tried again every half minute. The reader runs without it meanwhile.
- A slow output never holds the loop. A screen that takes many seconds to draw is given the newest state when it is free, and states it missed are not drawn.
- An output that fails, or cannot be opened, is logged and left out. It never stops a scan from being answered. An input or the latch that cannot be made stops the reader from starting.
- The same credential scanned again within a short time is ignored. A rotating badge scanned twice would otherwise be allowed and then refused as already used.
- The reader says the server is out of reach only after more than one heartbeat in a row has failed. A scan that cannot reach the server says so at once.
- A reader with no key, or whose key the server refuses, is not set up. It shows its own network address, asks the server nothing, and looks for its key again by itself.
- A heartbeat that fails is tried again after `keyCheck` seconds, so a reader whose server or clock comes back recovers within seconds.
- Every fault the reader shows by itself says what a person can do about it.

## Screens and layouts
- The layouts are the reader's, and each has a name. The server sends a layout's name and its words, and never a picture.
- A layout is added the way a panel is: it registers under its name in the screen plugin. A layout for the waiting screen and a layout for an answer are kept in two lists.
- What the reader shows with no server is its own: not set up, out of reach, a fault, and out of service where the server said only that. Nothing the server sends takes their place.
- The settings' words are the welcome layout's values until the server sends a waiting screen, and whenever it sends none.
- Every value is plain text. Control and formatting characters become spaces, and a text is cut at 200 characters. A screen keeps at most 16 values and a list at most 8 lines.
- A layout name the reader does not know is drawn with the plain layout, `message`, which shows the lines or the values it was given. A value a layout does not know is ignored, and one it is not sent is blank.
- A link is drawn as a QR code only if it begins `https://` or `http://`.
- Nothing the server sends for a screen can make a call fail or the reader stop.
- Every layout shares the heading bar and the connection mark. A layout draws below the bar, in black only, so a change of layout or state changes no red pixel. The bar's heading is the one in the server's last waiting screen, or the settings' while the server sends none, so only a new heading changes red.
- A refusal shows why in a few large words and what to do framed under it. When the server sends a reason and no words, the reader shows words of its own for the reason. It never shows the reason's code.
- A session shows the clock time it ends, never a count, so the screen is not drawn again each minute.

## From power on
In order:
1. The reader reads its settings. Settings that would not work stop it before anything is opened, and the service starts it again.
2. The latch is made, and is off. Only then is anything else opened.
3. The inputs and the outputs are made. One that cannot be opened is tried again as above.
4. The reader looks for its key and, with one, asks the server for its state. Only then is the first status shown. A panel that kept its last picture with no power is drawn once, in full, with what the reader is doing, and never with a "starting" picture first, which would cost a full draw.
5. Until the Pi's clock is set from the network, the server's certificate is not yet valid. The reader shows "Starting, waiting for the clock to be set". It does not count as a refused key or a server out of reach, and the reader tries again every `keyCheck` seconds.
6. With no network, the reader says so. With no key it shows the address to load one at. With a key the server refuses it is not set up. With the server out of reach it says so. It goes on trying each of these by itself, with no restart.
7. A restart forgets any session that was open. The latch is off after it, and the server is not told the session ended.

On a stop the latch goes off, the outputs are told the reader has stopped, and they have 75 seconds to show it. The service gives the reader 90 seconds before it is killed.

## Deciding nothing
- The server's answer is the only thing that switches the latch on. No setting, flag, build, input or plugin makes the reader allow. A latch plugin switches only when the loop tells it to.
- During a session the server decides what a scan means. An allowed answer that names the open session with seconds keeps it on for that long from then. One with no seconds says the server has ended it, and the reader switches off and tells it nothing more. A refusal leaves the session as it was. An allowed answer for another session ends the first and tells the server.
- The stand-in server is a separate program and is never part of the reader. At a bench the reader's real request goes to it.
- A scanned credential is sent as it was scanned, less the line ending. It is never changed, kept, logged or shown. What a person sees is the two lines the server sends back.
- The latch is off when the reader starts, when it stops, and when anything fails. A server that cannot be reached is a refusal.

## What is kept on the Pi
- One secret: the reader's key. It is in a file of its own, owned by the reader's user, mode 0400. It is never in the settings file, on the command line, in a log or in the repository.
- The reader runs as a service of its own user, `makerhome-reader`, which has no login and is never root. Its groups give it the serial port, the keyboard input, the pins, SPI and I2C, and nothing more.
- The settings file is JSON, at `/etc/makerhome-reader/settings.json`, owned by root and read by the reader's group, and the key's file is beside it, at `/etc/makerhome-reader/key`. The settings file holds no secret: the server's name, which plugins are fitted, and their pins and ports.
- `etc/install.sh` installs and updates the reader. It never overwrites a settings file or a key the Pi already has.
- What is fitted is set on the Pi and never sent by the server. What the reader guards, and what it is called, come from the server.
- The reader calls the server over HTTPS and checks the certificate against the Pi's own trust store. Nothing turns that check off.
- Every call names the reader in its User-Agent as `makerhome-reader/<version>`, and nothing else that identifies the Pi or a person. The version is set when the reader is built, with `-ldflags "-X main.version=..."`, and is `dev` otherwise.
- The reader listens on no port.
- Nothing about a member is kept.

## Logging
- The reader logs to standard output, one line for each event, and the Pi's own journal keeps it.
- A line says what happened and the server's reason. It never holds a credential or the key.

## Tests
- `go test ./...` passes on any machine, with no Pi and no hardware. The loop is tested through the stand-ins.
- Each answer the access check can give has a test of what the loop then does.
- The whole reader is tested against the stand-in server's own handler, over TLS, for a door and for a device.
- Each plugin has a test that its settings are read and that a block that would not work is refused.
- That the latch is off after a failure of each kind has a test of its own.
- A test for real hardware is kept apart, is run by hand at a bench, and says so in its name.
