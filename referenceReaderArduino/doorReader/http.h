// One call out: the request, the status, the Date line, the body as it arrives (standards.md).
//
// Every call is HTTP/1.0, so the answer comes in one piece and the connection closes after it. One call
// is made at a time, and each has a deadline.
#ifndef DOOR_READER_HTTP_H
#define DOOR_READER_HTTP_H

#include <stdint.h>

// The version, as the comment of changes at the top of doorReader.ino names it. Every call names the
// program as door-reader/<version>.
#define DOOR_READER_VERSION "2.2.0"

// An address split into its parts. host and path point into the text that was split. path has no
// leading slash, and may be empty.
struct UrlParts {
  const char *host;
  uint16_t port;
  const char *path;
};

// Splits an address that begins http:// in place. Answers false where it is not one.
bool urlSplit(char *url, UrlParts &parts);

#ifdef ARDUINO
#include <Arduino.h>

// What came back from a call.
struct HttpAnswer {
  uint16_t status;       // 0 where nothing came back in time
  bool dated;            // a Date line came, and date holds it
  uint32_t date;         // seconds since 1970
  char dateText[30];     // the Date line as it came, for status
  bool waitGiven;        // a Retry-After line of seconds came, and wait holds it
  uint16_t wait;
};

typedef void (*HttpSink)(void *sink, char c);

// Opens a connection, looking the name up first where it is one. Answers false where that fails.
bool httpBegin(const char *host, uint16_t port, uint32_t deadline);

// The request, written into a small buffer and sent in pieces.
void httpChar(char c);
void httpText(const char *text);
void httpTextP(const __FlashStringHelper *text);
void httpNumber(uint32_t number);
// The Host and User-Agent lines.
void httpHostLine(const UrlParts &parts);

// Sends the rest of the request, reads the answer and closes the connection. The body goes to sink a
// byte at a time as it arrives and is never held whole.
void httpExchange(HttpAnswer &answer, HttpSink sink, void *sinkState, uint32_t deadline);

// Ends a call that was begun and not exchanged.
void httpStop();
#endif

#endif
