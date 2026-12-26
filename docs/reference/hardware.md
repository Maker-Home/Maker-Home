# Hardware

What the hackerspace attaches to a tool or places in the building, and how the server talks to it: one thing with types, a regular integration key for each piece, a heartbeat and a hook, releases, unlocking by hand, and the two reference programs beside the reader. The rules are the HW ids in `requirements/access.md`; this page explains the mechanism and cites them.

## One thing with types

A reader at a door, a check-in tablet at the entrance, a wall display on a TV, a legacy door reader and a camera watching a doorway have one thing in common: each stands in the building with nobody watching it, holds a key, and asks the server what to do. So they are one record, hardware, with a type (HW-1, HW-2). One mechanism serves every type: the record with its name, type and location, the set-up that makes it a regular integration key, the heartbeat by which it shows that it is alive, what it is told to show, and its page. Nothing is built for readers alone, and no operation is for one type: an operation asks a permission, and a type's preset says which permissions a key of that type is made with.

A type is one value of a fixed catalogue, in code, and states its facts: a page or an operation asks the type for a fact, never for its name. The types in the catalogue:

| | Reader | Check-in tablet | Wall display | Legacy reader | Camera barcode reader |
|---|---|---|---|---|---|
| For | Letting a person through a door or onto a tool | Attendees checking themselves in to one session, and a person signing what its place requires (HW-11, HW-12) | Showing one screen on a TV: who is in the building, the sessions to come, a page of the site, or a web page (HW-14) | Letting a person through a door, where the reader in place cannot speak HTTPS (ACC-21) | Letting a person through a door by a badge or a session pass shown to a camera there (HW-18) |
| Its preset's permissions | The access check, its unlock among it, ending a tool session it opened, and its own state (ACC-24) | Checking a person in, finding a registration by a typed name and making a signature request at a check-in, at the session it is pointed at, and making a signature request for a person who shows a badge or a pass | What the screen chosen on its record needs, and nothing else (HW-9) | The access check, and its own state | The access check, and unlocking hardware, to open the door set on it (HW-16) |
| A person identifies themselves | By a scanned credential | By a scanned badge or pass, or, at a session, by their name as they type it | By a scanned badge or pass where its screen is Sign an agreement; otherwise no | By an access card, and by no other credential | By a badge or a session pass shown to the camera, and by no card |
| Located at | One tool, one area, or several tools (ACC-20) | An area, or nowhere; it may be pointed at a session | A tool, an area, or nowhere | One area | One area |
| Shows | What it is told to show, and the two lines of each answer | The session's name, or, not pointed, a scan field, and never the roster | The screen chosen on its record | Nothing | Nothing: it speaks through the camera |
| Behaviour | Asks and acts | Takes input from people | Shows | Asks and acts | Asks and acts |
| Expected every | 2 minutes, so that it calls once a minute (HW-7) | 60 seconds | 60 seconds | 2 minutes | 2 minutes |
| Holds a latch | Yes: a door or a machine, which the unlock by hand opens (HW-16) | No | No | Yes | No: it opens the door set on it, a reader that holds one |
| Takes releases | Yes (HW-15) | No | No | No | No: installed by hand |
| May call over plain HTTP | No | No | No | Yes, while the setting allows, for three calls and no other (SEC-68) | No |
| Given its key | Shown, and scanned | Shown, and scanned or pasted | Shown, and read from its input | Sent to it, since it has no scanner (HW-4) | Shown, and typed on the program's input |
| Settings | None | None | None | Its pins and how long a card opens the door (HW-17) | Its camera, the door it opens and for how long, and what the camera says |

Legacy hardware is a type and not a mark on a reader, since it differs from the reader in four of these facts, which a mark on one piece could not state without a rule for that piece. Room is kept for more types, each one more value with no table, page or credential of its own: a power lock-out that holds a tool's power on only while a tool session is open, and a usage sensor that only reports readings (HW-2).

## Set-up and the key

A piece of hardware's credential is a regular integration key, made by the operation that makes any key and tied to the hardware's record by a link set when the key is made (HW-3). The link tells a hardware's key from every other key and narrows it: the key holds what it was given only where its hardware reaches, the place it is located at (HW-5), the session a tablet is pointed at (HW-11), the permissions of a display's chosen screen (HW-9). The narrowing takes away and never gives, so a stolen reader's key cannot open a door the reader never stood at.

Set up fills the key in from the type's preset and the building's network (HW-4, SEC-60) and shows it once, as text and as a QR code of one line: `<key> <server address> <fingerprint>`, the fingerprint being the server's certificate's SHA-256 where that certificate is self-signed. A device that takes the line pins the fingerprint, so the key crosses the building's network only to the real server, reached by the host's address with no public authority. A reader scans the line with its own scanner, and only in the first hour after its computer starts, measured by uptime, so whoever sets a reader up again must be at the reader, able to turn it off and on. A wall display and a camera barcode reader read it from their standard input, typed once as `makerhome-wall-display -setUp` and `sudo -iu makerhome /opt/makerhome/referenceRTSPBarcodeReader/bin/rtspBarcodeReader -setUp`. The check-in tablet, hardware that is a browser, takes it by the device's camera or pasted on the frontend's set-up page, which sends it beside the frontend's own key on each call (HW-13).

A reader has no keyboard to type a Wi-Fi network on, so the page can add the network's name, password and security to the same QR code, drawn again in the browser as they are typed: the key's line, one space, and the standard Wi-Fi code, `WIFI:T:WPA;S:name;P:password;;`, with each of `\ ; , : "` escaped by a backslash, one line since a scanner sends each line as a scan of its own. Nothing typed there reaches the server. The reader joins by its own system's network manager, on Raspberry Pi OS by `nmcli`, holding the key in memory until it has an address and can check it.

A legacy reader has no scanner, so its key is sent to it instead. The server first asks `GET http://<address>:8437/setUp`, waiting 5 seconds, and goes on only when the piece answers 204, which says it is there and in its first hour; it then makes the key, saves it, and sends it by `POST http://<address>:8437/setUp` with the address at which legacy hardware reaches the server and the piece's settings, waiting up to 15 seconds for the piece to check the key with the server and answer 204 (HW-4, SEC-65). The order on the page is therefore: add the piece, turn plain HTTP for legacy hardware on, then Set up and Send (W-32).

## The heartbeat and the hook

Hardware and the server talk by plain requests alone, and neither holds a connection open (HW-7). Hardware calls; the server answers. The one call that matters is the read of who is calling, by which a key reads its own state (INT-14), and which writes nothing: its answer carries the hardware whole, its location, whether it is in service and the reason where it is not, until when its place is unlocked, what it is told to show, its settings, and the release it is ordered to run. Everything the server wants of a piece is in that answer and nowhere else, so a piece that reads it has learned all it needs, and a piece that missed a hook learns the same at its next read.

Hardware shows that it is alive by that read, made at least twice in its key's pace, which the server tells it in the answer, so the pace is changed on the key and no piece keeps a number of its own. A piece not seen for longer than its pace and ten seconds is offline, announced and put on the Gone quiet list as any quiet key is (HW-1, INT-14).

The server tells hardware that something changed by a hook, a plain request the other way, delivered by the same code that delivers any outgoing webhook (INT-8). One change reaching a reader:

```
  admin's unlock, or a session's door opening, or a mark of out of service
       |
       v
  the server writes the change and announces hardware.changed in the same transaction
       |
       v
  the worker signs a delivery with the piece's secret (HKDF of its key) and
  posts it to http://<the address the piece last reported from>:<its port>/hook
       |
       v
  the reader checks the signature and the time, answers, and reads its own state over HTTPS
       |
       v
  the answer says unlockedUntil, inService, screen, settings, release: the reader acts on that
       |
       v
  where unlockedUntil is ahead, the reader asks POST /access/check with action unlock,
  holds its latch on that answer alone, and asks again every 15 seconds while it holds
```

The hook carries the piece's id and the names of the fields that changed, signed in the headers `MH-Timestamp` and `MH-Signature` as any outgoing webhook is, and no authority: a forged, replayed, delayed or lost hook opens nothing and shuts nothing, since the reader acts only on what its own authenticated read says. The signing secret is worked out from the hardware's key on both sides, by HKDF with SHA-256 over the key's text with the label makerhome.hookSigning.v1, so the hardware holds nothing new. The server posts a piece's hooks only to the address its own health report came from, so whoever holds a piece's key can point its hooks nowhere but the machine they call from (SEC-60, SEC-65). A hook travels over plain HTTP inside the building, since hardware there holds no certificate the server could check; what that leaves open is `threatReview.md` section 18. A change that comes with the clock is announced at its own second by the job that asks the decider each minute (ACC-1), and a reader that holds a door unlocked also reads its state every 15 seconds and locks on silence: the hook makes a change fast, and the heartbeat makes it certain.

## Releases

A reader updates its program from the server (HW-15). An admin uploads a release, one program for one type with a version, and orders one reader, or every reader that already runs a lower version, to run it. The piece learns the order in its state read, fetches the program and a statement of it with its own key, and installs it only when the statement, signed with the type's Ed25519 key, names that program's size and hash. The public half of that key is installed on each reader when it is set up and never fetched, so a program put on a reader by anyone but the server is refused; the key is made once with `mh hardware make-release-key --type=reader`, and replacing it means a visit to every reader of the type. Readers ordered together wait a random time before fetching, install only while idle, and put the previous program back when the new one cannot reach the server. Going back is an order for an earlier version, one reader at a time.

## Unlocking by hand

An admin unlocks one piece of hardware that holds a latch for a set time, and locks it again (HW-16): a door stays open for a delivery, or a machine runs for a repair, with nothing scanned. The unlock is kept on the hardware's record, since it is an act and not something worked out, and it goes through the one decider as a session's unlock does (ACC-1), so an out-of-service mark keeps the latch off and the piece learns of it by the hook. It is refused outright for a piece that is located nowhere, out of service, offline, revoked or not set up, so a press never seems to do nothing and never opens a door later with nobody watching, and it ends with whatever made it possible: moving the piece, revoking its key or retiring it. Nobody who comes in meanwhile is on any record; the unlock itself is, in the audit trail, and once in the access record by the reader's unlock ask (ACC-13).

## The wall display

The reference wall display is a Go program in `referenceWallDisplay/` on a Raspberry Pi with a TV and a full-screen kiosk browser beside it (HW-14). The program holds the key in a file only its own user reads, makes every call to the server, and serves the screen as a page on the device's loopback address; the browser, run by a second user that cannot read the key, loads that page and nothing else, held by an allow-list the program writes. The screen is chosen on the display's page (HW-9): who's here, the roster of HW-10; the upcoming sessions; the two split by the way the TV hangs; Sign an agreement, drawn by the reference frontend, for which the browser is hardware that is a browser (HW-12, HW-13), its camera granted by the browser's policy for the site's origin, a scan coming from the camera or a desk scanner; or any web page by its address. The key holds the permissions of its chosen screen and no other, read at each call, so a display showing the sessions cannot read the roster. Three details of the program's own: it keeps each photo by the id of its file, since the bytes never change under it; its settings name the site beside the server, and a screen of the site with no site set says so on the program's page; and at every stop of the browser the kiosk service waits, 31 seconds at most, until the browser has written its cookies, so a browser session set up in the last half minute stays. A display whose screen is not Sign an agreement that opens the frontend's hardware page is told there is nothing to show there.

## The camera barcode reader

The reference camera barcode reader is a Go program in `referenceRTSPBarcodeReader/` on the server host, run as a user service of the service account, serving several cameras at once, each a hardware record with its own key (HW-18). It reads each camera's video over RTSP, decodes every frame or only the key frames, which costs far less processing on a large stream and reads a code only as often as the camera sends a key frame, and reads the 2D barcodes in them; a code is asked of the access check as a reader asks it (ACC-8), and on a yes the program opens the door set on the camera by the unlock any admin uses (HW-16), speaking the answer through the camera as its settings say, with `espeak-ng` making words into sound. The camera's type, address, user, password, stream path, door and words are settings of the hardware (HW-17), read with its key, so nothing about a camera is typed on the host. How a type of camera opens its stream and speaks is a small profile in the program, and the core names no vendor: any RTSP camera works with the general profile, and the first profile of its own is for a wired video doorbell. The camera's stream and password cross the building's network in plain RTSP; what is left is in `threatReview.md` section 18.
