# The access decision

How a scan at a door or a tool becomes a yes or a no: the one decider and its steps, the three credentials, the badge, the access check as a reader sees it, tool sessions, out of service, the network going down, and a reader an admin can build in an evening. The rules are the ACC ids in `requirements/access.md`; this page explains how they fit together and why, and cites them.

## One decider

Every answer about access comes from one piece of code (ACC-1, P5): a reader's check, another system's ask (ACC-14), a tool's page telling a member why the tool is not theirs, and the clock asking when a door kept unlocked will lock. It reads and never writes, so it can be asked about any moment and answers from what held on that day (P6). It takes a person, a place and a moment and walks the steps of ACC-2 in order, collecting every reason, so that the portal can show all of them while a reader shows the first (ACC-3, P11).

```
  scanned text
       |
       v
  1. whose credential?  --nobody's, or stale--> credentialUnknown, badgeExpired, badgeReplayed, enrollmentRevoked
       |
       v
  2. suspended?         --yes--> suspended (the one reason, whatever else holds)
       |
       v
  3. place in service and free?  --no--> outOfService, then inUse
       |
       v
  4. a reason to be there        membership in good standing or grace, whose plan covers
       |                         the place at this hour; else a session pass or a member's
       |                         registration for a session here now
       v
  5. the agreements the place requires
       |
       v
  6. old enough, guardian present where the band asks one
       |
       v
  7. the certifications the tool and the areas above it ask
       |
       v
  8. the rules plugins add
       |
       v
  allowed, or the reasons in this order, and any notice
```

Steps 1 and 2 end the walk with one reason. From step 3 on every step is taken and every reason kept, with two exceptions that keep the answer honest: the agreements and the age are asked whatever the membership and the certifications say, since a person with no membership still needs to know that they have not signed; and for a session pass step 4 reads the pass's registration and nothing else of the person, so a fixed code never carries a membership's access (EVT-34). A rule a plugin adds comes last and can only take away (INT-10). A refusal says what is missing and what to do about it, "Not certified" and "Take Laser Basics", and never names the person (ACC-3).

The same decider answers a second question, with no person in it: whether the place a piece of hardware is located at is unlocked by itself at a moment, for a session (EVT-39) or by an admin's unlock (HW-16), and until when. The state read tells a reader its place is unlocked, and writes nothing. The reader then asks by the access check's `unlock` (ACC-8), holds its latch on that answer alone, and asks again every 15 seconds while it holds. The ask writes the access record's one entry for each reader, place, cause and end, which proves the server told that reader to hold (ACC-13). A job asks the decider each minute for the moments at which the answer will change, so that the hook can tell the reader at the right second (HW-7). What is unlocked is worked out at each read and kept nowhere but as that entry.

## Three credentials, and why each is as strong as it is

A person is recognized at a reader in three ways and no other (ACC-4): the badge, the access card and the session pass. Which of them a reader reads is a fact on the reader's record, not a setting of the tool or the area (ACC-24), so a reader with no camera reads no code and a reader with no card reader reads no card, and the server answers a credential of a type the reader does not read exactly as a code that belongs to nobody.

| Credential | What it is | Where it works | Why it is as strong as it is |
|---|---|---|---|
| The badge | A code on the member's phone, a QR code that changes every few seconds (ACC-5) | Any reader with a camera or a 2D scanner | Signed by a key that never leaves the phone and naming the moment it was made, so a photo or a forwarded copy is useless within seconds. Not proof that the person holding the phone is the member, since enrolling needs only the sign-in (ACC-26) |
| The access card | The HID card assigned at orientation (ACC-6, ACC-18) | Any reader that reads cards, the readers in place today among them (ACC-21) | Fixed, so it can be copied or cloned. Kept for the people, readers and doors the badge cannot serve, and expected to be retired reader by reader (ACC-22) |
| A session pass | The fixed QR code in a nonmember's registration confirmation (EVT-33) | A reader with a camera or a 2D scanner, within the limits its program sets (EVT-34) | Fixed, but narrow: one session, named places, a few hours, and nothing of a membership rides on it |

In the server the types of credential are a registry: each type adds a resolver, which answers whose a scanned text is, or nobody's. Nobody's is one answer, by one path, with the same record, log line and words, so the answer does not tell a real code from a made-up one (ACC-4).

## The badge

The badge shows two things at once: which member's enrollment this is, and that the code was made in the last few seconds with that enrollment's key (ACC-5). The phone makes an Ed25519 key pair whose private key is marked non-extractable, so no script, the portal's included, can read it; it can only be asked to sign. Every eight seconds the phone signs a short message and shows it as a QR code:

```
mb.v1.<base64url(personId|enrollmentId|issuedAt)>.<base64url(signature)>
```

The ids are the person's and the enrollment's random ids (SEC-10); `issuedAt` is the phone's clock in seconds; the whole code is about 131 characters; and the version in the format is what lets another signature type be added. Making it needs no network, which is what lets the badge work with no signal and after the sign-in session has expired (ACC-28).

The server parses the code, finds the enrollment, verifies the signature, checks the code's age against its own clock, and then checks for replay: `issuedAt` must be later than the last one accepted for that enrollment, and the check and the update are one atomic step. Only then is the person handed to the decider. The replay check is why the badge needs the server and works only while the reader is online (ACC-11), and why a photo of a badge is useless within seconds. The code contains dots, dashes and underscores, so a reader passes the scanned text through unchanged.

## The access check, as a reader sees it

The check is one request and one flat answer (ACC-8). A reader sends what it scanned, with its key, and says what it is doing: start, to open the door or start a tool session, or ask, to find out and do nothing (ACC-14).

```
POST /api/v1/access/check
MH-Integration-Key: <the reader's key>

{"credential": "mb.v1.aEs3bVEyeFZ0OVJmTHAz...", "action": "start"}
```

Whatever the decision, the answer is 200 with every field present, so a reader branches on one field and may ignore the rest:

```
{"allowed": true,  "reason": "",                     "line1": "Sam Rivera",    "line2": "Laser 1 ready",     "sessionId": "c9Xv2LrT7mQpZ4kWb8NsYd", "seconds": 14400}
{"allowed": false, "reason": "certificationMissing", "line1": "Not certified", "line2": "Take Laser Basics", "sessionId": "",                       "seconds": 0}
```

Another status means the caller itself has a problem: a wrong key, too many requests, a server fault. The reader does not say which credential it scanned, nor where it is: the server knows from the reader's record what it reads and what it is located at (ACC-24, HW-5), which is why a reader's key can be given to the reader and nothing else, and why a reader moved to another door needs no change. `seconds` is how long a tool stays on from now, for a tool session opened or extended, and 0 at a door, whose reader holds its latch for the time in its own settings. A legacy reader at a door gets `allowed` alone, with every other field empty, since its answer crosses the building's network in the clear (ACC-21, SEC-68); the access record keeps the whole decision all the same (ACC-13).

An ask gets the same answer and reasons and changes nothing: nothing opens, no tool session starts, and a badge's one-time code is not used up. It may name a person with a tool or an area in place of a credential, which is how another system asks "may this person use this?" (ACC-14).

## Tool sessions

At a door the latch opens for a moment and that is all. At a tool an allowed start opens a tool session, in one of the two ways the tool is set to (ACC-9): on only, where the tool runs for its time and badging on again extends it, for a machine that is safe to leave running; or on and off, where the member badges off or presses Done and a time limit or the tool going idle catches a forgotten one, for a machine whose use is worth recording to the minute. The holder's scan again is their scan off, and it asks no decider, since ending opens nothing: it is answered not allowed, `sessionEnded`, so that no answer but the decider's yes ever switches a tool on. Two scans at one tool take turns under the tool's row, so both never find it free, and a session that nothing ends ended at its limit when read, so no job has to end one (P6).

## Out of service

A steward marks a tool or an area out of service with a reason, and every check from hardware there, or anywhere inside the area, is refused `outOfService` with the reason as its second line (ACC-12). The mark is asked after a suspension and before the membership, so a code that belongs to nobody is still answered as unknown and tells nothing. A reader learns the mark from the read of its own state, so "Out of service" shows without anyone scanning (HW-7). On the screens the act is Stop access here, since that is what the mark does.

## When the network is down

No server, no access (ACC-11, P9): a reader that cannot reach the server keeps its latch off, refuses every new scan and says so, and locks a door or a tool it held unlocked, while a tool session opened before runs to its own time. The server is inside the building, so losing the internet changes nothing at a door; the case this covers is the building's network or the server itself going down. An offline setting waits for the project lead's word (R7): refuse, the default and the right choice for a dangerous machine, or a cached list of card hashes for an outside door, treated as the cards themselves since a short number's hash is reversed in seconds. That plan rests on cards, which is one of the two things to settle before the last card is retired (ACC-22).

## An example reader: the laser cutter

A reader is something an admin can build in an evening from inexpensive parts, and the reference reader is the program for it (ACC-23). This example puts one beside the laser cutter.

**What the member does.** They open the portal on their phone and tap the badge; a QR code appears and changes every few seconds. They hold the phone a hand's width from the scanner beside the laser, hear a beep, and see a green light and "Sam Rivera / Laser 1 ready": the laser can be started. When finished they press the reader's Done button; the laser is disabled and the time on it is recorded. A member who is not signed off sees a red light and "Not certified / Take Laser Basics", and nothing is enabled.

**The parts.**

| Part | What to look for |
|---|---|
| A small computer on the network | A Raspberry Pi is the easiest to start with. A microcontroller with Wi-Fi, of the type programmed with the Arduino tools, does the same job for less once the first reader is proven |
| A 2D scanner module | The embedded type sold for kiosks and turnstiles, with a USB or serial connection. It must be a 2D scanner that reads from phone screens, which most do. It lights the code, decodes it and hands over plain text |
| A relay | A relay module the computer can switch, rated for the circuit it controls |
| A card reader, where the access card is read | A 125 kHz prox reader with a Wiegand output, the usual wiring between a reader and a door controller. Its 5 V data lines are brought to the computer's 3.3 V, and the card's number is sent to the access check as any credential is |
| Something to tell the member | Two lights and a buzzer are enough. A small two-line display can show the two lines the answer carries |
| A Done button | To end the tool session. Needed because the laser is set to on and off (ACC-9); a tool set to on only has no use for one |
| A power supply and a box | |

**How it is connected.**

```
  phone showing        2D scanner        small computer            member system
  the badge      -->   module      -->   (the reader)     <----->  POST /api/v1/access/check
                       USB or serial        |      |       HTTPS
                                            |      +--> lights, buzzer, display
                                            +--> relay --> the laser's enable circuit
```

**Setting it up.** The shop steward adds the reader on the Hardware page, located at the laser, and sets it up: the page shows the reader's key once, as text and as a QR code, and the steward holds it up to the reader's own scanner. The reader keeps the key and the server's address that the code carries (HW-3, HW-4).

**What the reader's program does.** This is the whole of it.

1. Wait for the scanner to hand over a line of text.
2. Send it, unchanged, to the access check with the reader's key, as a start (ACC-8).
3. If `allowed` is true: switch the relay on, show the two lines, keep the session's id, and start a timer for its seconds.
4. If it is false: show the two lines with the red light, and do nothing else. A false answer with the reason `sessionEnded` is the member's scan off: where it names the session the reader holds, switch the relay off and forget the session, with no red light (ACC-9).
5. When Done is pressed or the timer expires: switch the relay off and tell the server the session has ended.
6. Every fifteen seconds, read its own state, which says whether the laser is in service, so that "Out of service" shows without anyone scanning. Reading it is also how the server knows the reader is alive (HW-7).
7. If the server cannot be reached: keep the relay off and say so (ACC-11).

**What catches people out.**

- Use the scanner's serial mode, not its keyboard mode, if it offers both. As a keyboard it types the code, and a keyboard layout setting can change characters such as the dash and the underscore, both of which the badge contains.
- Let the scanner end each code with a line ending, and strip only that. Everything else is sent exactly as scanned.
- Switch the machine's own low-voltage enable or interlock circuit, where it has one. Do not switch mains power with a hobby relay. Where mains has to be switched, use a properly rated contactor or a certified networked socket, fitted by someone qualified.
- Off must mean disabled. Wire the relay so that a reader with no power, or one that has crashed, leaves the machine off (SEC-24).
- Check the server's certificate. A reader that skips this can be told "allowed" by anything on the network. Trust the authority that issues the certificate, or pin the fingerprint the set-up code carries, so that a renewal changes nothing at the reader (SEC-57, HW-4).
- Keep the key where only the reader's program can read it. The key works for this one laser and nothing else, and only from the building's network (SEC-22, SEC-60), so a lost reader is revoked in one step.
- A dim screen scans badly. No browser lets a page set the screen's brightness, so the badge shows its code on a white panel and asks the phone to keep its screen awake (POR-4).

**The same idea elsewhere.**

| Where | What changes |
|---|---|
| A door | The relay drives the door strike for a few seconds and then releases. There is no tool session and no Done button. The door still opens from the inside without the reader (SEC-24) |
| A socket for a small tool | The relay is a rated relay box feeding the socket, or a networked socket that the reader switches over the local network |
| A member with a card and no phone | A card reader is a second input that sends the card's number as the credential, and the reader's record says that it reads cards (ACC-24). A member has no fixed code for the scanner to read (ACC-4) |
| A camera in place of the scanner | A small camera board that decodes the code itself is slow and fussy about glare and focus; a scanner module is made for this and costs about the same. The camera barcode reader (HW-18) takes the other road: it reads a camera's stream on the server host, where processing is cheap |

## Where the door and the check-in differ

A door and a session's check-in ask different questions, and both are right (ACC-30, AGR-4). A person checked in can still be refused at a door: at a session of an event whose agreements are switched off, since the door alone decides entry (P5); at a session whose access opens a place outside its own chain that lists an agreement of its own; or at a reader placed in no area where several areas at the top list different agreements. A person let in at a door can still wait at check-in: at a session held deeper than the door; for a program's own documents, which no door asks; as a member brought by the import before the day the move names (MIG-24); or at a door kept unlocked, where nobody is asked anything (EVT-39). Each is safe: registering holds for nothing, the check-in only waits, and the person is told "Sign on your phone".
