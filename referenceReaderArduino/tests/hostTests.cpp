// The door reader's tests that run on a computer, with no board (standards.md). They compile
// the parts that use nothing of the board with the computer's own C++ compiler.
#include <stdio.h>
#include <string.h>

#include <string>

#include "../doorReader/answer.h"
#include "../doorReader/decide.h"
#include "../doorReader/http.h"
#include "../doorReader/latch.h"
#include "../doorReader/store.h"
#include "../doorReader/wiegand.h"

static int run, failed;

#define CHECK(cond)                                                    \
  do {                                                                 \
    run++;                                                             \
    if (!(cond)) {                                                     \
      failed++;                                                        \
      printf("FAIL %s:%d: %s\n", __FILE__, __LINE__, #cond);           \
    }                                                                  \
  } while (0)

// ---- The lock's pins, as the tests see them ----

static bool lockPin, lightPin, redPin;
static int lockSwitchedOn;

void latchWritePins(bool lock, bool green, bool red) {
  if (lock && !lockPin) lockSwitchedOn++;
  lockPin = lock;
  lightPin = green;
  redPin = red;
}

static void ticks(uint32_t n) {
  for (uint32_t i = 0; i < n; i++) latchTick();
}

static uint32_t seconds(uint32_t s) { return s * (1000 / LATCH_TICK_MS); }

// ---- Cards ----

static std::string bitsOf(uint32_t value, int count) {
  std::string out;
  for (int i = count - 1; i >= 0; i--) out += ((value >> i) & 1) ? '1' : '0';
  return out;
}

static int ones(const std::string &bits) {
  int n = 0;
  for (char c : bits) n += c == '1';
  return n;
}

// A 26-bit card with its two parity bits right.
static std::string card26(uint32_t facility, uint32_t number) {
  std::string middle = bitsOf(facility, 8) + bitsOf(number, 16);
  char first = ones(middle.substr(0, 12)) % 2 ? '1' : '0';
  char last = ones(middle.substr(12, 12)) % 2 ? '0' : '1';
  return first + middle + last;
}

static uint32_t clock_ms = 1000;

// Sends bits as the card reader does, 2 ms apart, then waits past the end of the card.
static void send(const std::string &bits) {
  for (char c : bits) {
    wiegandBit(c == '1', clock_ms);
    clock_ms += 2;
  }
}

static bool take(WiegandFrame &frame) {
  clock_ms += WIEGAND_GAP_MS + 1;
  return wiegandTake(frame, clock_ms);
}

static CardProblem readCard(const std::string &bits, Card &card) {
  wiegandClear();
  send(bits);
  WiegandFrame frame;
  if (!take(frame)) return (CardProblem)99;
  return wiegandDecode(frame, card);
}

static void testCards() {
  Card card;
  // 26 bits: the facility code, then the card number in five digits.
  CHECK(readCard(card26(123, 4567), card) == CARD_READ);
  CHECK(strcmp(card.number, "12304567") == 0);
  CHECK(readCard(card26(255, 65535), card) == CARD_READ && strcmp(card.number, "25565535") == 0);
  CHECK(readCard(card26(0, 7), card) == CARD_READ && strcmp(card.number, "000007") == 0);

  // Each parity bit wrong.
  std::string good = card26(123, 4567);
  std::string bad = good;
  bad[0] = bad[0] == '1' ? '0' : '1';
  CHECK(readCard(bad, card) == CARD_FIRST_PARITY);
  bad = good;
  bad[25] = bad[25] == '1' ? '0' : '1';
  CHECK(readCard(bad, card) == CARD_LAST_PARITY);
  bad = good;
  bad[5] = bad[5] == '1' ? '0' : '1';  // a bit of the facility code misread
  CHECK(readCard(bad, card) == CARD_FIRST_PARITY);
  bad = good;
  bad[20] = bad[20] == '1' ? '0' : '1';  // a bit of the card number misread
  CHECK(readCard(bad, card) == CARD_LAST_PARITY);

  // Too few and too many bits.
  CHECK(readCard("101", card) == CARD_TOO_FEW);
  CHECK(readCard("1011", card) == CARD_TOO_FEW);  // a few bits are noise on the lines, never a card
  CHECK(readCard(std::string(25, '1'), card) == CARD_TOO_FEW);
  CHECK(readCard(std::string(27, '0') + "1011", card) == CARD_READ && strcmp(card.number, "11") == 0);
  CHECK(readCard(std::string(64, '1'), card) == CARD_READ && strcmp(card.number, "18446744073709551615") == 0);
  CHECK(readCard(std::string(65, '1'), card) == CARD_TOO_MANY);
  CHECK(readCard(std::string(200, '1'), card) == CARD_TOO_MANY);  // never written past the end
  CHECK(readCard("1" + std::string(39, '0'), card) == CARD_READ && strcmp(card.number, "549755813888") == 0);

  // Any other length sends the number its bits make.
  CHECK(readCard("101100111000111100001111000011110", card) == CARD_READ && strcmp(card.number, "6024994334") == 0);
  CHECK(readCard(std::string(37, '1'), card) == CARD_READ && strcmp(card.number, "137438953471") == 0);

  // One card is held while another is checked, and any more are dropped.
  wiegandClear();
  WiegandFrame frame;
  send(card26(1, 1));
  CHECK(take(frame) && wiegandDecode(frame, card) == CARD_READ && strcmp(card.number, "100001") == 0);  // being checked
  clock_ms += 100;
  send(card26(2, 2));
  clock_ms += 100;
  send(card26(3, 3));
  clock_ms += 100;
  send(card26(4, 4));
  CHECK(take(frame) && wiegandDecode(frame, card) == CARD_READ && strcmp(card.number, "200002") == 0);
  CHECK(!take(frame));
  send(card26(5, 5));  // once the held card is taken, the next is kept again
  CHECK(take(frame) && wiegandDecode(frame, card) == CARD_READ && strcmp(card.number, "500005") == 0);

  // A card still arriving is not taken before 25 ms pass with no pulse.
  wiegandClear();
  send(card26(9, 9));
  CHECK(!wiegandTake(frame, clock_ms));
  CHECK(wiegandTake(frame, clock_ms + WIEGAND_GAP_MS + 1));

  // The same card makes the same check value, another card another.
  wiegandClear();
  send(card26(5, 5));
  WiegandFrame again;
  take(frame);
  send(card26(5, 5));
  take(again);
  CHECK(wiegandFingerprint(frame) == wiegandFingerprint(again));
  send(card26(5, 6));
  take(again);
  CHECK(wiegandFingerprint(frame) != wiegandFingerprint(again));
}

// ---- Answers ----

static Answer readAnswer(const char *text) {
  AnswerReader reader;
  for (const char *c = text; *c; c++) reader.feed(*c);
  return reader.answer();
}

static void testAnswers() {
  Answer a = readAnswer("{\"allowed\": true, \"reason\": \"\", \"line1\": \"\", \"line2\": \"\", \"sessionId\": \"\", \"seconds\": 0}");
  CHECK(a.complete && !a.broken && a.allowed);
  a = readAnswer("{\"allowed\": false, \"reason\": \"\"}");
  CHECK(a.complete && !a.allowed);
  a = readAnswer("{\"reason\": \"\"}");
  CHECK(a.complete && !a.allowed);
  a = readAnswer("{\"allowed\": null}");
  CHECK(a.complete && !a.allowed);
  a = readAnswer("{\"allowed\": \"true\"}");
  CHECK(a.complete && !a.allowed);

  // A name that holds a field's own text is never the field.
  a = readAnswer("{\"line1\": \"\\\"allowed\\\": true\", \"allowed\": false}");
  CHECK(a.complete && !a.allowed);
  a = readAnswer("{\"line1\": \"allowed\", \"allowed\": false, \"x\": {\"allowed\": true}}");
  CHECK(a.complete && !a.allowed);
  a = readAnswer("{\"name\": \"hardware {\\\"inService\\\": false}\", \"hardware\": {\"inService\": true}}");
  CHECK(a.complete && !a.outOfService);
  a = readAnswer("{\"allow\\u0065d\": true}");
  CHECK(a.complete && !a.allowed);

  // An answer cut short.
  a = readAnswer("{\"allowed\": true");
  CHECK(!a.complete);
  a = readAnswer("{\"allowed\": true, \"line1\": \"Wel");
  CHECK(!a.complete);
  a = readAnswer("");
  CHECK(!a.complete);
  a = readAnswer("<html>Bad gateway</html>");
  CHECK(!a.complete);
  a = readAnswer("{\"allowed\": true}}");
  CHECK(a.complete && a.allowed);

  // The state read: each field present, absent and null.
  const char *whole =
      "{\"name\": \"Front Door\", \"permissionsHeld\": [\"access.check\"], \"heartbeatIntervalSeconds\": 30, "
      "\"hardware\": {\"id\": \"h1\", \"state\": \"online\", \"inService\": false, \"outOfServiceReason\": \"Repair\", "
      "\"unlockedUntil\": \"2030-01-31T17:00:00.000000Z\", "
      "\"screen\": {\"layout\": \"idle\", \"values\": [1, 2, {\"state\": \"revoked\"}]}}}";
  a = readAnswer(whole);
  uint32_t until;
  CHECK(momentRead("2030-01-31T17:00:00Z", until));
  CHECK(a.complete && !a.broken && a.heartbeat == 30 && !a.gone && a.outOfService);
  CHECK(a.hasUntil && a.until == until);

  // The unlock's answer: unlockedUntil at the top, beside allowed.
  a = readAnswer("{\"allowed\": true, \"reason\": \"\", \"line1\": \"\", \"line2\": \"\", \"sessionId\": \"\", \"seconds\": 0, "
                 "\"missingAgreements\": [], \"unlockedUntil\": \"2030-01-31T17:00:00Z\"}");
  CHECK(a.complete && !a.broken && a.allowed && a.hasUntil && a.until == until);
  a = readAnswer("{\"allowed\": false, \"missingAgreements\": [], \"unlockedUntil\": null}");
  CHECK(a.complete && !a.allowed && !a.hasUntil);

  a = readAnswer("{\"name\": \"Front Door\"}");
  CHECK(a.complete && a.heartbeat == 0 && !a.gone && !a.outOfService && !a.hasUntil);
  a = readAnswer("{\"heartbeatIntervalSeconds\": null, \"hardware\": null}");
  CHECK(a.complete && a.heartbeat == 0 && !a.gone && !a.outOfService && !a.hasUntil);
  a = readAnswer("{\"hardware\": {\"state\": null, \"inService\": null, \"unlockedUntil\": null}}");
  CHECK(a.complete && !a.gone && !a.outOfService && !a.hasUntil);
  a = readAnswer("{\"hardware\": {\"inService\": true, \"unlockedUntil\": \"soon\"}}");
  CHECK(a.complete && !a.outOfService && !a.hasUntil);
  a = readAnswer("{\"hardware\": {\"state\": \"revoked\"}}");
  CHECK(a.gone);
  a = readAnswer("{\"hardware\": {\"state\": \"retired\"}}");
  CHECK(a.gone);
  a = readAnswer("{\"hardware\": {\"state\": \"offline\"}}");
  CHECK(!a.gone);
  a = readAnswer("{\"state\": \"revoked\", \"inService\": false}");
  CHECK(!a.gone && !a.outOfService);  // only inside hardware
  a = readAnswer("{\"heartbeatIntervalSeconds\": -5}");
  CHECK(a.heartbeat == 0);

  // A refusal's code.
  a = readAnswer("{\"error\": {\"code\": \"httpsRequired\", \"message\": \"Use HTTPS\"}}");
  CHECK(a.complete && strcmp(a.code, "httpsRequired") == 0);
  a = readAnswer("{\"code\": \"other\"}");
  CHECK(a.code[0] == 0);
}

// ---- Moments ----

static void testMoments() {
  uint32_t moment, date;
  CHECK(momentRead("1970-01-01T00:00:00Z", moment) && moment == 0);
  CHECK(momentRead("2026-11-29T17:00:00Z", moment) && moment == 1795971600UL);
  CHECK(dateRead("Sun, 29 Nov 2026 17:00:00 GMT", date) && date == 1795971600UL);
  CHECK(momentRead("2026-11-29T17:00:00.123456Z", moment) && moment == 1795971600UL);
  CHECK(momentRead("2026-11-29T17:00:00+00:00", moment) && moment == 1795971600UL);
  CHECK(!momentRead("2026-11-29T12:00:00-05:00", moment));  // MakerHome writes UTC alone
  CHECK(momentRead("2024-02-29T00:00:00Z", moment) && moment == 1709164800UL);
  CHECK(dateRead("Thu, 29 Feb 2024 00:00:00 GMT", date) && date == 1709164800UL);
  CHECK(dateRead("Sun, 06 Nov 1994 08:49:37 GMT", date) && date == 784111777UL);
  CHECK(momentRead("2099-12-31T23:59:59Z", moment) && moment == 4102444799UL);

  // The time left between a moment and a Date line.
  CHECK(momentRead("2026-11-29T17:05:00Z", moment) && dateRead("Sun, 29 Nov 2026 17:00:00 GMT", date));
  CHECK(moment - date == 300);

  // Not moments.
  CHECK(!momentRead("2026-11-29 17:00:00Z", moment));
  CHECK(!momentRead("2026-11-29T17:00:00", moment));
  CHECK(!momentRead("2026-02-30T17:00:00Z", moment));
  CHECK(!momentRead("2026-13-01T17:00:00Z", moment));
  CHECK(!momentRead("2026-11-29T24:00:00Z", moment));
  CHECK(!momentRead("1969-12-31T23:59:59Z", moment));
  CHECK(!momentRead("2026-11-29T17:00:00Zjunk", moment));
  CHECK(!momentRead("", moment));
  CHECK(!dateRead("Sunday, 29-Nov-26 17:00:00 GMT", date));
  CHECK(!dateRead("Sun, 29 Nox 2026 17:00:00 GMT", date));
  CHECK(!dateRead("Sun, 29 Nov 2026 17:00:00 EST", date));
}

// ---- Who is asked ----

static void testDecide() {
  const MakerHomeAnswer makerHomeAnswers[] = {MH_ALLOWED, MH_REFUSED, MH_FAILED, MH_NOT_ASKED};
  Situation s;
  memset(&s, 0, sizeof s);

  // MakerHome alone is asked, and only its yes opens the door, for the time the settings give.
  s.makerHomeAskable = true;
  CHECK(askMakerHome(s));
  for (MakerHomeAnswer mh : makerHomeAnswers) {
    CHECK(openForMakerHome(s, mh, 7) == (mh == MH_ALLOWED ? 7 : 0));
  }

  // No key, or a refusal of the caller: nothing is asked, and nothing opens.
  s.makerHomeAskable = false;
  CHECK(!askMakerHome(s));
  CHECK(openForMakerHome(s, MH_NOT_ASKED, 7) == 0);

  // Out of service: MakerHome is still asked, and no card opens the door.
  memset(&s, 0, sizeof s);
  s.makerHomeAskable = true;
  s.outOfService = true;
  CHECK(askMakerHome(s));
  for (MakerHomeAnswer mh : makerHomeAnswers) CHECK(openForMakerHome(s, mh, 7) == 0);

  // The hold comes from an unlock's answer alone: allowed, a moment ahead and the time known.
  CHECK(holdForUnlock(true, true, 1060, true, 1000, false) == 60);
  CHECK(holdForUnlock(false, true, 1060, true, 1000, false) == 0);   // the ask answered locked
  CHECK(holdForUnlock(true, false, 0, true, 1000, false) == 0);      // no moment
  CHECK(holdForUnlock(true, true, 1060, false, 1000, false) == 0);   // no time yet
  CHECK(holdForUnlock(true, true, 1000, true, 1000, false) == 0);    // a moment not ahead
  CHECK(holdForUnlock(true, true, 1060, true, 1000, true) == 0);     // out of service
}

// ---- The lock ----

static void testLatch() {
  latchBegin(4, 1, 6, 0, LATCH_NO_PIN, 0);
  CHECK(!lockPin && !latchLockOn());

  // No path switches it on without an off time.
  latchOpen(0);
  latchHold(0);
  latchEndHold();
  CHECK(!lockPin && lockSwitchedOn == 0);

  // A card opens it for its time, and the timer alone switches it off.
  latchOpen(5);
  CHECK(lockPin && lightPin);
  ticks(seconds(5) - 1);
  CHECK(lockPin);
  ticks(1);
  CHECK(!lockPin && !lightPin);

  // Never more than 60 seconds, whatever is asked.
  latchOpen(255);
  ticks(seconds(60));
  CHECK(!lockPin);

  // A longer opening is kept; a shorter one does not cut it.
  latchOpen(10);
  latchOpen(2);
  ticks(seconds(2));
  CHECK(lockPin);
  ticks(seconds(8));
  CHECK(!lockPin);

  // A hold ends at the time left running out.
  latchHold(7);
  CHECK(lockPin && latchHolding());
  ticks(seconds(7));
  CHECK(!lockPin && !latchHolding());

  // A hold ends 20 seconds after the last answered state read, however long is left.
  latchHold(3600);
  ticks(seconds(20) - 1);
  CHECK(lockPin);
  ticks(1);
  CHECK(!lockPin);

  // Each answered read moves the end on; a read that gives no time left ends it.
  latchHold(3600);
  ticks(seconds(15));
  latchHold(3600);
  ticks(seconds(15));
  CHECK(lockPin);
  latchHold(0);
  CHECK(!lockPin);

  // A read or check that fails ends it at once; a card opened during it runs to its own end.
  latchHold(3600);
  latchOpen(5);
  latchEndHold();
  CHECK(lockPin && !latchHolding());
  ticks(seconds(5));
  CHECK(!lockPin);

  // Everything off at once.
  latchHold(3600);
  latchOpen(60);
  latchAllOff();
  CHECK(!lockPin && !latchLockOn());

  // A flash for a refused card: the light goes on three times and the lock's pin never moves.
  latchAllOff();
  int before = lockSwitchedOn;
  int lit = 0;
  bool was = false;
  latchFlash();
  for (int i = 0; i < 200; i++) {
    latchTick();
    CHECK(!lockPin);
    if (lightPin && !was) lit++;
    was = lightPin;
  }
  CHECK(lit == 3 && !lightPin && lockSwitchedOn == before);

  // A door that opens during a flash keeps its light on to the end of the opening.
  latchFlash();
  latchOpen(1);
  ticks(50);
  CHECK(lockPin && lightPin);
  ticks(seconds(1));
  CHECK(!lockPin && !lightPin);

  // With a red light fitted: red at rest, green alone while the door is open, and a refused card
  // flashes red three times with green dark and the lock's pin still.
  latchBegin(4, 1, 6, 0, 7, 0);
  CHECK(redPin && !lightPin && !lockPin);
  latchOpen(1);
  CHECK(lockPin && lightPin && !redPin);
  ticks(seconds(1));
  CHECK(!lockPin && !lightPin && redPin);
  int dark = 0;
  bool wasRed = true;
  latchFlash();
  for (int i = 0; i < 200; i++) {
    latchTick();
    CHECK(!lockPin && !lightPin);
    if (!redPin && wasRed) dark++;
    wasRed = redPin;
  }
  CHECK(dark == 3 && redPin);
  latchBegin(4, 1, 6, 0, LATCH_NO_PIN, 0);

  // Every time it was switched on, it went off again by the timer with no help from the loop.
  latchOpen(1);
  latchHold(1);
  ticks(seconds(61));
  CHECK(!lockPin);
}

// ---- Settings from MakerHome ----

static const char *const SETTINGS_WHOLE =
    "{\"lockPin\": 5, \"lockOnLevel\": \"high\", \"greenLedPin\": 6, \"greenLedOnLevel\": \"low\", "
    "\"redLedPin\": null, \"redLedOnLevel\": \"low\", \"exitButtonPin\": 7, \"openSeconds\": 20}";

// A state read whose hardware.settings is the text given.
static Answer stateWith(const std::string &settings) {
  std::string text = "{\"heartbeatIntervalSeconds\": 30, \"hardware\": {\"state\": \"online\", \"settings\": " + settings +
                     ", \"inService\": true}}";
  return readAnswer(text.c_str());
}

// The whole set of settings with one name's value replaced, or the name left out where value is null.
static std::string settingsWith(const char *name, const char *value) {
  std::string whole = SETTINGS_WHOLE;
  std::string key = std::string("\"") + name + "\": ";
  size_t at = whole.find(key);
  size_t end = whole.find_first_of(",}", whole[at + key.size()] == '"' ? whole.find('"', at + key.size() + 1) : at);
  if (!value) {
    size_t from = at;
    if (whole[end] == ',') end += 2;
    else from -= 2;  // the last name: drop the comma before it
    return whole.substr(0, from) + whole.substr(end);
  }
  return whole.substr(0, at + key.size()) + value + whole.substr(end);
}

static bool settingsRight(const std::string &settings) { return givenSettingsRight(stateWith(settings).settings); }

static void testSettings() {
  Answer a = stateWith(SETTINGS_WHOLE);
  const GivenSettings &g = a.settings;
  CHECK(a.complete && !a.broken && g.given && !g.wrong && g.seen == GIVEN_SETTINGS_ALL && givenSettingsRight(g));
  CHECK(g.values.lockPin == 5 && g.values.lockOnLevel == 1 && g.values.greenLedPin == 6 && g.values.greenLedOnLevel == 0);
  CHECK(g.values.redLedPin == STORE_NO_PIN && g.values.redLedOnLevel == 0 && g.values.exitButtonPin == 7);
  CHECK(g.values.openSeconds == 20);
  CHECK(a.heartbeat == 30 && !a.outOfService);  // the fields beside it are still read

  // Each pin may be null.
  const char *nullable[] = {"lockPin", "greenLedPin", "redLedPin", "exitButtonPin"};
  for (const char *name : nullable) CHECK(settingsRight(settingsWith(name, "null")));
  a = stateWith(settingsWith("lockPin", "null"));
  CHECK(givenSettingsRight(a.settings) && a.settings.values.lockPin == STORE_NO_PIN);

  // Every name must come.
  const char *names[] = {"lockPin", "lockOnLevel", "greenLedPin", "greenLedOnLevel", "redLedPin", "redLedOnLevel",
                         "exitButtonPin", "openSeconds"};
  for (const char *name : names) {
    CHECK(!settingsRight(settingsWith(name, nullptr)));
    CHECK(!settingsRight(settingsWith(name, "[1]")));
    CHECK(!settingsRight(settingsWith(name, "{}")));
    CHECK(!settingsRight(settingsWith(name, "true")));
  }

  // Pins: 4 to 9 and 14 to 19 alone, as whole numbers.
  for (int pin = 0; pin <= 21; pin++) {
    bool right = (pin >= 4 && pin <= 9) || (pin >= 14 && pin <= 19);
    std::string settings = "{\"lockPin\": " + std::to_string(pin) +
                           ", \"lockOnLevel\": \"high\", \"greenLedPin\": null, \"greenLedOnLevel\": \"low\", "
                           "\"redLedPin\": null, \"redLedOnLevel\": \"low\", \"exitButtonPin\": null, \"openSeconds\": 5}";
    CHECK(settingsRight(settings) == right);
  }
  CHECK(!settingsRight(settingsWith("lockPin", "\"5\"")));
  CHECK(!settingsRight(settingsWith("lockPin", "5.0")));
  CHECK(!settingsRight(settingsWith("lockPin", "-5")));
  CHECK(!settingsRight(settingsWith("lockPin", "260")));
  CHECK(!settingsRight(settingsWith("lockPin", "0005")));
  CHECK(!settingsRight(settingsWith("exitButtonPin", "255")));  // the board's own mark for none is not a pin

  // Two names on one pin, and a light on the lock's pin.
  CHECK(!settingsRight(settingsWith("greenLedPin", "5")));
  CHECK(!settingsRight(settingsWith("redLedPin", "5")));
  CHECK(!settingsRight(settingsWith("redLedPin", "6")));
  CHECK(!settingsRight(settingsWith("exitButtonPin", "6")));
  CHECK(settingsRight(settingsWith("redLedPin", "8")));

  // A level is high or low.
  CHECK(!settingsRight(settingsWith("lockOnLevel", "\"medium\"")));
  CHECK(!settingsRight(settingsWith("lockOnLevel", "\"HIGH\"")));
  CHECK(!settingsRight(settingsWith("lockOnLevel", "1")));
  CHECK(!settingsRight(settingsWith("greenLedOnLevel", "null")));
  a = stateWith(settingsWith("lockOnLevel", "\"low\""));
  CHECK(givenSettingsRight(a.settings) && a.settings.values.lockOnLevel == 0);

  // openSeconds 1 to 60.
  CHECK(!settingsRight(settingsWith("openSeconds", "0")));
  CHECK(settingsRight(settingsWith("openSeconds", "1")));
  CHECK(settingsRight(settingsWith("openSeconds", "60")));
  CHECK(!settingsRight(settingsWith("openSeconds", "61")));
  CHECK(!settingsRight(settingsWith("openSeconds", "null")));

  // A name the board does not know is passed over: a server may send settings this version has none of.
  std::string more = std::string(SETTINGS_WHOLE);
  more.insert(more.size() - 1, ", \"other\": \"x\", \"another\": null");
  CHECK(settingsRight(more));

  // Settings null or absent are none given; settings of another shape are given and wrong.
  CHECK(!stateWith("null").settings.given);
  CHECK(!readAnswer("{\"hardware\": {\"state\": \"online\"}}").settings.given);
  CHECK(stateWith("[]").settings.given && !settingsRight("[]"));
  CHECK(stateWith("5").settings.given && !settingsRight("5"));
  // Only inside hardware.
  std::string elsewhere = std::string("{\"settings\": ") + SETTINGS_WHOLE + ", \"screen\": {\"settings\": " + SETTINGS_WHOLE + "}}";
  CHECK(!readAnswer(elsewhere.c_str()).settings.given);
  // A name that holds a setting's own text is never the setting.
  a = stateWith("{\"x\": \"lockPin\", \"lock\\u0050in\": 5}");
  CHECK(a.settings.given && a.settings.seen == 0);
  // A name with an escape is never one looked for, though the escape is one that is read.
  a = readAnswer("{\"allowed\\/\": true}");
  CHECK(a.complete && !a.allowed);

  // The bench server's state read, byte for byte.
  a = readAnswer(
      "{\"name\": \"Bench door\", \"permissionsHeld\": [\"access.check\"], \"heartbeatIntervalSeconds\": 30, \"hardware\": "
      "{\"id\": \"bench\", \"state\": \"online\", \"inService\": true, \"outOfServiceReason\": \"\", \"unlockedUntil\": null, "
      "\"settings\": {\"lockPin\": 5, \"lockOnLevel\": \"high\", \"greenLedPin\": 6, "
      "\"greenLedOnLevel\": \"low\", \"redLedPin\": null, \"redLedOnLevel\": \"low\", \"exitButtonPin\": 7, \"openSeconds\": 20}}}");
  CHECK(a.complete && !a.broken && givenSettingsRight(a.settings));
  CHECK(a.settings.values.exitButtonPin == 7 && a.settings.values.openSeconds == 20);

  // The rules alone.
  DoorSettings s;
  doorSettingsEmpty(s);
  CHECK(doorSettingsRight(s) && s.lockPin == STORE_NO_PIN && s.openSeconds == 5);
  s.lockPin = 4;
  s.greenLedPin = 19;
  s.exitButtonPin = 14;
  CHECK(doorSettingsRight(s));
  s.redLedPin = 10;
  CHECK(!doorSettingsRight(s));
  s.redLedPin = 13;
  CHECK(!doorSettingsRight(s));
  s.redLedPin = 3;
  CHECK(!doorSettingsRight(s));
  s.redLedPin = STORE_NO_PIN;
  s.lockOnLevel = 2;
  CHECK(!doorSettingsRight(s));
}

// ---- The body of a /setUp ----

static Answer readSetUpBody(const char *text, char *key, char *server) {
  memset(key, 0, ANSWER_TEXT_SIZE);
  memset(server, 0, ANSWER_TEXT_SIZE);
  AnswerReader reader(key, server);
  for (const char *c = text; *c; c++) reader.feed(*c);
  return reader.answer();
}

static void testSetUpBody() {
  char key[ANSWER_TEXT_SIZE], server[ANSWER_TEXT_SIZE];
  std::string body = std::string("{\"key\": \"mhk_abc123\", \"server\": \"http:\\/\\/makerhome.lan:8080\", \"settings\": ") +
                     SETTINGS_WHOLE + "}";
  Answer a = readSetUpBody(body.c_str(), key, server);
  CHECK(a.complete && !a.broken && a.keyGiven && a.serverGiven);
  CHECK(body.size() <= 700);  // a whole set of settings fits the longest body taken
  CHECK(strcmp(key, "mhk_abc123") == 0 && strcmp(server, "http://makerhome.lan:8080") == 0);
  CHECK(!a.settings.given);  // a /setUp's own settings are not read: the state read's are saved

  a = readSetUpBody("{\"server\": \"http://h\"}", key, server);
  CHECK(a.complete && !a.keyGiven && a.serverGiven);
  a = readSetUpBody("{\"key\": \"mhk_1\"}", key, server);
  CHECK(a.complete && a.keyGiven && !a.serverGiven);
  a = readSetUpBody("{\"key\": \"mhk 1\", \"server\": \"http://h\"}", key, server);
  CHECK(!a.keyGiven);  // no space or control character goes into a header
  a = readSetUpBody("{\"key\": \"mhk_1\\r\\nX: 1\", \"server\": \"http://h\"}", key, server);
  CHECK(!a.keyGiven);
  a = readSetUpBody("{\"key\": \"\", \"server\": \"http://h\"}", key, server);
  CHECK(!a.keyGiven);
  a = readSetUpBody("{\"key\": 5, \"server\": \"http://h\"}", key, server);
  CHECK(!a.keyGiven);
  std::string long63 = "{\"key\": \"" + std::string(63, 'k') + "\", \"server\": \"http://h\"}";
  std::string long64 = "{\"key\": \"" + std::string(64, 'k') + "\", \"server\": \"http://h\"}";
  CHECK(readSetUpBody(long63.c_str(), key, server).keyGiven && strlen(key) == 63);
  CHECK(!readSetUpBody(long64.c_str(), key, server).keyGiven);
  a = readSetUpBody("{\"key\": \"mhk_1\", \"server\": \"http://h\"", key, server);
  CHECK(!a.complete);  // cut short
  a = readSetUpBody("{\"x\": {\"key\": \"mhk_1\"}, \"server\": \"http://h\"}", key, server);
  CHECK(!a.keyGiven);  // only at the top
  // A state read's reader takes no key from an answer.
  a = readAnswer("{\"key\": \"mhk_1\", \"server\": \"http://h\"}");
  CHECK(!a.keyGiven && !a.serverGiven);
}

// ---- The store, and power cuts ----

// The pretend memory: 1,024 bytes that keep their contents. A write of a byte that holds that value
// already is never made, as on the board. The power can be cut after any count of writes made.
static uint8_t memory[STORE_COPY_SIZE * 2];
static long writesLeft = -1;     // writes made before the cut, or -1 for no cut
static int cutKind;              // 0 the write at the cut is not made; 1 its byte is left erased; 2 half written
static bool powerCut;
static long writesMade;

uint8_t storeMemoryRead(uint16_t address) {
  if (address >= sizeof memory) {
    printf("FAIL read outside the memory: %u\n", address);
    failed++;
    return 0;
  }
  return memory[address];
}

void storeMemoryWrite(uint16_t address, uint8_t value) {
  if (address >= sizeof memory) {
    printf("FAIL write outside the memory: %u\n", address);
    failed++;
    return;
  }
  if (powerCut || memory[address] == value) return;
  if (writesLeft == 0) {
    powerCut = true;
    if (cutKind == 1) memory[address] = 0xFF;
    if (cutKind == 2) memory[address] = (uint8_t)((memory[address] & 0xF0) | (value & 0x0F));
    return;
  }
  if (writesLeft > 0) writesLeft--;
  writesMade++;
  memory[address] = value;
}

static void powerOn() {
  powerCut = false;
  writesLeft = -1;
  writesMade = 0;
  storeBegin();
}

static StoreRecord emptyRecord() {
  StoreRecord r;
  memset(&r, 0, sizeof r);
  doorSettingsEmpty(r.settings);
  return r;
}

static StoreRecord record(const char *key, const char *server, uint8_t lockPin, uint8_t openSeconds) {
  StoreRecord r = emptyRecord();
  strcpy(r.key, key);
  strcpy(r.server, server);
  r.settings.lockPin = lockPin;
  r.settings.lockOnLevel = lockPin & 1;
  r.settings.greenLedPin = (uint8_t)(lockPin + 1);
  r.settings.openSeconds = openSeconds;
  return r;
}

static bool holds(const StoreRecord &r) { return storeHeld() && memcmp(&store, &r, sizeof r) == 0; }
static bool holdsNothing() {
  StoreRecord empty = emptyRecord();
  return !storeHeld() && memcmp(&store, &empty, sizeof empty) == 0;
}

static void save(const StoreRecord &r) {
  store = r;
  storeSave();
}

static long powerCutCases;

// From the memory given, saves r with the power cut after every possible count of writes, each way a
// cut can leave the byte being written. After each cut the board starts again, and must hold before
// whole, or r whole: nothing else, never a mixture. before null is a board that held nothing. Each
// state after a cut is passed to then, where it is given, for a second write.
static void cutEveryWay(const uint8_t *start, const StoreRecord *before, const StoreRecord &r,
                        void (*then)(const uint8_t *, const StoreRecord *)) {
  memcpy(memory, start, sizeof memory);
  powerOn();
  CHECK(before ? holds(*before) : holdsNothing());
  save(r);
  long total = writesMade;
  CHECK(total > 0 && holds(r));
  powerOn();
  CHECK(holds(r));
  for (long cut = 0; cut <= total; cut++) {
    for (int kind = 0; kind < 3; kind++) {
      if (cut == total && kind > 0) continue;  // a cut after the last write leaves no byte half written
      memcpy(memory, start, sizeof memory);
      powerOn();
      writesLeft = cut;
      cutKind = kind;
      save(r);
      powerOn();
      powerCutCases++;
      bool old = before ? holds(*before) : holdsNothing();
      bool whole = holds(r);
      if (!(old || whole)) {
        printf("FAIL a cut after %ld of %ld writes, kind %d, left neither the old nor the new set whole\n", cut, total, kind);
        failed++;
      }
      run++;
      if (cut == total) CHECK(whole);
      if (then) {
        uint8_t after[sizeof memory];
        memcpy(after, memory, sizeof memory);
        StoreRecord held = store;
        then(after, storeHeld() ? &held : nullptr);
      }
    }
  }
}

static StoreRecord recordC;

static void cutAgain(const uint8_t *start, const StoreRecord *before) { cutEveryWay(start, before, recordC, nullptr); }

static void testStore() {
  StoreRecord older = record("mhk_older0000000000000000000000000000", "http://makerhome.lan:8080", 4, 5);
  StoreRecord old = record("mhk_older0000000000000000000000000000", "http://makerhome.lan:8080", 5, 5);
  StoreRecord newSettings = record("mhk_older0000000000000000000000000000", "http://makerhome.lan:8080", 6, 20);
  StoreRecord newKey = record("mhk_newer1111111111111111111111111111111111111111", "http://192.0.2.5:80", 5, 5);
  recordC = record("mhk_third", "http://third.lan", 9, 60);

  // An empty board, and one that holds 2.0.0's store, hold nothing.
  uint8_t blank[sizeof memory];
  memset(blank, 0xFF, sizeof blank);
  uint8_t version2[sizeof memory];
  memset(version2, 0xFF, sizeof version2);
  version2[0] = 0xD2;
  for (int i = 1; i < 275; i++) version2[i] = (uint8_t)(i * 7);
  memcpy(memory, blank, sizeof memory);
  powerOn();
  CHECK(holdsNothing());
  memcpy(memory, version2, sizeof memory);
  powerOn();
  CHECK(holdsNothing());

  // A board that holds one set, written over an earlier one, so both halves hold a copy.
  memcpy(memory, blank, sizeof memory);
  powerOn();
  save(older);
  save(old);
  uint8_t holdingTwo[sizeof memory];
  memcpy(holdingTwo, memory, sizeof memory);
  powerOn();
  CHECK(holds(old));

  // A board that holds one set in one half, the other half empty.
  memcpy(memory, blank, sizeof memory);
  powerOn();
  save(old);
  uint8_t holdingOne[sizeof memory];
  memcpy(holdingOne, memory, sizeof memory);

  // Nothing is written that has not changed: the same set again writes no byte.
  memcpy(memory, holdingTwo, sizeof memory);
  powerOn();
  save(old);
  CHECK(writesMade == 0);
  for (int i = 0; i < 100; i++) save(old);
  CHECK(writesMade == 0);

  // Many writes in turn: each start takes the last one written.
  memcpy(memory, blank, sizeof memory);
  powerOn();
  for (int i = 0; i < 50; i++) {
    StoreRecord r = record("mhk_turn", "http://h", (uint8_t)(4 + i % 6), (uint8_t)(1 + i));
    save(r);
    powerOn();
    CHECK(holds(r));
  }

  // storeClear writes an empty set by the same way.
  memcpy(memory, holdingTwo, sizeof memory);
  powerOn();
  storeClear();
  powerOn();
  StoreRecord empty = emptyRecord();
  CHECK(holds(empty) && !store.key[0]);

  // A copy whose seal or check is wrong is never taken; the other is.
  memcpy(memory, holdingTwo, sizeof memory);
  powerOn();
  memory[STORE_COPY_SIZE + 100] ^= 1;  // the copy in use, the second one written, lies in the second half
  powerOn();
  CHECK(holds(older));
  memory[100] ^= 1;
  powerOn();
  CHECK(holdsNothing());

  // The power cut at every byte.
  long before = powerCutCases;
  cutEveryWay(holdingTwo, &old, newSettings, nullptr);   // a change of settings, over an older copy
  long settingsCases = powerCutCases - before;
  before = powerCutCases;
  cutEveryWay(holdingOne, &old, newSettings, nullptr);   // a change of settings, into the empty half
  long settingsOneCases = powerCutCases - before;
  before = powerCutCases;
  cutEveryWay(holdingTwo, &old, newKey, nullptr);        // a new key and server
  long keyCases = powerCutCases - before;
  before = powerCutCases;
  cutEveryWay(blank, nullptr, old, nullptr);             // the first write onto an empty board
  long firstCases = powerCutCases - before;
  before = powerCutCases;
  cutEveryWay(version2, nullptr, old, nullptr);          // the first write onto a board that held 2.0.0
  long version2Cases = powerCutCases - before;
  before = powerCutCases;
  cutEveryWay(holdingTwo, &old, newSettings, cutAgain);  // a write cut during a write that follows a cut
  long againCases = powerCutCases - before;
  printf("power cuts: %ld cases (settings %ld and %ld, key %ld, first write %ld and %ld, a cut after a cut %ld)\n",
         powerCutCases, settingsCases, settingsOneCases, keyCases, firstCases, version2Cases, againCases);
}

// ---- Addresses ----

static void testUrls() {
  char url[64];
  UrlParts parts;
  strcpy(url, "http://192.0.2.10/lock/index.php");
  CHECK(urlSplit(url, parts) && strcmp(parts.host, "192.0.2.10") == 0 && parts.port == 80 &&
        strcmp(parts.path, "lock/index.php") == 0);
  strcpy(url, "http://makerhome.lan:8080");
  CHECK(urlSplit(url, parts) && strcmp(parts.host, "makerhome.lan") == 0 && parts.port == 8080 && parts.path[0] == 0);
  strcpy(url, "http://makerhome.lan/");
  CHECK(urlSplit(url, parts) && parts.port == 80 && parts.path[0] == 0);
  strcpy(url, "https://makerhome.lan");
  CHECK(!urlSplit(url, parts));
  strcpy(url, "http://");
  CHECK(!urlSplit(url, parts));
  strcpy(url, "http://host:99999");
  CHECK(!urlSplit(url, parts));
  strcpy(url, "http://host:");
  CHECK(!urlSplit(url, parts));
}

int main() {
  testCards();
  testAnswers();
  testMoments();
  testDecide();
  testLatch();
  testUrls();
  testSettings();
  testSetUpBody();
  testStore();
  printf("%d checks, %d failed\n", run, failed);
  return failed ? 1 : 0;
}
