// Bits from the card reader's two lines, and a card's number from its bits (standards.md).
#include "wiegand.h"

#include <string.h>

#ifdef ARDUINO
#include <Arduino.h>
#include <util/atomic.h>
#define WIEGAND_ATOMIC ATOMIC_BLOCK(ATOMIC_RESTORESTATE)
#else
#define WIEGAND_ATOMIC
#endif

// The card arriving, and the one finished card held for the loop.
static volatile WiegandFrame arriving;
static volatile uint32_t lastBitAt;
static volatile WiegandFrame held;
static volatile bool heldFull;
static volatile bool dropping;  // a card that came while one was held: its bits are dropped

// The interrupts are held off, or this runs inside one, wherever these copy and clear.
static void clearFrame(volatile WiegandFrame &frame) { memset((void *)&frame, 0, sizeof frame); }

// Moves the arriving card to the held one, or drops it where one is held already.
static void finish() {
  if (!heldFull) {
    memcpy((void *)&held, (const void *)&arriving, sizeof held);
    heldFull = true;
  }
  clearFrame(arriving);
}

void wiegandBit(uint8_t bit, uint32_t nowMs) {
  if (nowMs - lastBitAt > WIEGAND_GAP_MS) {  // a new card begins
    if (arriving.count > 0) finish();
    dropping = heldFull;
  }
  lastBitAt = nowMs;
  if (dropping) return;
  uint8_t n = arriving.count;
  if (n > WIEGAND_MAX_BITS) return;  // too long already: it is dropped whole
  if (n < WIEGAND_MAX_BITS && bit) arriving.bits[n >> 3] |= (uint8_t)(0x80 >> (n & 7));
  arriving.count = n + 1;
}

bool wiegandTake(WiegandFrame &out, uint32_t nowMs) {
  bool taken = false;
  WIEGAND_ATOMIC {
    if (arriving.count > 0 && nowMs - lastBitAt > WIEGAND_GAP_MS) finish();
    if (heldFull) {
      memcpy(&out, (const void *)&held, sizeof out);
      clearFrame(held);
      heldFull = false;
      taken = true;
    }
  }
  return taken;
}

void wiegandClear() {
  WIEGAND_ATOMIC {
    clearFrame(arriving);
    clearFrame(held);
    heldFull = false;
    dropping = false;
  }
}

static uint8_t bitAt(const WiegandFrame &frame, uint8_t i) {
  return (frame.bits[i >> 3] >> (7 - (i & 7))) & 1;
}

static uint8_t ones(const WiegandFrame &frame, uint8_t from, uint8_t to) {
  uint8_t n = 0;
  for (uint8_t i = from; i < to; i++) n += bitAt(frame, i);
  return n;
}

// Writes the number bits [from, to) make in decimal at out, with at least minDigits digits, and
// answers where the text ends. It doubles a row of decimal digits for each bit, so it needs no 64-bit
// division on the board.
static char *decimalOf(const WiegandFrame &frame, uint8_t from, uint8_t to, char *out, uint8_t minDigits) {
  uint8_t digits[20];
  memset(digits, 0, sizeof digits);
  for (uint8_t i = from; i < to; i++) {
    uint8_t carry = bitAt(frame, i);
    for (uint8_t d = 0; d < sizeof digits; d++) {
      uint8_t v = (uint8_t)(digits[d] * 2 + carry);
      carry = v >= 10;
      digits[d] = carry ? v - 10 : v;
    }
  }
  int8_t top = sizeof digits - 1;
  while (top > 0 && digits[top] == 0 && top >= minDigits) top--;
  if (top < (int8_t)minDigits - 1) top = minDigits - 1;
  for (; top >= 0; top--) *out++ = (char)('0' + digits[top]);
  *out = 0;
  return out;
}

CardProblem wiegandDecode(const WiegandFrame &frame, Card &out) {
  memset(&out, 0, sizeof out);
  out.count = frame.count;
  if (frame.count < WIEGAND_MIN_BITS) return CARD_TOO_FEW;
  if (frame.count > WIEGAND_MAX_BITS) return CARD_TOO_MANY;
  switch (frame.count) {
    case 26:
      // HID's standard format: even parity over bits 1 to 12, an 8-bit facility code, a 16-bit card
      // number, and odd parity over bits 13 to 24.
      if (ones(frame, 1, 13) % 2 != bitAt(frame, 0)) return CARD_FIRST_PARITY;
      if (ones(frame, 13, 25) % 2 == bitAt(frame, 25)) return CARD_LAST_PARITY;
      decimalOf(frame, 9, 25, decimalOf(frame, 1, 9, out.number, 1), 5);
      return CARD_READ;
    default:
      break;
  }
  decimalOf(frame, 0, frame.count, out.number, 1);
  return CARD_READ;
}

uint16_t wiegandFingerprint(const WiegandFrame &frame) {
  uint16_t crc = 0xFFFF;
  for (uint8_t i = 0; i <= sizeof frame.bits; i++) {
    crc ^= i == 0 ? frame.count : frame.bits[i - 1];
    for (uint8_t b = 0; b < 8; b++) crc = (crc & 1) ? (crc >> 1) ^ 0xA001 : crc >> 1;
  }
  return crc;
}

#ifdef ARDUINO
static void lineZero() { wiegandBit(0, millis()); }
static void lineOne() { wiegandBit(1, millis()); }

void wiegandBegin(uint8_t pinD0, uint8_t pinD1) {
  pinMode(pinD0, INPUT_PULLUP);
  pinMode(pinD1, INPUT_PULLUP);
  wiegandClear();
  attachInterrupt(digitalPinToInterrupt(pinD0), lineZero, FALLING);
  attachInterrupt(digitalPinToInterrupt(pinD1), lineOne, FALLING);
}
#endif
