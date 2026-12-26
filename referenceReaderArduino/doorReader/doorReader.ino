// The reference reader for an Arduino Ethernet board: a legacy reader, which cannot speak HTTPS and
// so calls the server over plain HTTP (ACC-21, HW-2, SEC-68). Not secure, known, and
// kept only until such boards are replaced. How it is written and why: standards.md.
//
// 2.2.0
//  New
//   * The board asks the access check whether to hold the door unlocked, and holds it on that answer alone.
//   * An unlock ask that fails is sent once more before the hold ends.
//
// 2.1.0
//  New
//   * The server alone is asked.
//   * Every setting comes from the server: the pins and the open time.
//   * The board's network address is the one line changed for a board, below.
//   * The key arrives over the network, by POST /setUp, in the first hour after each start.
//   * GET /setUp answers whether the board will take a key: 204 yes, 403 past its first hour.
//   * Each state read brings the settings, and the board saves the ones that changed.
//   * The settings and the key are kept in two copies, so a power cut never loses them.
//   * A change of pins takes effect by a restart the board does itself, with the lock off.
//   * Until it holds a lock pin, the board drives no pin, so the door stays locked.
//   * The serial header is for looking: status, reset and restart.
//   * Shorter log lines.
//  Fixed
//   * Settings are written only when they change, so the heartbeat does not wear the memory.
//   * An address written with escaped slashes is read.
//
// 2.0.0
//  New
//   * Asks the server whether a card may come in, with the reader's own key.
//   * Unlock and Lock from the server.
//   * Tells the server it is alive, and listens for the server's hook.
//   * One program for every door.
//   * Green and red LED pins for the card reader's light.
//   * A refused card blinks the light three times.
//  Fixed
//   * Card timing. The end of a card is timed by the clock, not by counting loop passes.
//   * Buffer overflow on a card longer than 40 bits.
//   * Parity is checked on a 26-bit card. A misread card is dropped.
//   * Stray pulses shorter than a card are ignored. The card lines are pulled up.
//   * Watchdog. Only the main loop feeds it, so a hung loop restarts the board.
//   * No hang at power on when there is no network address. It keeps trying.
//   * Every network call has a time limit.
//   * The lock always has an off time, kept by the board's own timer.
//   * The timer's interrupt no longer calls the network or the serial port.
//   * Card numbers are never printed on the serial port.
//   * No text is built in memory, which could run the board out of it.

// ---- This board's network address, from its label. The one line changed for a board ----
#define MAC_ADDRESS {0x90, 0xA2, 0xDA, 0x0D, 0x00, 0x00}
// ---- Everything else comes from MakerHome (standards.md) ----

#include <Ethernet.h>
#include <avr/wdt.h>
#include <string.h>

#include "decide.h"
#include "http.h"
#include "latch.h"
#include "makerHome.h"
#include "settings.h"
#include "store.h"
#include "wiegand.h"

#define NETWORK_RETRY_MS 5000UL       // a board with no address tries again every 5 seconds
#define DHCP_TIMEOUT_MS 2500UL        // with the wait for an answer, getting an address stays under 5 s
#define DHCP_ANSWER_MS 2000UL
#define SAME_CARD_MS 2000UL           // the same card read again within 2 seconds is ignored
#define PIN_CARD_D0 2                 // the card reader's lines: the two pins that interrupt at a pulse
#define PIN_CARD_D1 3

static uint8_t mac[6] = MAC_ADDRESS;
static const char wordVersion[] PROGMEM = "door-reader " DOOR_READER_VERSION;

static void printP(const char *text) { Serial.println(reinterpret_cast<const __FlashStringHelper *>(text)); }
static uint8_t exitPin = STORE_NO_PIN;

static bool networkUp;
static uint32_t networkTryAt;

// The card being checked. Cleared after its check.
static Card card;
static bool lastCardKnown;
static uint16_t lastCard;             // a check value of the last card's bits, never its number
static uint32_t lastCardAt;

static Situation situation() {
  Situation s;
  s.makerHomeAskable = networkUp && makerHomeAskable();
  s.outOfService = makerHomeOutOfService();
  return s;
}

void setup() {
  // 1. The settings are read, and the lock's pin driven off, before anything else. Until the board
  // holds a lock pin it drives no pin at all.
  storeBegin();
  const DoorSettings &s = store.settings;
  if (s.lockPin == STORE_NO_PIN) {
    latchBegin(LATCH_NO_PIN, 0, LATCH_NO_PIN, 0, LATCH_NO_PIN, 0);
  } else {
    latchBegin(s.lockPin, s.lockOnLevel, s.greenLedPin, s.greenLedOnLevel, s.redLedPin, s.redLedOnLevel);
    exitPin = s.exitButtonPin;
  }
  // 2. The watchdog: 8 seconds, the longest this board allows.
  wdt_enable(WDTO_8S);
  // 3. The serial port, and the card reader's interrupts.
  Serial.begin(115200);
  printP(wordVersion);
  wiegandBegin(PIN_CARD_D0, PIN_CARD_D1);
  if (exitPin != STORE_NO_PIN) pinMode(exitPin, INPUT_PULLUP);
  // 4 and 5, the network and MakerHome, are started by the loop, which runs meanwhile.
}

// Starts the network, or keeps its address. Answers whether it took the loop's pass.
static bool network() {
  if (networkUp) {
    Ethernet.maintain();  // renews the address's lease when it falls due
    return false;
  }
  if ((int32_t)(millis() - networkTryAt) < 0) return false;
  Serial.println(F("net: dhcp"));
  if (Ethernet.begin(mac, DHCP_TIMEOUT_MS, DHCP_ANSWER_MS)) {
    networkUp = true;
    makerHomeBegin();
  } else {
    networkTryAt = millis() + NETWORK_RETRY_MS;
  }
  Serial.println(networkUp ? F("net: up") : F("net: no address"));
  return true;
}

static void exitButton() {
  static bool wasPressed;
  if (exitPin == STORE_NO_PIN) return;
  bool pressed = !(*portInputRegister(digitalPinToPort(exitPin)) & digitalPinToBitMask(exitPin));
  if (pressed) latchOpen(settingsOpenFor());  // asks no server, as today
  if (pressed && !wasPressed) Serial.println(F("exit: open"));
  wasPressed = pressed;
}

static void endCard() { memset(&card, 0, sizeof card); }

// Takes a card that has come and checks it at MakerHome. Answers whether it took the pass.
static bool checkCard() {
  WiegandFrame frame;
  if (!wiegandTake(frame, millis())) return false;
  uint16_t print = wiegandFingerprint(frame);
  CardProblem problem = wiegandDecode(frame, card);
  memset(&frame, 0, sizeof frame);
  // The log gives how many bits came and, for a card not read, why: 0 read, 1 too few bits, 2 too
  // many, 3 the first parity bit wrong, 4 the last parity bit wrong.
  Serial.print(F("card: bits "));
  Serial.print(card.count);
  Serial.print(F(" problem "));
  Serial.println(problem);
  if (problem != CARD_READ) {
    endCard();
    return false;
  }
  bool same = lastCardKnown && print == lastCard && millis() - lastCardAt < SAME_CARD_MS;
  lastCardKnown = true;
  lastCard = print;
  lastCardAt = millis();
  if (same) {
    Serial.println(F("card: same, ignored"));
    endCard();
    return false;
  }
  Situation s = situation();
  MakerHomeAnswer answer = askMakerHome(s) ? makerHomeCheck(card.number) : MH_NOT_ASKED;
  uint8_t open = openForMakerHome(s, answer, settingsOpenFor());
  if (open) latchOpen(open);
  // MakerHome's answer: 0 allowed, 1 not allowed, 2 failed, 3 not asked.
  Serial.print(F("MH: answer "));
  Serial.println(answer);
  Serial.println(open ? F("card: open") : F("card: refused"));
  if (!open) latchFlash();  // a light alone, and only where one has a pin of its own
  endCard();
  return answer != MH_NOT_ASKED;
}

void loop() {
  wdt_reset();  // only the loop tells the watchdog it is alive
  makerHomeSetUpOpen();  // closes the first hour once it has passed, before millis() can wrap
  settingsSerialPoll();
  exitButton();
  if (network()) return;
  if (checkCard()) return;
  if (networkUp && makerHomePoll()) return;
  if (settingsRestartDue() && !latchLockOn()) doorRestart();  // new pins, taken by a restart
}

void doorStatus() {
  printP(wordVersion);
  Serial.print(F("ip: "));
  if (networkUp) Serial.print(Ethernet.localIP());  // the network part is never read before it is started
  Serial.println();
  makerHomePrintStatus();
  Serial.print(reinterpret_cast<const __FlashStringHelper *>(wordSetUp));
  Serial.println(makerHomeSetUpOpen() ? F("open") : F("closed"));
  if (latchLockOn()) Serial.println(F("lock open"));
}

void doorRestart() {
  latchAllOff();
  Serial.println(F("restarting"));
  Serial.flush();
  wdt_enable(WDTO_15MS);
  for (;;) {
  }
}

// Nothing is ever made on the heap. These keep the heap's code out of the build, which the network
// library's destructors would otherwise bring in.
void operator delete(void *) {}
void operator delete(void *, size_t) {}
