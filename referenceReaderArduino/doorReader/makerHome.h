// The access check, the state read, the health report and the hook's port (standards.md sections 7, 9
// and 11).
#ifndef DOOR_READER_MAKER_HOME_H
#define DOOR_READER_MAKER_HOME_H

#include <stdint.h>

#include "decide.h"

// What MakerHome last said of the door reader itself.
enum MakerHomeStatus : uint8_t {
  STATUS_NOT_ASKED,      // not answered since power on
  STATUS_ANSWERING,      // the last call was answered
  STATUS_NOT_SET_UP,     // 401, or hardware revoked or retired
  STATUS_OUT_OF_ORDER,   // 403
  STATUS_UNREACHABLE,    // no answer in time, or any other status
};

#define MAKER_HOME_HOOK_PORT 8437   // the port the hook and /setUp come to

// Opens the hook's port, once the network is up. No call is made before.
void makerHomeBegin();

// Makes at most one call: the hook or /setUp, the state read or the health report, as each falls due.
// Answers whether it made one.
bool makerHomePoll();

// Whether a check may be sent now: a server and a key, and no refusal of the caller stopping it.
bool makerHomeAskable();

// The access check for a card's number.
MakerHomeAnswer makerHomeCheck(const char *number);

// Whether /setUp is still taken: the first hour after the program started, whatever started it. Once
// the hour has passed it stays closed until the next start. The loop asks every pass, so the clock never
// wraps unseen.

// "set up: ", for the log and status.
extern const char wordSetUp[];
bool makerHomeSetUpOpen();

MakerHomeStatus makerHomeStatus();
bool makerHomeOutOfService();
bool makerHomeDemonstration();

// MakerHome's time: the Date line of the last answered call, counted on by the board's own clock.
bool makerHomeTime(uint32_t &now);

// The lines of status about MakerHome.
void makerHomePrintStatus();

#endif
