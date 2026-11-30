// Bits from the card reader's two lines, and a card's number from its bits (standards.md).
//
// The interrupts only store the bit and the time. A card ends when no pulse has come for 25 ms. One
// finished card is held while another is checked; any more are dropped.
#ifndef DOOR_READER_WIEGAND_H
#define DOOR_READER_WIEGAND_H

#include <stdint.h>

#define WIEGAND_MAX_BITS 64
#define WIEGAND_MIN_BITS 26   // a card has 26 bits or more; a shorter burst is noise on the lines
#define WIEGAND_GAP_MS 25

// The bits of one card, the first bit the highest bit of bits[0]. A count above WIEGAND_MAX_BITS is
// a burst that was too long.
struct WiegandFrame {
  uint8_t count;
  uint8_t bits[WIEGAND_MAX_BITS / 8];
};

// Why a card was not read. CARD_READ is a card that was.
enum CardProblem : uint8_t {
  CARD_READ = 0,
  CARD_TOO_FEW,
  CARD_TOO_MANY,
  CARD_FIRST_PARITY,
  CARD_LAST_PARITY,
};

// A card's number as MakerHome is sent it.
struct Card {
  uint8_t count;           // how many bits it had
  char number[21];         // for MakerHome: decimal, at most 20 digits for 64 bits
};

// Reads a frame into a card. Answers CARD_READ, or why it was not read.
CardProblem wiegandDecode(const WiegandFrame &frame, Card &out);

// A short check value of a frame, to know the same card read again without keeping its number.
uint16_t wiegandFingerprint(const WiegandFrame &frame);

// One bit from a line, at a moment in milliseconds. This is the body of each line's interrupt.
void wiegandBit(uint8_t bit, uint32_t nowMs);

// Takes a finished card, if one waits. A card still arriving is finished once 25 ms pass with no pulse.
bool wiegandTake(WiegandFrame &out, uint32_t nowMs);

// Clears every card held and arriving.
void wiegandClear();

#ifdef ARDUINO
// Attaches the two lines' interrupts.
void wiegandBegin(uint8_t pinD0, uint8_t pinD1);
#endif

#endif
