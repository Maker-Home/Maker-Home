// The access check, the state read, the health report and the hook's port (standards.md sections 7, 9
// and 11).
#include "makerHome.h"

#include <Arduino.h>
#include <Ethernet.h>
#include <stdlib.h>
#include <string.h>

#include "answer.h"
#include "http.h"
#include "latch.h"
#include "settings.h"
#include "store.h"

#define CALL_BUDGET_MS 5000UL         // every call to MakerHome has 5 seconds
#define SET_UP_CHECK_MS 3000UL        // the check of a key sent by /setUp has 3, so the whole stays well inside the watchdog's 8
#define HOOK_BUDGET_MS 2000UL         // a request to the hook's port has 2 seconds to arrive
#define SET_UP_HOUR_MS 3600000UL      // /setUp is taken in the first hour after the program started
#define SET_UP_MAX_BODY 700           // the longest /setUp body taken
#define RETRY_MS 10000UL              // a read that fails is tried again after 10 seconds
#define PACE_UNKNOWN_S 60             // the pace until MakerHome gives one
#define PACE_FLOOR_S 10               // never more often than every 10 seconds
#define PACE_HOLDING_S 15             // while the door is held, every 15 seconds
#define HOOK_GAP_MS 1000UL            // hooks bring a read at most once a second
#define WAIT_UNKNOWN_S 60             // a 429 with no Retry-After waits a minute
#define UNREADABLE 1                  // a 200 whose answer could not be read

static const char requestCheck[] PROGMEM = "POST /api/v1/access/check";
static const char requestState[] PROGMEM = "GET /api/v1/integrationKeys/current";
static const char requestHealth[] PROGMEM = "PUT /api/v1/hardware/current/health";
static const char checkBefore[] PROGMEM = "{\"credential\": \"";
static const char checkAfter[] PROGMEM = "\", \"action\": \"start\"}";
static const char unlockBody[] PROGMEM = "{\"action\": \"unlock\"}";
static const char nothing[] PROGMEM = "";
static const char healthBefore[] PROGMEM = "{\"version\": \"" DOOR_READER_VERSION "\", \"faults\": [], \"hookPort\": ";
static const char healthAfter[] PROGMEM = "}";
const char wordSetUp[] PROGMEM = "set up: ";

static MakerHomeStatus status = STATUS_NOT_ASKED;
static bool outOfService;
static bool timeKnown;
static uint32_t timeBase;        // MakerHome's time at timeMark
static uint32_t timeMark;        // millis() when it came
static char dateText[30];        // the Date line it came in, for status
static uint32_t answeredAt;
static bool waiting;             // a 429 asked for a wait
static uint32_t waitEnd;
static bool readEver;
static uint32_t readAt;
static bool readFailed;
static bool readAsked;           // a hook came
static uint8_t unlockDue;        // asks of the unlock still to send: 2 after a state read says unlocked, 1 after one failed
static uint16_t heartbeat;
static bool healthDue;
static bool healthRefusalLogged;
static bool networkReady;        // the network is up, so calls may be made
static bool setUpClosed;         // the first hour has passed, and stays passed until the next start
static bool settingsRefusalLogged;
static EthernetServer hookServer(MAKER_HOME_HOOK_PORT);


static void feedAnswer(void *reader, char c) { static_cast<AnswerReader *>(reader)->feed(c); }

static bool due(uint32_t at) { return (int32_t)(millis() - at) >= 0; }

// One call to MakerHome, with the server and the key in the record. A body, where before is given, is
// before, middle and after. Answers the status, 0 for no answer in time, or UNREADABLE. Every answer
// gives MakerHome's time and any wait it asks for.
static uint32_t callBudget = CALL_BUDGET_MS;
static uint16_t call(PGM_P request, PGM_P before, const char *middle, PGM_P after, AnswerReader &reader) {
  uint32_t deadline = millis() + callBudget;
  HttpAnswer answer;
  answer.status = 0;
  char url[STORE_TEXT_SIZE];
  strcpy(url, store.server);
  UrlParts parts;
  if (urlSplit(url, parts) && httpBegin(parts.host, parts.port, deadline)) {
    httpTextP(reinterpret_cast<const __FlashStringHelper *>(request));
    if (*parts.path) {
      httpChar('/');
      httpText(parts.path);
    }
    httpTextP(F(" HTTP/1.0\r\n"));
    httpHostLine(parts);
    httpTextP(F("MH-Integration-Key: "));
    httpText(store.key);
    if (before) {
      httpTextP(F("\r\nContent-Type: application/json\r\nContent-Length: "));
      httpNumber(strlen_P(before) + strlen(middle) + strlen_P(after));
    }
    httpTextP(F("\r\n\r\n"));
    if (before) {
      httpTextP(reinterpret_cast<const __FlashStringHelper *>(before));
      httpText(middle);
      httpTextP(reinterpret_cast<const __FlashStringHelper *>(after));
    }
    httpExchange(answer, feedAnswer, &reader, deadline);
  } else {
    httpStop();
  }
  uint16_t code = answer.status;
  if (code != 0) {
    answeredAt = millis();
    if (answer.dated) {
      timeKnown = true;
      timeBase = answer.date;
      timeMark = answeredAt;
      memcpy(dateText, answer.dateText, sizeof dateText);
    }
    if (code == 429) {
      waiting = true;
      waitEnd = answeredAt + (answer.waitGiven ? answer.wait : WAIT_UNKNOWN_S) * 1000UL;
    }
  }
  bool health = request == requestHealth;
  if (!health && code == 200 && (!reader.answer().complete || reader.answer().broken)) code = UNREADABLE;
  bool fine = health ? code >= 200 && code <= 299 : code == 200;
  if (!fine && !(health && healthRefusalLogged)) {
    Serial.print(F("MH: "));
    Serial.print(reinterpret_cast<const __FlashStringHelper *>(request));
    Serial.print(F(" status "));
    Serial.print(code);  // 0 is no answer in time, 1 an answer that could not be read
    Serial.print(' ');
    Serial.println(reader.answer().code);  // the refusal's code, where it gave one
  }
  return code;
}

// A refusal of the caller, or no answer: the hold ends, no unlock is asked, and the status says why
// (section 11).
static void refused(uint16_t code) {
  latchEndHold();
  unlockDue = 0;
  if (code == 401) status = STATUS_NOT_SET_UP;
  else if (code == 403) status = STATUS_OUT_OF_ORDER;
  else if (code != 429) status = STATUS_UNREACHABLE;
}

// Takes in an answered state read. Settings that differ from the ones held are saved.
static void applyState(const Answer &a) {
  readEver = true;
  readAt = millis();
  readAsked = false;
  readFailed = false;
  if (a.gone) {  // revoked or retired: a key the server refuses
    refused(401);
    return;
  }
  bool taken = settingsTake(a.settings, nullptr, nullptr);
  if (!taken && !settingsRefusalLogged) Serial.println(F("settings: refused"));
  settingsRefusalLogged = !taken;
  status = STATUS_ANSWERING;
  heartbeat = a.heartbeat > 65535 ? 65535 : (uint16_t)a.heartbeat;
  outOfService = a.outOfService;
  uint32_t now;
  bool known = makerHomeTime(now);
  if (holdForUnlock(true, a.hasUntil, a.until, known, now, outOfService)) {
    unlockDue = 2;  // the hold comes from the unlock's answer alone, asked next
  } else {
    unlockDue = 0;
    latchEndHold();
  }
  healthDue = true;
}

static __attribute__((noinline)) void stateRead() {
  AnswerReader reader;
  uint16_t code = call(requestState, nullptr, nullptr, nullptr, reader);
  if (code == 200) {
    applyState(reader.answer());
    return;
  }
  readEver = true;
  readAt = millis();
  readAsked = false;
  readFailed = code != 401 && code != 403 && code != 429;
  refused(code);
}

// Checks the key and server a /setUp wrote into the record with a state read at that server. On a 200
// whose settings can be right, saves the server, the key and the settings in one write. Answers whether
// it saved them.
static bool tryKey() {
  AnswerReader reader;
  callBudget = SET_UP_CHECK_MS;
  uint16_t code = call(requestState, nullptr, nullptr, nullptr, reader);
  callBudget = CALL_BUDGET_MS;
  const Answer &a = reader.answer();
  if (code != 200 || a.gone || !settingsTake(a.settings, nullptr, nullptr)) return false;
  applyState(a);
  return true;
}

// Asks the access check whether the door is kept unlocked, and holds it on that answer alone. The ask is
// the same sent twice, so one that fails is sent once more; a second failure ends the hold.
static __attribute__((noinline)) void askUnlock() {
  AnswerReader reader;
  uint16_t code = call(requestCheck, unlockBody, "", nothing, reader);
  if (code != 200) {
    if (--unlockDue == 0) refused(code);
    return;
  }
  unlockDue = 0;
  status = STATUS_ANSWERING;
  const Answer &a = reader.answer();
  uint32_t now;
  bool known = makerHomeTime(now);
  uint32_t left = holdForUnlock(a.allowed, a.hasUntil, a.until, known, now, outOfService);
  if (left) latchHold(left);
  else latchEndHold();
}

static __attribute__((noinline)) void sendHealth() {
  healthDue = false;
  char port[6];
  utoa(MAKER_HOME_HOOK_PORT, port, 10);
  AnswerReader ignored;
  uint16_t code = call(requestHealth, healthBefore, port, healthAfter, ignored);
  healthRefusalLogged = code < 200 || code > 299;  // a refusal is logged once, and sent again later
}

bool makerHomeSetUpOpen() {
  if (!setUpClosed && millis() >= SET_UP_HOUR_MS) setUpClosed = true;
  return !setUpClosed;
}

// Reads the next byte of a request before its deadline. Answers -1 where none came in time.
static int nextByte(EthernetClient &client, uint32_t deadline) {
  while (!due(deadline)) {
    int c = client.read();
    if (c >= 0) return c;
    if (!client.connected()) return -1;
  }
  return -1;
}

// Reads a /setUp's headers for its Content-Length, then its body as it arrives. Its key and server are
// written into the record in memory, in place of the ones held. Answers whether both came in a body
// that can be read. Kept apart from the check that follows, so its reader is never on the stack beside
// the check's.
static __attribute__((noinline)) bool readSetUp(EthernetClient &client, uint32_t deadline) {
  char header[24];
  uint8_t n = 0;
  int16_t length = -1;
  for (;;) {
    int c = nextByte(client, deadline);
    if (c < 0) return false;
    if (c == '\r') continue;
    if (c != '\n') {
      if (n < sizeof header - 1) header[n++] = (char)c;
      continue;
    }
    header[n] = 0;
    if (n == 0) break;
    if (strncasecmp_P(header, PSTR("content-length:"), 15) == 0) length = (int16_t)atol(header + 15);
    n = 0;
  }
  if (length < 0 || length > SET_UP_MAX_BODY) return false;
  memset(store.key, 0, sizeof store.key);  // so nothing of a longer key held before is kept
  memset(store.server, 0, sizeof store.server);
  AnswerReader reader(store.key, store.server);
  for (; length > 0; length--) {
    int c = nextByte(client, deadline);
    if (c < 0) return false;
    reader.feed((char)c);
  }
  const Answer &a = reader.answer();
  return a.complete && !a.broken && a.keyGiven && a.serverGiven;
}

// Takes a /setUp. Answers the status to give: 204 saved, 400 a body that cannot be read, 403 after the
// first hour, 422 a key the server refused, or a server that cannot be reached or is no address. Where
// nothing is saved, the record is read again from the copy in use, which nothing here has written.
static uint16_t setUp(EthernetClient &client, uint32_t deadline) {
  if (!makerHomeSetUpOpen()) return 403;
  uint16_t code = !readSetUp(client, deadline) ? 400 : tryKey() ? 204 : 422;
  if (code != 204) storeBegin();
  Serial.print(reinterpret_cast<const __FlashStringHelper *>(wordSetUp));
  Serial.println(code);
  return code;
}

// Takes one request to the hook's port: POST /hook is answered 204 and brings a state read, POST /setUp
// brings the key in the first hour, and GET /setUp asks whether the hour is open: 204 open, 403 closed.
static __attribute__((noinline)) bool serveHook() {
  if (!networkReady) return false;
  EthernetClient client = hookServer.available();
  if (!client) return false;
  uint32_t deadline = millis() + HOOK_BUDGET_MS;
  char line[16];
  uint8_t length = 0;
  int c;
  while ((c = nextByte(client, deadline)) >= 0 && c != '\n') {
    if (c > ' ' && length < sizeof line - 1) line[length++] = (char)c;
    else if (c == ' ' && length < sizeof line - 1) line[length++] = '|';
  }
  line[length] = 0;
  // The first line is POST /hook HTTP/1.1; the method and the path are what count.
  bool isHook = strstr_P(line, PSTR("|/hook|"));
  bool isSetUp = strstr_P(line, PSTR("|/setUp|"));
  bool post = strncmp_P(line, PSTR("POST|"), 5) == 0;
  uint16_t code = 404;
  if (isHook || isSetUp) code = post ? 204 : 405;
  if (isHook && post) readAsked = true;
  if (isSetUp && post) code = setUp(client, deadline);
  if (isSetUp && line[0] == 'G') code = makerHomeSetUpOpen() ? 204 : 403;  // GET /setUp: will it take a key
  client.print(F("HTTP/1.0 "));
  client.print(code);
  client.print(F(" \r\nContent-Length: 0\r\n\r\n"));
  client.setConnectionTimeout(100);
  client.stop();
  return true;
}

void makerHomeBegin() {
  if (networkReady) return;
  networkReady = true;
  hookServer.begin();
}

static uint32_t paceMs() {
  if (readFailed) return RETRY_MS;
  uint32_t seconds = heartbeat ? heartbeat / 2 : PACE_UNKNOWN_S;
  if (seconds < PACE_FLOOR_S) seconds = PACE_FLOOR_S;
  if (latchHolding() && seconds > PACE_HOLDING_S) seconds = PACE_HOLDING_S;
  return seconds * 1000UL;
}

bool makerHomePoll() {
  if (serveHook()) return true;
  if (!settingsHaveServer() || !settingsHaveKey()) return false;
  if (waiting) {
    if (!due(waitEnd)) return false;
    waiting = false;
  }
  if (unlockDue) {
    askUnlock();
    return true;
  }
  if (healthDue) {
    sendHealth();
    return true;
  }
  if (readEver && !due(readAt + paceMs()) && !(readAsked && due(readAt + HOOK_GAP_MS))) return false;
  stateRead();
  return true;
}

bool makerHomeAskable() {
  if (!settingsHaveServer() || !settingsHaveKey()) return false;
  if (status == STATUS_NOT_SET_UP || status == STATUS_OUT_OF_ORDER) return false;
  return !waiting || due(waitEnd);
}

__attribute__((noinline)) MakerHomeAnswer makerHomeCheck(const char *number) {
  if (!makerHomeAskable()) return MH_NOT_ASKED;
  waiting = false;
  AnswerReader reader;
  uint16_t code = call(requestCheck, checkBefore, number, checkAfter, reader);
  if (code != 200) {
    refused(code);
    return MH_FAILED;
  }
  status = STATUS_ANSWERING;
  return reader.answer().allowed ? MH_ALLOWED : MH_REFUSED;
}

MakerHomeStatus makerHomeStatus() { return status; }
bool makerHomeOutOfService() { return outOfService; }

bool makerHomeTime(uint32_t &now) {
  if (!timeKnown) return false;
  now = timeBase + (millis() - timeMark) / 1000UL;
  return true;
}

void makerHomePrintStatus() {
  static const char names[] PROGMEM = "not yet\0answering\0key refused\0out of order\0unreachable";
  const char *name = names;
  for (uint8_t i = 0; i < status; i++) name += strlen_P(name) + 1;
  Serial.print(F("MH: "));
  Serial.println(reinterpret_cast<const __FlashStringHelper *>(name));
  if (timeKnown) {
    Serial.print(F("MH time: "));
    Serial.println(dateText);
  }
}
