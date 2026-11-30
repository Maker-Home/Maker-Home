// The lock's pin, the card reader's two light lines and the timer that switches them (standards.md
// sections 8 and 10).
//
// Nothing switches the lock on without a time to switch it off. The timer's interrupt counts each
// time down and switches the lock off whatever the loop is doing. The green light is on exactly while
// the lock is on. The red light, where it is fitted, is on while the lock is off. A refused card
// flashes the red light three times, or the green one where no red is fitted. The interrupt touches
// the lock's pin and the two lights' and nothing else.
#ifndef DOOR_READER_LATCH_H
#define DOOR_READER_LATCH_H

#include <stdint.h>

#define LATCH_TICK_MS 10
#define LATCH_OPEN_MAX_SECONDS 60   // the longest a card or the exit button opens the door
#define LATCH_HOLD_MAX_SECONDS 20   // a hold ends 20 seconds after the last answered state read
#define LATCH_NO_PIN 255

// Sets up the pins, the lock off first. A pin is LATCH_NO_PIN where its line is not fitted. A board
// that holds no lock pin passes LATCH_NO_PIN for all three, and drives no pin at all.
void latchBegin(uint8_t lockPin, uint8_t lockOnLevel, uint8_t greenPin, uint8_t greenOnLevel, uint8_t redPin,
                uint8_t redOnLevel);

// Opens the door for 1 to 60 seconds, for a card or the exit button. Zero opens nothing. An opening
// already longer is kept.
void latchOpen(uint8_t seconds);

// Holds the door unlocked from MakerHome for the time left, at most 20 seconds from now. Each answered
// state read calls it again. Zero ends the hold.
void latchHold(uint32_t secondsLeft);

// Flashes a light three times, for a refused card: the red one, or the green one where no red is
// fitted. It touches a light's pin alone and never the lock's, and does nothing where no light is fitted.
void latchFlash();

// Ends a hold. A door open for a card stays open to its own end.
void latchEndHold();

// Switches the lock off at once: no opening and no hold.
void latchAllOff();

// Whether the lock is on, and whether a hold is running.
bool latchLockOn();
bool latchHolding();

// One tick of the timer, every LATCH_TICK_MS. This is the body of the timer's interrupt.
void latchTick();

// Drives the pins. The board's own part writes them; the tests write a record of them.
void latchWritePins(bool lockOn, bool greenOn, bool redOn);

#endif
