// The settings and the key on the board, kept in two copies (standards.md).
#include "store.h"

#include <string.h>

// The count is kept lowest byte first, as the board and the computers the tests run on hold it.

#define SEAL 0x5C  // the last byte written. A store of an earlier shape began with 0xD2 or 0xA7, and is never taken

// Where each part lies in a copy. The count and the record are the body the check covers.
#define AT_SEAL 0
#define AT_COUNT 1
#define AT_RECORD 5
#define AT_CHECK (AT_RECORD + sizeof(StoreRecord))

StoreRecord store;
static bool held;
static uint16_t current;       // where the copy in use begins
static uint32_t count;         // its count

static uint16_t crcStep(uint16_t crc, uint8_t b) {
  crc ^= b;
  for (uint8_t i = 0; i < 8; i++) crc = (crc & 1) ? (crc >> 1) ^ 0xA001 : crc >> 1;
  return crc;
}

void doorSettingsEmpty(DoorSettings &s) {
  memset(&s, 0, sizeof s);
  s.lockPin = s.greenLedPin = s.redLedPin = s.exitButtonPin = STORE_NO_PIN;
  s.lockOnLevel = 1;
  s.openSeconds = STORE_OPEN_SECONDS_DEFAULT;
}

bool doorSettingsRight(const DoorSettings &s) {
  const uint8_t *b = (const uint8_t *)&s;  // the pins at 0, 2, 4 and 6, each followed by its level
  uint16_t used = 0;                        // a bit for each of pins 4 to 19
  for (uint8_t i = 0; i < DOOR_SETTINGS_PIN_BYTES; i += 2) {
    uint8_t pin = b[i];
    if (i < 6 && b[i + 1] > 1) return false;
    if (pin == STORE_NO_PIN) continue;
    if (pin < 4 || pin > 19 || (pin >= 10 && pin <= 13)) return false;
    uint16_t bit = (uint16_t)(1u << (pin - 4));
    if (used & bit) return false;
    used |= bit;
  }
  return s.openSeconds >= 1 && s.openSeconds <= 60;
}

// Whether the copy that begins at base is sound, and its count.
static bool copySound(uint16_t base, uint32_t &copyCount) {
  if (storeMemoryRead(base + AT_SEAL) != SEAL) return false;
  uint16_t crc = 0xFFFF;
  for (uint16_t i = AT_COUNT; i < AT_CHECK; i++) {
    uint8_t b = storeMemoryRead(base + i);
    if (i < AT_RECORD) ((uint8_t *)&copyCount)[i - AT_COUNT] = b;  // the count, lowest byte first
    crc = crcStep(crc, b);
  }
  return storeMemoryRead(base + AT_CHECK) == (uint8_t)crc && storeMemoryRead(base + AT_CHECK + 1) == (uint8_t)(crc >> 8);
}

void storeBegin() {
  uint32_t countA = 0, countB = 0;
  bool soundA = copySound(0, countA);
  bool soundB = copySound(STORE_COPY_SIZE, countB);
  held = soundA || soundB;
  current = soundB && (!soundA || countB > countA) ? STORE_COPY_SIZE : 0;
  count = current ? countB : countA;
  memset(&store, 0, sizeof store);
  doorSettingsEmpty(store.settings);
  for (uint16_t i = 0; held && i < sizeof store; i++) ((uint8_t *)&store)[i] = storeMemoryRead(current + AT_RECORD + i);
}

bool storeHeld() { return held; }

void storeSave() {
  const uint8_t *record = (const uint8_t *)&store;
  if (held) {
    uint16_t i = 0;
    while (i < sizeof store && record[i] == storeMemoryRead(current + AT_RECORD + i)) i++;
    if (i == sizeof store) return;  // nothing is written that has not changed
  }
  uint32_t newCount = held ? count + 1 : 1;
  uint16_t target = held && current == 0 ? STORE_COPY_SIZE : 0;
  storeMemoryWrite(target + AT_SEAL, 0);  // first: a copy being written is never taken
  uint16_t crc = 0xFFFF;
  for (uint16_t i = AT_COUNT; i < AT_CHECK; i++) {
    uint8_t b = i < AT_RECORD ? ((const uint8_t *)&newCount)[i - AT_COUNT] : record[i - AT_RECORD];
    storeMemoryWrite(target + i, b);
    crc = crcStep(crc, b);
  }
  storeMemoryWrite(target + AT_CHECK, (uint8_t)crc);
  storeMemoryWrite(target + AT_CHECK + 1, (uint8_t)(crc >> 8));
  storeMemoryWrite(target + AT_SEAL, SEAL);  // last: the copy is whole
  held = true;
  current = target;
  count = newCount;
}

void storeClear() {
  memset(&store, 0, sizeof store);
  doorSettingsEmpty(store.settings);
  storeSave();
}

#ifdef ARDUINO
#include <avr/eeprom.h>

uint8_t storeMemoryRead(uint16_t address) { return eeprom_read_byte((const uint8_t *)address); }
void storeMemoryWrite(uint16_t address, uint8_t value) { eeprom_update_byte((uint8_t *)address, value); }
#endif

static_assert(AT_CHECK + 2 <= STORE_COPY_SIZE, "a copy fits in its half");
