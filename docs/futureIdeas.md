# Ideas held for later

Nothing in this document is planned, scheduled or counted in any phase. Each idea is written up so that the architecture leaves room for it: a choice made now that would make one of them hard to add is worth knowing before the choice is made. An id here exists only so that the idea can be referred to, and every one carries the mark Future.

## Board elections

The hackerspace votes for its board electronically today, in Wild Apricot. The member system produces the voting roll (MEM-17). Running the vote is not part of it, so once Wild Apricot is turned off an election is run by other means from that roll (question 50).

- **VOT-1 An election** (*Future*) has the seats being filled, a nomination period, a voting period and the point at which its roll is taken.
- **VOT-2 Eligibility is derived** (*Future*). Who may vote and who may stand are worked out from recorded status at the moment the roll is taken, including any requirement of continuous good standing (MEM-17). Each member of a household votes for themselves.
- **VOT-3 Nominations** (*Future*). A member is nominated, accepts, and adds a statement. Where there are no more candidates than seats, no ballot is needed and the result is declared.
- **VOT-4 One member, one ballot** (*Future*). An eligible member votes once, signed in, in the portal.
- **VOT-5 The ballot is secret** (*Future*). The system records that a member voted, and separately what was voted, with nothing that connects the two.
- **VOT-6 Told and reminded** (*Future*). Eligible members are told when voting opens, and those who have not voted are reminded. Nobody is told how anyone voted.
- **VOT-7 Two tellers** (*Future*). Results are released only after two named members who are not candidates each confirm the tally.
- **VOT-8 The record** (*Future*). The roll, the turnout, the counts and both confirmations are kept.

What the architecture keeps open for it: standing is worked out for any past date, so the roll at a past moment needs nothing new (P6, REP-2); the audit trail must be able to record that a person did something without recording what, for a declared type of record, so that "every write is audited" (P10) never forces the voter onto the ballot row; a permission must be able to require two different people before an action takes effect, which would suit a large refund as well; a reminder goes to a computed list without revealing anything else about its members (MSG-3); and a ballot page for signed-in members needs nothing beyond the portal and the API.

## Equipment booking

A member reserving time on a machine ahead of using it. Today a courtesy rule covers it: the laser is left free during a session of a class and shortly before one.

- **BKG-1 A tool can be bookable** (*Future*), with the length of a slot, how far ahead it can be booked, and how much time one person may hold.
- **BKG-2 Only someone who could use the tool can book it** (*Future*). The same access decision is asked, for the time of the booking.
- **BKG-3 A booking is honored at the reader** (*Future*). During a booked slot the tool starts for its holder. Whether anyone else is refused or only warned is a setting.
- **BKG-4 An unused booking is released** (*Future*) a set time after it starts, and bookings repeatedly left unused are handled like no-shows.
- **BKG-5 A session of a class holds the tools it uses** (*Future*) for its time, ahead of any booking.

What the architecture keeps open for it: the access decision takes a moment, so it can be asked about a future time (ACC-1); free and in use are worked out from tool sessions and never a stored switch (P6), so a booking can join the sum; the access check stays as it is, and a booking adds a reason to the answer rather than a second call (API-11); the check that refuses clashes for an area is written over spans of time with nothing in it particular to an area, so it would serve a tool (EVT-25); and the no-show policy is settings, so it can cover bookings (EVT-21).

## Billing by use

Charging a member for what they use, on top of dues: time on the laser, filament on a 3D printer. The hackerspace does not charge this way today.

- **USE-1 A tool can have a rate** (*Future*): an amount for each minute of a tool session, or for each unit of a material it consumes (a gram of filament).
- **USE-2 Use is measured, not typed in** (*Future*). Time comes from the tool session (ACC-9). A material comes from whatever ends the tool session reporting how much was used, or from a person entering a weight where nothing can measure it.
- **USE-3 A plan can include an allowance** (*Future*): so many minutes or grams in each term, before any charge.
- **USE-4 Use is added to the payer's billing** (*Future*), each line showing the tool, the time and the amount, and is collected with the member's next charge (PAY-33). The member can see it building up in the portal.
- **USE-5 A member can be told, or stopped, at a limit** (*Future*) they or the hackerspace set.

What the architecture keeps open for it: every tool session is recorded with its start and end (ACC-9); the call that ends a tool session must be able to carry measurements, a name, a number and a unit, stored even though nothing reads them yet; an invoice line is of any type with its own description (PAY-5, PAY-19); a price that depends on the plan, and an allowance, are worked out through the price rules (INT-10) and never in the code that records the tool session; and everything in a payer's billing is collected in one charge (PAY-33).

## Cameras linked to activity

The system knowing the building's cameras, so that a moment of activity on a person's record leads to the camera's recording of that moment and place. A camera system is the outside system that holds the recordings. The hackerspace has cameras that follow ONVIF, the open standard for network cameras, from two makers, Hikvision and Foscam; the models, what records them and where each points are to confirm.

- **CAM-1 The cameras** (*Future*). A camera is a record: its name and the area it watches. An area may have several.
- **CAM-2 A moment at a place leads to its recording** (*Future*). Wherever a page shows a time together with a place, the time is a link to the recording of the cameras that watch that place at that moment: a line of the audit trail, a line of the access record, a line of a person's activity, a scan at a door or a tool session on a machine (ADM-2, AUD-7, ACC-13). Where an area has several cameras, the link offers each.
- **CAM-3 The recording stays in the camera system** (*Future*). The member system holds no picture and copies none. A link is reached in one of two ways: each camera record holds the pattern of an address in the camera system, with places for the camera and the moment, and the browser opens that address under the camera system's own sign-in; or a plugin asks the camera system for the recording at that moment and the page plays it in place, as ONVIF's Profile G provides, which cameras of the hackerspace offer it being to confirm (`sources.md`).
- **CAM-4 Following a link is an act of its own** (*Future*): it has a permission of its own, and each use is recorded.

Who may look at a recording, and how long a recording is kept, are the camera system's and the hackerspace's to settle, and are not designed here.

What the architecture keeps open for it: every record of activity keeps its moment to the second, a scan's on the access record and a tool session's start and end (ACC-9, ACC-13); every access record and every tool session keeps the tool or the area the hardware was located at, and every tool belongs to an area, so a tool session has a place a camera can watch (ACC-13); every access record keeps the key that asked and with it the hardware the key belongs to (ACC-13, HW-1); each part offers its lines to one list of what a person did in time order, each line carrying its moment, its place and the key that asked, empty where not known, so a link is one more thing a line can carry (ADM-2); the camera system is reached through a plugin behind an interface and the core never names it (P3, INT-2); and nothing is stored for a link, which is worked out from a camera, a place and a moment when it is asked for (P6).

## A live connection for hardware

A connection that a piece of hardware holds open to the server, as a second and optional way to hear what the server wants of it, beside the plain call (HW-8). What it would give is little once the hook reaches hardware (HW-7), since the server's wish then reaches a piece as soon as a worker is free. It would spare hardware a port to listen on, and it would work where the server cannot call the hardware. Whether any hardware needs that is not known.

It would need the connection itself (HW-8), a process that holds the connections (OPS-39), and the rule that keeps it inside the building (SEC-66). A piece of hardware would use one way or the other and never both at once: hardware that holds a connection would do everything over it, the same operations under the same names with the same answers, and would make a plain call only while its connection is down.

What the architecture keeps open for it: what hardware is to do is kept on its record, its location, what it shows and whether it is revoked, and never sent as an order once (HW-5, HW-6, HW-9); a hardware's state is answered whole in one read, so the same answer can travel on a connection (HW-7); the one fact of when the hardware was last seen does not say how it was seen (HW-7); who may call, how often and under which audit are held in the API layer alone, so a second way in reaches an operation through that layer and never around it (P12); and hardware acts on the state it last read, whatever brought it.

## A tip for the instructor

A line on a person's review of a session of a class they attended (EVT-47) by which they can tip the instructor, and a way for that tip to reach the instructor. A tip is money that a person chooses to give the instructor.

- **FBK-5 A tip line** (*Future*). The review offers a line for a tip: an amount the person chooses, for the instructor of that session. It is paid at the checkout page like any other payment, and no card data reaches the system (PAY-2, P4). Where a session had several instructors, a tip is shared as the session says its instructors' pay is shared (INS-3).
- **FBK-6 A tip reaches the instructor** (*Future*). A tip that is paid becomes a line of what that instructor is owed, for that session (INS-4). The treasurer reviews it with the instructor's other earnings (INS-5), it is paid to them as those are (INS-6), and the instructor sees it on their own page (INS-7). A tip that is given back is a new line that says so (P7).

To settle with the treasurer before it is built: how a tip is kept in the books between the day it is paid and the day it is passed on, since it is the instructor's money and no income of the hackerspace; whether the payment company's fee comes out of it; and what is reported of it for tax (INS-8).

What the architecture keeps open for it: each person who came to a session is asked for a review by a link that opens that one review (EVT-47, SEC-32); a person can buy before any invoice or any record of them exists, and a tip would be one more type of purchase (PAY-24); every line of an invoice says what it is for, so a tip is a type of line of its own and is never counted with dues or fees (PAY-5); what an instructor is owed is lines that are only ever added, each for one instructor and one session and each saying what it was worked from (INS-4); and each instructor of a session is recorded (INS-1, EVT-11).

## Hand-over

An admin passing their device to a person, so that the person fills in their own details by their own hand (ADM-10). It is an idea to discuss, and nothing of it is designed.

The idea is this. A person turns up and their details are missing or out of date. An admin signed in on a tablet or a laptop finds the person, or starts a new record, and hands the device over. The device then shows only that person's own forms, each of them empty: contact details, the emergency contact, agreements to sign, a payment method where none is saved, paying what is owed, agreeing to texts, and joining or registering for tonight's session. Or the admin shows a code that works once and for a few minutes, and the person fills in the same forms on their own phone (ADM-11). The admin takes the device back with their own second factor, or with a PIN set for that device, sees what the person entered beside what was on file, and accepts it.

A hand-over would be a narrow sign-in session of its own, and not the admin's sign-in session with things hidden (SEC-33, API-20). Its token would reach a short fixed list of operations for that one person and show nothing that is already on file. It would never change how the person signs in, enroll a badge, assign a card or replace a saved payment method. The audit trail would record both the admin who started it and the person who typed (AUD-5).

To discuss before it is designed: which forms it carries, how the admin takes the device back, and whether what a person signs at a check-in tablet, with no admin, is the same sign-in session (HW-11, HW-12).

What the architecture keeps open for it: a token's scope is part of every permission question, so a narrower credential of a new type is new rows and no new code (PRM-11, API-24); the operation that starts a join takes a person on record as its buyer, and takes a card only in the payment company's fields (MEM-4, PAY-2); and the wording agreed to for texts, and the code that confirms a number, are in the core and tied to no one page (MSG-9).

## Plugins on both sides

Plugins supported on both sides of the system. A plugin of the server would add operations of its own. A plugin of a frontend would add pages and menu entries of its own. A plugin could have a part on each side, and the two parts would share no code and meet only at the API, as the two apps do. Nothing of it is designed.

Today a plugin is a folder of the server that connects one outside system through one of the core's interfaces, and it adds no operation and no menu entry (INT-2, INT-6). A frontend holds no plugin: it draws a plugin's page from the section types that the contract names (INT-6). The one piece of a plugin that reaches a browser is a payment plugin's checkout script, which the server gives and the frontend serves from its own host name (SEC-19).

A marketplace of third-party plugins that update by themselves is a further idea, and with it an update that changes a plugin would wait for a system admin (SEC-25).

To settle before it is designed: how a plugin's operation gets a permission key and its other catalogue values, how a plugin's operations appear in the contract, and what the rule about markup on the frontend's host name says of a page that a plugin brings.

What the architecture keeps open for it: who may call, how often, with which reauthentication and under which scope are declarations on the operation's route, held in the API layer alone, so an operation a plugin adds would pass the same layer (P12, API-10); each catalogue is a fixed list of the server's own, so a permission key, a rate limit class or a refusal code that a plugin brings would be a change to the core, which is the first thing to open; the contract is generated from the code and never written by hand (API-1), and how a plugin's operations appear in it apart from the system's own is not designed; a frontend has no way to the system but the published API (P2); each part of the reference frontend adds its own menu entry from its own place, and no one list names them all; the rule on whose markup a page on the frontend's host name may carry says the system's alone (SEC-19), and would have to say that a frontend plugin is code a system admin installs and trusts as a plugin of the server is (SEC-25); the server and a frontend are two apps that share no code; every plugin is reached through a registry and an interface and never by its name (P3); and a class's roster type is a key of a registry that code the core did not write can add to, never a fixed list, with the standard roster for a key that nobody declares (EVT-1).

## A door that waits for the instructor

A door set to unlock for a session (EVT-39) would stay locked until an instructor of that session is first let in at it by their own badge, and then stand unlocked for the rest of its set time. So a door is never unlocked with nobody there.

- **EVT-42 The door waits for its instructor** (*Future*). The unlock of a door for a session begins at the first allowed scan of one of the session's instructors at that door inside the set time (EVT-11), read from the access record and stored nowhere (P6). Until then the door asks everyone, as it does at any other time.

What the architecture keeps open for it: the one decider works out whether a door is unlocked at each read of a reader's state (ACC-1, HW-7), so a further condition changes no reader and no field.

## Signing in to the hackerspace's other services

The member system as the identity provider for the hackerspace's other services: the one place a person signs in and the one the others trust. It would follow the OpenID Connect standard, so that anything supporting the standard is connected by configuration, not by code: the wiki, the online learning site, the public website, and outside services such as the hackerspace's Google accounts. The direction is one way only: the member system vouches for a person to the wiki, to Google and to the rest, and never asks Google or anyone else to vouch for a person to it. At launch a person signs in to the member system, and to nothing else through it; the wiki, the online learning site and the hackerspace's Google accounts keep their own sign-ins.

What a member would experience: they sign in once, at the member system. When they then open the wiki and press its sign-in button, they are passed straight through without typing anything, and the same at each connected service. They are not signed in to a connected service they have not opened, and each still shows its own sign-in button.

Why it is worth doing here, and what it costs:

| For | Against |
|---|---|
| The roll becomes the one source of who is a member, everywhere. A lapsed membership closes the members-only parts of the wiki without anyone editing a list | The member system becomes something every connected service depends on to sign people in (SSO-7) |
| One password, and one place where admins need a second factor | The sign-in server is the most valuable target in the system, so it must not be home-made (SSO-10) |
| The member system already holds the sign-in page, the roll and the facts a connected service would ask about, so what is added is the protocol | Each connected service has to be set up and tested once |
| The connected services named so far support it: the wiki software through a maintained extension, and Google accounts by configuration (`sources.md`; both to confirm when connected) | Slack offers this only on its higher plans, so Slack is reached as a message channel instead (SLK-1) |

Three ways to build it, between which the choice is not made (question 51):

| Way | What it is | For | Against |
|---|---|---|---|
| A library inside the member system | The PHP League's OAuth 2 server, with a maintained OpenID Connect layer on top. Laravel's OAuth 2 server, which makes the member system's own tokens, is built on it (API-15, OPS-18) | One system to run, and half of it already runs. Fits the rule of few libraries (OPS-18) | Speaks OpenID Connect only. The layer on top is not chosen, and has to be chosen for how well it is kept up |
| SimpleSAMLphp inside the member system | An established sign-on package, built on the same library, that speaks both OpenID Connect and SAML | No connected service is left out for speaking only SAML | A larger piece of software to configure and keep updated |
| A separate identity server | A dedicated sign-on server beside the member system, such as Keycloak | Does the most: every protocol, and admin screens of its own | A second system to run, back up and keep in step with the roll. People would sign in there, and the member system would trust its answer |

What it would have to do:

- **SSO-1 The standard, not a variant** (*Future*). An OpenID Connect identity provider with a discovery document, the authorization code flow with PKCE, signed identity tokens, a user-info endpoint and published signing keys that rotate.
- **SSO-2 Connected services are registered** (*Future*) by a system admin: the connected service's name, the exact addresses it may return people to, what it is allowed to learn, and a secret shown once.
- **SSO-3 What a connected service can learn** (*Future*). Always: a stable identifier for the person that is not their record number, their name and their email. Only where granted for that connected service: whether they are a member in good standing, their plan, their roles and the certifications they hold. This is what lets the wiki keep a page for members only, or the online learning site open a class to holders of a certification.
- **SSO-4 Status follows quickly** (*Future*). Tokens are short-lived, so a connected service learns of a lapsed membership at the next refresh. A connected service that supports being told is told at once when a person is suspended or signs out everywhere.
- **SSO-5 The person can see** (*Future*) which connected services they have signed in to, and can end any of them.
- **SSO-6 The same protections as signing in here** (*Future*). Admins pass their second factor before reaching any connected service. The sign-in endpoints carry rate limits. Every sign-in to a connected service is in the audit trail.
- **SSO-7 If the member system is down, nobody can newly sign in anywhere** (*Future*). That raises what is asked of its availability (OPS-10). People already signed in to a connected service stay signed in.
- **SSO-8 Other standards** (*Future*), SAML among them, only if a connected service the hackerspace needs cannot use OpenID Connect.
- **SSO-10 Built on an established library, never written by hand** (*Future*). The protocol itself, issuing and signing tokens and the standard endpoints, comes from a widely used, maintained library or server, one of the three ways above (question 51). The member system supplies only what is its own: the sign-in page, the roll, and what each connected service may learn. Before any is connected, the result is run against the OpenID Foundation's public conformance tests.
- **SSO-11 Accounts that already exist in a connected service** (*Future*) are tied to the right person the first time that person signs in to the connected service through the member system, by an email address they have proven. An account that matches nobody is listed for a system admin and is never joined to a person by guesswork.

What the architecture keeps open for it is SSO-12 to SSO-20: one stable id for each person, signing in as one part with one boundary, a token checked in one place, the facts a connected service would be told already stated by the system, nothing at launch depending on it, the sign-in part's own pages at the server's host name, a token that carries its client and its scope, one closure for every delegated credential, and a sign-in address that belongs to one person. Which connected services would come first waits with the feature (question 44).

## Other ideas

Each is here so that it is not forgotten, and so that the design does nothing that would rule it out.

| Idea | Note |
|---|---|
| An orientation given as a video, with the ID checked in person afterwards | ONL-2, CERT-14, CERT-15 and W-128. What an area and a certification require says whether an ID check is asked before the grant, so nothing built now rules it out. |
| A starting set of certifications made when the system is installed, such as an orientation | Ordinary records that an organization renames, changes or deletes. Nothing is built into the system for one organization's way of working. |
| Selling consumables and merchandise | Stays on Square for now. |
| A daily summary to the books per payment company | QBO-8. |
| Volunteer hours and workday attendance | A workday is already a session of an event, with check-in. |
| Incident and safety reports | Would join the access record and tool sessions. |
| Maintenance schedules per tool | Tool hours are recorded. |
| A minimum of two people present for dangerous tools | Would be an access rule (INT-10). |
| A member card in the phone's wallet | A static credential only. |
| Gift memberships and gift certificates for classes | Needs the coupon work (PAY-17). |
| Youth programs with guardian accounts | Age bands and guardians are on record (AGE-1). |
| Outside groups renting the classroom, with invoicing | Private sessions hold the area (EVT-26). |
| Label printing for totes and pallets | Units and holders are known. |
| A printed or on-screen "today at the hackerspace" board | From the calendar and tool states. |
