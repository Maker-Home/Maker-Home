// Whether MakerHome is asked for a card, and whether the door opens (standards.md).
//
// MakerHome alone is asked. Its yes opens the door. While its last answered state read says the door is
// out of service or names a demonstration, no card opens the door, and MakerHome is still asked so its
// record stays whole.
#ifndef DOOR_READER_DECIDE_H
#define DOOR_READER_DECIDE_H

#include <stdint.h>

// What the door reader knows when a card is shown.
struct Situation {
  bool makerHomeAskable;   // a key is held and no refusal of the caller stops a check
  bool outOfService;       // from MakerHome's last answered state read
  bool demonstration;      // from MakerHome's last answered state read
};

// MakerHome's answer to a check.
enum MakerHomeAnswer : uint8_t {
  MH_ALLOWED,     // a 200 whose allowed is true
  MH_REFUSED,     // a 200 whose allowed is not true
  MH_FAILED,      // anything else: no answer, a refusal of the caller, an answer that could not be read
  MH_NOT_ASKED,
};

// Whether MakerHome is asked for a card.
bool askMakerHome(const Situation &s);

// The seconds MakerHome's answer opens the door for: openFor, or 0 where it is no yes or the door is
// kept shut.
uint8_t openForMakerHome(const Situation &s, MakerHomeAnswer answer, uint8_t openFor);

#endif
