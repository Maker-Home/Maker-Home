# The hardware's manuals

The vendor manual for each piece of hardware the reader drives, with where it came from and its version. Beside them: [`wiegand.md`](wiegand.md), the wiring of a card reader; [`panel.md`](panel.md), how long the e-paper panel takes to draw; [`bench.md`](bench.md), the stand-in server, its scenes and cards; and [`benchChecklist.md`](benchChecklist.md), the list to work through with a reader in front of you. [`screens`](screens/README.md) has a picture of what the reader's screen shows for every scene of the stand-in server and every card a presenter scans.

| File | What it is | Version | Source |
|---|---|---|---|
| `SSD1619A.pdf` | Solomon Systech's manual for the SSD1619A, the controller of the Inky wHAT's red, black and white panel: 400 sources by 300 gates | Rev 0.10, Product Preview | https://cursedhardware.github.io/epd-driver-ic/SSD1619A.pdf |

## The Inky wHAT

Pimoroni publishes no manual for the board. Its Python library is the reference for the bytes the board is sent: https://github.com/pimoroni/inky, the file `inky/inky.py`, version 1.5.0. The reader's driver takes from it the identity chip's layout, the order of the commands, and the black and red waveform tables.

The sections of the manual the driver relies on:

- 6.2, RAM: the two RAMs and which waveform each pair of bits selects. LUT3 is listed as the same as LUT2, where Pimoroni's tables put red in LUT3 and leave LUT2 unused. The quick draw gives both the same waveform, so either reading holds.
- 6.6 and 6.7: the waveform table's 70 bytes, its seven groups of four phases, and the repeat count, where 0 runs a group once.
- Command 0x20: busy is high during an update, which must not be interrupted.
- Command 0x10: in deep sleep the busy line stays high, and only a hardware reset wakes the panel.
- Command 0x12: a soft reset leaves the RAMs as they are.
- Commands 0x3A and 0x3B: the frame rate, which sets how long each frame of a waveform lasts.

## The Pi's pins at power on

From power on until a program drives them, the pins are inputs with their default pulls. Raspberry Pi's documentation says so, and points to the peripherals manual for which way each is pulled:

- Raspberry Pi documentation, Raspberry Pi hardware, "GPIO configuration", "Power-on states": https://www.raspberrypi.com/documentation/computers/raspberry-pi.html#power-on-states
- Raspberry Pi's copy of Broadcom's "BCM2835 ARM Peripherals", section 6.2, Table 6-31, page 102, the "Pull" column: GPIO0 to GPIO8 High, GPIO9 to GPIO27 Low. https://datasheets.raspberrypi.com/bcm2835/bcm2835-peripherals.pdf

The Pi 3's BCM2837 has the same GPIO block. The pin latch refuses a pin whose pull would switch its relay on while the Pi boots.
