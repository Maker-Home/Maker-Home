// One call out: the request, the status, the Date line, the body as it arrives (standards.md).
#include "http.h"

#include <stdlib.h>
#include <string.h>

bool urlSplit(char *url, UrlParts &parts) {
  static const char scheme[] = "http://";
  if (strncmp(url, scheme, 7) != 0) return false;
  char *host = url + 7;
  char *end = host;
  while (*end && *end != ':' && *end != '/') end++;
  if (end == host) return false;
  uint16_t port = 80;
  char *after = end;
  if (*after == ':') {
    uint32_t value = 0;
    char *digit = after + 1;
    while (*digit >= '0' && *digit <= '9') {
      value = value * 10 + (uint32_t)(*digit - '0');
      if (value > 65535) return false;
      digit++;
    }
    if (digit == after + 1 || value == 0) return false;
    port = (uint16_t)value;
    after = digit;
  }
  if (*after != 0 && *after != '/') return false;
  const char *path = *after == '/' ? after + 1 : after;
  *end = 0;
  parts.host = host;
  parts.port = port;
  parts.path = path;
  return true;
}

#ifdef ARDUINO
#include <Dns.h>
#include <Ethernet.h>

#include "answer.h"

static EthernetClient client;
static uint8_t outBuffer[32];
static uint8_t outLength;

static int32_t left(uint32_t deadline) { return (int32_t)(deadline - millis()); }

bool httpBegin(const char *host, uint16_t port, uint32_t deadline) {
  outLength = 0;
  // The lookup reads an address written in numbers as it stands, and asks for a name three times at
  // most, so each try has an eighth of the time left.
  IPAddress address;
  DNSClient dns;
  dns.begin(Ethernet.dnsServerIP());
  int32_t each = left(deadline) / 8;
  if (each < 100 || dns.getHostByName(host, address, (uint16_t)each) != 1) return false;
  int32_t remaining = left(deadline);
  if (remaining < 100) return false;
  client.setConnectionTimeout((uint16_t)remaining);
  if (!client.connect(address, port)) {
    httpStop();
    return false;
  }
  return true;
}

static void flush() {
  if (outLength > 0) client.write(outBuffer, outLength);
  outLength = 0;
}

void httpChar(char c) {
  if (outLength == sizeof outBuffer) flush();
  outBuffer[outLength++] = (uint8_t)c;
}

void httpText(const char *text) {
  while (*text) httpChar(*text++);
}

void httpTextP(const __FlashStringHelper *text) {
  const char *p = reinterpret_cast<const char *>(text);
  for (char c = pgm_read_byte(p); c; c = pgm_read_byte(++p)) httpChar(c);
}

void httpNumber(uint32_t number) {
  char digits[11];
  uint8_t n = 0;
  do {
    digits[n++] = (char)('0' + number % 10);
    number /= 10;
  } while (number > 0);
  while (n > 0) httpChar(digits[--n]);
}

void httpHostLine(const UrlParts &parts) {
  httpTextP(F("Host: "));
  httpText(parts.host);
  if (parts.port != 80) {
    httpChar(':');
    httpNumber(parts.port);
  }
  httpTextP(F("\r\nUser-Agent: door-reader/" DOOR_READER_VERSION "\r\n"));
}

void httpStop() {
  client.setConnectionTimeout(100);  // the wait for a clean close is short
  client.stop();
  outLength = 0;
}

// Whether a header line begins with a name, any case, and a colon. Answers where its value begins.
static const char *httpHeaderValue(const char *line, const __FlashStringHelper *name) {
  const char *p = reinterpret_cast<const char *>(name);
  for (char c = pgm_read_byte(p); c; c = pgm_read_byte(++p), line++) {
    char l = *line;
    if (l >= 'A' && l <= 'Z') l = (char)(l - 'A' + 'a');
    if (l != c) return nullptr;
  }
  while (*line == ' ' || *line == '\t') line++;
  return line;
}

#define READING_STATUS 0
#define READING_HEADERS 1
#define READING_BODY 2

void httpExchange(HttpAnswer &answer, HttpSink sink, void *sinkState, uint32_t deadline) {
  memset(&answer, 0, sizeof answer);
  flush();
  char line[48];
  uint8_t length = 0;
  uint8_t stage = READING_STATUS;
  while (left(deadline) > 0) {
    int got = client.read();
    if (got < 0) {
      if (!client.connected()) break;
      continue;
    }
    char c = (char)got;
    if (stage == READING_BODY) {
      sink(sinkState, c);
      continue;
    }
    if (c == '\r') continue;
    if (c != '\n') {
      if (length + 1u < sizeof line) line[length++] = c;
      continue;
    }
    line[length] = 0;
    if (stage == READING_STATUS) {
      // HTTP/1.x NNN
      if (length < 12 || strncmp_P(line, PSTR("HTTP/1."), 7) != 0) break;  // not HTTP: no answer
      answer.status = (uint16_t)atol(line + 9);
      stage = READING_HEADERS;
    } else if (length == 0) {
      stage = READING_BODY;
    } else {
      const char *value = httpHeaderValue(line, F("date:"));
      if (value && (answer.dated = dateRead(value, answer.date))) strncpy(answer.dateText, value, sizeof answer.dateText - 1);
      value = httpHeaderValue(line, F("retry-after:"));
      if (value) {
        long seconds = atol(value);
        answer.waitGiven = seconds > 0;
        answer.wait = seconds > 3600 ? 3600 : (uint16_t)seconds;
      }
    }
    length = 0;
  }
  if (stage != READING_BODY) answer.status = 0;  // the status and headers did not all come in time
  httpStop();
}
#endif
