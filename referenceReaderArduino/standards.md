# The reference reader for an Arduino: standards

How the reference reader for an Arduino is written, for the people who write it and the people who review it. It is a C++ sketch for an 8-bit board, and the rest of MakerHome is not, so the rules for its code are here. `docs/codingStandards.md` points to this file and does not repeat it.

## It is a legacy reader

- The board cannot speak HTTPS. It has 2,048 bytes of memory and 32,256 bytes of program space, and the library that adds TLS to its Ethernet part needs 7 kB and 110 kB and does not support this family of boards. An SD card adds neither.
- So it calls the server over plain HTTP, which the server takes only for legacy hardware, only for three calls, only from the building's network, and only while a setting allows it (SEC-68).
- **This is not secure, and that is known.** It is a bad design, kept only so that boards already at doors keep working until they are replaced, and it is not a pattern for anything new. What crosses the network, below, says what is left unprotected.
- A reader for a new door is the reference reader on a Raspberry Pi, `referenceReader/`, which speaks HTTPS.

## What still comes from the project

- The rules of `CLAUDE.md` hold here: the vocabulary, no dates, no names of people, and the documents as the authority.
- These sections of `docs/codingStandards.md` hold here as written: **Comments, documentation and voice**, and **Git**.
- What the server does for a legacy reader is ACC-21, HW-2, HW-4, HW-17 and SEC-68, the access check ACC-8, and the state read and the hook HW-7 and HW-16. This file says how the program is built, and never what the access check answers.

## The board

- An Arduino Ethernet Rev3: an ATmega328P and a W5100 Ethernet part on one board, with 1,024 bytes that keep their contents with the power off. It has no USB port: it is flashed through its six-pin serial header, and the same header shows its status.
- The card reader's two lines are on pins 2 and 3, fixed in the code: they are the only pins of this board that tell the program of a pulse the moment it comes.
- Pins 0 and 1 are the serial header and 10 to 13 the Ethernet part. Every other pin the program uses is a setting, one of 4 to 9 or 14 to 19 (A0 to A5).
- The port the board listens on is 8437, fixed in the code, since it must be known before the board holds any setting.

## Layout

| Path | What it holds |
|---|---|
| `doorReader/doorReader.ino` | The comment of changes, the board's network address, power on and the loop |
| `doorReader/wiegand.*` | Bits from the two lines, and a card's number from its bits |
| `doorReader/latch.*` | The lock's pin, the card reader's light lines and the timer that switches them |
| `doorReader/store.*` | The two copies in the memory that keeps its contents, and the rules of the pins |
| `doorReader/settings.*` | The settings as the program uses them, taking them from the server, and the serial header |
| `doorReader/http.*` | One call out: the request, the status, the `Date` line, the body as it arrives |
| `doorReader/answer.*` | Reading the fields of a JSON answer as it arrives, the settings and the body of `/setUp` among them, and reading a moment |
| `doorReader/makerHome.*` | The access check, the state read, the health report, the hook's port and `/setUp` |
| `doorReader/decide.*` | Whether the server is asked for a card, and whether the door opens |
| `tests/` | Tests that run on a computer, with no board, and a server for a bench |

- The comment of changes is the first thing in `doorReader.ino`. It lists what each version changed, one short sentence to a line, under New and under Fixed, the newest version first.
- One line of the program is changed for a board before it is flashed: `MAC_ADDRESS`, its network address, from the label on the board. Nothing else differs between boards.

## Room

- The board has little room, and the build says how much is used. A build over 31,000 bytes of program or 1,200 bytes of global memory is not flashed. As built, the program is 28,968 bytes and 912 bytes.
- No text is built in memory. Text that never changes is kept in program space, and what comes off a wire is read into a buffer of a fixed size, or read as it arrives and never held whole. Nothing is made on the heap.
- An answer's fields are found by a small reader that knows a JSON string and its escapes, so nothing inside a name can be taken for a field. A name it does not know is passed over.
- One call out at a time.
- No interrupt calls the network, the serial port or the watchdog.
- The board's own timer and watchdog are used with no library.

## Settings come from the server

- Every setting comes from the server, and none is typed at the board. The board keeps the key, the server's address and the settings the server sends.
- The settings are one JSON object, `settings`, with these names (HW-17): `lockPin`, `lockOnLevel`, `greenLedPin`, `greenLedOnLevel`, `redLedPin`, `redLedOnLevel`, `exitButtonPin`, `openSeconds`. A pin is an integer or null, a level is `"high"` or `"low"`, and `openSeconds` is 1 to 60.
- They come two ways: in every state read, as `hardware.settings`, and with the key, by `/setUp`.
- A set is taken whole or not at all. Every name must come, each value of its type and in its range. The board refuses, and keeps what it had, a set that cannot be right: a pin outside 4 to 9 and 14 to 19, two names on one pin, a light on the lock's pin, a level that is neither. The server checks the same, so this is the board's own guard.
- Each answered state read that gives settings different from the ones kept saves them. One that gives the same ones writes nothing.
- Until a board holds a lock pin it drives no pin at all, so a door stays locked.
- A change of any pin or level is saved, then takes effect by a restart the board does itself, once the lock is off. `openSeconds` takes effect at once.

## The key, in the board's first hour

- The board takes two requests about its key on its port, beside the hook. `GET /setUp` asks whether the board is there and will take a key: 204 where its first hour is open, 403 where it is closed, with nothing read and nothing changed. `POST /setUp` brings the key.
- The body of the POST is `{"key": "mhk_...", "server": "http://host[:port]", "settings": {...}}`, with a `Content-Length` of at most 700 bytes, read as it arrives.
- A key is taken only in the first hour after the program started, whatever the board already holds. After that hour the POST is answered 403 and changes nothing.
- Every start opens the hour again, whatever started the program: power coming on, the reset button, the serial adapter opening the port, a flash, the watchdog, or a restart the board does itself. The board does not tell one start from another. This is accepted, by the project lead's decision, since it exposes nothing that plain HTTP does not already expose on the building's network.
- The board checks the key at once with its state read at the server named, and gives that check 3 seconds. On a 200 whose settings can be right, it saves the server, the key and the settings in one write, and answers 204.
- Where the server refuses the key, cannot be reached, is no `http://` address, or gives settings that cannot be right, the board answers 422. Where the body cannot be read, or has no key or no server, it answers 400. Either way it changes nothing.
- A key or a server's address is at most 63 characters, with no space and no control character.
- The key is never in the program, in the repository, in a log or written to the serial port.

## The store: two copies, so a power cut loses nothing

- The store keeps two copies of everything the board holds, one in each half of the 1,024 bytes. Each copy is a seal byte, a count, the record and a check value.
- A write goes whole into the copy that is not in use. Its seal is cleared first, so a copy being written is never taken. Then every byte is written with a count one higher, then the check value, and the seal last.
- At a start the board reads both copies and uses the sound one with the higher count. A copy is sound where its seal is set and its check value is right.
- So a write cut at any byte leaves the copy that was in use untouched and sound, and the board starts with the old set whole. A write cut after its last byte leaves the new set whole.
- Nothing is written that has not changed, so the heartbeat, which brings the settings every time, does not wear the cells.
- A board whose two copies are both unsound holds nothing, and is set up again.
- A store of another shape begins with another seal, and is never taken.
- This does not cover a cell that wears out, which settings changed a few times a year never come near, nor a brown-out that corrupts memory nobody was writing, which is what the chip's own brown-out guard is for.

## Reading a card

- The card reader holds both lines high and sends each bit as a short low pulse: on Data 0 for a 0, on Data 1 for a 1. A card ends when no pulse has come for 25 ms.
- Both lines are pulled up by the board, so a board with no card reader connected reads no cards.
- Each line has an interrupt on its falling edge. The interrupts only store the bit and the time. Everything else happens in the loop.
- At most 64 bits are kept. A longer burst is dropped whole. So is one shorter than 26 bits: no card is shorter, and a few stray pulses on the lines must never go out as a card.
- A 26-bit card is the standard format: a parity bit, an 8-bit facility code, a 16-bit card number and a parity bit. Both parity bits are checked, and a card that fails is a misread and is dropped. It is sent as the facility code, then the card number in five digits: facility 123 and card 4567 are `12304567`, the one form the server keeps a card's number in (ACC-6).
- A card of any other length is sent as the number its bits make.
- The same card read again within 2 seconds is ignored.
- A card's number is never written to the serial port or kept after its check.

## Asking the server

- Every call is HTTP/1.0 with a `Host` line, so the answer comes in one piece, with a `Date` line, and the connection closes after it. A call that carries a body states its length in a `Content-Length` line: without one the server does not read the body.
- The key travels in `MH-Integration-Key`, and every call names the program as `door-reader/<version>`.
- The access check is `POST /api/v1/access/check` with the card's number and the action `start`. The board reads `allowed` and nothing else. Only a 200 whose `allowed` is true opens the door, for `openSeconds`.
- A check is sent once and has 5 seconds to be answered. It is never sent again by itself.
- The unlock ask is the same call with the action `unlock` and nothing else: `{"action": "unlock"}`. The board reads `allowed` and the top-level `unlockedUntil`. It is a second body for a call the board already makes, so the three calls over plain HTTP stay three.
- While the last answered state read says the door is out of service, no card opens the door. The server is still asked, so its access record stays whole.

## The server's refusals

- A 200 is a decision. Anything else says the board itself has a problem, and opens nothing.
- 401, or a state read whose hardware is `revoked` or `retired`, is not set up. The board keeps asking its state at its pace, so a key brought back works again with no visit.
- 403 is out of order: the board sends no check and reads its state until that is answered. It is what a board sees while plain HTTP is switched off at the server (`httpsRequired`), or when it calls from outside the building's network.
- 429 sends nothing until the seconds in `Retry-After` have passed, or a minute where there are none.
- No answer in 5 seconds, or any other status, is a server out of reach.

## Unlocking

- The state read is `GET /api/v1/integrationKeys/current`, and it is the heartbeat. The board reads `heartbeatIntervalSeconds`, and inside `hardware` its `state`, `unlockedUntil`, `inService` and `settings`, and ignores the rest.
- It reads its state at least twice in the heartbeat's time, never more often than every 10 seconds, and once a minute until the time is known. A read that fails is tried again after 10 seconds.
- The state read tells the board when to ask, and the board never holds the lock on it. Where it gives time left and does not say out of service, the board asks the unlock on its next pass, a call of its own, so no pass makes two calls.
- The board has no clock. The time left of an unlock is the unlock's `unlockedUntil` less the `Date` line of the same answer. Where the answer is allowed and that is above zero, the board holds the lock on. The server writes the access record's line for that answer (ACC-13).
- The hold ends at the first of: the time left running out, counted by the board's own timer; a state read or an unlock that gives no time left, or a state read that says out of service; and 20 seconds after the last answered unlock.
- An unlock that fails is sent once more on the next pass, and a second failure ends the hold. The ask is the same sent twice, and the server writes its line once.
- A state read or a check that fails locks at once. While the door is held, the state is read, and the unlock asked, every 15 seconds.
- A card shown while the door is held is checked and answered as always. A refusal does not lock.
- Nothing about a hold is kept with the power off. After a restart the door is locked until the first answered unlock.
- The board takes `POST /hook` on its port, answers 204 and reads its state at once. Another path is answered 404 and another method 405. It reads the first line of the request and nothing more.
- However many hooks come, the state is read at most once a second, and no hook holds a lock on or moves the end of a hold: only an answered unlock does.
- The hook's signature is not checked. A hook decides nothing: the most a false one can do is make the board read its state.
- With each heartbeat the board sends its health report, `PUT /api/v1/hardware/current/health`, with its version, an empty list of faults and the port it takes hooks at. It gives no address: the server sends hooks to the address the report came from.

## The lock

- The lock's pin is driven off first thing after a start, as soon as the settings are read and before the serial port or the network. Until then every pin is an input. A board that holds no lock pin drives no pin.
- Nothing switches the lock on without a time to switch it off. Each time it is switched on, the off time is set in the board's own timer, and the timer's interrupt switches the lock off whatever the loop is doing, a call to the server included.
- The lock is off after every start. A hold ends whenever a call to the server fails. A door a card has just opened stays open to the end of its own few seconds.
- The watchdog restarts a board whose loop has not come round for 8 seconds, the longest this board's watchdog allows. Only the loop tells the watchdog it is alive. No call takes longer than 5 seconds, getting an address included.
- The exit button, where the settings give it a pin, opens the door for `openSeconds`. It asks no server, and it is the one thing besides the server's yes that switches the lock on.

## The card reader's light

- A door has no light of its own. The only light is the card reader's, which has a green part and a red part behind one lens, each with a line of its own. The settings name a pin for each line that is wired. A line is on while it is held low.
- The green line is on for exactly as long as the lock is on. The same timer switches the lock and the lights.
- A refused card flashes a light three times, 150 ms each: the red one where it has a pin, else the green one. A flash moves a light's pin alone, never the lock's.
- With no light named, a refused card changes nothing.
- **The red line works only with a card reader that takes a separate red light line.** HID's manual for the MiniProx gives its standard configuration as "internal/single": the reader runs its own light, red when ready with a green flash as it reads a card, and one line, the green one, holds it green. The red line does nothing on such a reader. The same manual says a reader "may be configured in the dual LED control line", and HID's guide to ordering says the configuration is programmed at the factory.
- A fault is not shown with the light. It is in `status`, in the log, and on the server's Hardware page, which shows a reader that has gone quiet.

## What crosses the network

- Whoever can listen on the building's network can read the key, on every call and when the server sends it by `/setUp`, each card's number, and the door's settings in each state read.
- A machine on that network that answers in the server's place can open a door, or hold it open.
- A machine on that network can send a board `/setUp` in the hour after it starts, and point it at a server of its own, which then decides the door. Anything that makes a board restart opens that hour.
- A key that was read can do what the door does, from the building's network: ask whether a card is good, and read that door's state and settings. It opens no door.
- So the readers' wired network is kept apart from the network guests use, as far as the building allows.
- The board keeps its settings and its key. It keeps nothing about a card or a member.

## What it does not do

- It is for a door. It is located at an area, never at a tool: it opens no session and has no Done button.
- It takes no update from the server. A new version is flashed through the serial header.
- It shows none of the words the server sends.
- It keeps no list of cards for when the network is down.
- It does not speak HTTPS, and never will on this board.

## From power on

In order:

1. The settings and the key are read from the store, and the lock's pin driven off.
2. The watchdog is started.
3. The serial port is started, the card reader's interrupts attached, and the exit button's pin set up.
4. The network is started. A board with no address tries again every few seconds and never stops for good, and the loop runs meanwhile.
5. The port is opened, for the hook and, in the first hour, for `/setUp`. With a key held, the state is read and the health report sent.

## Logging

- The log is the serial port at 115200 baud, one line for each event. It never holds a card's number or the key. `MH` is the server and `net` the network.
- `card: bits N problem P`: P is 0 read, 1 too few bits, 2 too many, 3 the first parity bit wrong, 4 the last parity bit wrong. `card: same, ignored` is the same card within 2 seconds. `card: open` or `card: refused` ends a card.
- `MH: answer A`: the server's answer to a card, 0 allowed, 1 not allowed, 2 failed, 3 not asked.
- `MH: <call> status S code`: a call the server refused, with its status and the refusal's code. Status 0 is no answer in time, and 1 an answer that could not be read.
- `net: dhcp`, `net: up`, `net: no address`: asking for an address, and how it went.
- `exit: open`: the exit button opened the door. `settings: refused`: settings that cannot be right.
- `set up: S`: the status the board answered a `/setUp`.
- The serial header takes three commands: `status`, `reset`, which clears the key and every setting, and `restart`. It is inside the door's box, and whoever can reach it can already replace the program, so it asks no password.

## Tests

- `make -C tests` passes on any machine, with no board. `decide`, `answer`, `store`, `latch` and the reading of a card's bits use nothing of the board, so the tests compile them with an ordinary C++ compiler.
- A card's bits: 26 bits, each parity bit wrong, too few and too many bits, and another length.
- An answer's fields: each field present, absent and null; a name that holds a field's own text; an answer cut short.
- The settings: a whole set; each name null, left out and of the wrong type; every pin from 0 to 21; two names on one pin and a light on the lock's pin; each level; `openSeconds` at its ends; a name the board does not know.
- The body of `/setUp`: the key and the server read; either left out, empty, too long, or with a space or a control character.
- A moment and a `Date` line read to the same count of seconds, and the time left between them.
- Whether the server is asked and whether the door opens: each answer, no key and out of service.
- The hold from an unlock's answer: allowed with a moment ahead, locked, no moment, no time yet, a moment not ahead, and out of service; and the unlock's `unlockedUntil` read at the top of its answer.
- The lock: no path that switches it on without an off time; a hold ended by each of its ends; a flash that never moves the lock's pin.
- The store, against a pretend memory that can cut the power after any count of writes, leaving the byte being written untouched, erased or half written. After each cut the store starts again, and must be sound and hold the old set whole or the new set whole: never a mixture and never nothing. This is done for a change of settings, a new key and server, the first write onto an empty board, and a write cut during a write that follows a cut.
- `tests/benchServer.py` is a small server for a bench. It answers the three calls over plain HTTP as the server does and takes any key, and its page allows, refuses, unlocks, changes the settings and sets a board up. It is never used at a door.
- A test on a board is run by hand at a bench. Proven so, against the bench server and against the real server: a card read on every tap; a key and settings sent by `/setUp` and kept through a restart; a card allowed and refused; unlock and lock by the hook, as the board held the lock on the state read; the lock going off when the server is lost; the green light following the lock and flashing for a refused card.
- Not proven on a board: the hold on the unlock's answer, which the host tests and the bench server hold alone; the lock's pin switching a real lock, the exit button, the red light line, a real power cut during a write, and days of running.

## Sources

| Fact | Source |
|---|---|
| The library that adds TLS to an Arduino Ethernet connection needs 110 kB of program space and 7 kB of memory and does not support AVR boards | The SSLClient library's README: https://github.com/OPEnSLab-OSU/SSLClient |
| The board's sizes | Read from a board with `avrdude`, and the ATmega328P datasheet |
| A card reader's terminals; its light's standard configuration, "internal/single"; held green by under half a volt on its line; and that it may be configured for two lines | HID's MiniProx Reader Installation Manual 5365-902 Rev D |
| A card reader's configuration is programmed at the factory | HID's Readers and Credentials How to Order Guide, PLT-02630 |
| The server answers an HTTP/1.0 call that has a `Host` line in one piece, with a `Date` line, and reads a body only where the call states its `Content-Length` | Measured with raw requests against the development site |
| A write of a byte of the kept memory is made only where the byte differs | avr-libc's manual, `eeprom_update_byte` |
