// Reading the fields of a JSON answer as it arrives, and reading a moment (standards.md).
#include "answer.h"

#include <stdlib.h>
#include <string.h>

#ifdef ARDUINO
#include <avr/pgmspace.h>
#else
#define PROGMEM
#define strcmp_P strcmp
#define strncmp_P strncmp
#define PSTR(s) s
#define PGM_P const char *
#define pgm_read_byte(p) (*(const uint8_t *)(p))
#define strlen_P strlen
#endif

// The fields the door reader reads. The first four are at the top of the answer, the code inside
// error, the next five inside hardware, and the settings inside hardware.settings. The key and the
// server are at the top of a /setUp body.
enum : uint8_t {
  K_NONE, K_ALLOWED, K_HEARTBEAT, K_HARDWARE, K_ERROR, K_STATE, K_UNTIL, K_IN_SERVICE, K_DEMONSTRATION, K_CODE,
  K_SETTINGS, K_KEY, K_SERVER, K_SETTING_FIRST
};

// The settings' names, in the order of DoorSettings.
enum : uint8_t {
  S_LOCK_PIN, S_LOCK_ON, S_GREEN_PIN, S_GREEN_ON, S_RED_PIN, S_RED_ON, S_EXIT_PIN, S_OPEN_SECONDS,
  S_COUNT
};
const char settingNames[] PROGMEM =
    "lockPin\0lockOnLevel\0greenLedPin\0greenLedOnLevel\0redLedPin\0redLedOnLevel\0exitButtonPin\0"
    "openSeconds";

enum : uint8_t { T_STRING, T_NUMBER, T_TRUE, T_FALSE, T_NULL, T_OBJECT, T_ARRAY };

static const char nameAllowed[] PROGMEM = "allowed";
static const char nameHeartbeat[] PROGMEM = "heartbeatIntervalSeconds";
static const char nameHardware[] PROGMEM = "hardware";
static const char nameError[] PROGMEM = "error";
static const char nameCode[] PROGMEM = "code";
static const char nameState[] PROGMEM = "state";
static const char nameUntil[] PROGMEM = "unlockedUntil";
static const char nameInService[] PROGMEM = "inService";
static const char nameDemonstration[] PROGMEM = "demonstration";
static const char nameSettings[] PROGMEM = "settings";
static const char nameKey[] PROGMEM = "key";
static const char nameServer[] PROGMEM = "server";
const char wordHigh[] PROGMEM = "high";
const char wordLow[] PROGMEM = "low";
static const char wordRevoked[] PROGMEM = "revoked";
static const char wordRetired[] PROGMEM = "retired";
static const char wordTrue[] PROGMEM = "true";
static const char wordFalse[] PROGMEM = "false";
static const char wordNull[] PROGMEM = "null";

AnswerReader::AnswerReader() : AnswerReader(nullptr, nullptr) {}

// Every field starts at zero, which is K_NONE, false and an empty text. The reader holds plain data
// alone, so it is cleared whole.
AnswerReader::AnswerReader(char *keyGiven, char *serverGiven) {
  memset(static_cast<void *>(this), 0, sizeof *this);
  keyOut = keyGiven;
  serverOut = serverGiven;
}

static bool isObjectAt(uint16_t objects, uint8_t depth) { return (objects >> (depth - 1)) & 1; }

// The field a value at this depth stands for.
uint8_t AnswerReader::pathHere() const {
  if (depth == 0 || !isObjectAt(objects, 1)) return K_NONE;
  if (depth == 1) return key1;
  if (!isObjectAt(objects, 2)) return K_NONE;
  if (depth == 2) return key2;
  if (depth == 3 && isObjectAt(objects, 3) && key2 == K_SETTINGS) return key3;
  return K_NONE;
}

static void append(char *text, uint8_t &length, bool &cut, char c) {
  if (length + 1 < ANSWER_TEXT_SIZE) {
    text[length++] = c;
    text[length] = 0;
  } else {
    cut = true;
  }
}

void AnswerReader::feed(char c) {
  if (result.complete || result.broken) return;
  if (inString) {
    // A string with an escape is never one of the names the reader looks for. \/, \\ and \" stand for
    // their character, which a server may write in an address. Any other escape marks the text as cut.
    if (escaped) {
      escaped = false;
      if (c == '/' || c == '\\' || c == '"') append(text, textLength, textCut, c);
      else textCut = true;
    } else if (c == '\\') {
      escaped = true;
      textEscaped = true;
    } else if (c == '"') {
      inString = false;
      endString();
    } else {
      append(text, textLength, textCut, c);
    }
    return;
  }
  switch (c) {
    case ' ': case '\t': case '\r': case '\n':
      if (inLiteral) endLiteral();
      return;
    case '"':
      if (inLiteral || depth == 0) { result.broken = true; return; }
      inString = true;
      textLength = 0;
      textCut = false;
      textEscaped = false;
      text[0] = 0;
      return;
    case '{': case '[':
      if (inLiteral || depth >= 16) { result.broken = true; return; }
      if (depth == 0) {
        if (c != '{') { result.broken = true; return; }
      } else {
        if (expectKey) { result.broken = true; return; }
        deliver(c == '{' ? T_OBJECT : T_ARRAY);
      }
      if (c == '{') objects |= (uint16_t)(1u << depth);
      else objects &= ~((uint16_t)(1u << depth));
      depth++;
      expectKey = c == '{';
      return;
    case '}': case ']':
      if (inLiteral) endLiteral();
      if (depth == 0 || isObjectAt(objects, depth) != (c == '}')) { result.broken = true; return; }
      depth--;
      if (depth == 0) result.complete = true;
      expectKey = false;
      return;
    case ':':
      if (inLiteral || !expectKey) { result.broken = true; return; }
      expectKey = false;
      return;
    case ',':
      if (inLiteral) endLiteral();
      if (depth == 0) { result.broken = true; return; }
      expectKey = isObjectAt(objects, depth);
      return;
    default:
      if (depth == 0 || expectKey) { result.broken = true; return; }
      if (!inLiteral) {
        inLiteral = true;
        textLength = 0;
        textCut = false;
      }
      append(text, textLength, textCut, c);
      return;
  }
}

void AnswerReader::endString() {
  if (!expectKey) {
    deliver(T_STRING);
    return;
  }
  uint8_t key = K_NONE;
  if (!textCut && !textEscaped) {
    if (depth == 1 && keyOut) {
      if (strcmp_P(text, nameKey) == 0) key = K_KEY;
      else if (strcmp_P(text, nameServer) == 0) key = K_SERVER;
    } else if (depth == 1) {
      if (strcmp_P(text, nameAllowed) == 0) key = K_ALLOWED;
      else if (strcmp_P(text, nameHeartbeat) == 0) key = K_HEARTBEAT;
      else if (strcmp_P(text, nameHardware) == 0) key = K_HARDWARE;
      else if (strcmp_P(text, nameError) == 0) key = K_ERROR;
    } else if (depth == 2 && key1 == K_ERROR) {
      if (strcmp_P(text, nameCode) == 0) key = K_CODE;
    } else if (depth == 2 && key1 == K_HARDWARE) {
      if (strcmp_P(text, nameState) == 0) key = K_STATE;
      else if (strcmp_P(text, nameUntil) == 0) key = K_UNTIL;
      else if (strcmp_P(text, nameInService) == 0) key = K_IN_SERVICE;
      else if (strcmp_P(text, nameDemonstration) == 0) key = K_DEMONSTRATION;
      else if (strcmp_P(text, nameSettings) == 0) key = K_SETTINGS;
    } else if (depth == 3 && key1 == K_HARDWARE && key2 == K_SETTINGS) {
      PGM_P name = settingNames;
      for (uint8_t i = 0; i < S_COUNT; i++, name += strlen_P(name) + 1) {
        if (strcmp_P(text, name) == 0) key = (uint8_t)(K_SETTING_FIRST + i);
      }
    }
  }
  if (depth == 1) key1 = key;
  else if (depth == 2) key2 = key;
  else if (depth == 3) key3 = key;
}

// A whole number of at most three digits, up to 254. 255 is the board's own mark for no pin.
static bool smallNumber(const char *text, uint8_t &out) {
  uint16_t value = 0;
  uint8_t n = 0;
  for (; text[n] >= '0' && text[n] <= '9' && n < 4; n++) value = (uint16_t)(value * 10 + (text[n] - '0'));
  out = (uint8_t)value;
  return n && n <= 3 && !text[n] && value < STORE_NO_PIN;
}

// Copies a key or server of a /setUp: text with no space or control character in it. The buffer was
// cleared before, and the text is at most ANSWER_TEXT_SIZE - 1 characters.
static bool takeText(const char *text, bool cut, char *out) {
  if (cut || !*text) return false;
  for (const char *p = text; *p; p++) {
    if ((uint8_t)*p <= ' ' || *p == 127) return false;
  }
  strcpy(out, text);
  return true;
}

// One of the settings, at its index. A value cut short is never right. openSeconds' range, and the
// pins' and levels' rules, are doorSettingsRight's.
static bool settingValue(GivenSettings &g, uint8_t which, uint8_t type, const char *text, bool cut) {
  if (cut) return false;
  uint8_t *field = (uint8_t *)&g.values + which;
  if (which <= S_OPEN_SECONDS && (which % 2 == 0 || which == S_OPEN_SECONDS)) {  // a pin, or openSeconds
    *field = STORE_NO_PIN;
    return (type == T_NULL && which != S_OPEN_SECONDS) || (type == T_NUMBER && smallNumber(text, *field));
  }
  if (which < S_OPEN_SECONDS) {  // a level
    *field = text[0] == 'h';
    return type == T_STRING && (strcmp_P(text, wordHigh) == 0 || strcmp_P(text, wordLow) == 0);
  }
  return false;
}

bool givenSettingsRight(const GivenSettings &g) {
  return g.given && !g.wrong && g.seen == GIVEN_SETTINGS_ALL && doorSettingsRight(g.values);
}

void AnswerReader::endLiteral() {
  inLiteral = false;
  uint8_t type = T_NUMBER;
  if (!textCut && strcmp_P(text, wordTrue) == 0) type = T_TRUE;
  else if (!textCut && strcmp_P(text, wordFalse) == 0) type = T_FALSE;
  else if (!textCut && strcmp_P(text, wordNull) == 0) type = T_NULL;
  // Anything else is read as a number: the fields read as numbers check their digits themselves.
  deliver(type);
}

void AnswerReader::deliver(uint8_t type) {
  uint8_t here = pathHere();
  if (here >= K_SETTING_FIRST) {
    uint8_t which = (uint8_t)(here - K_SETTING_FIRST);
    result.settings.seen |= (uint16_t)(1u << which);
    if (!settingValue(result.settings, which, type, text, textCut)) result.settings.wrong = true;
    return;
  }
  switch (here) {
    case K_ALLOWED:
      result.allowed = type == T_TRUE;
      break;
    case K_HEARTBEAT: {
      long seconds = type == T_NUMBER && !textCut ? atol(text) : 0;
      result.heartbeat = seconds > 0 ? (uint32_t)seconds : 0;
      break;
    }
    case K_STATE:
      result.gone = type == T_STRING && !textCut &&
                    (strcmp_P(text, wordRevoked) == 0 || strcmp_P(text, wordRetired) == 0);
      break;
    case K_UNTIL:
      result.hasUntil = type == T_STRING && !textCut && momentRead(text, result.until);
      if (!result.hasUntil) result.until = 0;
      break;
    case K_IN_SERVICE:
      result.outOfService = type == T_FALSE;
      break;
    case K_DEMONSTRATION:
      result.demonstration = type != T_NULL;
      break;
    case K_CODE:
      if (type == T_STRING) strncpy(result.code, text, sizeof result.code - 1);
      break;
    case K_SETTINGS:
      result.settings.given = type != T_NULL;
      if (type != T_OBJECT) result.settings.wrong = true;
      break;
    case K_KEY:
      result.keyGiven = type == T_STRING && takeText(text, textCut, keyOut);
      break;
    case K_SERVER:
      result.serverGiven = type == T_STRING && takeText(text, textCut, serverOut);
      break;
    default:
      break;
  }
}

// Moments from 1970 to 2099, where every fourth year is a leap year.
static uint8_t daysIn(uint16_t y, uint8_t m) {
  static const uint8_t lengths[12] PROGMEM = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};
  return (uint8_t)(pgm_read_byte(&lengths[m - 1]) + (m == 2 && y % 4 == 0));
}

static const char monthNames[] PROGMEM = "JanFebMarAprMayJunJulAugSepOctNovDec";

// Reads text by a pattern into six fields: 'd' is a digit, added to the field being read; 'a' is any
// letter; 'm' is a month's name, read as its number; any other character must be itself, and ends a
// field that was read. Answers where the text it read ends, or null.
static const char *scan(const char *text, PGM_P pattern, uint16_t *fields) {
  uint8_t field = 0;
  bool filled = false;
  fields[0] = 0;
  for (char p = (char)pgm_read_byte(pattern); p; p = (char)pgm_read_byte(++pattern)) {
    char c = *text;
    if (p == 'd') {
      if (c < '0' || c > '9') return nullptr;
      fields[field] = (uint16_t)(fields[field] * 10 + (c - '0'));
      filled = true;
      text++;
    } else if (p == 'a') {
      if (!((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z'))) return nullptr;
      text++;
    } else if (p == 'm') {
      uint8_t m = 0;
      while (m < 12 && strncmp_P(text, monthNames + 3 * m, 3) != 0) m++;
      if (m == 12) return nullptr;
      fields[field] = m + 1;
      filled = true;
      text += 3;
    } else {
      if (c != p) return nullptr;
      text++;
      if (filled && field < 5) fields[++field] = 0;
      filled = false;
    }
  }
  return text;
}

// Seconds since 1970 of a moment in UTC.
static bool secondsOf(uint16_t y, uint16_t mo, uint16_t d, uint16_t h, uint16_t mi, uint16_t s, uint32_t &seconds) {
  if (y < 1970 || y > 2099 || mo < 1 || mo > 12 || d < 1 || d > daysIn(y, (uint8_t)mo)) return false;
  if (h > 23 || mi > 59 || s > 60) return false;
  uint16_t days = (uint16_t)((y - 1970) * 365 + (y - 1969) / 4 + d - 1);
  for (uint8_t m = 1; m < mo; m++) days += daysIn(y, m);
  seconds = days * 86400UL + h * 3600UL + mi * 60U + s;
  return true;
}

static const char momentPattern[] PROGMEM = "dddd-dd-ddTdd:dd:dd";
static const char datePattern[] PROGMEM = "aaa, dd m dddd dd:dd:dd GMT";

bool momentRead(const char *text, uint32_t &seconds) {
  uint16_t f[6];
  text = scan(text, momentPattern, f);
  if (!text) return false;
  if (*text == '.') {  // parts of a second, which are dropped
    text++;
    while (*text >= '0' && *text <= '9') text++;
  }
  // MakerHome writes a moment in UTC: Z, or an offset of none.
  if (strcmp_P(text, PSTR("Z")) != 0 && strcmp_P(text, PSTR("+00:00")) != 0) return false;
  return secondsOf(f[0], f[1], f[2], f[3], f[4], f[5], seconds);
}

bool dateRead(const char *text, uint32_t &seconds) {
  uint16_t f[6];
  text = scan(text, datePattern, f);
  return text && *text == 0 && secondsOf(f[2], f[1], f[0], f[3], f[4], f[5], seconds);
}
