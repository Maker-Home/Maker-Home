# A card reader on Wiegand

A prox reader such as HID's MiniProx 5365 sends each card as a burst of short pulses on two wires, D0 for a 0 and D1 for a 1. That's Wiegand, the usual wiring between a reader and a door controller. The `wiegand` input reads the two pins, checks the parity of a standard 26-bit card (H10301), drops a misread one, and sends the card's number to the server's access check as it would send a badge. Nothing is decided on the Pi.

## Wiring

With the Inky wHAT on the header, everything else goes through its rear breakout (3v3, sda, scl, #4, gnd, mosi, miso, sck, ce1, 5v). This keeps the door locked from power on:

| Wire | Breakout | Pin | Why |
|---|---|---|---|
| Reader D0, green | #4 | GPIO4 | Pulled high from power on, as Wiegand's lines rest |
| Reader D1, white | ce1 | GPIO7 | Pulled high from power on |
| Relay IN, for a relay that switches on when its pin is high | miso | GPIO9 | Pulled low from power on, so the relay stays off while the Pi boots |
| Reader red, relay VCC | 5v | | The MiniProx takes 5 to 16 V, about 30 mA, 110 mA at its peak |
| Reader black, relay GND | gnd | | One ground for all |

The reader's data lines are 5 V and the Pi's pins take 3.3 V. Measure first, with the reader powered and nothing else connected: a line that rests near 5 V needs a divider at the Pi's end, 10 kΩ from the reader's wire and 20 kΩ to ground, or a level shifter; one that floats or rests near 0 V is open collector and goes straight to the pin, which the input pulls up. The reader's LED and beeper wires, brown and yellow, aren't used.

GPIO7 and GPIO9 belong to SPI until `config.txt` gives them back. Keep SPI on and its first chip select, which the panel uses, and drop the second chip select and MISO:

```
dtparam=spi=on
dtoverlay=spi0-1cs,no_miso
```

`/boot/firmware/overlays/README` lists `no_miso` under `spi0-1cs`. Don't use `spi0-0cs`: it takes away the chip select the panel needs.

## Settings

```json
"inputs": [{"type": "wiegand", "d0": "GPIO4", "d1": "GPIO7"}],
"latch": {"type": "pin", "pin": "GPIO9", "activeLow": false}
```

`frameGapMilliseconds` is the quiet that ends a card, 25 if left out. A 26-bit card sends its facility code and then its card number in five digits, so the card written 123-4567 sends 12304567, the one form the server keeps a card's number in. Any other length, such as HID's 35- and 37-bit formats, sends the number its bits make. A card is never logged; the journal says how many bits came and, for one not read, why.

## Bringing it up

1. Measure the data lines and wire the divider or not.
2. Add the overlay line, reboot, and check that the relay stays off through the boot. `pinctrl get 4,7,9` shows GPIO7 and GPIO9 as plain pins once it took.
3. Put the `wiegand` input and the relay on GPIO9 in the settings and restart the reader. `journalctl -u makerhome-reader -f` says the reader has started.
4. Tap a card. The journal says "a card was read" with `bits=26`, or why it wasn't. Assign the card to someone on the server first.
5. Tap an assigned card and check that the relay clicks at once, whatever the panel is still drawing.
