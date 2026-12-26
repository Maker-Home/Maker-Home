// Whether MakerHome is asked for a card, and whether the door opens (standards.md).
#include "decide.h"

// MakerHome is asked even while the door is kept shut, so its access record stays whole.
bool askMakerHome(const Situation &s) { return s.makerHomeAskable; }

uint32_t holdForUnlock(bool allowed, bool hasUntil, uint32_t until, bool timeKnown, uint32_t now, bool outOfService) {
  if (!allowed || !hasUntil || !timeKnown || outOfService || until <= now) return 0;
  return until - now;
}

uint8_t openForMakerHome(const Situation &s, MakerHomeAnswer answer, uint8_t openFor) {
  if (answer != MH_ALLOWED || s.outOfService) return 0;
  return openFor;
}
