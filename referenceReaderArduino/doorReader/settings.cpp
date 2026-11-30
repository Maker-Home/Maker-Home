// The settings and the key as the program uses them, and the commands on the serial header
// (standards.md).
#include "settings.h"

#include <Arduino.h>
#include <string.h>

static bool restartDue;
static char line[12];
static uint8_t lineLength;
static bool lineTooLong;

bool settingsHaveServer() { return store.server[0]; }
bool settingsHaveKey() { return store.key[0]; }
uint8_t settingsOpenFor() { return store.settings.openSeconds; }
bool settingsRestartDue() { return restartDue; }

// Marks a restart due where the pins and levels given differ from the ones held.
static void restartIfPinsDiffer(const DoorSettings &s) {
  if (memcmp(&s, &store.settings, DOOR_SETTINGS_PIN_BYTES) != 0) restartDue = true;
}

bool settingsTake(const GivenSettings &given, const char *key, const char *server) {
  DoorSettings &s = store.settings;
  if (given.given) {
    if (!givenSettingsRight(given)) return false;
    restartIfPinsDiffer(given.values);
    s = given.values;
  }
  // strncpy fills the rest with zeros, so nothing of a longer key held before is kept.
  if (key) strncpy(store.key, key, STORE_TEXT_SIZE);
  if (server) strncpy(store.server, server, STORE_TEXT_SIZE);
  storeSave();
  return true;
}

// Prints the settings under their own names, then whether a key is held. Never the key.
static void printStatus() {
  doorStatus();
  Serial.print(F("server: "));
  Serial.println(store.server);
  Serial.println(settingsHaveKey() ? F("key: held") : F("key: none"));
  const DoorSettings &s = store.settings;
  const uint8_t *b = (const uint8_t *)&s;
  const char *name = settingNames;
  for (uint8_t i = 0; i < GIVEN_SETTINGS_NAMES; i++, name += strlen_P(name) + 1) {
    Serial.print(reinterpret_cast<const __FlashStringHelper *>(name));
    Serial.print(F(": "));
    if (i == 7) Serial.print(s.openSeconds);
    else if (i % 2) Serial.print(reinterpret_cast<const __FlashStringHelper *>(b[i] ? wordHigh : wordLow));
    else if (b[i] != STORE_NO_PIN) Serial.print(b[i]);
    Serial.println();
  }
  if (restartDue) Serial.println(F("restart due"));
}

static void commands() { Serial.println(F("status, reset, restart")); }

static void runLine() {
  if (strcmp_P(line, PSTR("status")) == 0) {
    printStatus();
  } else if (strcmp_P(line, PSTR("reset")) == 0) {
    DoorSettings empty;
    doorSettingsEmpty(empty);
    restartIfPinsDiffer(empty);
    storeClear();
    Serial.println(F("cleared"));
  } else if (strcmp_P(line, PSTR("restart")) == 0) {
    doorRestart();
  } else {
    commands();
  }
}

void settingsSerialPoll() {
  while (Serial.available() > 0) {
    char c = (char)Serial.read();
    if (c == '\r' || c == '\n') {
      if (lineTooLong) {
        commands();
      } else if (lineLength > 0) {
        line[lineLength] = 0;
        runLine();
      }
      lineLength = 0;
      lineTooLong = false;
    } else if (lineLength + 1u < sizeof line) {
      line[lineLength++] = c;
    } else {
      lineTooLong = true;
    }
  }
}
