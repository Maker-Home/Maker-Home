// Whether MakerHome is asked for a card, and whether the door opens (standards.md).
//
// MakerHome alone is asked. Its yes opens the door. While its last answered state read says the door is
// out of service, no card opens the door, and MakerHome is still asked so its record stays whole.
#ifndef DOOR_READER_DECIDE_H
#define DOOR_READER_DECIDE_H

#include <stdint.h>

// What the door reader knows when a card is shown.
struct Situation {
  bool makerHomeAskable;   // a key is held and no refusal of the caller stops a check
  bool outOfService;       // from MakerHome's last answered state read
};

// MakerHome's answer to a check.
enum MakerHomeAnswer : uint8_t {
  MH_ALLOWED,     // a 200 whose allowed is true
  MH_REFUSED,     // a 200 whose allowed is not true
  MH_FAILED,      // anything else: no answer, a refusal of the caller, an answer that could not be read
  MH_NOT_ASKED,
};

// The seconds left of a hold, from an unlock's answer: until less MakerHome's time now, where the answer
// is allowed, gives a moment and the time is known, and 0 otherwise or out of service. The latch holds
// on this alone; a state read only says when to ask.
uint32_t holdForUnlock(bool allowed, bool hasUntil, uint32_t until, bool timeKnown, uint32_t now, bool outOfService);

// Whether MakerHome is asked for a card.
bool askMakerHome(const Situation &s);

// The seconds MakerHome's answer opens the door for: openFor, or 0 where it is no yes or the door is
// kept shut.
uint8_t openForMakerHome(const Situation &s, MakerHomeAnswer answer, uint8_t openFor);

#endif
