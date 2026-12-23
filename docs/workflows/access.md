# Workflows: access

The workflows of access to tools and areas. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/access.md`, and the mechanism is `../reference/accessDecision.md` and `../reference/hardware.md`.

### W-25 Putting the badge on a phone
**Who:** a member. **Starts when:** they open the portal signed in on a phone for the first time (W-107).
1. The portal suggests installing to the home screen.
2. The phone creates its key. The public half goes to the server, which records the enrollment. Being signed in is all that is asked (ACC-26).
3. When they open the badge, from the button in the header or the tile on the home, it appears with no network needed, even at the first tap, and changes every few seconds (ACC-5). From then on it works without signal, however long the phone stays offline.
4. The member is told on every channel they have that a new phone was enrolled, and the reader's display says so at their next badge-in (NTF-9).

**Ends with:** a phone that is a badge, and stays one when its sign-in session expires (ACC-28).
**Goes wrong:** the phone cannot make the key (the portal says so and asks them to update the browser, and they use the access card meanwhile); the phone's clock is wrong (the portal says so); the member already has the set number of phones enrolled (they revoke one first, W-30); it is tried from a link in a message (it cannot be done there, since the member is not signed in); the member did not enroll that phone (the notices tell them, and they revoke it, W-30); they sign out on the phone (its key is discarded and the enrollment revoked, and they enroll again after signing in).
**Needs:** ACC-5, ACC-26, ACC-28, NTF-9, POR-2 to POR-5, POR-23.

### W-26 Entering the building
1. The member taps their access card at the door's reader, or shows the badge on their phone if the reader has a camera (ACC-4).
2. The reader sends the credential it scanned, in one request (ACC-8). The server decides (ACC-2): among what it asks at this door are the orientation, which the building marks as required (CERT-2), each agreement the place requires, the liability waiver among them (AGR-4, ACC-30), and the person's age against the door's line, with their guardian's scan where the line asks one (AGE-5). It asks nothing of an ID check.
3. The door opens. The display greets them, with a notice if something needs their attention.

**Goes wrong:** the person is not current in an agreement the place requires ("Not signed yet", "Sign on your phone"); a person the agreement is not for, as a visitor on a pass is not for a waiver for members, is not refused for it (AGR-4); nor is a member who came from the import before the day the settings name for asking them (MIG-24); the person is too young for the door, or their guardian has not scanned in first (W-87); the member's plan does not grant this area ("Not on your plan", "Ask about plans"), or it is outside the plan's or the area's hours ("Outside hours", with when it next opens) (ACC-2, ACC-16); a plugin's rule refuses ("Not allowed now", or "Can't check now" where it could not answer) (ACC-2, step 8).
**Needs:** ACC-1, ACC-2, ACC-4, ACC-6, ACC-8, ACC-13, ACC-16, ACC-21, ACC-30, AGR-4, AGE-5, CERT-2, MEM-3, MIG-24, API-11, OPS-2, INT-10, SEC-68.

### W-27 Using a tool
1. The member badges on at the tool's reader. The server checks the certifications that the tool lists and those that each area it is inside asks (CERT-2), the agreements its area and each area above it require (ACC-30), and the line for the member's age in force at the tool (AGE-5).
2. Power comes on and a tool session starts (ACC-9).
3. On a tool set to on only, it switches off by itself after its set time. On a tool set to on and off, the member badges off or presses Done, and a time limit ends it if they forget. Either way the tool session is recorded.

**Goes wrong:** someone else has a tool session ("In use"); the tool is out of service (ACC-12); the member is not certified, has an agreement of the place still to sign that is for them (AGR-4), or is too young or without their guardian (W-28); the member's plan does not grant the tool's area, or it is outside the hours (ACC-2, ACC-16); a plugin's rule refuses (ACC-2, step 8).
**Needs:** ACC-2, ACC-8, ACC-9, ACC-16, ACC-30, CERT-2, ACC-12, AGE-5, AGR-4, INT-10.

### W-28 Refused at a reader
1. The reader shows the first reason in two short lines, which are the server's words: "Not certified / Take Laser Basics" (ACC-3). A refusal never names the person (ACC-8).

**Needs:** ACC-3, ACC-8, ACC-30, AGE-5, AGR-4, INT-10.

### W-29 The network is down
**Starts when:** the building's network, or the server, is down. Losing the internet alone changes nothing at a door or a tool, because the server is inside the building (ACC-11).
1. A reader cannot reach the server. It keeps its latch off, refuses every new scan, and its display says why.
2. A door or a tool it held unlocked locks at once (W-39, W-139).
3. A tool session opened before runs to its own time, or until Done.
4. When the network returns, the reader's next heartbeat finds the server, and scans are decided again.

**Needs:** ACC-11, ACC-23, EVT-39, INT-14, SEC-24, OPS-1.

### W-30 A lost phone or a lost card
1. From any signed-in browser the member revokes the lost phone's enrollment (POR-5). An admin who holds the permission to revoke another person's enrollment can revoke it for them (ACC-18).
2. The lost phone was signed in as well, so the member ends that sign-in session, or signs out everywhere (W-107), which also revokes every enrollment as the setting starts (ACC-28).
3. For a card, the Membership role replaces the lost card with a new one, in person. Another card the member holds is not touched (ACC-6). With no new card to hand, the lost one is unassigned by itself, under the same permission.
4. The lost credential is refused from that moment. The member is told on every channel they have that their card changed (NTF-9).

**Needs:** POR-5, POR-16, ACC-6, ACC-18, ACC-28, SEC-21, NTF-9, PRM-3.

### W-31 A broken tool: reported, out of service, back in service
1. A member reports the problem from the portal, or from the link on a Slack post. That link carries no authority: it opens the report form in the member system, where they sign in. The report goes to the tool's shop steward and its channel (ACC-19).
2. A steward marks the tool out of service with a reason, on the Tools page or the tool's own page (ACC-12). Every reader located at the tool refuses everyone, and its display says "Out of service" with the reason.
3. When it is fixed, the steward returns it to service. The channel is told.

An area is marked and returned in the same way (ACC-12).

**Needs:** ACC-19, ACC-12, SLK-5, SLK-8, QUE-3.

### W-32 Putting a new reader into service
**Who:** the shop steward of the area the tool or area is inside, or a system admin. An area at the top, such as the building with its front door, and what is in no area are a system admin's (ACC-29). A system admin makes each area at the top on the Areas page, and gives a shop steward a role limited to their area, with Add steward on the area's page or from the person's roles (W-65).
1. Before the first hardware, a system admin sets the building's network: the list of network ranges the hackerspace counts as its own (SEC-60). While it is empty Set up is drawn disabled, with "Set the building network first" (HW-4).
2. The steward or the system admin sets up the tool or area on the Tools page or the Areas page, a door to the shop included: its name, the shop it belongs to, the certifications attached to it and, for an area, which of them it marks as required (CERT-2), and what a person must have to be there (ACC-30). Which credentials are read there is the reader's own matter (ACC-4).
3. On the Hardware page they press New hardware, or New hardware here on the tool's or the area's own page, and give, with a reauthentication (W-108), the reader's type, its name, its location, its screen and its settings (HW-3).
4. They press Set up, with a reauthentication. It makes the reader's key by the operation that makes any key, tied to the reader and filled in with the reader's preset (HW-4). The page shows the key once, as text, with the server's address, and as a QR code.
5. A reader that is not on the network yet is given Wi-Fi in the same step: beside the key they type the network's name and password and choose its security, and the QR code is drawn again with the network in it (HW-4). They hold the QR code up to the reader's own scanner. The reader checks the key by reading its own state, and keeps the key and the address only when the server takes it.
6. The reader reads its own state and learns before any scan whether it may check. It goes on reading it, at least twice in its expected time, and that is its heartbeat; with each one it tells the server the port at which it takes hooks, and from then on the server tells it of a change by a hook (HW-7).
7. The Hardware page shows the reader as online, with when it was last seen and the version of its software. System admins see the new key in their daily summary (SEC-28).
8. A test scan with an admin's badge confirms the relay acts.

A legacy reader is put into service in another order, since it has no scanner and is sent its key (HW-4). It is added at an area. A system admin then sets the address at which legacy hardware reaches this server over plain HTTP, and turns on the setting that lets legacy hardware call over plain HTTP, with a reauthentication, which is refused until a piece of it is added (SEC-68). The reader is switched on, and within its first hour they press Set up, type its address on the building's network and press Send: the server makes its key and sends it there with the reader's settings, and the page says whether the reader took it. Its pins and how long a card opens the door are set in its page's Settings (HW-17). While the setting is on the Hardware page carries a red banner, which goes when the last legacy reader is revoked or retired.

A check-in tablet is set up the same way, and its key is scanned or pasted on the frontend's set-up page (HW-13). A wall display takes its key on its command line (W-119). Building a reader is W-89. A reader is moved to another tool or area on its page, by its Location, with a reauthentication: its key does not change, and each earlier scan keeps the place it was made at (HW-5).

**Goes wrong:** the person setting up does not hold the permission to manage keys (Set up is drawn disabled, with words, and someone who holds it sets the reader up); a key is made for a reader that already holds a working key (refused as takenByAnother: Replace key sets it up again, W-70); a new key is shown to a reader whose own key works (it takes the key only in the first hour after it is turned off and on, and after that hour it changes nothing and says so, HW-4); the page that shows a key after Replace key is loaded again (the key is replaced again, and the new one is shown); the QR code is photographed (the photograph is a working key until the key is revoked, and while the key names the building's network it works only from there: the key is revoked or replaced, W-70); the reader calls from an address outside its allowed networks (refused, and it alerts); the reader sends a type of credential it does not read (answered as a code that belongs to nobody, ACC-24); a steward tries to add hardware outside their own shop (refused, as for a place that does not exist); the tool or area already has eight pieces of hardware (refused: one is moved away first, HW-5); the reader is not seen within its pace and ten seconds (the page shows it as offline, and it is announced and put on the Gone quiet list, ACC-10); the reader calls from an address the server may not send hooks to (the report is refused, the reader shows a fault, and changes reach it at its heartbeat); the reader is switched off (nothing is sent to it, it reads offline, and when it comes back it reads its state first); plain HTTP is off (the legacy reader is refused, opens for nobody, and the refusal alerts, SEC-68).
**Needs:** ACC-7, ACC-10, ACC-24, ACC-29, ACC-30, CERT-2, HW-1 to HW-7, HW-17, ADM-16, API-22, INT-14, PRM-5, SEC-22, SEC-28, SEC-59, SEC-60, SEC-65, SEC-68.

### W-89 An admin builds a reader for the laser cutter
**Who:** an admin, who builds the reader, and the laser's shop steward. **Starts when:** the laser is to be opened only to people signed off on it.
1. The builder gathers the parts listed in `../reference/accessDecision.md`.
2. The shop steward sets up the laser as a tool in their area: the certification it requires and its line for each age band (ACC-29, CERT-2, AGE-4).
3. The shop steward adds the reader on the Hardware page, located at that laser, with a reauthentication, and it is set up: the page shows the builder the reader's key once, as text and as a QR code (W-32).
4. The builder sets the scanner to serial mode, wires the relay into the laser's enable circuit so that off means disabled, and loads the reader's program, which is the reference reader (ACC-23). The reader scans the QR code, checks the key with the server, and keeps the key and the server's address, checking the server's certificate (HW-4, SEC-57).
5. They run three tests: a person signed off (the laser is enabled, and Done disables it), a person not signed off (red light, "Not certified"), and the network cable out (the laser stays off).
6. The reader shows on the Hardware page as online, with when it was last seen and the version of its software, and the laser's tool sessions start to appear on its record (ACC-9).

**Ends with:** a laser that runs only for members signed off on it, and a record of who used it and for how long.
**Goes wrong:** the scanner changes characters (it is in keyboard mode; switch it to serial); the badge will not scan (the phone's clock is wrong, or its screen is dim); the reader is tried away from the building, as on a bench at home (refused: its key's allowed network is the building's); the reader is taken (the steward revokes it, W-70).
**Needs:** ACC-7, ACC-8, ACC-9, ACC-11, ACC-23, ACC-24, ACC-29, HW-3, HW-4, INT-14, SEC-22, SEC-24, SEC-57, SEC-59, SEC-60.

### W-117 An admin types what a reader shows while it waits
**Who:** an admin who may manage hardware. **Starts when:** a reader with a screen should say something while nobody is scanning, such as where the person is and what to do there.
1. The admin opens the reader's page and types, under Screen, what its screen shows while it waits: the name of a screen that the reader's program knows, and a few short lines of words for it (HW-9).
2. The words are kept with the hardware, and the change is recorded as any change to hardware is.
3. The server tells the reader by a hook, and the reader learns them when it reads its own state (HW-7), and shows them until a person scans. After an answer it goes back to them.

**Ends with:** a reader that says what the hackerspace wants said, with the words kept on the server and not in each reader.
**Goes wrong:** no words are set (the reader shows the words in its own settings); the reader's program does not know the screen's name (it shows the lines it was given, plainly). Both are the reader's own rules (`referenceReader/README.md`).
**Needs:** HW-7, HW-9, ACC-8.

### W-119 A wall display shows who is in the building
**Who:** everyone who comes in; an admin, in an emergency. **Starts when:** a person is let in at an outside door.
1. A system admin adds a wall display as hardware and chooses Who's here as its Screen on its page (HW-9, HW-14). Set up shows the display's key once, and on the device the admin runs the program's set-up and types the key with the server's address once; the program reads it from its input, never from its arguments, and keeps it only when the server takes it (HW-4).
2. A person scans at an outside door and is let in. From that moment they are on the roster of who is in the building (HW-10).
3. The wall display shows the roster: each person by their display name, shortened to fit, with no exception.
4. Any later allowed scan in the building, at a door or a tool, keeps the person on the roster. Nobody badges out: a person leaves the roster a set time after their last allowed scan.
5. An admin who holds the permission reads the same roster on the admin screens.

**Ends with:** a roster at the entrance of who is in the building, read from the access record, with nothing stored.
**Goes wrong:** a person came in behind someone else and never scanned (they are not on the roster); a person left hours ago (they stay on it until the set time has passed); a member's script or a key asks who is in the building without the permission (refused, SEC-67); a wall display whose screen is another asks for the roster (refused); the display's key is used from outside the building (refused); the display cannot read the roster for five minutes (the names are cleared, and it says when they were last read); a visitor at the entrance reads the names (accepted by the project lead, HW-10).
**Needs:** HW-10, HW-9, HW-14, ACC-13, ACC-29, SEC-60, SEC-67, PRM-14.

### W-120 A person signs at the entrance tablet
**Who:** a member, or a nonmember with a session pass, with no admin. **Starts when:** a person arrives who has not signed what the building requires, or whose signature has expired.
1. They scan a badge or a session pass at a check-in tablet that is not pointed at a session (HW-12).
2. The tablet opens the first agreement its place requires of them that they have not signed, whole, on its own page (AGR-4, ACC-30).
3. They sign. A parent or guardian signs with a person under 18 (AGR-8).
4. The tablet says what is left, and they scan again for it.
5. It shows nothing of them once they finish, cancel or leave it a minute.

The station may be a wall display whose screen is Sign an agreement, which shows the same pages (HW-14). The station's pages are pages of the reference frontend (HW-13).

**Ends with:** a signature on the person's record, which says it was signed at a check-in tablet and which type of credential was shown (AGR-2).
**Goes wrong:** nothing is left to sign (the tablet says so, and nothing is kept); the code is unknown, an access card, or a pass that no longer works (the tablet says it is not known and names nobody); someone signs with another person's badge or pass (the signature is in that person's name, HW-12); a person has no badge and no pass (the tablet says to ask an admin, W-1); the person walks away mid-form (the tablet clears itself after a minute untouched).
**Needs:** HW-11, HW-14, HW-12, HW-13, ADM-8, AGR-2, AGR-5, AGR-8, ACC-30.

### W-133 An admin updates the readers
**Who:** a system admin, or an admin who may manage all hardware, who uploads a release; an admin who may manage a reader, who orders it. **Starts when:** a new version of the reader's program is ready.
1. Once, before the first reader is set up, a system admin makes the reader type's signing key with the command line tool, and the public half it prints is installed on each reader when it is set up (HW-15, W-32).
2. On the Hardware page, under Releases, the admin chooses the Type, the File and its Version, and presses Upload, with a standing reauthentication (HW-15, SEC-59).
3. On one reader's row they press Update, choose the Version, and press Update, with a standing reauthentication. The reader's Version column shows Update pending, with the version and when it was ordered.
4. The server tells the reader by a hook, and the reader reads its state, or it does so at its next heartbeat. From that read the reader learns the order, waits a random time of up to a minute, fetches the program and its signed statement with its own key, checks the signature against the public half it holds, and installs the program once it is idle (HW-7, HW-15, ACC-23).
5. The reader restarts into the new program and states the new version on its calls. That ends the order, and the release is marked Installed under Releases (INT-14).
6. Once the release has run well on that reader, the admin presses Update all. It offers only a release some reader already runs, and orders it onto every reader that the admin manages, that holds a working key, that was seen in the last 24 hours and that runs neither a higher version nor that one, and the page says how many.
7. Where the release proves bad, the admin goes back one reader at a time: on each reader's Update they choose the earlier version, which says that it goes back from the version the reader runs.

**Ends with:** every reader running the release the admin chose, with no visit to any of them.
**Goes wrong:** no reader runs the release yet (Update all is drawn disabled, with "Update one reader first"); no release of the reader's type is uploaded (Update is drawn disabled, with "Upload a release first"); the reader's version moved since the form was drawn (refused, and it is ordered again); the reader states a version that was never uploaded, and an earlier release is ordered (the order goes back from none, the reader refuses the lower version, and the order ends not taken); the reader does not take the update within 24 hours, or takes it and its new program never reaches the server (the order ends, and the Version column says the update was not taken, with the last fault the reader reported; a program that reaches no server is put back after five minutes or three starts); the program's own version differs from the one typed (the reader puts it back and refuses that version from then on, so the corrected program is uploaded as a new version); the signature does not match, because the type's key was replaced and the reader holds the old public half (the reader refuses every update until the new public half is installed by hand); the admin deletes a release a reader runs (refused); the release is deleted (every order that names it ends, and nothing already signed is withdrawn, `../threatReview.md` section 18).
**Needs:** HW-2, HW-7, HW-15, ACC-23, INT-14, SEC-4, SEC-59, SEC-64, ADM-16.

### W-139 An admin unlocks a door or a tool by hand
**Who:** an admin who may unlock hardware, or the shop steward of the area the hardware is in. **Starts when:** a door should stand open for a while, or a machine should run with nobody signed in: a delivery, an open house, a repair.
1. The admin presses Unlock on the admin home, or Unlock in the More of the hardware's own page (HW-16).
2. The form opens in place. From the admin home it lists the doors and tools by name, one choice for each piece of hardware the admin may see. One that cannot be unlocked is drawn disabled, with a few words that say why.
3. The admin picks the door or tool and gives the time, in hours and minutes, up to the organization's limit. The form says that anyone can use it until then and that nobody is recorded. The admin may be asked to confirm it is them (W-108).
4. The server keeps the unlock on the hardware's record, with who made it, and tells the piece by a hook (HW-7). The piece reads its state and holds its latch: the door is open, or the machine is on. Its screen says Unlocked.
5. The Hardware page, the piece's page and the page of its tool or area say that it is unlocked, until when and by whom.
6. At the end the piece locks by its own clock. To end it sooner the admin presses Lock on the piece's page.

**Ends with:** a door or a tool unlocked for a set time and locked again, with one entry in the audit trail and one in the access record that say who unlocked it and until when (ACC-13). Nobody who came in, or used the machine, is on any record.
**Goes wrong:** the time is over the limit (refused); the place goes out of service meanwhile (it locks, and stays locked while that lasts, ACC-12); the piece is moved, or its key revoked (the unlock ends with that change, HW-5, HW-6); the piece loses the server (it locks at once, W-29); a session holds the same door or tool unlocked (Lock ends the admin's unlock alone, and the page says that the session still holds it, and until when, EVT-39); the hook is lost (the piece learns of the unlock at its next heartbeat, within a minute).
**Needs:** HW-16, HW-7, HW-5, HW-6, EVT-39, ACC-1, ACC-9, ACC-12, ACC-13, ADM-16, QUE-1, PRM-5, SEC-59.

### W-140 A camera at a door reads a badge
**Who:** a member, or a nonmember with a session pass, at a door with a camera; an admin and a system admin, to set it up. **Starts when:** a person holds their badge or session pass up to the camera at the door.
1. Once, a system admin installs the camera barcode reader program on the server host (HW-18). For each camera an admin adds a camera barcode reader on the Hardware page, located at the door's area, and on its page sets its settings: the camera's type, address, user and password, the door it opens and for how long, and what the camera says (HW-17).
2. The admin presses Set up. The key is shown once, and on the host the system admin runs the program's set-up and types the key and the server's address. The program checks the key with the server and keeps it (HW-4).
3. The program reads the camera's settings with that key and watches the camera. A person holds up their badge or session pass, on a phone's screen or on paper.
4. The program decodes the code and asks the access check, as a reader does (ACC-8). On a yes it unlocks the door set on the camera for its seconds, as an admin's unlock does (HW-16), and the camera says its words or plays its message. On a no nothing opens and the camera says the refusal's words.
5. The access record has the check, with the person and the door's area, and the unlock with the camera's key as who made it (ACC-13).

**Ends with:** the person through the door, recorded, and the door locked again a few seconds later by its own reader.
**Goes wrong:** the code is not current or not the person's (refused, and the camera says so); the camera cannot be reached (nothing is read, and the camera barcode reader's health says so); the door is offline or not set up (the unlock is refused, and the health says so); the server cannot be reached (nothing opens); the camera's password changes (the admin types the new one on the page, and the program reads it at once by its hook); a code shown twice in a row (asked once).
**Needs:** HW-18, HW-17, HW-16, HW-2, HW-4, HW-7, ACC-8, ACC-13, ACC-24, SEC-59, SEC-60.

### W-33 Another system asks whether a person may use something
1. Another system asks "may this person use this tool now?" with its integration key, which may make the access check (ACC-14).
2. It makes the same access check a reader makes, saying it is only asking, with a scanned credential or with the person and the tool or area. It gets the same answer and reasons (ACC-8).
3. Nothing opens, and no tool session starts, is extended or ends. The check is recorded in the access record, marked as an ask, and left out of what counts visits (ACC-13).

**Goes wrong:** the code belongs to nobody (answered and recorded as at any check).
**Needs:** ACC-13, ACC-14, ACC-24, API-7.
