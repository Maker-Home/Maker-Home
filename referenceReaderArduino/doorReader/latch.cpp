// The lock's pin, the card reader's two light lines and the timer that switches them (standards.md
// sections 8 and 10).
#include "latch.h"

#ifdef ARDUINO
#include <Arduino.h>
#include <util/atomic.h>
#define LATCH_ATOMIC ATOMIC_BLOCK(ATOMIC_RESTORESTATE)
#else
#define LATCH_ATOMIC
#endif

#define TICKS_PER_SECOND (1000 / LATCH_TICK_MS)

// Ticks left of a card's opening and of a hold. The lock is on while either is above zero.
static volatile uint16_t openTicks;
static volatile uint16_t holdTicks;
// Ticks left of a flash of the light: three flashes of 150 ms, 150 ms apart.
#define FLASH_PHASE_TICKS (150 / LATCH_TICK_MS)
static volatile uint8_t flashTicks;

static bool redFitted;  // whether the red light has a line of its own

static void drive() {
  bool lock = openTicks > 0 || holdTicks > 0;
  bool phaseOn = (flashTicks / FLASH_PHASE_TICKS) & 1;
  // Green shows the door open. A refusal flashes red where red is fitted, and green where it is not.
  bool green = lock || (!redFitted && phaseOn);
  bool red = !lock && (flashTicks == 0 || phaseOn);
  latchWritePins(lock, green, red);
}

void latchTick() {
  if (openTicks > 0) openTicks--;
  if (holdTicks > 0) holdTicks--;
  if (flashTicks > 0) flashTicks--;
  drive();
}

void latchFlash() {
  LATCH_ATOMIC { flashTicks = 6 * FLASH_PHASE_TICKS - 1; }
}

void latchOpen(uint8_t seconds) {
  if (seconds == 0) return;
  if (seconds > LATCH_OPEN_MAX_SECONDS) seconds = LATCH_OPEN_MAX_SECONDS;
  uint16_t ticks = (uint16_t)seconds * TICKS_PER_SECOND;
  LATCH_ATOMIC {
    if (ticks > openTicks) openTicks = ticks;
    drive();
  }
}

void latchHold(uint32_t secondsLeft) {
  if (secondsLeft > LATCH_HOLD_MAX_SECONDS) secondsLeft = LATCH_HOLD_MAX_SECONDS;
  LATCH_ATOMIC {
    holdTicks = (uint16_t)secondsLeft * TICKS_PER_SECOND;
    drive();
  }
}

void latchEndHold() { latchHold(0); }

void latchAllOff() {
  LATCH_ATOMIC {
    openTicks = 0;
    holdTicks = 0;
    drive();
  }
}

bool latchLockOn() {
  bool on;
  LATCH_ATOMIC { on = openTicks > 0 || holdTicks > 0; }
  return on;
}

bool latchHolding() {
  bool on;
  LATCH_ATOMIC { on = holdTicks > 0; }
  return on;
}

#ifdef ARDUINO
static uint8_t lockPin, lockOn, greenPin, greenOn, redPin, redOn;
static bool lockFitted, greenFitted;
static bool lockWritten, greenWritten, redWritten;

void latchWritePins(bool lock, bool green, bool red) {
  if (lockFitted && lock != lockWritten) digitalWrite(lockPin, lock ? lockOn : !lockOn);
  if (greenFitted && green != greenWritten) digitalWrite(greenPin, green ? greenOn : !greenOn);
  if (redFitted && red != redWritten) digitalWrite(redPin, red ? redOn : !redOn);
  lockWritten = lock;
  greenWritten = green;
  redWritten = red;
}

// Sets one light's pin up at the level given, before the pin drives.
static void lightBegin(uint8_t pin, uint8_t level) {
  digitalWrite(pin, level);
  pinMode(pin, OUTPUT);
  digitalWrite(pin, level);
}

void latchBegin(uint8_t lockPinGiven, uint8_t lockOnLevel, uint8_t greenPinGiven, uint8_t greenOnLevel,
                uint8_t redPinGiven, uint8_t redOnLevel) {
  lockFitted = lockPinGiven != LATCH_NO_PIN;
  lockPin = lockPinGiven;
  lockOn = lockOnLevel;
  if (lockFitted) lightBegin(lockPin, !lockOn);  // the level is set before the pin drives, so it never opens
  lockWritten = false;
  greenFitted = greenPinGiven != LATCH_NO_PIN;
  greenPin = greenPinGiven;
  greenOn = greenOnLevel;
  greenWritten = false;
  if (greenFitted) lightBegin(greenPin, !greenOn);
  redFitted = redPinGiven != LATCH_NO_PIN;
  redPin = redPinGiven;
  redOn = redOnLevel;
  redWritten = true;  // red is on while the lock is off
  if (redFitted) lightBegin(redPin, redOn);
  // Timer 1 counts at 2 MHz and interrupts every 10 ms.
  TCCR1A = 0;
  TCCR1B = _BV(WGM12) | _BV(CS11);
  OCR1A = (uint16_t)(F_CPU / 8 / 1000 * LATCH_TICK_MS - 1);
  TCNT1 = 0;
  TIMSK1 = _BV(OCIE1A);
}

ISR(TIMER1_COMPA_vect) { latchTick(); }
#else
// The tests set up the latch with this, with no pins and no timer.
void latchBegin(uint8_t, uint8_t, uint8_t, uint8_t, uint8_t redPinGiven, uint8_t) {
  redFitted = redPinGiven != LATCH_NO_PIN;
  openTicks = 0;
  holdTicks = 0;
  flashTicks = 0;
  drive();
}
#endif
