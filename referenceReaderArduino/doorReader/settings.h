// The settings and the key as the program uses them, and the commands on the serial header (standards.md
// section 5).
//
// Every setting comes from MakerHome and is kept in the store. The serial header is for looking:
// status, reset and restart. The key is never written back to the serial port.
#ifndef DOOR_READER_SETTINGS_H
#define DOOR_READER_SETTINGS_H

#include <stdint.h>

#include "answer.h"
#include "store.h"

bool settingsHaveServer();
bool settingsHaveKey();
uint8_t settingsOpenFor();
// Saves settings MakerHome gave, with the key and the server where they are given, in one write.
// Settings that did not come keep the ones held. Answers false where they came and cannot be right:
// nothing is then saved. A change of a pin or a level is saved, then takes effect by a restart.
bool settingsTake(const GivenSettings &given, const char *key, const char *server);

// Whether a change of a pin or a level waits for the restart that brings it in.
bool settingsRestartDue();

// Reads what has come on the serial header, and runs each command as its line ends.
void settingsSerialPoll();

// Written in doorReader.ino: the lines of status that are not settings, and a restart.
void doorStatus();
void doorRestart();

#endif
