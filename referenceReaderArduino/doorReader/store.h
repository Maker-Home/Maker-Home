// The settings and the key on the board, kept in two copies so a power cut never loses them
// (standards.md).
//
// The board has 1,024 bytes that keep their contents. Each half holds one copy. A write goes whole into
// the copy that is not in use: its seal is cleared first, then every byte is written with a count one
// higher, then the check value, and the seal last. At a start the sound copy with the higher count is
// used. So a write cut at any byte leaves the copy that was in use untouched and sound. A byte that
// would not change is not written, and a record that would not change writes nothing.
#ifndef DOOR_READER_STORE_H
#define DOOR_READER_STORE_H

#include <stdint.h>

#define STORE_TEXT_SIZE 64        // a text of at most 63 characters and its end
#define STORE_COPY_SIZE 512       // each copy has half of the 1,024 bytes
#define STORE_NO_PIN 255
#define STORE_OPEN_SECONDS_DEFAULT 5

// The settings MakerHome sends, in the order of their names. A pin is STORE_NO_PIN for none. A level
// is 1 for high and 0 for low. Every field is one byte, so no compiler pads them: the board and the
// tests keep the same bytes.
struct DoorSettings {
  uint8_t lockPin;
  uint8_t lockOnLevel;
  uint8_t greenLedPin;
  uint8_t greenLedOnLevel;
  uint8_t redLedPin;
  uint8_t redLedOnLevel;
  uint8_t exitButtonPin;
  uint8_t openSeconds;       // 1 to 60
};

// How many of DoorSettings' first bytes are pins and levels, which take effect by a restart.
#define DOOR_SETTINGS_PIN_BYTES 7

static_assert(sizeof(DoorSettings) == 8, "the settings have no padding");

// Everything the board keeps. An empty text is none.
struct StoreRecord {
  DoorSettings settings;
  char server[STORE_TEXT_SIZE];
  char key[STORE_TEXT_SIZE];
};

static_assert(sizeof(StoreRecord) == 8 + 2 * STORE_TEXT_SIZE, "the record has no padding");

// The record held, in memory. Change it, then storeSave.
extern StoreRecord store;

// The settings of a board that holds none: no pins, 5 seconds.
void doorSettingsEmpty(DoorSettings &s);

// Whether a set of settings can be right: each pin none, 4 to 9 or 14 to 19; no two names on one pin;
// each level high or low; openSeconds 1 to 60.
bool doorSettingsRight(const DoorSettings &s);

// Reads both copies and takes the sound one with the higher count. Where neither is sound, the record
// is empty.
void storeBegin();

// Whether a sound copy is held.
bool storeHeld();

// Writes the record into the copy not in use, where it differs from the copy in use.
void storeSave();

// Clears the key and every setting, by the same write.
void storeClear();

// The memory itself. The board reads and writes its EEPROM; the tests a pretend memory. A write of a
// byte that holds that value already is never made.
uint8_t storeMemoryRead(uint16_t address);
void storeMemoryWrite(uint16_t address, uint8_t value);

#endif
