# referenceReaderArduino

A door reader for MakerHome on an Arduino Ethernet board. You tap an access card on a prox reader, the board asks the member system's access check, and it switches the door's lock on the answer. An admin can also unlock and lock the door from MakerHome: when MakerHome says the door is unlocked, the board asks the access check whether to hold it, holds the lock on that answer, and asks again every 15 seconds.

**It's a legacy reader.** This board is an 8-bit microcontroller with 2 KB of memory, and it can't speak HTTPS: the TLS library for its Ethernet part needs more memory than the whole board has. So it talks to the server over plain HTTP, which MakerHome allows only for legacy hardware, by a setting, for three calls. That's not secure, and everyone involved knows it: anyone on the building's network can read its key and the card numbers it sends, or answer in the server's place. It's here so that boards already at doors keep working until they're replaced. For a new door, build [`referenceReader`](../referenceReader/README.md) on a Raspberry Pi, which speaks HTTPS.

[`standards.md`](standards.md) says how the program works and why. ACC-21, HW-2, HW-4 and HW-17 ([`docs/requirements/access.md`](../docs/requirements/access.md)) and SEC-68 ([`docs/requirements/security.md`](../docs/requirements/security.md)) say what the server does for it.

## Parts

- An Arduino Ethernet Rev3, or an Uno-class ATmega328P board with a W5100 Ethernet part
- A prox card reader with a Wiegand output, such as HID's MiniProx 5365, on 5 to 16 V
- A switch for the lock that a 5 V pin can drive
- A 5 V USB serial adapter for the board's six-pin header. The board has no USB port

## Wiring

| Wire | Pin |
|---|---|
| Card reader Data 0 | 2 |
| Card reader Data 1 | 3 |
| The lock's switch | Any of 4 to 9 or A0 to A5. You tell MakerHome which |
| Card reader green light line, optional | Any free one of those |
| Exit button to ground, optional | Any free one of those |

The card reader takes its own power, 12 V is usual, and shares the board's ground. Its data lines are 5 V, which this board takes directly.

**Find the pin that really drives the lock before you set it in MakerHome.** A lock left on a pin named as a light is pulsed by a refused card's flashes. Until the board has been told its lock pin it drives no pin at all, so the door stays locked.

**The red light needs a card reader made for it.** A standard HID reader, a part number ending 00, runs its own red light and obeys the green line alone. Leave the red light pin empty for those.

## Build and flash

You need `arduino-cli` with the `arduino:avr` core and the Ethernet library.

Put the board's network address, from its label, at the top of `doorReader/doorReader.ino`. It's the one line that changes between boards:

```cpp
#define MAC_ADDRESS {0x90, 0xA2, 0xDA, 0x0D, 0x00, 0x00}
```

```sh
arduino-cli compile --fqbn arduino:avr:ethernet --build-path /tmp/doorReader doorReader
arduino-cli upload --fqbn arduino:avr:ethernet --input-dir /tmp/doorReader -p /dev/ttyUSB0
```

The build has to stay at or under 31,000 bytes of program and 1,200 bytes of global memory.

## Setting a door up

Nothing is typed into the board. Its key and its settings come from MakerHome over the network.

1. On MakerHome's Hardware page, add a Legacy reader at the door's area, and give it its settings: the lock's pin and level, the light's, how long a card opens the door.
2. In MakerHome's settings, set the address legacy hardware reaches the server at, and turn on plain HTTP for legacy hardware. The Hardware page shows a red banner while it's on.
3. Switch the board on. Within an hour, press Set up on the reader's page, type the board's address and press Send. MakerHome asks the board whether it's ready, makes the key, and sends it with the settings.
4. Tap a card.

A board takes a key only in the first hour after it starts. If you missed it, press its reset button, or switch it off and on.

## Looking at it

The serial header, at 115200 baud, shows what the board is doing. It never shows a card's number or the key.

```sh
arduino-cli monitor -p /dev/ttyUSB0 -c baudrate=115200
```

| Command | Does |
|---|---|
| `status` | The version, the board's address, how the server last answered, whether set up is open, and every setting |
| `reset` | Clears the key and every setting |
| `restart` | Restarts the board |

[`standards.md`](standards.md) lists the log's lines under Logging.

## Tests

The parts that use nothing of the board run on a computer, the proof that a power cut never loses the settings among them:

```sh
make -C tests
```

`tests/benchServer.py` stands in for MakerHome on a bench. It takes any key, and its page allows or refuses every card, unlocks and locks, changes the settings and sets a board up. Never use it at a door.

```sh
python3 tests/benchServer.py --port 8080
```
