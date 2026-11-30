// Whether MakerHome is asked for a card, and whether the door opens (standards.md).
#include "decide.h"

// MakerHome is asked even while the door is kept shut, so its access record stays whole.
bool askMakerHome(const Situation &s) { return s.makerHomeAskable; }

uint8_t openForMakerHome(const Situation &s, MakerHomeAnswer answer, uint8_t openFor) {
  if (answer != MH_ALLOWED || s.outOfService || s.demonstration) return 0;
  return openFor;
}
