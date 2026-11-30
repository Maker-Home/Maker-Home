// Reading the fields of a JSON answer as it arrives, and reading a moment (standards.md).
//
// The reader knows a JSON string and its escapes, so nothing inside a name can be taken for a field.
// It keeps the few fields the door reader uses and never holds the answer whole.
#ifndef DOOR_READER_ANSWER_H
#define DOOR_READER_ANSWER_H

#include <stdint.h>

#include "store.h"

// The settings MakerHome sends, in hardware.settings of the state read.
struct GivenSettings {
  bool given;                                   // hardware.settings came, and not as null
  bool wrong;                                   // a value of the wrong type, or out of its range
  uint16_t seen;                                // a bit for each of the eight names that came
  DoorSettings values;
};

#define GIVEN_SETTINGS_ALL 0x00FF
#define GIVEN_SETTINGS_NAMES 8

// The settings' names, in program space, one after another, each ended: lockPin, lockOnLevel,
// greenLedPin, greenLedOnLevel, redLedPin, redLedOnLevel, exitButtonPin, openSeconds.
extern const char settingNames[];

// "high" and "low", in program space, for the reader and for status.
extern const char wordHigh[];
extern const char wordLow[];

// Whether settings that came can be taken: every name came, each value of its type, and
// doorSettingsRight holds.
bool givenSettingsRight(const GivenSettings &g);

// The fields read from MakerHome's answers, and from the body of a /setUp.
struct Answer {
  bool complete;            // the answer's outer object closed
  bool broken;              // the answer is not JSON of the shape expected
  bool allowed;             // the access check's allowed, and true only where it is true
  uint32_t heartbeat;       // heartbeatIntervalSeconds, 0 where absent, null or not above zero
  bool gone;                // hardware.state is revoked or retired
  bool hasUntil;            // hardware.unlockedUntil is a moment
  uint32_t until;           // that moment, in seconds since 1970
  bool outOfService;        // hardware.inService is false
  bool demonstration;       // hardware.demonstration is present and not null
  char code[24];            // error.code, the code of a refusal, for the log
  GivenSettings settings;   // hardware.settings
  bool keyGiven;            // a /setUp body's key came, and was written where it was asked
  bool serverGiven;         // a /setUp body's server came, and was written where it was asked
};

// A text of at most 63 characters fits. The escapes \/, \\ and \" are read as the character they stand
// for. A name with any escape is never one of the names looked for.
#define ANSWER_TEXT_SIZE 64

// Feeds an answer to the reader one byte at a time.
class AnswerReader {
 public:
  AnswerReader();
  // A reader for the body of a /setUp: its key and server are written into the two buffers given, each
  // of ANSWER_TEXT_SIZE bytes, and every other field is skipped.
  AnswerReader(char *keyOut, char *serverOut);
  void feed(char c);
  const Answer &answer() const { return result; }

 private:
  void endString();
  void endLiteral();
  void deliver(uint8_t type);
  uint8_t pathHere() const;

  Answer result;
  char text[ANSWER_TEXT_SIZE];
  uint8_t textLength;
  bool textCut;
  bool textEscaped;
  uint8_t depth;
  uint16_t objects;     // a bit for each depth: 1 an object, 0 an array
  bool inString;
  bool escaped;
  bool inLiteral;
  bool expectKey;
  uint8_t key1;         // the field named at depth 1
  uint8_t key2;         // the field named at depth 2, inside hardware
  uint8_t key3;         // the field named at depth 3, inside hardware.settings
  char *keyOut;
  char *serverOut;
};

// Reads a moment in UTC as MakerHome writes one, YYYY-MM-DDThh:mm:ssZ, with parts of a second
// or +00:00 allowed, into seconds since 1970. Answers false where it is not one.
bool momentRead(const char *text, uint32_t &seconds);

// Reads an HTTP Date line's value, written Www, DD Mmm YYYY hh:mm:ss GMT, into seconds since 1970.
bool dateRead(const char *text, uint32_t &seconds);

#endif
