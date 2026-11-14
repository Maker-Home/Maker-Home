# MakerHome, the Tampa Hackerspace member system: design

**Status: the build of phase 1, Foundation, is nearly complete, and phase 2, Membership and billing, is being planned (D152, section 18).** In phase 1 the fixes from the reviews of the code are joined, and so is what closes the gaps that an audit of the phase found, the arrangement for a real host among them (OPS-19). The findings of the latest review are in hand. The plan for phase 2 has been reviewed, and what it asks of this specification is written in as proposals (R161 to R200) and as questions 71 to 78. The phases are built back to back, with no release to the public between them (D183). The system is built on Laravel, both the server and the reference frontend (D161, section 17.1). This specification stays the authority: the code follows it, and a change of mind is written here before it is written in code. The API contract, `api/openapi.json`, is generated from the code and never written by hand (API-1). Two things from phase 0 are still to do and are needed before the parts that lean on them: the saved-card proof of concept and the Wild Apricot inventory (section 16). Section 20 lists the questions still open, and a section that depends on one says so. What has been decided and what this draft only proposes are listed separately in section 19. The system is named MakerHome (D143); these documents also call it "the member system".

Companion documents: `overview.md` gives the plan in brief, with every feature and everything Wild Apricot does for the hackerspace now. `workflows.md` walks every workflow step by step. `migrationPlan.md` is the order of the move off Wild Apricot. `codingStandards.md` is how the code is written. `threatReview.md` is the written threat review: what is protected, from whom, how, and what is left (MIG-30).

## 1. Purpose

Tampa Hackerspace runs its membership on Wild Apricot and wants to stop. The member system replaces it completely and adds what Wild Apricot cannot do: decide, at a door or a machine, whether the person standing there may use it.

It does six jobs:

1. **Members.** Who they are, which plan they hold, whether they are in good standing, which liability waiver they signed and whether it is still current, and which extra services (storage, for one) they pay for. With the roll come the things that depend on it: the voting roll, the member directory and members-only pages.
2. **Payments.** Dues, service fees, class fees and donations, collected through outside payment providers. The system holds tokens and never card numbers. Failed payments are common, so getting a member to fix one and following through until it is fixed is designed as carefully as taking the payment.
3. **Certifications.** Which person is signed off on which tool, how they earned it, and when it runs out.
4. **Access.** A small reader at a device or a door sends a scanned credential and gets back yes or no.
5. **Events and classes.** A public calendar where members and nonmembers register and pay, promoted on Meetup and other calendars. Members can ask for a class, and a class without a teacher can find one.
6. **Messages.** Notifications, mailing lists, email blasts and Slack, reaching each person on the channel that works for them.

Two requirements run across all six:

- **Every outside system is a drop-in part** (P3). A payment provider, a calendar, an email service, Slack or a door controller is a piece of code that meets a published PHP interface.
- **It is secure from the first operation** (P12), because registration and payment are open to the public internet.

## 2. Scope

**Built for Tampa Hackerspace, and nothing in the code says so** (D24). One organization per install. Its name, branding, addresses, plans, policies and wording are settings or data, never code, so another organization could start its own instance by configuring it (OPS-9). The code is open source, under version 3 of the GNU Affero General Public License or any later version (D181, D184). The license's text is the file `LICENSE` at the root of the repository, unaltered.

**In scope:** the six jobs above; a server with a published API; a reference web frontend with public pages, a member portal that installs on a phone, and admin screens; a member directory; members-only pages; reporting; an import from Wild Apricot, including taking over the saved cards; the specification of the access check a reader makes, and a reference reader.

**Out of scope:**
- Holding card numbers or bank details in any form.
- Double-entry accounting. The system keeps a ledger of what members owe and paid, and exports to an accounting package.
- A website builder. The public website stays where it is and links to or embeds the calendar. Members-only pages (section 12.1) are plain pages with an audience, nothing more.
- Reader hardware as a product. Any device that can make the access check works; the project supplies the API and one reference build.
- Hosting several organizations in one install (D24). A second organization means a second instance.
- Running board elections. The system produces the voting roll; the vote itself is kept in section 22, which exists only so the architecture leaves room for it.
- Signing members in to the wiki and the hackerspace's other tools (D100). It is a future feature, kept in section 5.6 so the architecture leaves room for it.

**Assumed until answered:** a few hundred members and a few thousand people on record; tens of readers; volunteers as admins (questions 4 and 5).

### 2.1 How the hackerspace runs today

Taken from the hackerspace's public website and wiki (section 21), so the design fits what already happens. Anything wrong or out of date here should be corrected before it shapes a requirement.

| Topic | Today |
|---|---|
| Organization | A volunteer-run 501(c)(3) nonprofit with a board of seven. Three adjoining units: 4931, 4933 (storage) and 4935 (the big classroom). |
| Plans | Regular at $50 a month or $500 a year. Family at $75 a month or $750 a year, covering up to three people, each with their own access card. The wiki also mentions a Supporting plan at $100 a month. All renew automatically. |
| Joining | An in-person tour first, then online paperwork, then New Member Orientation. A new member shows ID and a local address. The access card is handed over at the end of orientation. |
| Access | Members have 24/7 access with an access card, which is looked up in a database of its own. That database follows each member's status in Wild Apricot automatically. Open Make Night is free and public every Tuesday evening. Members may bring nonmembers with them, who may not use tools. |
| Classes | Two kinds. Safety sign-off classes are free to members and required before using most tools. Make & Take classes are open to everyone, with a member discount. Some classes are members only. Seats are limited. |
| Certifications | "Signed off" on a tool after its class. At least one chain exists: the second laser cutter requires the first laser's sign-off plus an online course with a quiz. |
| No-shows | A written policy: cancel at least 24 hours ahead; a late arrival counts as a no-show unless the instructor accepts it; the first no-show is a warning, then $10, $20, $30 and rising; an unpaid fee blocks new registrations; appeals go to the board within 7 days; fees go to the instructor of the missed class. |
| Instructors | Mostly volunteers. They take attendance by scanning QR codes in the Wild Apricot admin app. |
| Storage | 27-gallon totes at $5 a month, billed yearly, and pallets at $30 a month, paid through a Square store. Nothing ties a paid tote to its holder's standing. Supporting members, shop stewards and instructors get totes free. |
| Events | Classes and events are hosted on the membership site. Meetup promotes the free and public ones and sends people to the site to register. The Meetup group is on Meetup's standard organizer plan. The big classroom is also booked for private events. |
| Closures | For storms the board decides; classes are canceled and the closure is announced by email, Slack and social media. |
| Board elections | Contested seats are voted on electronically, in Wild Apricot. Standing for the board needs six consecutive months in good standing. Two members validate and tally. |
| Payments | Wild Apricot charges members' saved cards through an AffiniPay account that the hackerspace itself owns. Some legacy members still pay through PayPal subscriptions, which PayPal charges on its own schedule. PayPal notifies a small legacy program of each event, and the program tries to record each payment in Wild Apricot: it finds the member by a PayPal subscription value held on their Wild Apricot record, and falls back to their email address. Dues are in Wild Apricot and storage is in Square, so following up on what a member owes means looking in two places. |
| Sales tax | Wild Apricot can add up to two taxes, at rates an admin types in, to membership, event, store and manual invoices, and never to donations. Whether the hackerspace has any switched on today is not known. The account inventory reports it (MIG-40). |
| Systems in use | Wild Apricot (membership, joining, events, invoices, email blasts, board election voting, the member directory, members-only pages, the member and admin phone apps), AffiniPay (the payment company behind Wild Apricot's charges), Square (store, storage fees, donations), PayPal (legacy members' subscriptions) with its small legacy program, QuickBooks Online (the books), Meetup, Slack (the main member channel), an online course site (Moodle), a wiki, shared drives for release forms and manuals, and text messages to people who opted in. |

## 3. Principles

These settle most design arguments before they start. Each has a number so a review can cite it.

- **P1. API first.** Every capability is an operation of the API before it is a screen. The API contract, the one document that describes every operation, is published and complete. It is generated from the code and never written by hand (D153).
- **P2. The frontend has no privileges.** The reference frontend talks only to the published API. It has no database access and no private endpoint. Anything it does, a phone app, a kiosk or a member's script can do with the right credential.
- **P3. Outside systems sit behind interfaces.** The core knows capabilities (`paymentProvider`, `messageTransport`), never products. A provider is a self-contained directory that can be added, replaced or removed without touching the core.
- **P4. No card data.** Card numbers are typed into the payment provider's own fields. The system keeps the provider's token and display hints only.
- **P5. One decider.** Each decision has one piece of code that makes it. `accessDecision` decides access; the billing schedule decides when to charge. Everything else carries the answer out.
- **P6. Derived, not stored.** Standing, whether a certification or a waiver is current, whether a seat is free and whether something needs attention are computed from recorded facts when asked. No scheduled job keeps a status column up to date, so nothing is ever wrong until a job catches up.
- **P7. The ledger is the record.** Money rows are never edited or deleted. A correction is a new row.
- **P8. Integrations never break the operation.** A change is committed first; announcing it to providers and outside systems happens afterwards and can be retried. A slow or failed integration never slows or fails what a person is doing. The payment call that is itself the operation is the one exception. A charge is proposed to be ordered first and carried out by a worker, which would leave that exception unused but for beginning a checkout (PAY-16, R161, question 71).
- **P9. The building keeps working.** A reader always gives the person in front of it an answer and a reason. What each door and device does when the network is down is a setting made on purpose, never an accident.
- **P10. Everything is audited.** Every write records who, when, what changed and through which credential.
- **P11. A person can always see why.** A refusal, at a reader or on a screen, says what is missing and what to do about it.
- **P12. Secure from the first operation.** The public side faces the open internet and takes payments from strangers. Every operation states who may call it and how often before it can exist. Rate limiting, input checking and audit are part of the layer every request passes through, never something added afterwards.
- **P13. Nothing depends on one volunteer.** Work that needs a person goes to a role and sits in a queue until the fact behind it changes. It is never a message to one named person that can be missed.
- **P14. The hackerspace owns its business.** When a renewal is due, what is owed, who is in good standing and what happens when a payment fails are all decided here. An outside system carries out one action when told: take this payment, send this message, publish this event. None of them holds a schedule, a rule or a status that the hackerspace runs on. So any of them can be replaced, and a member can be moved from one payment system to another, without the business noticing.

## 4. Vocabulary

One name per thing, used the same way in documents, screens, the API and code.

| Word | Meaning |
|---|---|
| **MakerHome** | The name of the system these documents specify (D143). They also call it the member system. |
| **person** | Any human the system knows: member, nonmember, instructor, admin. One record per human. |
| **member** | A person who holds a membership. |
| **nonmember** | A person with no membership: someone taking a class, a visitor, someone a member has brought along. Never called a guest. |
| **admin** | A member who holds one or more roles that grant permissions: board members, shop stewards, instructors and the other volunteers who run things, a helper given a role for one event included. Every admin signs in with a second factor (SEC-2). There is no paid staff, and everyone else is a member. The **system admin** is the role that looks after the system itself. |
| **permission** | One named thing a person or a key may do. Every API operation requires one. |
| **role** | A named set of permissions given to an admin: treasurer, shop steward. |
| **level** | How much of an area a role may do: view, work or manage. |
| **shop steward** | The volunteer responsible for a shop area and its devices. |
| **household** | Persons whose memberships are paid together by one payer, as on a Family plan. |
| **age band** | The range of ages a person falls in, worked out from their date of birth (AGE-2). Each device, area and course says what a band may do there. |
| **guardian** | The adult on record for a person under 18. They sign the waiver for them, and their presence is what a "with a guardian" line asks for. |
| **child** | The person under 18 whom a guardian answers for. The word names the tie to the guardian and not an age band, and no other word is used for it. |
| **payer** | The person whose payment method is charged. Usually the member; on a Family plan, one of them. |
| **account** | Everything one payer pays for, seen together: memberships, services, the payment method, what is owed. |
| **plan** | A kind of membership: its price, term and what it grants. |
| **membership** | One person's holding of a plan over time. |
| **standing** | Where a membership stands right now, from pending to ended (MEM-6). Always derived (P6). |
| **agreement** | A document a person must sign: the liability waiver, the member agreement. Versioned. A person is **current** in one when they have signed any version of it and, where it is set to expire, the signature has not run out (AGR-3). |
| **service** | An extra a member pays for on top of their plan: a storage tote, a pallet. It has its own price and term and can expire. |
| **unit** | One numbered thing a service hands out: tote 14, pallet 3. |
| **certification** | A named approval: "Laser cutter". The one record that a person has completed something and is still current in it. A person **holds** it. On the floor people say they are "signed off" on a tool; that means holding its certification. |
| **renewal** | Extending something for another period: a membership or a service by its next payment, a certification by its refresher. |
| **device** | A physical machine or tool that access is controlled to: a laser cutter, a table saw. |
| **area** | A room, door or zone that access is controlled to. |
| **room** | A place an event happens in. A room can also be an area. |
| **reader** | The small controller at a device or area that scans a credential and asks the server. To the API it is an integration like any other (section 5.3). |
| **credential** | What a person presents to a reader: the rotating badge, an access card, a printed code, a class pass. The word is also used for what a caller presents to the API: a token or an integration key (section 5.3). |
| **badge** | The rotating code shown on a member's phone. |
| **enrollment** | One phone's registered badge key. A person can have several. |
| **session** | One person's use of a device, from badging on to the end. |
| **event** | Anything posted on the calendar. The hackerspace posts classes and general events (Open Make Night, a meetup, a workday), and both are events here. |
| **course** | The reusable definition of a class: what it teaches, what it requires, what certification it grants. |
| **class** | An event that teaches a course. It can require certifications and can grant one. |
| **instructor** | A person recorded as teaching a class. A class has one or several. |
| **registration** | One person's seat at an event. |
| **pass** | The QR code in a registration's confirmation. It checks the person in and, where the class is set to, lets them through named doors and onto named devices for a limited time on the day. |
| **check-in** | Recording that a registered person arrived. |
| **no-show** | A registration whose person neither canceled in time nor was checked in. |
| **class request** | A person's ask for a course to be scheduled. |
| **closure** | A period the board declares the hackerspace closed, as for a storm. |
| **provider** | A drop-in implementation of a capability interface: the PayPal payment provider, the Amazon SES message transport, the Slack message transport. The word alone always means this. Laravel has classes it calls by the same word, which wire up a part of an application: one of those is always called a **service provider**. |
| **legacy subscription** | A recurring payment that a member set up at a payment provider before this system, and that the provider runs itself. Recorded, never made (section 8.8). |
| **capability** | A kind of integration, defined by one PHP interface. |
| **hook** | A named announcement that something happened (`membership.lapsed`). Never called an "event", which means the calendar. |
| **webhook** | A hook delivered to an outside URL, or a call an outside system makes to us. |
| **database migration** | One change to the structure of the database, written the way Laravel writes them (OPS-11). It is called this in full wherever it could be mistaken for the migration, which always means the move off Wild Apricot (`migrationPlan.md`). |
| **rule** | A provider's typed say inside a decision, such as an extra access rule. |
| **notification** | A message the system sends by itself because something happened, to the person concerned or to a role. |
| **mailing list** | A named set of recipients, either computed from the roll or subscribed to. |
| **blast** | One message a person writes and sends to one or more mailing lists. |
| **recovery case** | The open record of one failed renewal, from the first failure until it is paid or the membership ends. |
| **queue** | A list of things that need a person, shown to the role that handles them. The word alone always means this (D111). The technical lines the server works through are the **job queue** and the **webhook queue**, never "the queue". |
| **directory** | The list of members who chose to be listed, visible to other members. |
| **page** | A piece of written content with an audience: everyone, members, a role. |
| **sign-in session** | One browser signed in as one person, from the sign-in until it ends (SEC-21). Never called a session alone, which means a person's use of a device. |
| **token** | The signed value that stands for a signed-in person at the API (API-15). A **personal token** is one a member makes for their own scripts. |
| **integration key** | A named credential for something that is not a person: a script, an outside system, a reader, a frontend. Also called a key. |
| **client** | A frontend or an app that a system admin has registered to send people to the sign-in pages and to receive their tokens (API-14). |
| **scope** | The named list of operations a token is good for, where that is less than its person may do (API-24). |
| **second factor** | A second proof at sign-in: a code from an authenticator app, or a passkey or security key (SEC-2). |
| **fresh proof** | A person proving again who they are at the moment of an action (SEC-59). |
| **the building's own network** | The list of network ranges that the hackerspace sets as its own (SEC-60). Being on it grants nothing. |
| **identity provider** | The system that others trust to say who a person is and whether they are a member. Also called a single sign-on provider. What the member system would be for the hackerspace's other tools, once that future feature is built (section 5.6). |
| **connected tool** | Another system or outside service (the wiki, the course site, the hackerspace's Google accounts) that would let people sign in through the member system. A future feature (section 5.6). |
| **hand-over** | An admin passing their device to a person so that person can fill in their own details. |
| **reference frontend** | The example PHP web application: public pages, portal and admin screens. It is the first-party example of a client, and not the only one the API is built for (D169). |
| **portal** | The member-facing part of the reference frontend. |

## 5. Architecture

### 5.1 Components

```
 Visitors          Members             Admins         Readers at doors     Other clients
 (public)       (phone, desktop)                       and devices        (scripts, kiosks)
    |                 |                  |                  |                   |
    v                 v                  v                  |                   |
 +----------------------------------------------+           |                   |
 |  Reference frontend (Laravel, Blade)         |           |                   |
 |  public pages | member portal | admin screens|           |                   |
 +----------------------+-----------------------+           |                   |
                        |  HTTPS, JSON                      |                   |
                        v                                   v                   v
 +---------------------------------------------------------------------------------+
 |  Sign-in pages    served by the server: the one place a password is typed       |
 |  API  /api/v1     the only way in: permission, rate limit, input check, audit   |
 +---------------------------------------------------------------------------------+
 |  Core: people, memberships, services, ledger, certifications, access decision,  |
 |        events, notifications, mailing lists, reports                            |
 |  Provider registry | Hooks (outbox) | Rules | Jobs and scheduler | Audit        |
 +------+---------------+----------------+----------------+----------------+-------+
        |               |                |                |                |
  paymentProvider  messageTransport   eventPublisher    accessController  importSource ...
    PayPal           Amazon SES         Google Calendar   (door systems)    Wild Apricot
    AffiniPay        Slack, text        Slack channel
    Square                              social media
```

Both parts are built on Laravel (D161, section 17.1). The **server** is the API, the sign-in pages, the core, the provider registry, a job queue with workers and the database. It is a Laravel application that serves the API, the sign-in pages and the published contract's documentation page (API-9), and no other page. It runs inside the building (D84). The **reference frontend** is a second, thin Laravel application that can run on the same machine or a different one. Its pages are Blade templates, which are Laravel's page templates, styled with the Tabler kit, which is built on Bootstrap (section 5.4). The two are separate applications in separate folders of one repository (D113). They share no code. The frontend's API client is generated from the contract (API-1), as any other client's can be. The frontend, the sign-in pages and the API are all open to the internet from the first day, and people outside come in through a Cloudflare tunnel (D104, D120, section 15.9). **Readers** and every other client talk to the same API, each with a credential from section 5.3.

### 5.2 The API

The API has to serve two very different callers well, and it is designed from both ends.

| | The simplest caller | The most demanding caller |
|---|---|---|
| Who | A small device at a door or a machine, holding an ordinary integration key | An outside service that trusts the member system to say who a person is |
| What it sends | One scanned credential: the number from a barcode, a card, or the badge on a phone | A person arriving to sign in |
| What it needs back | One answer: may this person use this device, true or false | Proof of who the person is, and what they are entitled to |
| How much of the API it must implement | One request | A published standard, so nothing is written specially for it |
| Where | Section 10.4 | Section 5.6, a future feature (D100) |

Everything else in the API sits between these two. If either end stops being easy, the design has gone wrong.

- **API-1 The contract is generated from the code, and it is exact** (D153, D171). Many different clients are to connect, and the reference frontend is only the first-party example (D169). The contract is what every one of them builds against, so it says exactly what the code does. The API is implemented in PHP, and each fact about an operation is declared once, in code (D171, R49). Every field and every type in the contract is one the code declares. Nothing in it is guessed, or worked out by a tool that reads the code. The operation's route, in an ordinary Laravel route file, gives its method and path, names its controller and carries what API-10 asks of it. Its request and its answer are typed classes, and a field of a person carries its visibility class there (SEC-10). The API contract is one OpenAPI 3.1 document in the repository, `api/openapi.json`. The project's own generator, run by the command line tool, writes it from the routes and those classes, and then writes the reference frontend's client from it (OPS-14, R45). Any other client can be generated from the same file with standard tools. Neither file is written or edited by hand. A change that would break an existing client is caught by the check of API-2. The contract is written as JSON and not as YAML: PHP reads and writes JSON by itself, so nothing reads or writes YAML and no library is added (OPS-18). A test fails when a committed file differs from what the command would write, and tests check each operation's answers against what it declares.
- **API-2 Versioned.** Paths start `/api/v1`. Within a version the API only grows; a breaking change is a new version, and the old one keeps working for an announced period: twelve months after its replacement is announced, which the contract's description states (R123). A check holds the code to that (D171). It compares the generated contract with the last released one and fails on a change that would break an existing client: an operation or a field removed or renamed, a type changed, an input made required that was not, a value removed from a list of allowed values, or a permission, a scope or a fresh proof made stricter. The last released contract is a committed file, `api/openapi.released.json`. It is written only when a release is made, by a command that is run when the project lead asks, `mh api release` (OPS-14). Until the first release there is nothing to compare with. A breaking change is made only as a new version of the API.
- **API-3 One error shape.** Every refusal carries a stable `code`, a `message` for the person, a `devMessage` for the developer and, for a form, the fields at fault. A `devMessage` goes to every caller, so it never says whether another record exists and never carries a query, a path or a secret. A refusal has this shape whatever HTTP status it carries. The statuses it can carry include 413 for a request that is too large, 500 for a fault in the server and 503 for a server that cannot answer for the moment. Which status fits which refusal is in `codingStandards.md`, API.
- **API-4 Safe to retry.** Any call that moves money, creates a registration or sends a message accepts an idempotency key and answers a repeat with the first result. A repeat that has a kept answer is answered with it before a fresh proof is asked for, so a repeat of a call that asked for a proof each time is answered and not refused (SEC-59, R64).
- **API-5 Lists** are paged by cursor and can be filtered and sorted on declared fields, and only on fields the caller may see (SEC-10).
- **API-6 Formats.** JSON. Times in UTC. Money as an integer count of minor units with a currency code.
- **API-7 The kinds of caller,** and the credential of each, are section 5.3.
- **API-8 Nothing private.** The reference frontend uses only what is published (P2): the operations in the contract, and the two addresses of the OAuth 2 standard at which any client gets a person's token and renews it (API-14). Those two addresses are not operations. They follow the standard's names and not this API's style, and the contract names them in its security definition (D167). The sign-in pages are pages of the server and not operations either (API-13).
- **API-9 Published.** The contract is served by the server with readable documentation, so a member writing a script or a volunteer building a reader has everything in one place.
- **API-10 Permission, rate limit, proof and scope declared.** Each operation declares in its code (API-1) who may call it, its rate limit class, whether it asks for a fresh proof, and which scopes of token include it (SEC-1, SEC-7, SEC-59, API-24). The four are declared on the operation's route, as route middleware (R49). The middleware that states one is the middleware that enforces it, so all four are enforced by the API layer before the operation's own code runs. A test walks every route of the API and fails one that lacks any of the four, or that names a value its catalogue does not hold. The system's catalogues are in code, each an enum with one home (D153): the permission keys, the rate limit classes, the scopes, the visibility classes (SEC-10), the names of hooks as the API carries them, the queue keys and the refusal codes. The generated contract carries a copy of each. The catalogue of permission keys gives each key its marks: whether holding it reads personal data (PRM-12), and whether it is for a person only (PRM-14). Phase 2 adds two more: whether a person holds the permission by being in good standing, as for searching the directory (DIR-2), and whether a holding of it may be limited to one record, as sending may be limited to one mailing list (PRM-5, MSG-7). A client then reads from the contract why a caller holds a permission and how far it reaches (R190). A limit counted by target (SEC-7) has no declaration yet: in phase 1 those limits are on the sign-in pages alone, which are not operations, and the name `x-rateLimitTarget` is held for phase 2 (R47).
- **API-11 The simplest call stays simple.** A device gets its answer with one request carrying one credential, and can act on a single true or false without implementing anything else in the API (ACC-8). No later feature may add a required step, a required field or a second request to that call.
- **API-12 Withdrawn** (D104). It had each operation declare whether a request from outside the building could reach it.

### 5.3 Signing in and API credentials

Every request to the API is public or carries a credential. This section says, for each kind of caller, what the credential is, how it is obtained, where it lives, how long it lasts and how it ends. The security definitions in the API contract are the credentials of this section. How each is protected (the second factor, passwords, how long a sign-in lasts, which actions ask for proof again) is section 15.3.

| Caller | Credential | Can reach |
|---|---|---|
| **Public** | None. Rate-limited | The calendar, event pages, plans, the public feeds, starting a registration or a membership, donating, mailing list sign-up, asking for a class |
| **Person** | A token, issued after the person signs in on the server's own sign-in pages (API-13 to API-16) | What the person's roles allow. A member reaches their own records, and another person's only through a relationship on record (PRM-15) |
| **Person, with less** | A token with a narrower scope: a personal token, a single-purpose link's, a hand-over's, a check-in tablet's (API-18 to API-21, API-24). The private calendar feed is the smallest of these (API-23) | Only the operations the scope names |
| **Integration** | A named key (API-22): a script, an outside system, a reader, the card system, or a frontend speaking for itself (API-17) | Only the permissions it was given, on the devices and areas it was limited to |
| **A provider calling in** | The provider's signature on the call, or proof by asking the provider back (SEC-26) | The one address that provider was given (INT-9) |

A reader is not a kind of its own. It is an integration whose key has one fixed shape (ACC-24). A class pass is a credential shown to a reader, never to the API (section 11.7).

A call to the API uses three headers of the system's own, and their names are fixed (R37). An integration key is sent in `MH-Integration-Key` (API-22). A frontend states the address of the person it is calling for in `MH-Caller-Address` (API-17). Every answer carries the id of its request in `MH-Request-Id` (LOG-2).

Sign-in at launch is by email address, with a password or a one-time link sent by email (D110). Every admin also gives a second factor, a code from an authenticator app or a passkey or security key, and a member may turn one on (D117, D123, SEC-2). Signing in with a passkey in place of a password comes after launch. Signing in here with a Google or other outside account is not wanted (D37).

- **API-13 People prove who they are only on the server's own sign-in pages** (D121). The sign-in part of the server (SSO-13) serves the pages where a person types a password, opens an emailed sign-in link, gives a second factor, resets a password, claims a record (MIG-4), sets up or removes a second factor, or gives a fresh proof (SEC-59). A sign-in is also set up there for the first time: from a link sent to the address a person gave when joining (MEM-4), or from the one-time link the command line tool gives for a system admin it has just made (OPS-31). Nothing else does: no frontend or app shows a field for a password or a second factor, and no API operation accepts one. The pages are served at the server's host name, beside the API (SEC-19). That name is set when the system is installed and not changed afterwards (SSO-17). What that name is, is question 57. The pages are the member system's own. They are built on Laravel's session, password hashing, rate limiter and forgery check, and Laravel's own packages check the second factor inside them (D170, OPS-18). The rules of section 15.3 are what they must do. A client sends a person to one of three addresses on that host name. To sign in, it is the authorization address of the OAuth 2 standard, `/oauth/authorize` (API-14), which shows the sign-in pages at `/signIn` to a browser that is not signed in. The second is `/signIn/security`, where a signed-in person changes their own password, second factor or sign-in address (R37). The third is `/signIn/secondFactor/again`, where a signed-in person whose role's powers are not live gives their second factor again and is sent back to the client (SEC-21, R127). The address where a fresh proof is given is not one of these: the operation that asks for the proof answers it (API-14).
- **API-14 A client gets a person's token by exchanging a one-time code** (D121, D167). A client is a frontend or an app that a system admin has registered, with its name and the exact addresses it may send people back to. It is given a client secret when it is registered, which is shown once. A system admin registers a client, changes one and removes one through operations of the API, each with a fresh proof (SEC-59). A client can also be registered from the server's command line (OPS-31). That is how the first client comes to exist, because a person's token is issued only through a registered client, so no operation can register the first (D185). The reference frontend is the one client at launch. The exchange is the authorization code flow of the OAuth 2 standard, with PKCE (RFC 6749, RFC 7636). It is made by Laravel's OAuth 2 server and not written by hand (OPS-18). Its two addresses and the names it uses are the standard's and not this API's style, so that any client can use an ordinary library for it:
  1. The client makes a random secret, keeps it, and sends the person's browser to the authorization address, `/oauth/authorize`, with the standard's values: `response_type`, always `code`; `client_id`, its own id; `redirect_uri`, the address to return to; `code_challenge`, a one-way fingerprint of the secret, and `code_challenge_method`, always `S256`; `state`, a random value that ties the answer to this request; and `scope` (API-24).
  2. A browser that is not signed in at the server is shown the sign-in pages (API-13), and the person signs in there. A browser that is already signed in is not asked again. The person is not asked to approve the client, because a system admin registered it. Asking for a person's consent comes with members' apps (APP-4).
  3. The server sends the browser back to the client's registered address with a one-time code and the same `state`. The code works once, within ten minutes, and only for that client and that secret. The ten minutes are the library's and are not a setting (R53).
  4. The client calls the token address, `/oauth/token`, with the code, the secret and its client secret. It gets back the person's token and a renewal value. The token address is not an operation of the API. It takes a form and not JSON, a refusal there has the standard's shape and not the one of API-3, and it carries the rate limit of the sign-in class (SEC-7). A caller over that limit is answered in the same shape, with the error `slow_down` and when to try again (R69). A frontend also presents its key there and states the browser's address, so that the limit is counted for each browser and not for the frontend as a whole (API-17, R109). The token address checks the credential first, and makes no check of the browser's address before it. Its count is a count of its own, kept apart from the count of the sign-in pages, and a call is taken back off it when tokens are issued. So an address that is over the pages' count still exchanges a code and renews, and nobody at a shared address can stop sign-in or renewal for the others there (SEC-63, R203).

  A return address is an `https` address with no fragment and no user part. It is compared exactly: an address that is not registered exactly is refused. One whose host is a loopback IP address is not accepted, because the standard has such an address matched whatever its port; a host name is compared like any other. That one rule holds where a client is registered or changed and at the authorization address (R62). Every client uses PKCE: a request to the authorization address that carries no fingerprint of a secret, or one not made with SHA-256, is refused. A code counts as used only when tokens were issued for it. The claim on the code and the issuing are one transaction, and a failure of any kind undoes both, so the client can present the code again (R60). A code presented again after tokens were issued for it is refused, and the sign-in session it came from is ended. That end is written apart from the refused call, so it stays. A fresh proof (SEC-59) is asked for through an operation of the published API: the client names the operation and the record, and is answered with the address on the sign-in pages to send the person to (R37).
- **API-15 What a token is** (D167). A signed value, made and checked by Laravel's OAuth 2 server (OPS-18). The server signs each token with the private half of a key pair of its own and checks it with the public half (SEC-4, SEC-64). It is not a random value that the server looks up by a fingerprint. The server still keeps a record of each token: its id, the client it was issued to, its scope (API-24), when it was issued, when it ends and whether it has been revoked. The subject a token names is its sign-in session, by that session's id, and never the person (SSO-12, R54). The sign-in session holds the person, when and how each factor was last proven (a password, an emailed link, an authenticator code, a passkey or security key), and the fresh proofs given (SEC-59). Every call checks the signature, the token's record and its sign-in session, so a token that was revoked, or whose session has ended, is refused at the next call although its signature is still good. The one check of SSO-14 returns all of it, and how long ago a factor was proven (SEC-21, SEC-59) is read from it. A token lasts a short set time, a setting. The client renews it at the token address with the renewal value, which is the standard's refresh token (API-14). Each renewal gives a new token and a new renewal value and revokes the old ones. A renewal value counts as used only when tokens were issued for it, by the rule of a one-time code (API-14, R60). An old renewal value presented again after that ends the whole sign-in session, because it means the value was copied. A renewal value lasts as long as a sign-in session may sit idle (SEC-21), so a session that is used stays alive. A token ends when it runs out, when it is revoked, when its sign-in session ends (SEC-21), or when the person is suspended (MEM-10).
- **API-16 Where a person's token lives, and what a browser holds.** The token and its renewal value are held by the client that made the exchange, on a server. The reference frontend keeps them in its session store (SEC-19) and gives the browser only a cookie that names the entry. A browser never receives a person's token, and the API never accepts a cookie as a credential. So a browser holds two cookies, one from the frontend and one from the sign-in pages, each unreadable by scripts and set for its exact host (SEC-18). A phone with the badge also holds the badge key, and the name and standing that are shown offline (section 10.3, POR-3). A browser calls the API itself only for public operations, with no credential (EVT-16). Everything a signed-in person does goes from the browser to the frontend, and from the frontend to the API. A client that runs wholly in a browser or on a phone, and so would hold a token there, is not registered at launch: it comes with members' apps (section 5.7).
- **API-17 A frontend is a caller too, with a key of its own.** Each deployment of a frontend holds two credentials of its own, beside the tokens of the people signed in through it. The first is its client secret. A frontend is a registered client (API-14), and it shows that secret at the token address and nowhere else. The second is a named integration key that holds exactly one permission: stating the address of the person it is calling for. It presents the key on every call to the API: alone for a public operation, and beside the person's token for a signed-in one. It presents the key at the token address too, beside its client secret, and states the browser's address there. The limit at the token address is then counted by that address, as a limit by source is everywhere else, so one browser cannot spend what every person signed in through that frontend shares. A client that states no address is counted by its own (R109). What that count is kept apart from, and when a call is taken back off it, is API-14 (R203). The API believes a stated address from such a key and from nothing else (SEC-54), and records which key vouched for it. The key reads no record and opens nothing by itself: without a person's token it reaches only what the public can. A system admin makes it, like any key (API-22). The first frontend's key cannot be made that way: a frontend makes no call without its key, so there is no screen yet to make one on. It is made on the server's command line, as the first client is: `mh client add` takes an option that also makes the frontend's key, and prints it once with the client's id and its secret (OPS-31). This is proposed, and it is asked (R111, question 70). With that option the client is a frontend. So beside each return address given, the command also registers the address on the same host that the frontend's fresh proof comes back to, because a fresh proof is refused for an address the client did not register (SEC-59). Whoever holds the key states callers' addresses that the API believes. So where a registered client or a working frontend's key already has the name, the command says so and asks on a terminal whether to make another, and off a terminal it refuses (R223). Both credentials live in that frontend's environment, never in a browser, and the server keeps only a fingerprint of each. The client secret is long and random, so it is kept and compared as a key's secret is, and never under the slow hash that a password gets (SEC-20): a slow check would add nothing, and could be used to tire the server. The key lasts until it is replaced, and is revoked in one step. The client secret lasts as long as the client is registered.
- **API-18 A personal token** (D128). From launch a member can make a token for their own scripts. It reads that member's own records and the public calendar, and acts for the member: registering for an event, canceling a registration, updating their own details. It moves no money: its scope includes no operation that orders a charge, pays an invoice, takes a paid service or changes a plan. Each of those would spend the member's saved method with the member not there, and a script that was copied would spend it too (SEC-11, R174). Its scope is fixed. It carries none of the person's roles, it cannot enroll a badge, and it can do nothing that asks for a fresh proof (SEC-59), which needs the person present: changing the sign-in address, changing the payment method, downloading all their data, viewing a stored identity document. The member makes it while signed in, and making one asks for a fresh proof each time (SEC-59, D188). The proof is the signed-in person's, so a personal token can never make another. The member sees the token once and keeps it wherever their script runs. It is a signed token like any other and is sent the same way (API-15). Where another token names its sign-in session, a personal token names a record of its own of the same kind, which no browser holds and where no factor is ever proven. It carries an end, set from a setting when it is made (R52). It lasts until then or until the member revokes it, which they can do at any time (POR-16), and when it has ended the member makes a new one. The command that signs everyone out ends it too (SEC-29). A change of password does not, and neither does the member signing out everywhere (SEC-21, D177). It does not work while the person is suspended. It is limited as a source of its own (SEC-7), and everything it does is recorded as done with that token (AUD-1).
- **API-19 A single-purpose link** (SEC-32). The credential is a secret in the link's address, sent by the system to one person, and it lives wherever that message does: a mailbox, a text, a Slack direct message. On arrival the frontend exchanges it for a token whose scope is that link's one thing, and the secret leaves the address. The exchange is an operation of the API, and not the token address of API-14. The token is a signed token like any other (API-15). It names a record of its own of the sign-in-session kind, as a personal token does (API-18), and no factor is ever proven there. That record holds the person the link was sent to. Where the link went to an address that belongs to no person on record, it holds the address and no person (R56). The server keeps the secret's fingerprint. How long each kind lasts, and whether it works once, is the table in SEC-32. The links by which a person signs in, resets a password or claims a record carry the same kind of secret and lead to the sign-in pages (API-13).
- **API-20 A hand-over** (SEC-33, ADM-10). The credential is a token whose scope is the hand-over's fixed list, for one person. A signed-in volunteer with the permission starts it. An operation of the API issues the token. It is a signed token like any other (API-15), and it names a record of its own of the sign-in-session kind, as a personal token does (API-18, R56). It lives on the device that was handed over, which holds nothing else meanwhile, or on the person's own phone, opened by a one-time code (ADM-11). It ends when the person presses Done or after a short time idle.
- **API-21 A check-in tablet** (ADM-7). The credential is a token whose scope is one event's check-in and waiver operations. An admin, or an instructor of that event, makes it while signed in. An operation of the API issues it. It is a signed token like any other (API-15), and it names a record of its own of the sign-in-session kind, as a personal token does (API-18, R56). It lives on the tablet, which does not hold its maker's own sign-in. It ends when the event's window ends or when its maker ends it, and it is listed among its maker's sign-in sessions.
- **API-22 An integration key.** A named key for something that is not a person. A system admin makes it, with a fresh proof (SEC-59), and a reader's key is also made by the shop steward of its shop (ACC-7). It is given permissions from the catalogue and, where wanted, limited to chosen devices and areas, within the rules of PRM-12: never more than its maker holds, and never a permission that is for a person only (PRM-14). It is at least 128 random bits with a fixed, recognizable prefix and a short public id, so that a key pasted somewhere public can be found by a search, and a key can be named in a list or a log without being shown. It is shown once, and the server keeps a hash. It has no end date unless it reads personal data (PRM-12), and it is disabled or replaced in one step. Its end is set when it is made and is not changed afterwards: a key that needs another end is a new key, as a key with other permissions is (R131). Limiting a key to devices and areas is built with devices and areas (section 18). What a key is for, a frontend's key or a general one, follows from the permissions it holds and is not kept apart (P6). How a key stands is worked out the same way, and its answer gives it: whether it is working, ended or revoked; the permissions it holds at this moment (PRM-12); whether it has outlived its maker, which it has where the maker is suspended or no longer holds every permission the key was given; and whether it reads personal data. A screen shows these and decides none of them (P5, R130). It works from anywhere (D105), except a reader's key and the card system's key, which work only from the building's own network (SEC-60, D115). Its health is INT-14, and unusual use of it alerts (SEC-28).
- **API-23 The private calendar feed** (EVT-14). A calendar application cannot sign in, so a person's private feed is a secret address, which the person takes from the portal and gives to their calendar. The secret is long and random, the server keeps its fingerprint, and it lasts until the person replaces it, which they can do at any time. The feed shows titles and times and nothing else.
- **API-24 One scope model.** A token that may do less than its person carries a scope: a named list of operations, fixed in code, and each operation declares which scopes include it (API-10). A scope is a scope of the OAuth 2 standard (D167). It is carried in the token and kept on the token's record with its client (API-15). A client asks for a scope by name at the authorization address (API-14). At launch one scope is asked for there: everything the person may do. Every other scope is given by the operation that issues its token and is never asked for there (API-18 to API-21, R56). The scopes at launch are: everything the person may do, which is what the reference frontend's tokens carry; the personal token's (API-18); one for each kind of single-purpose link (SEC-32); the hand-over's (SEC-33); and the check-in tablet's (ADM-7). The one answer of PRM-11 takes the token's scope together with the person's roles. A scope that an app asks for (APP-5) would be one more row.

Where this meets the future sign-in for other tools (section 5.6): the sign-in pages, their host name and their own browser session are what a connected tool would be passed through. The exchange is already the OAuth 2 standard's, made by an established library (D167), and that library is the base of the first of the three ways section 5.6 lists. Sign-in for other tools still needs the OpenID Connect layer on top of it, which is not chosen, and each tool connected (SSO-10). When that feature is built, no operation and no frontend changes its part (SSO-13, SSO-14, SSO-17 to SSO-20). Until then nothing here claims to be OpenID Connect, and nothing outside the member system signs in through it (D100).

### 5.4 The reference frontend

One thin Laravel application with three faces, all built on the published API (D161). It has no database (P2): it reaches the API through its generated client (API-1), and its pages are Blade templates. None of the faces shows a sign-in form: each sends the person to the server's sign-in pages and receives a one-time code (API-13, API-14).

- **Public pages:** the calendar, event pages, registration and checkout, joining, mailing list sign-up.
- **Portal:** the member's own pages, responsive, installable on a phone, with the badge (section 12).
- **Admin screens:** queues, the roll, the ledger, certifications, devices and integration keys, events, messages, reports, providers (section 13).

Its first version is built with the Tabler dashboard kit, if the kit meets the project's needs (D168, which refines D69). Tabler is open source and is built on Bootstrap. Whether it meets the needs is tested as the frontend is built: every page passes the automated accessibility check, works at 360 pixels wide, and runs under the content security policy with no inline script and no `style` attribute (POR-1, POR-11, SEC-18). It shows the kit's dark theme by default (D190), and the sign-in pages of the server look the same, so that a person passing between the two sees one system. What is taken from the kit is in `codingStandards.md`, Pages. Nothing else about how it looks is fixed here. Every page it serves shows a link to the system's source (POR-17).

It is called a reference because it is replaceable: another group could write a different frontend, or the hackerspace's existing website could embed the calendar (EVT-16), without asking for anything new from the server. Many different clients are to connect to the member system, and this one is only the first-party example (D169). Nothing in the API is matched to it alone: every client builds against the published contract (API-1). The three faces are served together on one host name, the frontend's, and what a frontend holds is SEC-19.

### 5.5 Background work

Work that does not belong inside a request is of two kinds, and each has its own mechanism (section 17.1).

- **Work that happens on the clock** (charging renewals that fall due, announcing that something has lapsed or expired, sending a scheduled report or blast, making the nightly backup, purging old logs) is a scheduled job. Laravel's scheduler fires the jobs that are due, and every run leaves a row (OPS-12).
- **Work that follows from something that happened** (delivering a hook, sending a message, pushing an event to a calendar, processing an incoming webhook, building a heavy report) goes on the job queue, which worker processes drain. The job queue is Laravel's queue, kept in the database. A job put on it inside a transaction is therefore committed with the change that caused it, or not at all, which is how a hook is announced only after its change is committed (INT-7). A job is retried with increasing delays and ends in a visible failed state that admins can see and retry. Calls to a payment company are kept apart on the job queue and have a worker of their own, as deliveries to outgoing webhooks have (OPS-19). One call can hold a worker for its whole time limit, and an import run can hold the worker of everything else for an hour, and neither may keep a payer waiting at a checkout page (PAY-16, R194).

A watchdog reports a stuck worker; it never does the worker's job.

### 5.6 Sign-in for the hackerspace's other tools (*Future*)

**Not built now (D100).** At launch a person signs in to the member system, and to nothing else through it. The wiki, the online course site and the hackerspace's Google accounts keep their own sign-ins, as today. Like section 22, this section is out of scope (section 2). It stays in the design so that nothing built for launch gets in the feature's way, and so that what was worked out is not lost. Apart from what is prepared now (SSO-12 to SSO-20), everything below describes the feature as it would be.

The idea: the member system becomes the identity provider for the hackerspace's other tools and services, the one place a person signs in and the one the others trust (D28). It would follow the OpenID Connect standard, so that anything supporting the standard is connected by configuration, not by code: the wiki, the online course site, the public website, and outside services such as the hackerspace's Google accounts. The direction is one way only (D37): the member system vouches for a person to the wiki, to Google and to the rest, and never asks Google or anyone else to vouch for a person to it.

What a member would experience: they sign in once, at the member system. When they then open the wiki and press its sign-in button, they are passed straight through without typing anything, and the same at each connected tool. They are not signed in to a tool they have not opened, and each tool still shows its own sign-in button.

Why it is worth doing here, and what it costs:

| For | Against |
|---|---|
| The roll becomes the one source of who is a member, everywhere. A lapsed membership closes the members-only parts of the wiki without anyone editing a list | The member system becomes something every tool depends on to sign people in (SSO-7) |
| One password, and one place where admins need a second factor | The sign-in server is the most valuable target in the system, so it must not be home-made (SSO-10) |
| The member system already holds the sign-in page, the roll and the facts a tool would ask about, so what is added is the protocol | Each tool has to be connected and tested once |
| The tools named so far support it: the wiki software through a maintained extension, and Google accounts by configuration (section 21; both to confirm when connected) | Slack offers this only on its higher plans, so Slack is reached as a message channel instead (section 14.4) |

**Three ways to build it.** The choice between them is not made (D100). The base of the first is in place, because its library now makes the member system's own tokens (D167):

| Way | What it is | For | Against |
|---|---|---|---|
| A library inside the member system | The PHP League's OAuth 2 server, with a maintained OpenID Connect layer on top. The server half is in use: Laravel's OAuth 2 server is built on it (OPS-18) | One system to run, and half of it already runs. Fits the rule of few libraries (OPS-18) | Speaks OpenID Connect only. The layer on top is not chosen, and has to be chosen for how well it is kept up |
| SimpleSAMLphp inside the member system | An established sign-on package, built on the same library, that speaks both OpenID Connect and SAML | No tool is left out for speaking only SAML | A larger piece of software to configure and keep updated |
| A separate identity server | A dedicated sign-on server beside the member system, such as Keycloak | Does the most: every protocol, and admin screens of its own | A second system to run, back up and keep in step with the roll. People would sign in there, and the member system would trust its answer |

What D167 puts in place is the standard's own exchange for the member system's clients: the authorization code flow with PKCE, signed tokens, renewal values that rotate, and registered clients (API-14, API-15). It does not build this feature. The OpenID Connect layer is still to choose: the discovery document, identity tokens, the user-info endpoint and published signing keys of SSO-1. That layer, what each tool may learn and the connecting of each tool are still to build. No tool is connected.

**What is prepared now,** so that any of the three can be added without reworking what was built for launch:

- **SSO-12 One stable id for each person,** random, never reused and not the record number, fit to be the identifier a tool is given. It is not what a token names: a token's subject is the id of its sign-in session (API-15). A tool would be given the person's id.
- **SSO-13 Signing in is one part with one boundary.** The sign-in pages, passwords, the second factor and sign-in sessions sit behind one interface, and nothing else reads a password, a sign-in session or a token. That part serves its own pages (API-13). It can later issue tokens to other tools (the first two ways), or hand signing in to a separate server and trust its answer (the third).
- **SSO-14 A token is checked in one place.** Every operation asks one part who the caller is. For a person's token, that part has Laravel's OAuth 2 server check the token and then reads the token's sign-in session (API-15). For an integration key, it makes the member system's own check of keys (API-22). It gives one answer for either, and no operation tells them apart. A token issued to a connected tool would change that part and no operation.
- **SSO-15 What a tool would be told is already a fact the system can state:** whether a person is a member in good standing, their plan, their roles and the certifications they hold, each from the same functions the rest of the system uses (P6), and whether their email address has been proven.
- **SSO-16 Nothing at launch depends on it.** Members-only pages are served by the member system itself (section 12.1), not by another tool trusting it.
- **SSO-17 The sign-in part has its own pages and browser session, at the server's host name** (API-13, API-14). They are what a connected tool would pass a person through without asking again. The host name is the issuer address such a tool would store, which is why it is set once at install.
- **SSO-18 A token already carries its client and its scope, and its sign-in session holds when each factor was proven** (API-15). Scopes are those of the OAuth 2 standard, and the one answer of PRM-11 takes the scope into account (API-24). A tool's or an app's narrower token is then new rows and no new code.
- **SSO-19 One list of what no delegated credential may hold** (PRM-14), applied to keys and personal tokens now, and to tools and apps when they come.
- **SSO-20 A sign-in address belongs to one person** (MEM-20), so tying an account that already exists in a tool to a person by a proven address (SSO-11) is safe.

What it would have to do, when it is built:

- **SSO-1 The standard, not a variant.** An OpenID Connect provider with a discovery document, the authorization code flow with PKCE, signed identity tokens, a user-info endpoint and published signing keys that rotate.
- **SSO-2 Connected tools are registered** by a system admin: the tool's name, the exact addresses it may return people to, what it is allowed to learn, and a secret shown once.
- **SSO-3 What a tool can learn.** Always: a stable identifier for the person that is not their record number, their name and their email. Only where granted for that tool: whether they are a member in good standing, their plan, their roles and the certifications they hold. This is what lets the wiki keep a page for members only, or the course site open a course to holders of a certification.
- **SSO-4 Standing follows quickly.** Tokens are short-lived, so a tool learns of a lapsed membership at the next refresh. A tool that supports being told is told at once when a person is suspended or signs out everywhere.
- **SSO-5 The person can see** which tools they have signed in to and can end any of them.
- **SSO-6 The same protections as signing in here.** Admins pass their second factor before reaching any tool. The sign-in endpoints carry rate limits. Every sign-in to a tool is in the audit trail.
- **SSO-7 If the member system is down, nobody can newly sign in anywhere.** That raises what is asked of its availability (OPS-10). People already signed in to a tool stay signed in.
- **SSO-8 Other standards** (SAML) only if a tool the hackerspace needs cannot use OpenID Connect.
- **SSO-9 Withdrawn** (D37). Signing in to the member system with a Google or other outside account is not wanted.
- **SSO-10 Built on an established library, never written by hand.** The protocol itself (issuing and signing tokens, the standard endpoints) comes from a widely used, maintained library or server, one of the three ways above (question 51). The member system's own tokens already come from one: the OAuth 2 server of the first way (D167). The OpenID Connect layer is still to choose. The member system supplies only what is its own: the sign-in page, the roll, and what each tool may learn. Before any tool is connected, the result is run against the OpenID Foundation's public conformance tests.
- **SSO-11 Accounts that already exist in a tool** are tied to the right person the first time that person signs in to the tool through the member system, by an email address they have proven. An account that matches nobody is listed for a system admin and is never joined to a person by guesswork.

Which tools would connect first (question 44) waits with the feature.

### 5.7 Apps written by members

Members of a hackerspace like making software, and sooner or later some will want to build their own apps on the member system: a wall display of tonight's classes, a bot, a phone widget. The API is on the internet from the first day (D104), and a member's own script has a personal token from the first day (APP-6). What an app for other people still needs is a way to act for a member with that member's consent, and that part is not built at launch.

What is true from the first day, so that it can be added:

- **APP-1 Nothing relies on the API being hidden.** Every protection is applied by the API itself to every request, whoever sent it (SEC-47). The frontend is one client among others (P2, D169). The one thing the API takes on a frontend's word, under that frontend's own key, is the address a request came from (API-17, SEC-54).
- **APP-2 The API is described well enough for a stranger to use it:** the published contract and documentation (API-9), and a stated promise about how long a version keeps working, which is twelve months after its replacement is announced (API-2).
- **APP-3 The seams are there.** Signing in is one part and a token is checked in one place (SSO-13, SSO-14). A client already gets a token by sending the person to the sign-in pages and exchanging a one-time code, as the OAuth 2 standard has it (API-14), and a token already carries a scope (API-24). What an app adds is the person's consent, scopes of the member's choosing, and members registering apps themselves. It is the same piece of work as sign-in for other tools (section 5.6), and would be chosen with it.
- **APP-6 A token of one's own, from launch** (D128). A member can make a personal token for their own scripts, limited to their own records and to acting for themselves, and can revoke it (API-18). Narrowing one to scopes of the member's choosing comes with the rest (Later).

What is added when the hackerspace decides to let members' apps in (Later):

- **APP-4 An app acts for a member, with their consent.** The member sees what the app is asking for, agrees or not, and can take the agreement back at any time. The app never sees their password.
- **APP-5 An app gets less than the member has, never more.** It asks for named scopes, such as "read my membership", "read the calendar" or "register me for a class". What it can never be given is the list of PRM-14: the access check, an identity document, an export of personal data, and a change to roles, settings or a provider's keys are all on it, and so is the badge's key, which does not leave the member's phone.
- **APP-7 Registering an app.** A member registers an app with its name and the addresses it returns people to. An app used only by its author needs nothing more. Before other members can use it, a system admin approves it.
- **APP-8 Limits for each app and each member.** An app that misbehaves is slowed or cut off alone, without touching its author's own membership or anyone else's app.
- **APP-9 A sandbox.** A separate copy of the system with made-up members, where an app can be built and tested without touching anything real.
- **APP-10 Every action says which app did it,** in the audit trail and the logs (AUD-1, LOG-1).

## 6. Integrations: providers, hooks and rules

Everything else in the design leans on this part. Outside code takes part in three ways, each with a different job.

| Mechanism | What it is for | Can it stop the operation? |
|---|---|---|
| **Provider** | The core needs something done by an outside system: take a payment, send a message, publish an event | It is the operation, or part of it |
| **Hook** | Something happened and others may care | No. It is announced after the fact |
| **Rule** | A decision should take an extra opinion into account | Yes, with a typed verdict and a reason |

### 6.1 Providers

- **INT-1 One PHP interface per capability.** The interface, its typed request and result objects and its documented refusals are the whole contract. The core is written against the interface and never against a product.
- **INT-2 A provider is a drop-in directory.** It holds a manifest and the classes that implement the interface. The manifest names the capability and interface version, the settings and secrets the provider needs, the webhooks it receives and the hooks it listens to. Installing a provider is placing the directory under `server/providers` and enabling it on the admin screen. No core file changes. A provider installed as a Composer package is not built now: the registry reads that one folder, and the package route comes later if it is wanted (R122). The registry that finds and loads providers is the system's own (section 17.1). A provider in this sense is not one of Laravel's service providers, which are a different thing with a similar name (section 4).
- **INT-3 Dependency injection.** Core services receive their collaborators through their constructors, typed by interface. Laravel's container assembles them. Swapping a provider is a configuration change.
- **INT-4 Declared abilities.** Providers differ: one payment provider can charge a saved token, another cannot refund in part. Each interface names its optional abilities, and a provider declares which it has. The core asks; it never guesses from the provider's name.
- **INT-5 A conformance suite and a fake for every interface.** The suite is a set of tests any provider of that capability must pass. The fake is a working in-memory provider used in development and tests. A contributor writing a new provider starts from both. What a developer's machine may switch on is OPS-6.
- **INT-6 Settings and secrets.** The admin screen for a provider is drawn from the manifest's settings list. Secrets are stored encrypted and never shown again after entry. The manifest also states the least authority the provider's key needs at the outside system, such as a mail key that can only send, or a payment key that cannot change where money is paid out, and the set-up screen says so. The provider's answer gives each setting as the manifest declares it: its key, its type, whether it is a secret, and what it is. A screen draws and sends each field by the declared type and never by the value now stored, so a setting that has no value yet is still sent as a whole number, or as a yes or no, where it is one.
- **INT-11 Isolation.** A provider that throws, times out or returns nonsense is caught at the interface boundary, logged with context and reported as a provider fault. It cannot corrupt core state.
- **INT-12 Interface versions.** An interface carries a version. A provider states the version it was built for, and the registry refuses a mismatch with a clear message instead of failing later. A provider that the registry will not hand out does not fit: one built for another version of its interface, one whose folder has changed since an admin accepted it, and one that a developer's machine holds back (OPS-6). It is handed to nothing, whatever its state says. Its answer says that it does not fit and why, in words for an admin, and a provider in use that is handed to nothing is logged as an error. A command on the server, `mh providers waiting`, lists each provider in use that is handed to nothing, with the reason. It changes nothing, and it fails while there is one, so that an update or a monitor can run it (ADM-4, R220).
- **INT-13 Several providers of one capability can be active.** Several payment providers at once is normal. Each stored payment method remembers its provider. Where exactly one must be chosen (which transport sends email), that is a setting. Until it is set, the first transport in use that carries email sends it, which is right while there is one (R146).
- **INT-14 Every integration key has a health.** Admins see when each key last called. A key can be marked as expected to call at least every so often; when it goes quiet that is announced (`integration.quiet`) and put in a queue, and announced again when it is heard from. This is how a reader that has lost power or network is noticed, with nothing built for readers alone.
- **INT-15 A provider can be wound down in steps.** A provider is in one of four states: in use; closing, where it takes on nothing new and goes on serving what it already has; history only, where it does nothing new and can still be asked about the past (a refund, a dispute, a delivery record); and off. A provider is switched off only when nothing still depends on it. Each part of the system says what depends on a provider, and a change of state is refused while what that change asks about still does. In phase 1 these count: incoming calls for it that still wait to be processed, chat accounts tied at it, backups that go to it, and an import run from it that is under way (R150). One rule says which change of state asks which check. Whether the provider fits (INT-12) is asked only for a state that takes on new work. What depends on a provider by a setting, which is the transport that email goes by, the transport of the alert (LOG-5) and a queue's posting places (QUE-4), is asked whenever the new state takes on no new work: closing, history only and off alike. Waiting calls and ties are asked for off. An admin always has a way out of a broken provider. One that does not fit is handed to nothing in any state, so none of the three checks refuses a change to it, and its waiting calls are not counted. An admin can also give up a failed incoming call, by an operation that marks it refused, so that a count of failed calls can reach nothing (OPS-13, R213).

### 6.2 Capabilities

| Capability | What it does | First providers | When |
|---|---|---|---|
| `paymentProvider` | Hosted card entry, charges, refunds, saved payment methods (section 8.2) | AffiniPay, PayPal, Square | Launch |
| `messageTransport` | Carries a message by email, text or Slack, to a person or to a shared place (a mailing list, a channel), and reports bounces and complaints back. A transport may also keep a channel's membership in step with a mailing list (section 14) | Amazon SES for email; Slack | Launch |
| `eventPublisher` | Creates, updates and cancels an event listing somewhere else | Google Calendar, a Slack channel, social media. Meetup is posted by hand (section 11.3) | Launch |
| `importSource` | Reads people, memberships, payments, events and lists from another system | Wild Apricot | Launch |
| `storageProvider` | Stores files: signed agreements, photos, exports | Local disk | Launch |
| `challengeProvider` | Puts a challenge in front of a public form when abuse is suspected (SEC-15) | To choose | Launch |
| `backupDestination` | Receives an encrypted backup, or an encrypted copy of the audit trail, and keeps it off the server (OPS-34) | A folder on another disk. A destination off the site is added later (D180) | Launch |
| `learningProvider` | Hears from an outside course site that a person passed, so a certification can be granted (CERT-14) | Moodle | Next |
| `accessController` | Pushes who-may-enter into an outside door system that makes its own decisions (section 10.6) | None planned. Today's card system asks the API instead (ACC-21) | Later |
| `accountingExporter` | Sends ledger totals to an accounting package | QuickBooks Online | Next |
| `agreementSigner` | Collects a signature on an agreement in an outside service | Built-in signing first | Later |

These are the design's names for the capabilities, and the names of the rules in section 6.5 are written the same way. In code each one's contract is the interface of the same name with a capital first letter, as Laravel names a class (D166): `paymentProvider` is `PaymentProvider`, and `priceRule` is `PriceRule`.

Text is one more channel on `messageTransport`, with its own provider (question 34). The built-in calendar feed (EVT-14) is part of the core and needs no provider.

### 6.3 Hooks

- **INT-7 Hooks leave through an outbox.** When something happens, a hook row is written in the same database transaction as the change itself, and the job that announces it is put on the job queue in that same transaction (section 5.5). A worker delivers it afterwards. A hook therefore exists if and only if the change did, and delivery can be retried without redoing the change. Each listener and each outgoing subscription is delivered by a job of its own, with its own retries, so one that fails holds up no other.
- Each hook has a name, an id, the time it happened, a version and a payload of ids plus a snapshot of the facts at that moment. The payload is the same for every listener and every outside subscriber. It carries nothing that only the server's own listeners need, such as the id of a sign-in session: that is kept on the record the hook names, and a listener reads it there (R89).
- Delivery is at least once. Every listener must cope with seeing a hook twice.

The launch hooks, by area:

| Area | Hooks |
|---|---|
| People | `person.created`, `person.updated`, `person.merged`, `agreement.signed`, `agreement.expiring`, `agreement.versionPublished` |
| Sign-in and security | `signIn.newDevice`, `password.changed`, `signInAddress.changed`, `secondFactor.setUp`, `secondFactor.removed`, `secondFactor.reset`, `role.granted`, `role.ended`, `integrationKey.created`, `integrationKey.replaced`, `integrationKey.revoked` |
| Membership | `membership.started`, `membership.renewed`, `membership.planChanged`, `membership.graceStarted`, `membership.lapsed`, `membership.paused`, `membership.resumed`, `membership.canceled`, `membership.ended`, `membership.suspended`, `membership.reinstated` |
| Services | `service.started`, `service.renewed`, `service.expiring`, `service.expired`, `service.ended` |
| Payments | `payment.succeeded`, `payment.failed`, `payment.refunded`, `payment.disputed`, `paymentMethod.expiring`, `recoveryCase.opened`, `recoveryCase.needsContact`, `recoveryCase.closed` |
| Certifications | `certification.granted`, `certification.expiring`, `certification.expired`, `certification.revoked` |
| Access | `access.granted`, `access.denied`, `session.started`, `session.ended`, `device.outOfService`, `device.inService`, `device.problemReported` |
| Integrations | `integration.quiet`, `integration.heard`, `provider.changed`, `webhookSubscription.changed` |
| Events | `event.published`, `event.changed`, `event.canceled`, `event.needsTeacher`, `event.attendanceDue`, `registration.confirmed`, `registration.canceled`, `registration.waitlistOffered`, `registration.checkedIn`, `registration.completed`, `noShow.recorded`, `noShow.appealed`, `classRequest.created`, `closure.declared`, `closure.lifted` |
| Messages | `message.bounced`, `message.complained`, `mailingList.subscribed`, `mailingList.unsubscribed` |

The sign-in and security row is proposed (R38). Every notification is triggered by a hook (NTF-1), and these are the hooks behind the security notices: a sign-in from a new device, a changed password or sign-in address, and a second factor set up, removed or reset (MSG-2, NTF-9); a role given or ended (PRM-7); and an integration key made, replaced or revoked (SEC-28). `integrationKey.replaced` is proposed apart (R72): a replacement is announced by a hook of its own, in the change that makes it, and it is what the daily summary of SEC-28 reads.

Hooks such as `membership.lapsed`, `membership.ended`, `certification.expired` and `service.expired` mark a moment that arrives with the clock and not with a write. So does `role.ended` for a holding that reaches its end date (PRM-6). A scheduled job announces each of them, once. It announces only: the standing itself is derived (P6), as is what a person's roles allow, and each is already correct whether or not the job has run.

`membership.ended` marks a membership that reaches its end with the clock: an assigned one passing its end date (MEM-11), or a canceled one passing its last paid day (MEM-9). It is proposed (R67). An assigned membership that an admin ends early is announced as `membership.ended` as well, in the change that ends it (MEM-11, R115). `membership.canceled` marks the act of canceling, while the paid time still runs, and `membership.lapsed` marks the end of the grace period of a membership that was not paid (MEM-6).

Two hooks of the integrations row stand behind two of the board's notices (SEC-59, NTF-5), and both are proposed. `provider.changed` marks a provider that was first recorded, whose state changed (INT-15) or whose settings changed (INT-6). It carries the provider's id, its capability, its state, whether it is installed and whether its keys changed, and never the value of a setting. The board is told only where the keys changed, which is the act D127 names (R142). `webhookSubscription.changed` marks an outgoing webhook subscription that was added, changed or removed (INT-8). It carries whether the subscription was added, whether it was removed, whether it carries personal data and whether personal data now goes to an address it did not go to before, with the names of the fields that changed. The board is told in that last case (R143, R219).

The four hooks about a person carry ids and the names of the fields that changed, and no personal value, for every subscriber alike (INT-8). `person.created` carries the person's id and the names of the fields the record was made with. `person.updated` carries the id and the names of the fields that changed. `person.merged` carries the id of the record kept, the id of the merged record, the id of the change of sign-in address where the merge made one, and the names of the fields the merge filled. `signInAddress.changed` carries the ids of the change, and names the address for messages among the changed fields where that changed too. This is proposed (R152).

### 6.4 Webhooks

- **INT-8 Outgoing.** An admin with the permission can subscribe an outside URL to chosen hooks. A hook sent to an outside address carries ids and the names of the fields that changed, and no personal values, unless the subscription is marked as carrying personal data. Marking it so needs the permission to export personal data and a fresh proof (SEC-59). Such a subscription appears in the report of PRM-8, and each delivery on it counts as an export (REP-7). It is recorded as one on the audit trail when it is delivered (AUD-2), so the record that the data left does not rest on the delivery log, which is working state and is purged. Each delivery is signed with a secret of that subscription, kept encrypted (SEC-4), over the body and the time, so that the receiver can prove where it came from and refuse an old one. Changing a subscription's address makes a new secret, shown once in the answer to that change (R70). Removing a subscription erases its secret in the same change (R65). A delivery is retried with increasing delays, and is recorded in a delivery log that admins with the permission can read and replay from. A stored delivery holds the facts that were sent, so the permissions to read the log and to replay from it count as reading personal data (PRM-12). Where an address may point is SEC-65.
- **INT-9 Incoming.** A provider that receives calls from its outside system (a payment provider reporting a refund, the email service reporting a bounce, a text service reporting a STOP reply) declares so in its manifest and gets its own address. The provider's code verifies the call is authentic (SEC-26). The server stores it as a row and answers at once, and a job on the job queue processes it afterwards (OPS-13, D164). The answer has no body, with one exception: a provider that declares the ability (INT-4) may have a call it has proven answered with a short plain text, which is how an outside system's check of the address is passed. A call that is not proven is never answered with one (R103). Calls about the same record are processed in the order they arrived. Processing the same call twice has no further effect. A stored call carries the sender's own id for it where the provider reads one, and that id is unique for the provider. A second arrival of the same call is answered as taken, and is neither stored nor worked again. A provider that reads no id is as it was (R205). A stored message can hold a payer's address or a reference to a payment method, so it is shown on the log page only under a permission.
- **INT-16 A notification is a prompt, not the record.** A notification that would change money or standing makes the server read the charge's state from the provider (section 8.2, "Read a charge") wherever the provider allows it, and act on what it reads. Where it does not, as with PayPal's legacy notifications, a subscription's notifications are applied in the order of the provider's own times, and an older one never undoes a newer. A report can arrive before the charge it is about has been recorded here. A report that matches no charge yet is kept, in the system's own terms and never as the body of the call, and the call is answered as processed. It is never refused, because a call that is refused holds every later call about its record (INT-9). The kept report is matched when its charge is recorded or settled (PAY-16). Where it is kept is working state (AUD-1), and both are proposed (R193, question 75).

### 6.5 Rules

- **INT-10 Rules are few, named and typed.** A rule lets a provider take part in a decision without owning it. Three exist at launch:
  - `accessRule` adds a check to the access decision (section 10.1). It answers allow, deny with a reason code, or no opinion.
  - `priceRule` adjusts a price (member discount, coupon, scholarship) and says why.
  - `taxRule` works out the tax on an invoice line and says which taxes and rates it used (section 8.10). The first one reads the treasurer's table.
- A rule reads and answers. It never writes. A rule that fails is treated as a denial with its own reason code, and the failure is logged. For `priceRule` and `taxRule` a denial means the charge is not made (D103): the person is asked to try again shortly, a system admin sees the fault, and a wrong amount is never charged because a rule could not answer.

### 6.6 What adding a provider looks like

A volunteer wants to add a new payment provider:

1. Reads the `paymentProvider` interface and its documentation.
2. Copies the fake provider as a starting point into a new directory.
3. Fills in the manifest: name, settings (API keys), the webhook it receives.
4. Implements the interface against the provider's sandbox.
5. Runs the conformance suite until it passes.
6. A system admin enables the provider and enters its keys.

No core file was edited, and step 5 is the acceptance test.

## 7. People and memberships

- **MEM-1 One record per human.** A person is a member, a nonmember, an instructor or an admin by what they hold, not by which table they are in. A nonmember who later joins keeps their history.
- **MEM-2 Households.** Several persons can be paid for together by one payer, each with their own sign-in (MEM-20), credentials, certifications and vote. A Family plan is a household with a limit on its size. Each person's place in a household is kept with its first and last day, so the system can say who was in a household on any day (MEM-17). A household's membership belongs to the household, and not to the person who pays. A person's standing through it is read from their place in the household on the day asked, the payer's included. So a payer who leaves the household loses standing through it from their last day, and the membership stays with the household and its new payer. Nothing is moved to another holder, and no holder is rewritten (MEM-6, R207). The first day of a place that the import makes is MIG-2. What the payer may see and do on the others' records is PRM-15.
- **MEM-3 Plans.** A plan sets its price, its term (monthly, yearly), how many people it covers, which areas and hours it grants, its price on classes, the services it includes without charge (SVC-11), its start conditions (MEM-5), its grace period, whether its memberships may be paused (MEM-8), and whether the public can buy it or only admins can assign it. A grace period is kept with the day it began to apply, so standing for a past day reads the grace that held on that day (MEM-17). Who creates and changes a plan is PRM-3.
- **MEM-4 Joining online.** A visitor picks a plan, gives their details, signs the agreements and pays, without an admin's involvement unless the plan requires a step that a person must confirm. A link sent to the address they gave sets up their sign-in (API-13). The form answers the same way whether or not the address is already on file (SEC-16). A join that is paid makes a new record every time. The form never looks an address up, so its answer and how long it takes are the same whatever is on file. Where the address is already on file, the check for likely duplicates flags the pair, and the membership role merges them (MEM-14). An address that is another record's sign-in address is told that a membership was bought with it. A person who is signed in joins as themselves. Holding the paid membership until the address's owner confirms from an email loses: a person who has paid would not be a member at once (MEM-5). This is proposed, and it is asked (R165, question 73).
- **MEM-5 A member at once; access after orientation** (D44). A person is a member from the moment they join: when their first payment is received and the agreements are signed, their standing is good. Member prices, members-only classes, the portal and Slack are theirs straight away. What they do not yet have is a way in by themselves. Access is granted at the orientation walk-through, where their ID is checked (MEM-18) and their access card is handed over (ACC-18). Orientation is modeled as a certification that the doors and devices require (section 9), so "no access until orientation" needs no special machinery. Until then a reader refuses them with the reason `certificationMissing` and the words "Orientation needed". A plan can still be set to need an admin's approval before it starts. Whether the tour the hackerspace asks for before joining is enforced the same way is question 8.
- **MEM-6 Standing is derived** from the paid-through date, the plan's grace period, pauses and suspensions:

  | Standing | Meaning | Access |
  |---|---|---|
  | pending | Joining was started and the first payment or an agreement is not complete | No |
  | good | Paid through today or later | Yes |
  | grace | Past the paid-through date, inside the plan's grace period | Yes, with a warning at the reader and in the portal |
  | lapsed | Past the grace period | No |
  | paused | The member asked to pause; no charges | No |
  | suspended | Admins suspended the person | No |
  | ended | Canceled and past its last paid day, or assigned and past its end date, whether that date was set when it was assigned or by an admin ending it early (MEM-11) | No |

  The paid-through date is read from the paid periods on record and from the corrections to them. Where a correction says that a period now ends on an earlier day, standing reads the period as ending on that day. The import records such a correction when the source shortens a period it brought (MIG-3, R125). A correction is a record of its own, which names the period and the day it now ends. It only ever shortens a period. A period can be corrected more than once, and the latest correction stands (R140).

  An agreement holds a membership at pending only until each agreement that was required on the day its cover began has been signed once for that person (MEM-4, AGR-4). Nothing later returns a member to pending: not an eighteenth birthday, at which a guardian's signature stops counting (AGR-8), not a signature that ran out (AGR-3), and not a new agreement. Such a member is not current in that agreement and is still in good standing. What needs a current signature asks for it where it is needed (AGR-4, AGR-6). Reading pending as "any agreement not current" loses: a paid member would turn pending on a birthday (MEM-5). A membership whose cover began before agreements took effect here is not held for them (MIG-24). This is proposed (R188).

  An answer about a person gives that person's standing now, worked out when it is asked and never stored: the best standing among the memberships that cover them, as the holder or through their household, and none where no membership covers them. Standing through a household is read from the person's place in it on the day asked (MEM-2, R207). It is seen by whoever may see that person's membership (PRM-15).

  Standing says whether a person is a member. It does not open a door by itself: the access decision also asks for the orientation certification (MEM-5), and for whatever else the device or area requires (ACC-2).

- **MEM-7 Changing plan.** A member or an admin can move a membership to another plan. The money is settled by proration (section 8.6).
- **MEM-8 Pausing.** A membership can be paused for a period and resumes by itself or on request, if the plan allows it.
- **MEM-9 Canceling.** A member can cancel in the portal. The membership runs to the end of what is paid and then ends. No further charge is made. An admin ending a membership on a named day is another act, and there is one operation for it: the one that ends an assigned membership early, under the permission that assigns a membership (MEM-11). Phase 2 builds no second one. It lets that operation end a paid membership as well, which phase 1's refuses, and adds what the end of a paid membership needs: what the person still holds (MEM-19). This is proposed (R197).
- **MEM-10 Suspension.** Admins can suspend a person at once, with a reason. It stops access everywhere immediately and is separate from payment: lifting it restores whatever standing the facts give. A person who is suspended is not suspended again. That is refused, so that no reason is dropped unseen, and the suspension that holds stays on the record with its reason and who gave it (R77).
- **MEM-11 Admin-assigned memberships.** Sponsored, scholarship and volunteer memberships (D146): no charge or a reduced one, a recorded reason and an optional end date. The reason and who assigned it carry the visibility class `admin` (SEC-10), so the member and their household do not read them. Whoever may assign a membership may end an assigned one early, with a reason that is recorded and is in the same class. A membership assigned by mistake is ended and assigned again. The end is announced as `membership.ended` (section 6.3, R115). Ending one is one operation. It takes the reason and, where wanted, the last day, which is not later than the end the membership already has and not earlier than the day before. With no day given, the membership ends at once. An end that takes effect at once is announced in the change that makes it, and a later one by the daily job, each once. A membership that no admin assigned is refused there in phase 1, since a paid one is canceled (MEM-9), and so is one that the import source is still in charge of (MIG-25). Ending asks for a recent proof, as assigning does (SEC-59, R153). An end only ever moves earlier. A day after the end the membership already has, and any day for a membership that has ended, is refused as a rule's refusal with a code of its own, `endOnlyEarlier`, and not as malformed input. An end at once that is sent again after it has come is answered with the membership as it stands, and nothing is written (R222). A reduced charge is not built for launch: an assigned membership is one without charge, and nothing holds a reduced amount. Whether a reduced one is needed at launch is asked (R187, question 78).
- **MEM-12 Agreements,** the liability waiver above all, are section 7.1.
- **MEM-13 Profile.** Contact details, emergency contact, photo (optional) and fields the hackerspace defines for itself. Contact details and the emergency contact are built in phase 1. The photo and the hackerspace's own fields are built in phase 2, with the portal's profile, the joining form and the file store the photo needs (section 18, R114).
- **MEM-14 Duplicates.** The system warns when a new person looks like an existing one and lets admins merge two records, keeping both histories. A merge where either record has a sign-in belongs to a system admin and asks for a fresh proof (SEC-59). It keeps exactly one sign-in, chosen on the screen, and tells both addresses. A merge moves the merged record's roles to the record kept, which is giving a role. So where either record holds a role, the merge belongs to a holder of the global admin permission, and nobody merges their own record (PRM-7). Where both hold the same role, one holding stands, and it keeps the later of the two times the role was last used (PRM-8). The record kept takes from the merged one what it lacks itself: a date of birth, a postal address, an emergency contact. Where both hold a date of birth and the two differ, the merge is refused until one is corrected, because age decides access and a guardian's reach, and nothing is guessed (R74). A merged record's id goes on leading to the person kept. The merged record names the person kept and is never removed. An answer that names a person by a merged id names the person kept, the kept person's history holds what was written under either id (AUD-7), and a call that names a merged id is answered as for a record that does not exist (SEC-10, R73).
- **MEM-15 Visits, and nonmembers a member brings** (Next). A nonmember signs in and signs the waiver; one brought by a member is recorded against that member.
- **MEM-16 Extra services** are section 7.2.
- **MEM-17 The voting roll.** The system can list, for any date, who is eligible to vote and who is eligible to stand for the board. Eligibility that depends on continuous good standing over a period is worked out from the recorded history. Running the vote itself is not planned (section 22).
- **MEM-18 The identity check** (D31, D114). A new member shows a government ID, and proof of a local address where the ID does not show it. The check is made on the document itself, in person, at orientation. What the system keeps of it is an admin setting with two choices:
  - **The record alone:** the kind of document, who checked it and when. No image is taken or kept.
  - **The image as well:** a photograph of each document, attached to the profile and encrypted (SEC-35). The member photographs it in the portal or during a hand-over (ADM-10), or an admin scans it.

  Either way admins see that a person's ID was checked, and by whom, without opening anything. Recording that an ID was checked is a permission of its own, apart from opening a stored image, and it is the one an orientation instructor holds (PRM-3): an instructor never needs to open an image. Changing the setting changes what is kept from then on. What becomes of images already held is to confirm. How images are protected is SEC-35.
- **MEM-19 Leaving.** When a membership ends or lapses, admins see what that person still holds: active credentials (already refused by the dates), storage units, upcoming registrations, instructor duties and anything the hackerspace handed over outside the system. The automatic Slack channels are not on that list, because the system removes the person from them itself (SLK-4).
- **MEM-20 One sign-in address, one person** (D124). The email address a person signs in with is theirs alone. No two records sign in with the same address, and one that another record already uses is refused in a way that does not tell who else is on file (SEC-16). A person can be on record with no sign-in address: a young child, or someone who has not yet claimed their record (MIG-4). A guardian acts for a child from the guardian's own sign-in (PRM-15), and nobody shares one.
- **MEM-21 Changing a sign-in address.** It is never done from a single-purpose link, in a hand-over or with a personal token (SEC-32, SEC-33, API-18). There are two ways:
  - **By the person,** signed in, with a fresh proof (D123, SEC-59). The notice to the old address carries a way to undo the change for a set time, a setting. The way is a link in a message that the sign-in pages send to the old address when the change is made. It leads to a page there, and a press on that page puts the old address back, ends every sign-in session of the person and uses up their unused links (SEC-20). It works once, for a time that starts at seven days, and only while that change is the person's latest and nobody else signs in with the old address. A change that was undone carries no undo of its own (R95).
  - **For the person, by a volunteer** who holds the permission for it (D119). The volunteer first checks a photo ID against the person in front of them, and the system records that an ID was seen, of what kind and by whom. This is also how a person whose address is dead or shared is given a sign-in, and how a volunteer is given a first one before claiming is built (MIG-4). For a person who holds a role, it belongs to a system admin.

  Either way the new address is confirmed from the new address before it replaces the old, a notice goes to the old address (MSG-2), every other sign-in session of the person ends (SEC-21), and the change is recorded (AUD-3).

### 7.1 Agreements and the liability waiver

The system has to answer two questions about any person at any time: are they current, and exactly which waiver did they sign.

- **AGR-1 Versions.** An agreement (the liability waiver, the member agreement, a minor's waiver) is kept as numbered versions. Each version holds its exact text and when it took effect. A published version is never edited; a change is a new version.
- **AGR-2 A signature is a record.** It holds the person, the agreement and version, when and where it was signed (online registration, the portal, the check-in tablet, on paper), the name as signed and, for a minor, the guardian who signed. One signed at a check-in tablet also names who set the tablet up, since nobody else was watching (ADM-7). The exact text that was signed is kept with it and can be shown or downloaded later. A signature is never altered or deleted while policy says it must be kept, and a signed liability waiver is kept even when its signer has their personal data deleted (SEC-5, D147).
- **AGR-3 Current is derived** (P6), and a change of wording never ends it (D70). A person who has signed an agreement stays current when a new version is published; only people signing from then on sign the new one. Whether a signature expires with time is a setting on the agreement, and the admin setting it up is asked. The answer defaults to no, since most of the hackerspace's insurance does not call for it. Where it is set to expire, a person is current while their signature is inside that period.
- **AGR-4 What requires the waiver.** Membership, every device and area (ACC-2), and every class and event by default. An event can be marked as not needing one (an online class).
- **AGR-5 Where it is signed.** During online registration or joining, in the portal, on the check-in tablet, or on a person's own phone from a link. Each attendee signs for themselves: a registration made for someone else sends that person their own link.
- **AGR-6 Checked at check-in.** The check-in screen shows each attendee's waiver state. A person who is not current is not checked in until they sign, which they can do on the spot (EVT-9).
- **AGR-7 Paper.** Admins can record a waiver signed on paper, with a scan attached. This is also how release forms already on file come across (question 30).
- **AGR-8 Minors.** A minor's waiver is signed by a guardian, who is named on the record (AGE-8). On the member's eighteenth birthday that signature stops counting and they sign for themselves (AGE-7).
- **AGR-9 Reports.** Who is current and who is not; who signed which version and when; whose signature runs out soon, where the agreement expires; who is registered for an upcoming event and has not signed. Each can be exported.
- **AGR-10 Told ahead.** Where an agreement is set to expire, a person whose signature is about to run out is told ahead of time with a link to sign. A change of wording asks nobody to sign again (AGR-3).

### 7.2 Extra services

Storage is the first extra service. Today it is paid through a separate store, with nothing tying a paid tote to a member's standing (section 2.1).

- **SVC-1 A service is defined once:** its name, price, how often it is billed (a tote is priced by the month and billed by the year), who may take it (members in good standing by default) and, where it is limited, its numbered units and where they are.
- **SVC-2 A member takes a service** in the portal, or admins assign it. Where units are numbered, a free one is assigned and shown to the member.
- **SVC-3 Billing.** A service is billed through the same ledger and payment methods as dues (section 8): on the account's billing day, on its own term, and in one charge with anything else due that day (PAY-33). A service can be offered on more than one term. A small charge made by itself loses a noticeable share to the payment company's fee for each charge (to confirm against the hackerspace's rates), so a small service can also be offered by the year, as totes are today.
- **SVC-4 A service can expire.** Each service a member holds has a paid-through date. Its state is derived from that date like standing (P6): active, grace, expired, ended. A fixed-term service ends on its date unless renewed.
- **SVC-5 Tied to membership.** When a membership lapses or ends, its services stop renewing, and admins are shown what that member still holds (MEM-19).
- **SVC-6 Told ahead, and at expiry.** The member is told before a service expires and when it does. Admins are told at expiry, because an expired tote or pallet usually means something has to be moved.
- **SVC-7 Reports.** Services by state; expired, with the unit each still occupies and for how long; expiring soon; free units; income by service.
- **SVC-8 Ending.** A member can end a service in the portal. It runs to the end of what is paid, and the unit is freed when admins confirm it is empty.
- **SVC-9 A service can grant access** (Next): a storage room that opens only for people who hold a storage service.
- **SVC-10 Waiting for a unit.** When every unit is taken, a member joins a waiting list for that service and is offered the next one that frees. An offer lasts a set time, a setting. An offer that runs out untaken passes to the next person waiting, so a unit is not held for someone who does not answer (R195).
- **SVC-11 Included services.** A plan or a role can include a number of units without charge (two totes for a supporting member or a shop steward; class-material totes for an instructor). An included unit is tracked like a paid one and ends when the plan or role that included it does.
- **SVC-12 A unit has a holder.** Admins can look up any unit and see who holds it and whether it is paid, which is what answers "whose tote is this?"

### 7.3 The member directory

- **DIR-1 By choice.** A member is not listed until they choose to be, and they choose each thing shown: name, photo, interests and skills, how to reach them, the certifications they hold.
- **DIR-2 Members only.** The directory is visible to signed-in members in good standing. It is never public, cannot be exported, and its searches are rate-limited so it cannot be harvested.
- **DIR-3 Finding help.** A member can search by name, skill or certification, which answers "who is signed off on the laser and willing to help?"
- **DIR-4 Leaving.** A person leaves the directory when their membership ends.
- **DIR-5 Brought across.** Listings come from Wild Apricot at migration with each member's existing choice of what to show; anything unclear is treated as not shown.

### 7.4 Age

- **AGE-1 Age is derived from a date of birth** (P6). The date of birth is recorded for every member, and for a nonmember where an event or a device has an age limit. There is no stored "is a minor" mark to go stale: the band a person is in is worked out when it is asked.
- **AGE-2 Age bands are settings.** They start as under 16, 16 to 17, and 18 and over (D42). The lines can be moved or a band added without code. The bands are defined in the permission system (PRM-9).
- **AGE-3 Age changes nothing about the account itself** (D73). A person of any age who has an account signs in, carries a badge and uses the portal like anyone else. Age is used in one place only: the lines on devices, areas and courses (AGE-4). Each band also has a default line, which a newly added device, area or course starts from.
- **AGE-4 Age rules are set on each device, area and course** (D72). Where a device, an area or a course is defined, its configuration carries one line for each age band, and each line is one of three settings:

  | Setting | At a device or an area | For a course or an event |
  |---|---|---|
  | Alone | Can enter or use it by themselves | Can attend by themselves |
  | With a guardian | Can enter or use it only while their guardian is present | Can attend only with their guardian attending too |
  | Not at all | Refused, whatever else they hold | Cannot register |

  So the table saw can be closed to anyone under 16, open to 16 and 17 with a guardian, and open to adults, while the 3D printers are open to all three. The lines belong to the thing they govern and are set by whoever is permitted to configure it (PRM-13).
- **AGE-10 A certification does not lift an age line.** A person under 18 who completed the class and holds the certification still needs their guardian present wherever the device's line for their age says so. A course's own lines decide who may take the class; the device's lines decide who may use the device afterwards.
- **AGE-5 The access decision applies all of it** (ACC-2), with the reasons `ageLimit` and `guardianRequired`. A guardian counts as present when they have badged in to the same area shortly before; how long before is a setting. An entry that a reader reports from a time it was offline never counts as presence (ACC-11).
- **AGE-6 Registration checks age on the day of the event,** not the day of registering. An event can require that a young attendee comes with their guardian, and then the two are registered together.
- **AGE-7 Birthdays change things by themselves.** Nothing has to be edited when a member turns 16 or 18: the new band's rules apply from that day. Ahead of it, the member and their guardian are told what changes. At 18 the member signs the waiver for themselves (AGR-8).
- **AGE-8 A guardian is a person on record,** tied to each child they answer for. One guardian can have several, and a child can have more than one guardian. What a guardian may see and do on the child's record, from the guardian's own sign-in, is PRM-15, and so is what the child sees of the guardian.
- **AGE-9 Reports.** Members by band; young members with no guardian on record; members about to change band; people on a household's account with no date of birth on record (PRM-15).

## 8. Payments

### 8.1 What is and is not held

- **PAY-1 No card data.** The system never receives, stores or logs a card number, a security code or a bank account number.
- **PAY-2 Provider-hosted entry only.** A payer types card details into fields served by the payment provider, or on the provider's own page. This keeps the hackerspace at the lightest level of card-industry compliance (SAQ A).
- **PAY-3 A saved payment method is a token.** The system stores the provider's name, its token (encrypted) and display hints: brand, last four digits, expiry month and year.
- **PAY-4 More than one provider at a time** (INT-13). A member can pay through any of them, and each saved method stays with the provider that issued it. Which provider is offered first is a setting, and it starts as AffiniPay (D137).

### 8.2 The payment provider contract

What every payment provider must do, in plain terms. The typed interface is written from this list at build time.

| Operation | Purpose |
|---|---|
| Begin checkout | Give the frontend what it needs to show the provider's card fields or to send the payer to the provider's page |
| Complete checkout | Turn the result of the payer's entry into a charge, a saved payment method, or both |
| Charge a saved method | Take a payment when the payer is not present (a renewal) |
| Refund | Return all or part of a charge to where it came from |
| Remove a saved method | Delete the token at the provider |
| Read a charge | Fetch a charge's current state, for reconciliation |
| Verify and read a webhook | Prove an incoming call is authentic and translate it into the system's own terms |

Every result is given in the system's own terms, whatever the provider calls them: succeeded, pending, or failed with one of a fixed set of reasons (try again later; this method will never work; the payer must act; provider fault). Every charge and refund carries an idempotency key. Whether AffiniPay and PayPal accept one on a charge and on a refund is to confirm: section 21 holds no source for either. So every charge and every refund also carries the system's own id for it as the provider's reference, and a charge can be read at the provider by that id. A repeat then never rests on the key alone (PAY-16, R162).

Optional abilities a provider declares (INT-4):

- charging a saved method;
- adopting saved methods that already exist at the provider (MIG-12);
- authorizing without capturing;
- refunding in part;
- bank debit;
- receiving saved methods handed over from another provider (PAY-48);
- reporting settlements and fees;
- reporting disputes;
- updating expired cards automatically;
- reporting subscriptions that the provider runs itself, for those that already exist (section 8.8);
- ending a subscription that the provider runs itself, which moving a legacy subscriber and switching a membership lean on (PAY-59, MIG-14). It is proposed, and whether PayPal allows it is to confirm (R177, question 11);
- reporting payments taken at the provider outside the member system, such as at a register (section 8.9).

Notes on the first providers:

- **AffiniPay** documents hosted fields that keep the merchant at SAQ A, and charging saved methods and recurring charges through its API (section 21). Its developer documentation is published under the name 8am. Members' saved cards are already in the hackerspace's own AffiniPay account (section 2.1). Proving the member system can use them is section 16.1.
- **PayPal** carries the legacy subscriptions (section 8.8). For new payments it takes one-time payments through its own pages. Whether the hackerspace's PayPal account may charge a saved method without the payer present is to confirm. If it may not, PayPal takes one-time payments only (PAY-6).
- **Square** is the third provider (D88), in use today for the store, storage fees and donations (section 2.1). The store itself stays in Square (section 8.9). Whether its payment form keeps the hackerspace at the lightest level of card-security obligations is to confirm (PAY-2). By its documentation (section 21):
  - its payment form hands the server a single-use token;
  - a card can be saved on file with the customer's permission and charged later with no buyer present;
  - the hackerspace can use its own account with its own access token, with no partner application;
  - payments taken at its register can be read through the same API;
  - its notifications are signed, and it has a separate sandbox.

### 8.3 Billing

- **PAY-5 The ledger.** Invoices, payments, refunds and credits, each an append-only row (P7). An invoice has lines (a membership term, a service term, a class seat, a materials fee, a no-show fee). What a person owes is the sum of the rows. Tax, where there is any, is an amount on the line it belongs to (section 8.10).
- **PAY-6 The member system owns the schedule** (D77, P14). It decides when a renewal is due and tells the provider to charge the saved method. No new renewal schedule is ever made at a payment provider, so a provider that can take renewals only by running a schedule of its own takes one-time payments and is not used for renewals. The only schedules that exist are the legacy subscriptions members set up at PayPal before this system, which are recorded and run down (section 8.8). Moving a member from one provider to another therefore changes nothing but the saved method (section 8.7).
- **PAY-7 Renewal.** On the due date the system raises the invoice, charges the saved method and, on success, moves the paid-through date forward and sends a receipt.
- **PAY-8 Failed payment.** A failed renewal opens a recovery case and starts the process in section 8.4. Standing moves to grace and then to lapsed by the dates alone (MEM-6).
- **PAY-9 Updating a payment method.** A member replaces their saved method in the portal through the provider's fields. Replacing or removing a saved method asks the member for a fresh proof (D123, SEC-59), with one exception: a method entered from a failed-payment link replaces the saved one with no further proof (PAY-24, D130). Saving a method where none is saved, and paying an invoice with a method that is not saved, ask for none. Everything overdue on the account is retried at once, each thing on its own case (PAY-34).
- **PAY-10 Refunds.** Admins with the permission can refund all or part of a payment through the provider. The refund is a new ledger row tied to the payment. A refund moves no paid-through day by itself. It is money going back, as a dispute changes nothing for the member (PAY-11). Where the membership should also stop, ending it is a second act (MEM-9). This is proposed, and it is asked (R164, question 72). A refund is two calls: one records the order with its amount, and one confirms it, which is the call the fresh proof is given for (SEC-59, R180).
- **PAY-11 Disputes.** When a provider reports a chargeback, the system records it, announces `payment.disputed` and puts it in an admin queue. It takes no automatic action against the member.
- **PAY-12 Payments made outside.** Admins can record cash, a check or a bank transfer against an invoice, with a note.
- **PAY-13 Receipts and invoices** are emailed and always available in the portal. An invoice that is raised and not charged at once, as for a member who pays by cash or by check (MIG-27), is told to its payer when it is raised (MSG-2, R182).
- **PAY-14 Reconciliation.** Admins can compare the ledger with what each provider reports for a period and see every difference.
- **PAY-15 Accounting export** (Next) through `accountingExporter`, with a plain file export at launch. The treasurer keeps the books in QuickBooks Online, so that is the first package a provider is written for (D93). What its API needs is to confirm when that provider is built.
- **PAY-16 Never twice.** A retry, a double click or a repeated webhook never produces a second charge or a second refund (API-4). A charge is ordered first and carried out afterwards. The operation that wants money taken records the order in its own transaction, and a worker then asks the provider and records the outcome (section 5.5). So a charge exists if and only if its order was committed, no database transaction waits on a payment company, and a crash at any point neither loses a charge nor makes a second one. An operation that orders a charge answers that it is pending, and the client reads the charge until it is settled. A refund, and removing a saved method at a provider, go the same way. Beginning a checkout is the one call to a provider that is made inside an operation (section 8.2). Making the payment call inside the operation, as P8 allows, loses: every such operation would have to prove by itself that a retry cannot charge twice. This is proposed, and it is asked (R161, question 71). A charge that was sent and whose answer is not known is in a state of its own. It is never recorded as failed and never tried again as a new charge. It is settled only by reading the charge at the provider by the system's own id, or by repeating the same call with the same key (section 8.2, R162).
- **PAY-17 Discounts and coupons** through `priceRule`: a code that takes an amount or a share off a membership, a class or an event, with limits on who may use it, how often and until when. Wild Apricot's discount codes are in use, so this is needed at launch (D52).
- **PAY-18 Donations** (D91). The member system takes them itself at launch, through the same payment providers: a donate page open to the public, and an optional donation line at any checkout. A donation is one-time or recurring, from a member or the public, and the member system owns a recurring one's schedule as it does for dues (PAY-6). Each gets an emailed receipt whose wording the treasurer supplies, saying what a nonprofit's receipt must say. A recurring donation can be stopped from the portal, or from a link in any of its receipts (SEC-32). Donations taken at a register are read into the same ledger (PAY-61), so all of them are seen in one place. A recurring donation is charged on its own day, the day it was first given. Where that is the payer's billing day, it joins whatever else is due in one charge (PAY-33). It is not moved to the billing day: a donor from the public has none, and a member's gift would move to a day they did not choose (R171). Wild Apricot's donation page is in use, so this is needed at launch (D52).
- **PAY-19 One-off charges.** Admins with the permission can raise an invoice to a person for a stated reason (a no-show fee, a replaced saw cartridge). It is paid like any other. A kind of invoice can be marked as blocking new registrations until paid (EVT-21).

### 8.4 Failed payments: getting them fixed

Failed payments are common, and each one is dues the hackerspace loses unless a person acts.

- **PAY-20 Head it off.** A member whose card will expire before their next renewal is told ahead of time. A yearly renewal is announced ahead, since the amount is large and long forgotten. Where a provider can update expired cards by itself, that ability is used. After launch (Next, D112), a member can keep a second payment method that is tried when the first fails.
- **PAY-21 Read the reason.** Every failure is sorted into the fixed set in section 8.2, and the reason picks the response. A "try again later" failure is retried automatically, on days 3 and 7 after the first failure (D63). A "this method will never work" failure is not retried at all: the member is asked for a new method at once. The other two reasons follow these two. "The payer must act" is not retried either, and the member is told at once, because no retry succeeds until they have acted. "Provider fault" is retried as "try again later" is, because nothing is wrong with the method (R183).
- **PAY-22 One recovery case per failed renewal.** The case opens on the first failure and stays open until the invoice is paid, the membership ends, or admins close it with a reason. Where it stands is derived (P6): retrying, waiting on the member, with admins, recovered, ended. A case cannot be lost or forgotten, because it is not a task anyone has to create.
- **PAY-23 A sequence that widens.** The member is contacted in steps, each on more channels than the last: email and a portal banner first; then a Slack direct message and a text, where the member has linked Slack and agreed to texts; the reader's display at every badge-in while in grace; and a final notice before access stops. The grace period is 14 days, with access continuing throughout and stopping when it ends (D63). The steps, their timing and their wording are settings, starting from those figures. Every step first checks that the case is still open, so a payment that has been fixed silences everything at once.
- **PAY-24 The fix is one tap.** Every message carries a link that opens the payment page for that one recovery case directly. The link works for a limited time and for that one purpose only (SEC-32). The member enters a method in the provider's fields, the overdue invoice is charged immediately, and the result is shown on the spot. Standing returns to good the moment the payment succeeds. The method the member enters pays what is overdue and becomes their saved method for later renewals in the same step, with no further proof (D130). Attempts through one link are counted against that link and against the limits on card testing (SEC-12). "On the spot" means that the page reads the charge until it is settled, which takes a moment (PAY-16). What follows a payment cannot refuse it. Whatever could refuse is checked and reserved when the charge is ordered: a unit is held, a discount code's use is claimed, the agreements are checked. What follows the payment then only records. A payment that was received is never rolled back. Where what follows still fails, the payment stands and the payer holds a credit, which the treasurer's role decides on (R163). A checkout that the public starts, to join or to donate, is read and completed with a secret of its own, shown once when the checkout starts and kept as a fingerprint. The checkout's id is no credential, because an id is written to the log, to hooks and to the audit trail (SEC-12, R192).
- **PAY-25 Other ways to pay.** From the same page a member can pay the one invoice through a different provider without saving a method, and admins can record cash or a check (PAY-12).
- **PAY-26 A person follows through.** On day 7 without a fix (D63), the case goes to the admin role that handles membership (P13). The recovery queue shows each case: member, amount, days overdue, reason, what has been sent and whether the case's link was opened, the last personal contact, notes and the next step. Nothing tracks whether a message was read, so the link is what can be known (R172). Admins can log a contact, record a promised-by date, hold the sequence for a hardship, or extend the grace for one member with a reason.
- **PAY-27 Admins see it where they work.** A daily summary goes to the admin channel in Slack: new failures, cases that now need a personal contact, and what was recovered. No member's payment state is ever posted where other members can see it (SLK-9).
- **PAY-28 Household members are told.** Before a Family plan's access stops, every person on it is told, not only the payer.
- **PAY-29 After lapse.** A lapsed member gets a short series of messages with a one-tap way back. Rejoining restores the membership without repeating orientation, and certifications that have not expired still count. A member who comes back after their membership has ended starts a new term that day, and that day becomes their billing day.
- **PAY-30 Services too.** A failed service renewal goes through the same process, on a case of its own (PAY-34).
- **PAY-31 Measured.** Recovery rate, days to recover, the amount at risk, failures by reason, and which step led to the fix (REP-4).

### 8.5 One account, one bill

Tracking what each member pays for across dues and extra services, and chasing each separately, is a major pain today (D29, section 2.1). Here all of it is one account.

- **PAY-32 One account page per payer,** the same for the member and for admins: the membership, each service with its unit, the state of each, the next charge with its breakdown, the payment method, the history, and any open recovery case.
- **PAY-33 One billing day, and one charge for whatever falls due on it** (D75).
  - Every account has one billing day: the anniversary of the day the member signed up (D78). For a monthly term that is the same day each month, and for a yearly term the same date each year. A member who signed up on a day that a shorter month does not have is billed on that month's last day. The billing day is counted from the payer's first paid membership term here, and a new one begins only when a member comes back after their membership ended (PAY-29). For a membership that Wild Apricot still bills, none is kept: it is read from the mirror, as the day after the paid-through day there, so that shadow billing asks on the day the source would charge (MIG-15). The step that switches the membership writes the billing day from that same day, so the first charge here falls where the source's would have (MIG-14, MIG-17, R186).
  - Each thing on the account keeps its own term and is billed on the billing day when that term comes round. Paying for the membership by the year does not make a monthly tote yearly: the tote is billed on that day every month, and the membership on that day once a year.
  - Whatever falls due on the same day is collected in one charge, with one receipt that lists each line. For a member who pays monthly, dues and tote are always one charge. For a member who pays yearly, the tote is a small charge of its own in the months when the membership is not due, and joins the membership's charge in the month when it is.
  - A service taken partway through is charged for the days up to the next billing day, so that it falls into step (PAY-43).

  This is how subscription billing is usually done.
- **PAY-34 A follow-up for each thing that failed** (D106). When a charge fails, each thing that was on it gets a recovery case of its own: one for the membership, one for each service. Each case has its own messages, its own link and its own retries from then on, so a member can put one right and leave another. A failed tote puts only the tote into grace, never the membership (PAY-30). Messages still keep to the limits of NTF-7.
- **PAY-35 The payments board.** Admins have one list of everyone who is behind on anything, membership or service: the amount, how many days, what is affected, and where the recovery case stands. From it they can open the person, log a contact or send a message.
- **PAY-36 Updating is easy.** A member changes their payment method or their details in the portal. A link in any message about a failed payment pays what is owed and saves the new method in one tap (PAY-24), and a volunteer can help in person (ADM-10, ADM-11). Replacing a saved method any other way is the member's own act, signed in and with a fresh proof (PAY-9).
- **PAY-37 Withdrawn** (D148). It had members asked once a year, and whenever a message to them failed, to confirm their contact details.

### 8.6 Changing plan: proration

A member who changes plan partway through a term has paid for time on the old plan that they will not use, and owes for time on the new one. Proration settles the two fairly (D47).

- **PAY-38 By the day.** The unused part of what was paid is the old plan's price for the term, times the share of the term's days still to come. The cost of the new plan for those same days is worked out the same way. The change is the difference between the two. Amounts are worked out in the smallest currency unit and rounded once, at the end, in the member's favor.
- **PAY-39 Shown first.** Before the member confirms, the page shows the credit, the charge, the difference, when the change takes effect and what the next renewal will be. An admin sees the same figures, and the API gives them as a preview that changes nothing.
- **PAY-40 Moving up.** A change to a dearer plan takes effect at once, and the difference is charged then to the saved payment method. If that charge fails, the plan does not change.
- **PAY-41 Moving down.** A change to a cheaper plan takes effect at the next renewal by default, so there is nothing to credit. Where the hackerspace allows it at once, the credit stays on the account and is used against coming charges. A credit is paid out as a refund only by an admin (question 9).
- **PAY-42 On the ledger.** A proration is two lines on one invoice, a credit for the old plan and a charge for the new, each stating the days and the rate it was worked from, so anyone can check the sum. Nothing already on the ledger is edited (P7).
- **PAY-43 The same arithmetic everywhere.** Changing between monthly and yearly, taking or ending a service partway through a term (PAY-33) and resuming after a pause all use the same proration, from one piece of code (P5). Adding a person to a Family plan, or taking one off, is not among them and moves no money: a plan has one price whatever the number of people on it (MEM-3), so there is nothing to prorate (R166).
- **PAY-44 The billing day never moves.** A plan change keeps the member's billing day (PAY-33). A change in the length of the term, monthly to yearly or back, takes effect on the next billing day.

### 8.7 Moving a member from one payment provider to another

Because the member system owns the schedule and the ledger (P14, PAY-6), which payment provider holds a member's saved method is a detail that can change: for one member who prefers another way to pay, or for the whole hackerspace if it changes payment company.

- **PAY-45 What moves, and what does not.** Only the saved payment method moves. The membership, its plan, its billing day, its paid-through date, its services, its invoices and its history are the member system's and are untouched. The member's next charge is made through the new provider.
- **PAY-46 One method for renewals, at one provider, at any moment.** An account has exactly one saved method that renewals are charged to, so a member can never be charged by two providers for the same thing. The change from the old method to the new one is a single step. A second method kept as a backup (PAY-20) can be at a different provider.
- **PAY-47 A member moves by saving a method at the new provider,** in that provider's own fields, signed in to the portal and with a fresh proof, since it replaces a saved method (PAY-9). A link in a message takes them to that page. The member system then uses the new method for the next charge and removes the old one at the old provider. No card number passes through the member system at any point (PAY-1).
- **PAY-48 Saved methods can be handed over between providers, where both allow it.** Some payment companies will transfer saved cards to another company directly, without the member doing anything. Where that is possible it is arranged between the two companies, and the member system records the new reference each member's method now has. A provider declares whether it can receive methods this way. Whether a given pair of companies will do it is to confirm with them.
- **PAY-49 Moving everyone.** When the hackerspace changes payment company, the old provider is set to closing (INT-15): no new methods are saved there, and it goes on charging the members who have not yet moved. Members are asked to save a method at the new provider, with the same widening sequence and admin queue as a failed payment (section 8.4), and a list shows who has moved and who has not. Nobody loses access because a move is under way. A member is asked to save a method with nothing owed in three cases: a provider that is closing, a card that could not be taken over (MIG-5), and a legacy subscriber who is invited (PAY-59). Each is asked the same way. The message leads to the payment page in the portal, where the person signs in, and it carries no link that saves a method by itself. A link of that kind would let whoever holds the message put their own card on a member's account, and SEC-32 has none. A member who was asked and has not yet saved one is an item of the queue for failed payments (QUE-3, R173). This is proposed, and it is asked (R178, question 76).
- **PAY-50 The past stays where it happened.** A payment remains tied to the provider that took it. A refund or a dispute on it goes through that provider, which is why a provider that is no longer charging is kept as history only until nothing can still come back to it.
- **PAY-51 Seen in reports.** Members by provider, the progress of a move, and what each provider took and cost over a period.

Leaving Wild Apricot is the same idea one level up: the membership stays, and what bills it changes in one step (MIG-14).

### 8.8 Subscriptions that already live at a provider

The member system replaces the small legacy program that records legacy members' PayPal subscription payments in Wild Apricot today (D89, section 2.1). The rules below are written for any provider that runs a subscription of its own; PayPal is the one that exists.

- **PAY-52 Recorded, not run.** A legacy subscription belongs to the member's own agreement with the provider. The member system does not charge it, retry it or change its amount. It records what the provider reports. This is the one exception to owning the schedule, and it covers only subscriptions that already exist (PAY-6). PayPal itself calls this kind of notification a legacy method that it still supports (section 21).
- **PAY-53 What is held for each.** The provider, the provider's id for the subscription, the member and membership it pays for, the amount and interval last seen, and the last notification. The id is the key (D90). It is copied from the field in Wild Apricot that holds it today (MIG-33).
- **PAY-54 The listener.** One API operation receives the provider's notifications. It is that provider's "verify and read a webhook" (section 8.2), and it is called with no sign-in, so each message is proven genuine before anything is done (SEC-26). It goes through the webhook queue like any incoming webhook (OPS-13). For PayPal's notifications, which can only be proven by asking PayPal back, the steps are:
  1. Store the message on the webhook queue and answer at once. The address is rate-limited like any public one (SEC-7). The job that processes the message does the rest.
  2. Send the message back to PayPal exactly as it came, and go on only when PayPal answers that it is genuine. One that PayPal does not confirm is discarded and counted (SEC-28).
  3. Check that it was meant for the hackerspace's own PayPal account.
  4. Set aside one already handled, judged by the payment's id together with its status, since PayPal warns that the id alone is not enough (section 21).
  5. Apply a subscription's messages in the order of PayPal's own times (INT-16).
- **PAY-55 Finding the member** (D90, D132). First by the subscription's id. If no subscription on record has that id, by the payer's email address, when exactly one person has it: the id is then kept so that the next notification matches directly, and the audit trail says the match was made by email. No other condition applies and nobody has to confirm the match. In every other case the payment is held, whole, in a queue for the treasurer's role to assign (QUE-3). A payment received is never dropped and never guessed.
- **PAY-56 What each notification does.**

  | The provider reports | The member system |
  |---|---|
  | A payment received | Records the payment in the ledger against the member's dues for that term, and moves the paid-through date forward. Whether a receipt is sent is a setting, since PayPal sends its own |
  | A payment failed or skipped | Opens a recovery case (section 8.4). The messages ask the member to fix it at PayPal or to save a card in the portal, since the system cannot retry it |
  | The subscription canceled or ended | Marks it ended. The membership runs to its paid-through date, and the member is invited to save a method in the portal. It is not taken as resigning |
  | A refund or a reversal | Records it against the payment (PAY-10, PAY-11) |
  | Anything else | Kept with the subscription's history, and acted on by nobody |

- **PAY-57 What PayPal takes is what is recorded.** A legacy subscription may take an amount that differs from today's price for the plan. What is received is recorded as it is. Whether an old rate is honored for the term or leaves a balance owing is a setting the board decides (question 55).
- **PAY-58 A payment that does not come.** Because the provider holds the schedule, silence is news too. The next payment is expected one interval after the last. When it is some days late (a setting) with no word from the provider, standing follows the dates as for anyone (MEM-6) and the same recovery case opens.
- **PAY-59 Moving a legacy member to a saved method.** A subscription cannot be handed over the way a saved card can (PAY-48); the member has to act. What moves a legacy subscriber is that act of their own, made with a saved method on file. Nothing moves them by itself, and no admin moves them (R184). They save a method in the portal, the first charge to it is set for their paid-through date, and they are shown how to cancel the subscription at PayPal. If the hackerspace's PayPal account is able to cancel it for them, the system does that in the same step (to confirm). The membership has one biller throughout (MIG-14): a PayPal payment that still arrives after the move is recorded as a credit and queued for the treasurer to refund or apply, never kept silently.
- **PAY-60 Seen in reports.** Legacy subscribers and what each pays; notifications matched by email; payments held unassigned; subscriptions gone quiet; anyone paying twice; and the count running down over time.

### 8.9 Payments taken at a provider's own register

The store stays in Square (D88): its products, its stock and its register are Square's. What the member system wants is the money in one view.

- **PAY-61 Read in, not rung up.** A provider that declares the ability reports the payments taken at it outside the member system. Each is read into the ledger as a sale made elsewhere: the amount, the tax the provider collected where it reports it, the time, the place, and the person when the provider knows the customer and exactly one member matches. A sale with no person belongs to nobody, which is normal at a register.
- **PAY-62 Never counted twice.** A payment the member system itself started at that provider is known by its id and is not read in again.
- **PAY-63 It changes nobody's standing.** These rows are for the treasurer's one view of the money, the reports and the accounting export (PAY-15). They are not dues, they pay no invoice, and no access depends on them.
- **PAY-64 Square is also a way to pay.** It is an ordinary payment provider under section 8.2 as well: a member may save a card there and have renewals and services charged to it, by the same rules as at any other provider (PAY-4, PAY-46).

### 8.10 Sales tax

Most of what the hackerspace charges is not taxed, and a little of it is. The table is a reading of what Florida's statutes and its Department of Revenue say (section 21), given so that the design is the right size for it. It is not advice (PAY-72).

| Kind of charge | Florida sales tax | How sure |
|---|---|---|
| Membership dues | Exempt, because the hackerspace is a 501(c)(3). The statute exempts dues, membership fees and admission charges imposed by such an organization | High |
| A class fee, for instruction | Not taxed. Instruction is not among the services Florida taxes | Fairly high |
| A class's materials or kit, charged as its own line | Likely taxed, as a sale of goods. No source read settles it | Medium |
| A storage tote or pallet space | Not taxed. The tax on renting commercial property has been repealed | Fairly high |
| A donation with nothing given in return | Not a sale | Fairly high |
| Merchandise and consumables | Taxed. A nonprofit's exemption certificate covers what it buys, not what it sells, and it registers to collect tax on its sales | High |

The combined rate in Tampa was 7.5% when this was written: 6% for the state and 1.5% of county surtax. The surtax can change from one year to the next.

No payment provider works tax out: by their documentation, AffiniPay, PayPal and Square's payment call charge the amount they are given (section 21). Wild Apricot works tax out itself today (section 2.1), and the member system does the same (D95).

- **PAY-65 The member system can charge sales tax, and charges none until it is told to** (D95). Every kind of charge starts untaxed. A kind of charge is taxed because the treasurer's table says so, never because of code.
- **PAY-66 The tax table.** It is kept by the treasurer's role, behind the highest level of the money area (section 13.3). Each kind of invoice line (a membership term, a service term, a class seat, a materials fee, a donation, a fee, and any kind added later) is in a tax class. A class is taxed or not. A taxed class names its taxes, each with a name, a rate and the day it starts. Two taxes can apply together, the state's and the county's, because that is how the rate is made up and how the return reports it. A new rate starts on its day and never changes an invoice already raised (P7).
- **PAY-67 One line can be set apart.** An event or a service can put its own line in a different class from the usual one for its kind: one class's materials fee is for goods the student takes home, another's is for the use of a machine.
- **PAY-68 Shown as its own amount.** Tax is worked out line by line, shown on the invoice and the receipt under the tax's name, and included in the one total the payment provider is told to charge. Where a provider accepts the tax as a separate figure, it is passed along. No provider is asked to work it out.
- **PAY-69 Refunds and the tax report.** A refund returns the tax with the amount it belonged to. For any period the tax report gives taxable sales, untaxed sales by class and the tax collected under each tax, in the shape the return asks for. Tax collected at a register is read in with each sale (PAY-61), so one report covers all of it. The same figures go into the accounting export (PAY-15).
- **PAY-70 Kept simple on purpose.** Everything is sold at one place, the building, so the rate never depends on the buyer's address. Prices are shown before tax. Marking a buyer as exempt, such as a school that holds a certificate of its own, is not built at launch.
- **PAY-71 A tax service can be dropped in later.** Working tax out is a rule (`taxRule`, INT-10). A rule that asks a tax calculation service could take the place of the one that reads the table, if the hackerspace ever sold to buyers somewhere else. None is planned.
- **PAY-72 Confirmed before it is switched on.** The table at the top of this section is where the treasurer's accountant starts, not the answer: the accountant confirms each row before a rate is switched on. Switching a class to taxed records who did it and on whose advice (AUD-1).

## 9. Certifications

A certification is the single record that a person has completed something and is still current in it. That one mechanism carries tool sign-offs, class order, refreshers, orientation and who may teach.

- **CERT-1 Definition.** A certification has a name, a description, how long it stays valid (or forever), which course grants it, which course refreshes it, and who may grant it by hand.
- **CERT-2 Devices and areas require certifications.** A device lists the certifications a person must hold to use it, beside its line for each age band (AGE-4). Several devices can share one (six identical printers), and one device can need several.
- **CERT-3 Granted by completing a class.** When an instructor marks an attendee as having completed a class, the certification its course grants is recorded with the class as its source (EVT-10).
- **CERT-4 Granted by hand.** A person allowed to grant a certification can do so directly after a one-to-one check, with a note. Who may grant what is itself recorded (question 24).
- **CERT-5 Order: X before Y.** A course lists the certifications a person must hold before registering. Completing the wood shop safety class grants the certification the router table class asks for. A course that controls no device can still grant a certification, so any chain of classes can be expressed.
- **CERT-6 Certifications expire.** A certification can be given a validity period. Where it stands is worked out from its dates alone (P6):

  | State | Meaning | Counts at a device, or for a course that requires it |
  |---|---|---|
  | current | Inside its validity period | Yes |
  | due for renewal | Still current, and inside the renewal window before it runs out | Yes, with a reminder |
  | expired | Past its validity period, but still within the time it can be renewed | No |
  | lapsed | Expired for longer than that | No. It has to be earned again from the start |

  A certification with no validity period is always current.
- **CERT-7 Renewal.** Renewing a certification gives it another validity period without earning it again (D53). Each certification says:
  - how it may be renewed: by its refresher course, usually shorter than the original; by retaking the full course; by a new grant from someone permitted to give it; or by an online course where there is one (CERT-14);
  - how long before it runs out renewal opens;
  - how long after expiry it can still be renewed, before it lapses.

  Renewing early loses nothing: the new period runs from the end of the old one, not from the day of renewal. Only holders of the certification, current or expired, can register for its refresher.
- **CERT-8 Warning before expiry.** The holder is told ahead of time, more than once, with a link to the next refresher. If no refresher is scheduled, the expiring holders count as class requests for it (EVT-17), so the people who schedule classes see the demand before anyone is locked out.
- **CERT-9 Revocation.** Admins with the permission can revoke a certification at once, with a reason. Access to what it gates stops immediately.
- **CERT-10 The member's view.** In the portal a member sees every certification they hold, when each expires, every device and what it would take to use it, and the next class that would get them there (P11).
- **CERT-11 Who may teach.** A course names the certification its teacher must hold ("Instructor: laser cutter"). Becoming an instructor for a course is being granted that certification.
- **CERT-12 Existing records.** Certifications already earned are brought in at migration with their original dates (question 38), approvals to teach included. Where a validity period is set for a certification that had none, it runs for existing holders from the day it is set, so that nobody expires on the first day.
- **CERT-13 History.** Every grant, renewal, expiry and revocation is kept with who did it and on what evidence.
- **CERT-14 Granted by an online course** (Next). Where a certification is earned by passing an online course with a quiz, as the second laser cutter is today, a `learningProvider` reports the pass and the certification is granted, provided the person holds what that certification itself requires.

Open in this area (question 24): whether an expired first certification should also switch off the one built on it, and whether regular use of a device should count as a refresher.

## 10. Access to devices and areas

### 10.1 The decision

- **ACC-1 One decision.** `accessDecision` takes a person, a device or area and a moment, and answers allowed or not with reasons. Every path uses it: a reader's check, the portal's "what can I use", an admin's "why was this refused", a cached list for an offline door, a push to an outside door system.
- **ACC-2 What it checks, in order:**
  1. The credential resolves to one person.
  2. The person is not suspended.
  3. The device or area is in service and free.
  4. The person has a reason to be there: a membership in good standing or grace whose plan covers this area at this hour, a pass for a class happening there now (section 11.7), or an admin role.
  5. The person's required agreements are current.
  6. The person is old enough for this device or area, and their guardian is present where their age band requires it (section 7.4).
  7. The person holds every certification the device or area requires, unexpired.
  8. Any `accessRule` a provider adds.
- **ACC-3 Reasons are fixed codes** with a message for the person: `credentialUnknown`, `badgeExpired`, `badgeReplayed`, `enrollmentRevoked`, `suspended`, `outOfService`, `inUse`, `noMembership`, `membershipPending`, `membershipLapsed`, `membershipPaused`, `outsideHours`, `passNotValidNow`, `passNotValidHere`, `agreementMissing`, `ageLimit`, `guardianRequired`, `certificationMissing`, `certificationExpired`, `ruleDenied`. The reader shows the first; the portal shows all of them (P11).
- **ACC-14 Asking without acting.** An integration with the right permission can ask "may this person use this device?" and get the same answer without opening anything or writing an access record. It is the access check a reader makes (ACC-8) with `action` set to `ask`, and it is the general authorization API for other systems. Asking is a permission of its own. A reader's key and the card system's key never hold it (ACC-24), so a key taken from a reader cannot try codes without leaving a record of each.
- **ACC-16 Hours.** A plan and an area can each carry a schedule. Members have 24/7 access today, so the schedules start empty; they exist for a plan or an area that should be limited.

### 10.2 Credentials

- **ACC-4 Two ways to be recognized** (D46). A member is let through a door or onto a device by the badge or the access card. A registration can carry a third credential, the class pass:

  | Credential | What it is | Where it works | Strength |
  |---|---|---|---|
  | The badge | The code on the member's phone, shown as a QR code that changes every few seconds (section 10.3) | At any reader with a camera or 2D scanner to read it | A photo, screenshot or forwarded copy of it is useless within seconds |
  | The access card | The security code card assigned to the member at orientation | At any reader that reads cards, including the ones in place today | Fixed, so it can be copied or cloned, depending on the card type |
  | A class pass | The QR code in the confirmation of a registration (section 11.7) | At a reader with a camera or 2D scanner, within the limits its class sets (EVT-34) | Fixed, but narrow: one class, named places, a few hours |

  Each device or area says which of these it accepts. A printed code on a card or sticker, where one is wanted, is a credential of its own: a long random value bound to one person, and never the card's number, so that a card's number shown as a barcode opens nothing.

- **ACC-6 The access card** is never the member number and can be replaced in one step when lost. A person can hold more than one at once (D195): each is a credential of its own, bound, replaced and unbound by itself, and losing one changes nothing about the other. It serves people without a suitable phone, readers with no camera, and doors that must work with the network down (section 10.5).
- **ACC-21 Today's card system asks the member system.** Instead of looking cards up in a database of its own, the card system will call the member system's API with the access card number and get back an approval or a refusal (D45, D49). It is one more caller of the access check (ACC-8), and its integration key holds that single permission: it cannot sign in, read a member, or reach any other part of the API. The key's shape is fixed: the access check with `start`, the bare answer of yes or no with nothing about the person, and no other operation (ACC-24). It works only from the building's own network (SEC-60). The cards members already carry keep working, and one decision covers both credentials. To confirm before this is built (question 18): the type of card in use and the length of its number, since a short number can be guessed, and where the card system would keep its key.
- **ACC-22 The card is expected to be retired over time** (D46), with the badge taking its place. The design allows for that without forcing it:
  - Card acceptance is a setting per device and area, so it can be switched off in one place at a time and finally everywhere.
  - A report shows how many entries still use a card, where, and which members have never used the badge, so the hackerspace can see when retiring it would hurt nobody.
  - Two things have to be settled before the last card goes. Members whose phones cannot show the badge need another way in. And the plan for a network outage rests on cards, so readers that can check a badge without the server would have to come first (section 10.5).
- **ACC-17 Raising the bar.** A sensitive action (overriding an out-of-service device) can be set to require the rotating badge and refuse static credentials. That guards against a copied card. It is not proof that the person holding the phone is the member (ACC-26).
- **ACC-18 Issuing a card.** A blank card is bound to a person by scanning it, in person. The instructor of an orientation class binds cards for the people completing that class, as happens at the end of orientation, and the membership role binds one for anyone (PRM-3). Binding a card that already belongs to someone is refused. A person can hold more than one card, so binding a new one unbinds no other: a card is replaced or unbound by itself (ACC-6). Unbinding a card, and revoking another person's enrollment, go with the same permission. The person is told on every channel they have when their card changes (NTF-9).

### 10.3 The rotating badge

The badge shows two things at once: which member's enrollment this is, and that the code was made in the last few seconds with that enrollment's key. It resists copying by a bystander. It does not prove that the person holding the phone is the member, because enrolling needs only the member's sign-in (ACC-26) and the server cannot tell a phone's key from one made elsewhere.

**Enrolling a phone.** The first time a member opens the badge in the portal on a phone:

1. The browser creates a key pair using the phone's built-in cryptography, with the private key marked non-extractable. No script, including ours, can read the private key; it can only be asked to sign. Ed25519 is the only type (D99). A phone whose browser cannot do it is told so plainly and asked to update the browser, and the member uses their access card meanwhile (ACC-6). The badge's format carries a version, so another type can be added later if too many phones are left out.
2. The key pair is kept in the browser's on-device database.
3. The public key is sent to the server, which records an enrollment for that person: an id, the public key, a label for the phone, and when it was created and last used.

**Showing the badge.** Every eight seconds the phone signs a short message and shows it as a QR code:

```
mb.v1.<base64url(personId|enrollmentId|issuedAt)>.<base64url(signature)>
```

`issuedAt` is the phone's clock in seconds. The whole code is about 120 characters. Making it needs no network: the key is on the phone, so the badge works with no signal.

**Checking the badge.** When a reader sends the code, the server:

1. Parses it and finds the enrollment. An unknown or revoked enrollment, or one that belongs to someone else, is refused.
2. Verifies the signature against the enrollment's public key.
3. Checks the time: the code must be no more than 15 seconds old and no more than 5 seconds ahead of the server's clock.
4. Checks for replay: `issuedAt` must be later than the last one accepted for this enrollment. The check and the update are a single atomic step, so two readers sent the same code at the same moment cannot both win. It is kept for each enrollment, so two phones of one member whose clocks differ by a few seconds do not refuse each other.
5. Hands the person to the access decision.

Requirements:

- **ACC-5** The rotating badge works as described above. The person and the enrollment are named in a code by their random ids (SEC-10), never by record numbers.
- **ACC-26 Enrolling needs only that the member is signed in** (D116). A phone is enrolled from a sign-in session, however that began, with no confirmation in the building and no admin's approval. It cannot be done in a hand-over, from a single-purpose link, or with a personal token or a key (SEC-33, SEC-32, PRM-14), since in none of those is the member signed in. A member can enroll more than one phone, up to a set number, a setting. The member is told of a new enrollment on every channel they have (NTF-9), and the reader's display says so at their next badge-in.
- **ACC-27 Withdrawn** (D131). It had the badge stop working unless the phone had been online within a set time. The badge works offline with no limit, as copied.
- **ACC-28 What ends an enrollment.** The member revokes it (POR-5), or an admin with the permission revokes it for them (ACC-18). Signing out on a phone discards its key, and the server revokes that enrollment. When a sign-in session runs out, the badge goes on working. That is what lets it work offline with no limit: the phone never has to check in with the server (D131, POR-4). A suspension revokes nothing: the access decision refuses a suspended person, and the badge works again when the suspension is lifted. Whether ending every sign-in session of a person (SEC-21) also revokes their enrollments is a setting, which starts as yes (R30).
- The phone side (showing the badge, enrolling, listing and revoking enrollments) is POR-4 and POR-5.
- The portal compares the phone's clock with the server's whenever it is online and tells the member if the clock is too far off to work.
- A reader that accepts badges needs a 2D scanner that reads phone screens, and must pass the scanned text through unchanged. The code contains dots, dashes and underscores, so a reader must never split or trim on them.
- Which browsers support this signature type, and what share of members' phones that covers, is to confirm (question 42).
- Some phones clear a website's on-device storage after weeks without use unless the site is installed to the home screen. The portal asks the browser to keep its storage, encourages installing, and makes enrolling again a single step when the phone is online.

### 10.4 Readers and the access check

A reader is the small controller at a door or a machine: a microcontroller with a scanner module, a relay and a small display is enough. It is deliberately simple: scan, ask, act.

**To the API a reader is not a special kind of client. It is an integration like any other** (section 5.3, D38). Every operation a reader uses is one that any integration with that permission could call, and nothing in the system is built for readers alone: no separate credential, no separate set of addresses, no separate health monitor. What this section specifies is about doors and machines whoever is asking: the access check, sessions, out of service, and what happens offline.

- **ACC-7 Putting a reader in place** (D109, D126). The shop steward of a shop sets up any device or area in that shop, a door to it included: what it requires, which credentials it accepts and what it does when the network is down. The steward then creates the reader's key. A system admin does the same for what belongs to no shop, such as the front door, and can do it for any shop (ACC-29). The key is loaded into the reader. Creating a reader's key belongs to the access area's highest level (section 13.3) and asks for a fresh proof (SEC-59). No other kind of key can be made that way, and system admins see new keys in a daily summary (SEC-28). The key is shown once and can be disabled or replaced at any time, like any key. Because the key is limited to what the reader guards, the reader never has to say which device it is asking about.
- **ACC-24 What a reader's key may do.** A reader's key has one fixed shape, whoever makes it. All that is chosen when it is made is what it guards (one device or area, or several devices, ACC-20) and which kinds of credential the reader's hardware can read. The key can:
  - make the access check with `start`, and get the full answer. It cannot `ask` (ACC-14);
  - end a session that the same key opened, and no other;
  - read the state of its own device or devices;
  - fetch the cached list and send in the decisions it took offline, where what it guards is set to cached list, and only then (ACC-11).

  The server refuses a credential of a kind the key's reader cannot read, with the same answer as for a code that belongs to nobody. So an access card's number is accepted only from the key of a reader that reads cards. The card system's key is narrower still (ACC-21). A `start` from an address not seen before for that key is marked on the access record itself (ACC-13) and alerts (SEC-28).
- **ACC-29 Every device and area belongs to one shop or to none** (D126). The record of a device or an area names its shop, and that is what a shop steward's role is limited by (PRM-5). What belongs to no shop is a system admin's. An area is also marked as an outside door of the building where it is one (EVT-34).
- **ACC-8 The access check.** One request, one small flat answer with every field always present:

  ```
  POST /api/v1/access/check
  MH-Integration-Key: <integration key>

  {"credential": "mb.v1.aEs3bVEyeFZ0OVJmTHAz...", "action": "start"}
  ```
  ```
  {"allowed": true,  "reason": "",                     "line1": "Sam R.",        "line2": "Laser 1 ready",     "sessionId": "c9Xv2LrT7mQpZ4kWb8NsYd", "seconds": 14400}
  {"allowed": false, "reason": "certificationMissing", "line1": "Not certified", "line2": "Take Laser Basics", "sessionId": "",                       "seconds": 0}
  ```

  This is the whole of what a simple device has to implement (API-11): send the credential it scanned, read `allowed`, switch the relay. The credential can be the badge code, a class pass's code, an access card's number or a printed code; the device does not need to know which. The server does: from each key it accepts only the kinds that key's reader can read (ACC-24). Everything else in the answer is optional for it to use. The card system's key receives the bare answer, `allowed` alone with the other fields left empty, since it should learn nothing about the person (ACC-21). Which answer a key gets is fixed by its kind and is not chosen when it is made (ACC-24).

  `action` says what the caller is doing. `start` opens the door or starts a session and is recorded as an entry. `ask` only asks: nothing opens and no entry is recorded (ACC-14).

  Every decision is HTTP 200, allowed or not, so the caller branches on one field. Other statuses mean the caller itself has a problem (wrong key, too many requests, server fault). `line1` and `line2` are sized for a two-line display. An allowed answer can still carry a notice in `line2`, such as a payment that is overdue (PAY-23).

- The other access operations:

  | Operation | Purpose |
  |---|---|
  | `POST /api/v1/access/sessions/{id}/end` | The member badged off, the time ran out, or the tool went idle |
  | `GET /api/v1/devices/{id}` | The device's state: in service or not, free or in use. A reader with a display asks for this now and then, and each time it asks it is also showing that it is alive (INT-14) |
  | `GET /api/v1/access/allowlist` | Only where the offline setting permits: the static credentials that would be allowed, as hashes |
  | `POST /api/v1/access/offlineDecisions` | Decisions made while the server could not be reached, sent later with their times |

- **ACC-9 Sessions.** An area's reader opens the door for a moment. A device's reader starts a session, and each device is set to one of two ways of ending it (D79):

  | Setting | How it works | What is recorded |
  |---|---|---|
  | On only | The member badges on, and the device is enabled for a set time and then switches off by itself. Badging on again before it runs out extends it | Who started it and when |
  | On and off | The member badges on, then badges off or presses Done when finished. A time limit, or the reader reporting the tool idle, ends it if they forget | Who used it, and for exactly how long |

  The time is set for each device in both cases. Either way the record answers who was on a machine when something went wrong. Billing by use (section 22.3) would need the second setting.
- **ACC-10 A quiet reader is noticed** the way any quiet integration is: its key is marked as expected to call regularly (INT-14).
- **ACC-12 Out of service.** A person with the permission can mark a device out of service with a reason. Every check is refused with `outOfService` until it is returned to service, except for the people allowed to maintain it. A reader with a display shows the state without anyone having to scan.
- **ACC-13 The access record** (D101). Every scan at a door or a machine is recorded, allowed or refused: that is every `start`. A check made with no scan, an `ask`, writes no access record (ACC-14) and appears only in the request log. The record holds the key that asked, the device or area, the person if known, credential kind, time, answer and reason. An entry also says when it is a reader's claim from a time it was offline (ACC-11), when it came from an address not seen before for that key (ACC-24), and when it has been marked doubtful because the key that made it was taken (SEC-22). How long it is kept is question 37.
- **ACC-19 Reporting a problem.** Anyone signed in can report a problem with a device from the portal or from Slack. The report goes to the device's shop steward and its channel, and a steward can turn it into an out-of-service mark in one step.
- **ACC-20 One key, several devices.** A key limited to more than one device (a controller with several relays) names which device it is asking about in the request.
- **ACC-25 Unknown codes are capped** (D125). A reader that keeps seeing codes that belong to nobody is capped for its key, by the hour and by the day. Past either cap that key's unknown codes are no longer answered: the call is refused as over the limit (SEC-7), and admins are alerted (SEC-28). A code that belongs to someone is always answered at once, whatever the count, so nobody's guessing shuts a door on a member. The two caps are settings, set low enough that a guesser gets a few hundred tries at most (R31).

### 10.5 When the network is down

Each device and area has an offline setting, chosen on purpose (P9):

- **Refuse.** No server, no access. The default, and the right choice for dangerous machines.
- **Cached list.** The reader keeps the list from `allowlist` and uses it for static credentials while the server cannot be reached, for a limited time. The right choice for the outside doors, so a network fault does not lock members out.
- Never "allow everyone".

- **ACC-11** The offline setting works as above, within these limits:
  - The cached list is issued only to the key of a device or area that is set to cached list. Each fetch is recorded (AUD-2), and a fetch from an address not seen before for that key alerts (SEC-28).
  - The list holds hashes, and the hash of a short card number is reversed in seconds. So the list is treated as the cards themselves: when a reader on a cached list is taken or opened, every card on its list is replaced (SEC-22).
  - Decisions taken offline are uploaded afterwards. They are accepted only from the key of a device or area set to cached list, and only for times at which the server recorded that key as silent (INT-14). They are marked as the reader's claim, and never count towards a later decision, such as a guardian's presence (AGE-5).
- The rotating badge needs the server for its replay check, so at launch it works only while the reader is online. A reader that can verify badges by itself is a later option.
- The server is inside the building (D84), so losing the internet connection changes nothing at a door or a machine. The offline setting is for the rarer case: the building's own network, or the server itself, being down.

### 10.6 Outside door systems

- **ACC-15** (Later) Some door systems keep their own list of who may enter and decide by themselves. For those, an `accessController` provider pushes the answer of the access decision into the outside system whenever it changes: a membership lapses and the card stops working there. The outside system still decides nothing; it holds a copy. Today's card system does not need this, since it asks the API about each card (ACC-21). It is kept only for a door system that cannot ask.

### 10.7 An example reader: the laser cutter

A reader is something a volunteer can build in an evening from inexpensive parts (D74). This example puts one beside the laser cutter.

- **ACC-23 A worked example is kept current.** This section, and the program for it once building starts, are kept in step with the access check, so that a volunteer can build a reader from the documents alone.

**What the member does**

1. Opens the portal on their phone and taps the badge. A QR code appears and changes every few seconds.
2. Holds the phone a hand's width from the scanner mounted beside the laser.
3. Hears a beep and sees a green light and the words "Sam R. / Laser 1 ready". The laser can now be started.
4. When finished, presses the reader's Done button. The laser is disabled and the time on it is recorded.

A member who is not signed off sees a red light and "Not certified / Take Laser Basics", and nothing is enabled.

**The parts**

| Part | What to look for |
|---|---|
| A small computer on the network | A Raspberry Pi is the easiest to start with. A microcontroller with Wi-Fi, of the kind programmed with the Arduino tools, does the same job for less once the first reader is proven |
| A 2D scanner module | The embedded kind sold for kiosks and turnstiles, with a USB or serial connection. It must be a 2D scanner that reads from phone screens, which most do. It lights the code, decodes it and hands over plain text |
| A relay | A relay module the computer can switch, rated for the circuit it controls |
| Something to tell the member | Two lights and a buzzer are enough. A small two-line display can show the two lines the answer carries |
| A Done button | To end the session. Needed because the laser is set to "on and off" (ACC-9). A device set to "on only" has no use for one |
| A power supply and a box | |

**How it is connected**

```
  phone showing        2D scanner        small computer            member system
  the badge      -->   module      -->   (the reader)     <----->  POST /api/v1/access/check
                       USB or serial        |      |       HTTPS
                                            |      +--> lights, buzzer, display
                                            +--> relay --> the laser's enable circuit
```

**What the reader's program does**

This is the whole of it:

1. Wait for the scanner to hand over a line of text.
2. Send it, unchanged, to the access check with the reader's key (ACC-8), saying `"action": "start"`.
3. If `allowed` is true: switch the relay on, show `line1` and `line2`, keep the `sessionId`, and start a timer for `seconds`.
4. If it is false: show `line1` and `line2` with the red light. Do nothing else.
5. When Done is pressed or the timer runs out: switch the relay off and tell the server the session has ended.
6. Once a minute, ask for the device's state, so that "Out of service" shows without anyone scanning. Asking is also how the server knows the reader is alive (INT-14).
7. If the server cannot be reached: keep the relay off and say so. The laser's offline setting is "refuse" (section 10.5).

**What catches people out**

- **Use the scanner's serial mode, not its keyboard mode,** if it offers both. As a keyboard it types the code, and a keyboard layout setting can change characters such as the dash and the underscore, both of which the badge contains.
- **Let the scanner end each code with a line ending, and strip only that.** Everything else is sent exactly as scanned.
- **Switch the machine's own low-voltage enable or interlock circuit,** where it has one. Do not switch mains power with a hobby relay. Where mains has to be switched, use a properly rated contactor or a certified networked socket, fitted by someone qualified.
- **Off must mean disabled.** Wire the relay so that a reader with no power, or one that has crashed, leaves the machine off (SEC-24).
- **Check the server's certificate.** A reader that skips this can be told "allowed" by anything on the network. Trust the authority that issues the certificate, not the one certificate, so that a renewal changes nothing at the reader (SEC-57).
- **Keep the key where only the reader's program can read it.** The key works for this one laser and nothing else, and only from the building's own network (SEC-22, SEC-60), so a lost reader means one key to revoke.
- **A dim screen scans badly.** The badge page sets the phone to full brightness by itself (POR-4).

**The same idea elsewhere**

| Where | What changes |
|---|---|
| A door | The relay drives the door strike for a few seconds and then releases. There is no session and no Done button. The door still opens from the inside without the reader (SEC-24) |
| A socket for a small tool | The relay is a rated relay box feeding the socket, or a networked socket that the reader switches over the local network |
| A member with a card and no phone | A printed code, which is a credential of its own (ACC-4), is read by the same scanner. For proximity cards, a card reader is a second input that sends the card's number as the credential, and the reader's key says that it reads cards (ACC-24) |
| A camera in place of the scanner | A small camera board that decodes the code itself works on a bench, but it is slow and fussy about glare, focus and the fine detail of a badge on a phone screen. A scanner module is made for exactly this and costs about the same. Treat the camera as an experiment |

## 11. Events and classes

### 11.1 The calendar and registration

- **EVT-1 Events, classes and courses.** Everything posted on the calendar is an event. A **class** teaches a course; the course holds what every offering shares (description, required certifications, the certification it grants, default price, length and capacity). A **general event** (Open Make Night, a meetup, a workday) has no course. Both are posted, listed, registered for and checked in the same way.
- **EVT-2 Public calendar.** Anyone can see published events by month, week and list, filter them, and open an event's page. Members-only events and member prices appear once a member signs in.
- **EVT-3 Members register** in the portal at the member price, with a saved payment method if they wish.
- **EVT-4 Nonmembers register without joining.** A nonmember gives a name and email, signs the liability waiver if the event requires it and they are not already current (AGR-4), and pays if there is a fee. No account is created up front. The confirmation email carries three separate things: a link that manages the registration, a button that proves the address when it is pressed, and the code that checks the person in (EVT-33). The registration joins an existing person's record only once the email address is proven, or by an admin.
- **EVT-5 Prices.** An event can be free or priced, with different prices for members and nonmembers and a separate materials fee. A safety class can be free to members and priced for nonmembers, or members only. Payment goes through a payment provider exactly as dues do (PAY-1 to PAY-4).
- **EVT-6 Capacity, holds and waitlist.** A seat is held for a few minutes while its checkout completes, then released. A full event takes a waitlist, and a seat that frees is offered to the people on it (EVT-31). Nobody has to check a payment by hand before a seat is confirmed.
- **EVT-7 Canceling a registration.** Each event carries a cancellation deadline and a refund policy (full until a point, partial, none). A person cancels from the portal or from the link in their email, and the refund follows the policy. Admins can override.
- **EVT-8 Changes by the hackerspace.** When an event is moved or canceled, everyone registered is told, refunds are made where owed, and every outside listing is updated (EVT-13).
- **EVT-9 Check-in, three ways,** all recording the same thing. The teacher card and the web page show the roster: who has arrived, who has not, and each attendee's waiver state. The tablet is left unattended, so it shows no roster (ADM-7).
  - **The teacher card** in the portal on the instructor's phone (POR-12): tap a name, or scan an attendee's badge or the code on their confirmation with the phone's camera.
  - **A tablet** at the room, in check-in mode (ADM-7): attendees check themselves in by scanning their badge or confirmation code, or by typing their name.
  - **A web page** on any computer: the full roster with a check-in control on each row.

  A person who is not current in the waiver signs before they are checked in (AGR-6).

  The code an attendee shows is their ticket to the class (D182). A member shows their badge. A nonmember shows the pass from their confirmation, on their phone or printed on paper (EVT-33). What the teacher card answers to each scan is POR-12.
- **EVT-10 Completion.** After a class the instructor marks each attendee as completed or not. Completion grants the course's certification (CERT-3), and adds the person to the course's Slack channel where it has one (SLK-12).
- **EVT-11 Instructors.** Every class records who teaches it: one instructor or several (D82). Each must hold the certification its course asks of a teacher (CERT-11). Being an instructor of a class gives a person a little more over that one class than anyone else has:

  | An instructor of a class may | And may not |
  |---|---|
  | Edit the text about it: the description, what to bring and wear, the materials list, the pictures | Cancel it, or change its price, its number of seats, its room, its date or time, its refund terms or where it is published (D107). Those stay with the events role, and an instructor can ask |
  | See the roster and send a message to the people registered | See more about an attendee than the class needs: their name, whether they have arrived, their waiver state |
  | Check people in, mark who completed, and hand in attendance | |
  | Open the room and the devices for the class (EVT-32) | |

  An edit to the text is recorded with who made it, and goes out to the outside listings (EVT-13). An event that is not a class can have its hosts recorded the same way.
- **EVT-12 Requirements.** A course's required certifications (CERT-5), an age limit and a members-only setting are checked at registration, and the refusal says what is missing and how to get it. The liability waiver is required by default (AGR-4). A requirement completed somewhere else beforehand, such as an online module, is a certification like any other.
- **EVT-15 Series.** An event can have several meetings (four Tuesday evenings) registered as one, and an event can repeat on a pattern (every Tuesday).
- **EVT-28 Drop-in events.** An event can need no registration at all. It still appears on the calendar and can still take check-ins, which is how visits to Open Make Night are counted.
- **EVT-29 Kinds and places.** An event has a category the hackerspace defines (safety class, Make & Take, meetup, workday, private), which the calendar filters on, and is either in a room or online. An online event sends its link to registered people only.
- **EVT-31 A waitlist offer must be confirmed.** When a seat opens, the first person waiting is told at once, on the channels they chose, and the seat is held for them for a set time. The seat is theirs only when they confirm, paying if there is a fee. Having been sent the message is never treated as having accepted. They can also decline, which passes the seat on at once. Confirming and declining are each a press on the page, never the opening of a link (SEC-32). If the time runs out with no answer, the seat is offered to the next person; the first is told it has passed and keeps their place for the next opening. When the event is too close for a full offer period, everyone still waiting is offered the seat together and the first to confirm has it. The lengths are settings (question 47).
- **EVT-30 What an instructor is owed** is section 11.8.

### 11.2 Asking for a class, and classes that need a teacher

- **EVT-17 Class requests.** A person can ask for a course to be scheduled, with the days and times that suit them. Requests add up per course. A person can also suggest a class that does not exist yet, which goes to admins to consider. When a class for a requested course is published, everyone who asked is told first. Expiring certifications feed the same count for their refresher course (CERT-8). Who may ask is question 25.
- **EVT-18 Needs a teacher.** A course with demand and nobody to teach it, and a scheduled class whose instructor has dropped out, are both marked as needing a teacher. A board lists them with the demand behind each. Everyone who holds the course's instructor certification (CERT-11) is told, in Slack as well as by their usual channel. An instructor offers to take one, with dates; admins confirm; the class is created or the instructor assigned. A class cannot be published without an instructor.
- **EVT-19 Offering to teach something new** (Next). A person proposes a new course; admins review it, and approving it creates the course and grants the proposer its instructor certification.
- **EVT-20 Demand board.** Admins see, per course: open requests, certifications about to expire, waitlist lengths on recent offerings, how long since it was last taught, and whether it is marked as not meeting demand (REP-10).

### 11.3 Publishing to other calendars

- **EVT-13 The member system is the source.** Each event says where it is published. Publishing pushes it through the chosen `eventPublisher` providers; changing or canceling it updates each listing. Each listing links back to the event's page here for registration and payment. By default only free and public events go to Meetup, which is the hackerspace's practice today. A publisher that fails is retried and shown to admins; it never blocks the event.
- **EVT-38 Where events are posted at launch** (D97): the Meetup group, a Slack channel (through the Slack message transport, SLK-5), a Google calendar the hackerspace owns, and social media. Each has a default by kind of event. Where a place gives a program no way in, or the hackerspace's account there does not allow it, the publisher prepares the text, the picture and the link instead, and the listing waits in a queue for a volunteer to post by hand and mark as posted (QUE-3). The event's page shows where it is posted and what is still waiting. Meetup is posted by hand, for the reason given below in this section. Which of the other three can be posted by program is to confirm for each (question 28), and social networks restrict it most.
- **EVT-14 Calendar feeds.** The server offers standard calendar feeds (iCalendar): one public feed of all events, feeds by category, and a private feed per person of the events they are registered for or teaching. Any calendar application can subscribe. A private feed is reached by a secret address, which is a credential in its own right (API-23).
- **EVT-16 Embedding.** The hackerspace's own website can show the calendar from the API's public operations or a small embed, without the reference frontend.
- **Meetup.** The Meetup listing is prepared here and posted by a volunteer (EVT-38, D97). The hackerspace's group is on Meetup's standard organizer plan (section 2.1), and Meetup offers its API with the Meetup Pro subscription only (section 21), so a program has no way in. No Meetup provider is built. If the group ever moves to a plan with API access, Meetup becomes one more `eventPublisher` provider and nothing else changes: the API's guide shows creating an event as a draft and publishing it, and whether it can cancel one would be confirmed then.
- Sign-ups made on Meetup itself do not hold a seat here, which also matches today's practice.

### 11.4 No-shows

The hackerspace has a written no-show policy, and running it by hand is work for the board. The system carries the policy out.

- **EVT-21 The policy is settings.** Which events it covers (those with limited seats, free safety classes included), the cancellation deadline, whether a late arrival counts, and the ladder of consequences per repeat: a warning that must be acknowledged, then fees that rise, then removal from other registrations until paid. The hackerspace's published ladder is the starting configuration.
- A registration becomes a no-show by the facts (P6): the event ended, the person did not cancel before the deadline and was not checked in. Whether a fee is issued automatically or only after a board member confirms is question 26.
- An unpaid no-show fee blocks new registrations (PAY-19), and from the configured repeat onwards the person's other registrations move to the waitlist until it is paid.
- **EVT-22 Appeals.** The person can appeal from a link in the notice within the policy's window, giving a reason. The appeal goes to an admin queue; waiving or reducing the fee is a ledger entry with the reason recorded.
- **EVT-23 Where the fee goes.** A no-show fee is credited to the instructor of the missed class in the record of what they are owed (EVT-30), or to the general fund if the instructor declines. Where a class has several instructors the fee is shared between them as the class is set, equally unless it says otherwise.
- **EVT-24 Attendance must be handed in.** An event whose attendance has not been submitted by the deadline after it ends is put in front of its instructor again and then in an admin queue, since no-shows cannot be worked out without it.

### 11.5 Rooms and private events

- **EVT-25 Rooms.** Every in-person event names a room. Two events cannot take one room at the same time, and the person scheduling is told about the clash before saving.
- **EVT-26 Private events.** A room can be booked for a private event that holds the room, appears on the admin calendar and is hidden from, or shown without detail on, the public one.
- A class can also hold the devices it uses, so that nobody starts a session on the laser while a laser class is running (Next).

### 11.6 Closures

- **EVT-27 Declaring a closure.** A person with the permission declares the hackerspace closed for a period. In one action: every event in the period is listed; each is canceled, or its instructor is asked to decide, as the board chooses; registered people are told and refunded where owed; outside listings are updated; and the announcement goes out by email, Slack and text. Lifting the closure sends the reopening announcement. A closure does not change access unless the board says so.

### 11.7 Getting into a class

People in a class often have no access of their own. A nonmember has no badge and no card, and nobody in a sign-off class is yet signed off on the machine being taught. Two ways in are supported (D80). Each class is set to use either or both.

- **EVT-32 The instructor opens it.** An instructor of the class badges on to the room and to each device the class uses. The session belongs to the class, is recorded under that instructor, and runs for the length of the class. The people in the class use the device under the instructor's supervision and are given no access of their own.
- **EVT-33 A pass with the registration.** The confirmation a person gets when they register carries a QR code, which already checks them in (EVT-9). A person shows it on their phone or printed on paper (D182). The confirmation is laid out so that the code prints clearly. The server keeps the code only as a fingerprint (SEC-36), so it cannot show a pass again: a person prints it from the confirmation, and one who has lost it is sent a new pass, at which the old one stops working (R57). Where the class is set to, the same code is a pass: shown at a reader, it lets that person through the doors and onto the devices the class names, the front door included, within the limits of EVT-34. The code is a value of its own, apart from the link that manages the registration: it checks in and opens, and can do nothing else (SEC-36).
- **EVT-34 What limits a pass.** The first four are set where the class is defined, and the last three apply to every pass:

  | Limit | How it is set |
  |---|---|
  | Which doors and devices | A list on the class. Anything not on the list refuses the pass |
  | The date and the time | A window around each meeting of the class: from so many minutes before it starts to so many after it ends. A class with several meetings has a window for each |
  | The person | One registration, one person. The pass is not good for anyone else's seat |
  | Whether an instructor must be there first | At an outside door, the pass opens it only once an instructor of that class has badged in at the building. That is the default, and a class can be set otherwise (D122). For each device: usable on the pass alone, or only once an instructor has badged on to it or has checked the person in |
  | Age | The door's or device's own line for the person's age still applies (AGE-4) |
  | The waiver | The person must be current, as for any access (ACC-2) |
  | The address | A pass opens a door only when the registration's email address has been proven by a press from its confirmation (EVT-4) |

- **EVT-35 A pass follows its registration.** It works only while the registration is confirmed. It stops the moment the registration is canceled or refunded, or the class is canceled, and if the class is moved its window moves with it. Nothing has to be revoked by hand, because the window and the list are read at the moment the pass is shown (P6).
- **EVT-36 A pass is for anyone registered,** not only nonmembers. A member's registration for a sign-off class lets them onto the machine for the class in the same way, using their own badge.
- **EVT-37 Every use is on the record:** which pass, which door or device, when, and the answer. The class's page shows who came in on a pass and when.

A pass is a fixed code sent by email, so it is weaker than the badge. That is why it is narrow (SEC-36). A reader that cannot reach the server refuses a pass.

### 11.8 Instructors' time and pay

The treasurer pays instructors for some classes and not for others, depending on the class (D83).

- **INS-1 Who taught is a record.** Every meeting of a class records each instructor who taught it (EVT-11). A class nobody was paid for is recorded as well, so that the hours people give are counted.
- **INS-2 Start and stop times.** For each meeting, each instructor has the time the class was scheduled to start and end and the time they really started and stopped, taken from the buttons on their dashboard (POR-12). Where a button was not pressed the scheduled time stands, and the record says so. An admin with the permission can correct a time, with a reason, and the correction is audited.
- **INS-3 A pay arrangement on each class.** Each class says how its instructors are paid, starting from what its course says and changeable for that class by the events role or the treasurer:

  | Arrangement | Worked out from |
  |---|---|
  | None | Nothing is owed. The class is taught by a volunteer |
  | A set amount | For the class, or for each meeting of it |
  | By the hour | The hours scheduled, or the hours really taught (INS-2), as the class says |
  | By the head | The number of people who showed up |
  | A share of the fees | The class fees really collected, after refunds, with or without the materials fee |

  No-show fees are added to whichever applies (EVT-23). Where a class has several instructors, the class says how the amount is shared.
- **INS-4 Earnings are worked out when attendance is handed in.** Each is a line for one instructor and one class, and it shows the facts it was worked from: the hours, the head count, the fees collected, the rate. Lines are only ever added (P7). A refund made afterwards, or a correction, is a new line that says what it corrects.
- **INS-5 The treasurer reviews before anything is owed.** New earnings wait in the treasurer's queue. The treasurer approves them, or changes an amount with a reason.
- **INS-6 Payment is recorded, not made.** The treasurer pays instructors outside the system, by check or transfer, and records the payment against the approved lines it covers: how it was paid and its reference. Those lines then show as paid. Paying through a payment provider is a later option.
- **INS-7 The instructor sees their own.** In the portal: every class they taught, the times, what each earned, what is approved and what has been paid. They can question a line, which goes to the treasurer's queue.
- **INS-8 Reports for the treasurer.**

  | Report | Shows |
  |---|---|
  | Owed now | Approved and unpaid earnings, by instructor, with the classes behind each |
  | By instructor, for a period | Classes and meetings taught; hours scheduled and hours really taught; people registered, showed up and passed; fees collected; earnings by arrangement; approved, paid and still owed |
  | By class | What the class took in, what its instructors earned, what was left |
  | Paid in a year | The total paid to each instructor, for the hackerspace's tax reporting |
  | To look at | Classes with no pay arrangement set; meetings with no start or stop recorded; earnings waiting longer than they should |

  Each can be run for any past period, exported, and sent on a schedule (REP-2, REP-5).

## 12. The member portal

- **POR-1 Responsive.** Every portal page works from a 360-pixel phone to a desktop, with the same abilities.
- **POR-2 Installable.** On a phone the portal installs to the home screen and opens like an app, full screen, with its own icon. It replaces the Wild Apricot member app and admin app that members and instructors use today. The installed portal takes its name from the organization's settings (OPS-9). Its icon is the project's own, one that names no organization, until a setting can hold a file. The organization's own icon comes then (R196).
- **POR-3 Works offline.** Once installed, the portal opens with no network. It shows the member's name, their last known standing with how long ago it was checked, and a banner saying it is offline. Anything that needs the network is greyed out. The cached page itself holds no personal data; the phone fills it in from what the portal stored at sign-in. The service worker caches that generic page and never an answer to a signed-in request, and a test asserts it. The stored name and standing are cleared at sign-out, and no credential for the API is kept on the phone (API-16).
- **POR-4 The badge** is one tap from the home screen, full brightness, and works offline with no limit (section 10.3).
- **POR-5 Enrollments.** A member sees the phones enrolled for their badge, when each was last used, and can revoke any.
- **POR-6 Membership, services and payments.** Standing in plain words, next charge and amount, invoices and receipts, changing the payment method, changing plan, pausing and canceling. The extra services the member holds, the unit and expiry of each, and taking or ending one (section 7.2). A payment problem is a banner at the top of every page until it is fixed (PAY-23).
- **POR-7 Certifications and devices** are CERT-10.
- **POR-8 Events.** The calendar, my registrations, waitlist offers, canceling, asking for a class (EVT-17). Instructors get the needs-a-teacher board (EVT-18).
- **POR-9 Profile and preferences.** Contact details, emergency contact, agreements signed with the version of each and whether the member is current, signing a new one, mailing list subscriptions, how to be notified (NTF-3).
- **POR-10 Device board** (Next). Which devices are free, in use or out of service.
- **POR-11 Accessible.** WCAG 2.1 AA.
- **POR-12 The teacher card.** The instructor's dashboard: a very simple screen made for a phone (D83). An instructor's portal home shows the class they are teaching today or next: time, room, how many are registered and how many have arrived. Opening it gives:
  - a **Start class** and an **End class** button, which record when the instructor really started and stopped (INS-2);
  - the roster, with two marks beside each name: **showed up** and **passed**. A tap sets each; scanning a person's badge or pass sets "showed up" (EVT-9);
  - each person's waiver state, and a way to send the class a message;
  - **Hand in**, which closes the class's attendance (EVT-24) and grants the certification to everyone marked as passed (EVT-10).

  The card answers every scan, because the code scanned is the attendee's ticket to the class (D182, EVT-9). What it answers is proposed (R57):

  | What is scanned | The card answers |
  |---|---|
  | The badge or the pass of a person registered for this class | The person's name and their waiver state, and "showed up" is set. A person who is not current in the waiver signs first (AGR-6) |
  | The code of a person who is already checked in | That they are checked in, and at what time. Nothing changes, so a copy of a pass shown by a second person is seen |
  | A pass for another class or another day | Which class or day it is for. Nobody is checked in |
  | A pass whose registration was canceled or refunded | That it was (EVT-35) |
  | The badge of a member who is not registered for this class | That they are not registered, with an offer to add them if a seat is free |
  | A code that cannot be read or is not known, or a badge that has run out | Which of those it is |

  Nothing else is on it. It works one-handed, with large targets, and keeps working on the building's network when the internet is down.
- **POR-13 Notices in the portal** (Next). A list of the member's recent notifications, and push notifications to the installed portal on phones that support them.
- **POR-14 The directory** (section 7.3): searching it, and choosing whether and how to be listed.
- **POR-15 Pages** (section 12.1): the members-only pages and files.
- **POR-16 Sign-in and security.** A member sees where they are signed in and can end any one or all of them (SEC-21), turns a second factor on or off (SEC-2), and makes or revokes a personal token (API-18). Whatever touches how they sign in is done on the server's sign-in pages, which the portal sends them to (API-13).
- **POR-17 A link to the source on every page** (D181). Every page of the reference frontend shows a link to the system's source code: the public pages and the admin screens as well as the portal. The license asks that everyone who uses a changed copy over a network be offered that copy's source (section 21), and the link is how a running copy makes the offer. The address it leads to is a setting, so a copy that another organization has changed points at that organization's own source.

### 12.1 Pages and files

The hackerspace keeps pages and documents in Wild Apricot that only members should see.

- **CNT-1 A page has an audience.** Admins write a page (formatted text, images, attached files) and choose who may see it: everyone, members in good standing, a role, or holders of a certification. A page's body is plain text with a fixed set of marks: headings, lists, emphasis, links, and a picture or a file named by its id. The frontend draws the marks as markup of its own and shows everything else as it was typed. Markup that an admin writes loses, because no page of the frontend's host name may carry markup that a person wrote (SEC-19, R167).
- **CNT-2 Shown where it belongs.** Pages appear in the portal's navigation for the people who may see them. A signed-out person following a link to a members-only page is asked to sign in; a person without the right to it is told why. A page is not a person's record, so it is not answered as not found the way another person's record is (SEC-10). The refusal names the audience the page is for (P11, R168).
- **CNT-3 Files obey the page.** A file attached to a page can be fetched only by someone who may see the page. Its address cannot be guessed, and it is never served from a public folder.
- **CNT-4 Versions.** Every change to a page is kept, with who made it.
- **CNT-5 Not a website builder.** No themes and no layouts. The public website and the wiki remain what they are, and the wiki restricts its own pages by its own sign-in. Doing that through a shared sign-in is a future feature (section 5.6).
- **CNT-6 Brought across.** The existing members-only pages and files are moved at migration (question 45).

## 13. Admin screens

- **ADM-1 Lists.** People, memberships, services, invoices, events, registrations, certifications, devices, integration keys and access records each have a list with search, filters, saved views and export. Search and filters are built with each list. Saved views and export are built in phase 2, with the money reports, so that export, its record and the board's notice are built once (REP-7, section 18, R113).
- **ADM-2 The person page** shows everything about one person in one place: standing, ledger, services, agreements, certifications, credentials and enrollments, registrations and no-shows, messages sent, access record and audit trail, with the actions admins can take.
- **ADM-3 Roles and permissions** are section 13.3.
- **ADM-4 Providers.** Install, enable, configure and test each provider, and see its recent faults.
- **ADM-5 Hooks and webhooks.** Subscriptions, the delivery log, failed deliveries and replay.
- **ADM-6 Reports** are section 13.2.
- **ADM-7 Tablet check-in mode.** An admin, or an instructor of the event, sets a tablet up for one event. The tablet then holds a token of its own, good only for that event's check-in and waiver operations, and not its maker's own sign-in (API-21). So it can be left at the door: attendees check themselves in and sign the waiver on it (EVT-9, AGR-5). It finds a name only as the name is typed, never shows the roster, and shows nothing else about a person. Its token ends when the event's window ends or when its maker ends it, and it is listed among its maker's sign-in sessions (SEC-21). A waiver signed on it names the tablet's maker as its host (AGR-2). A waiver signed that way is accepted (D140).
- **ADM-8 Front desk mode** (Next). The same tablet idea at the entrance, with a token of its own in the same way: nonmember sign-in, waiver signing, recording a tour.
- **ADM-9 Queues** are section 13.1.
- **ADM-10 Hand-over.** A person turns up on the night and their details are missing or out of date. A volunteer signed in on a tablet or laptop finds the person, or starts a new record, and hands the device over. The screen now shows only that person's own forms, and shows them empty: contact details, emergency contact, agreements to sign, a photo of their ID taken with the device where the hackerspace keeps the image (MEM-18), a payment method in the provider's fields where none is saved, paying what is owed, and registration for tonight's event. The forms and the provider's card fields refuse the browser's saved values where the browser allows it. Nothing else can be reached from the device (SEC-33). Finishing, or a short time idle, locks the screen. The volunteer reopens it with their own second factor or PIN, sees what the person entered beside what was on file, and accepts it. The audit trail records that the person entered the details themselves, in a hand-over started by that volunteer (AUD-5). The device recommended is the person's own phone (ADM-11) or a tablet kept for the purpose. A person who needs a new sign-in address is helped under MEM-21, not in a hand-over. Two of the forms arrive with phase 3, which builds what they rest on: the photo of an ID, and registration for tonight's event. Phase 2 builds the hand-over with the others (section 18, R170).
- **ADM-11 Or on their own phone.** From the same screen the volunteer shows a code the person scans. The code works once and for a few minutes, and opens the same hand-over, with the same narrow scope, on the person's phone (SEC-33). The volunteer's screen shows when the code has been used and when the person is done.
- **ADM-12 The payments board** is PAY-35.

### 13.1 Queues: what needs a person

A volunteer who signs in should see what needs doing without hunting for it (P13).

- **QUE-1 Each role has a home** listing its queues with a count on each.
- **QUE-2 An item is in a queue because of a fact, and leaves when the fact changes** (P6). Nobody ticks an item off; paying the invoice, signing the waiver or assigning the instructor removes it. A person can add a note or take an item so that two people do not work the same one. A take holds for a set time, a setting that starts at seven days, and the taker renews it by taking the item again. After that the item is free for anyone who works the queue. So an item whose taker forgot it does not stay taken (P13), and a take made long ago does not come back with an item that left the queue and returned (R105). An item about a person is given only to a caller who may see what the item tells of that person: the name, and for a queue that tells more, such as that the person is under 18, that as well. A caller who may not is not given the item, and it is not in the count they see (R106). Two kinds of item have no fact that changes afterwards, and leave by age: an error that was logged, in the system faults queue (LOG-5), and a count of security events, in the security events queue (SEC-28). A scheduled job's run that failed is shown in the system faults queue as the error line it logged, which the log screen opens, and not as the run. So it leaves by age as well, and not when a later run succeeds (R232).
- **QUE-3 The launch queues, and the roles that work each** (D155). Which roles work a queue is data on the queue. Each queue starts with the roles in the table below. An admin with the permission changes them on the queue. The reference frontend has a screen that lists every queue, and a settings screen for each, where that admin sets the roles that work it and whether and where it posts (QUE-4). An admin who holds the permission and works no queue reaches both (R233). A person sees a queue when they hold one of its roles. A role says nothing about queues: it holds levels and the permissions that stand apart, and nothing else (PRM-3). A queue finds its starting roles by the key each starting role keeps, and never by a role's name (PRM-3, R108).

  | Queue | Role | An item is |
  |---|---|---|
  | Payments to recover | Membership | An open recovery case that needs personal contact (PAY-26), or a member who was asked to save a payment method and has not (PAY-49) |
  | Members without access yet | Membership | Joined, and no orientation after longer than it should take |
  | Wild Apricot out of step | Membership | While both systems run: a person whose membership in Wild Apricot does not match their standing here (MIG-42) |
  | Guardian missing | Membership | A member under 18 with no guardian on record (AGE-8). They are refused wherever a guardian is required until one is added |
  | Leaving | Membership | A membership ended with something still held (MEM-19) |
  | Expired services | Shop steward, membership | A service expired with its unit still occupied (SVC-6) |
  | Waivers missing | Events | Registered for an upcoming event and not current (AGR-9) |
  | Attendance due | Events | An event ended and attendance was not handed in (EVT-24) |
  | Instructor pay | Treasurer | Earnings waiting for approval, approved earnings not yet paid, and lines an instructor has questioned (INS-5, INS-7) |
  | No-shows to confirm | Board | A no-show awaiting confirmation, or an appeal (EVT-21, EVT-22) |
  | Needs a teacher | Events, instructors | A course with demand or a class without an instructor (EVT-18) |
  | Listings to post | Events | An event published somewhere that has to be posted by hand, or changed or canceled after it was (EVT-38) |
  | Class demand | Events | Requests or expiring certifications over the threshold with nothing scheduled, or a course not meeting demand (EVT-20, REP-10) |
  | Device problems | Shop steward | A reported problem, or a device out of service (ACC-19) |
  | Gone quiet | System admin | An integration key that should call regularly has not: a reader that lost power or network, a script that stopped (INT-14) |
  | Disputes | Treasurer | A chargeback to answer (PAY-11) |
  | Payments with no member | Treasurer | A payment a provider reported that matched nobody, or that arrived after the member moved to another method (PAY-55, PAY-59) |
  | Unreachable | Membership | A person whose email bounces and who has no other working channel (NTF-6) |
  | System faults | System admin | Failed jobs, a job that a worker has held too long, a scheduled job's run that failed, failed hook deliveries, provider faults, a logged error (LOG-5), and a backup that failed or has gone stale (OPS-36) |
  | Security events | System admin | A count of security events of one kind that reached that kind's number, or a key that called from a new address (SEC-28) |

  The security events queue is proposed (R144). An item of it has no fact that changes afterwards, so it leaves by age, as a logged error leaves the system faults queue (QUE-2). A join that waits for an admin's approval (MEM-5), and a chat invitation that has to be made by hand (SLK-3), are not queues. Each is a notice to a role (NTF-5), and the first is also a list on an admin screen (R173).

- **QUE-4 Queues reach Slack.** A queue can post a daily summary, or each new item, to an admin channel (SLK-6). A post ends with a link to that queue's page, made from the frontend's address, which is a setting (SLK-8, R147).

### 13.2 Reports

Reports serve people who meet monthly and decide things, so each one has to be right, be the same every time it is asked, and arrive without being fetched.

- **REP-1 Every number has one definition.** "Active member", "joined", "left", "recovered" and every other counted thing is defined once in writing, shown beside the report, and computed the same way wherever it appears.
- **REP-2 Any date, not only today.** Because standing and the other states are derived from recorded facts (P6), a report can be run for any past date and give what was true then: members in good standing on the last day of a quarter, who held a certification on the day of an incident.
- **REP-3 Every list is a report.** Any admin list can be filtered, grouped, totaled, saved as a named view and exported.
- **REP-4 A catalogue of built-in reports,** below, each with fixed definitions.
- **REP-5 Delivered on a schedule.** Any report or saved view can be sent to a role or posted to a Slack channel daily, weekly or monthly. The board's monthly summary is one of these.
- **REP-6 Reports are API operations** (P1). A spreadsheet or an outside tool can pull a report with an integration key that holds the permission for it (PRM-12).
- **REP-7 Permissions and audit.** A report shows only what the reader's role may see. Any path by which the personal data of more than one person leaves the system is an export: a list exported from a screen (ADM-1, REP-3), a report or saved view sent on a schedule (REP-5), a report pulled with a key (REP-6), a webhook marked as carrying personal data (INT-8). Each needs the permission to export personal data, and each is recorded: who, what, how many rows, and to whom. For a scheduled send the recipients are worked out when it is sent, not when it was set up.
- **REP-8 Heavy reports run in the background** and tell the person when they are ready.
- **REP-9 Trends.** Reports that count something over time show the trend and the comparison with the period before.
- **REP-10 Unmet demand is measured.** For each course: how many times it was offered, how often it filled, how quickly, how many people were still on the waitlist when it started, how many waitlist offers ran out unanswered, and how many people asked for it while nothing was scheduled. A course that regularly starts with people still waiting is flagged as not meeting demand on the events report, the board summary and the demand board (EVT-20). What counts as "regularly" is a setting.

The catalogue at launch:

| Area | Reports |
|---|---|
| Board summary | One page: members by plan and standing, joins and departures, income by kind, failed payments and recovery, class activity, anything in a queue too long |
| Membership | The roll by plan and standing; joins, departures and net change by month; how long members stay; the joining funnel (tour, paperwork, payment, orientation, first visit); members not seen for a while; lapsed members; households; the voting roll (MEM-17); members by age band, young members with no guardian on record and members about to change band (AGE-9) |
| Money | Income by kind and month (dues, services, classes, fees, donations); sales tax collected, with taxable and untaxed sales (PAY-69); what providers paid out against the ledger, with fees; who is behind on what, across membership and services (PAY-35); invoices outstanding by age; renewals expected in the coming weeks; refunds and disputes |
| Failed payments | Open cases by age and state; recovery rate and days to recover; amount at risk and amount lost; failures by reason; which step led to the fix (PAY-31) |
| Services | By state; expired with the unit still held; expiring soon; free units; waiting lists; income by service; included units by plan and role (SVC-7) |
| Waivers | Current and not current; by version; running out soon; unsigned for upcoming events (AGR-9) |
| Certifications | Holders of each; expiring soon and expired; grants by month and by who granted; how many members can use each device |
| Events | Seats filled; registrations, attendance and no-shows; income per event; by course, category and instructor; courses not meeting demand, with waitlist and request numbers behind each (REP-10); courses not taught for a while; nonmembers who later joined |
| Instructors | The treasurer's reports on instructors' time and pay (INS-8) |
| Access | Entries by hour and day; device hours; refusals by reason; reader uptime; time out of service per device; how much the access cards are still used (ACC-22) |
| Messages | Blasts delivered, bounced, complained about and unsubscribed from; list sizes over time; notifications that could not be delivered |
| System and security | Provider faults, failed jobs, rate limit hits, refused sign-ins, permission refusals; every admin with their roles and when each was last used (PRM-8) |

What the board and the treasurer look at every month today is question 36; those reports are built first and checked against Wild Apricot's numbers during the side-by-side period (MIG-6).

### 13.3 Permissions

Admins are not all permitted the same things, and what a member may do depends on their age. One permission system holds both (D50, D51), so there is a single place to see and to set who may do what.

- **PRM-1 Everything is a permission.** Every API operation requires one named permission (SEC-1). The names form a fixed catalogue, grouped by area: members, money, events, certifications, access, messages, reports, system. Nothing is allowed by default.
- **PRM-2 Levels within an area.** In each area the permissions fall into levels, each including the ones below it:

  | Level | Means | Example, in money |
  |---|---|---|
  | View | See it | Read a member's invoices |
  | Work | Do the everyday job | Record a check; log a contact on a recovery case |
  | Manage | Change how it runs, and take the sensitive actions | Refund; create or change a plan; waive a fee |

  A few permissions stand apart from the levels because each is sensitive by itself: opening an identity document, exporting personal data, changing roles, changing a provider's keys, suspending a person, confirming a no-show fee or an appeal, changing another person's sign-in address, resetting a second factor, and merging two records where either has a sign-in. Creating a plan and changing one, its price included, are at the manage level in money.
- **PRM-3 Roles are data.** A role says which level it has in each area, plus any of the permissions that stand apart. A system admin creates, changes or retires a role on a screen, with no code. The system starts with a few. The table is a proposal for the board to correct (question 52), not a decision:

  | Role | Members | Money | Events | Certifications | Access | Messages | Reports | System |
  |---|---|---|---|---|---|---|---|---|
  | System admin | Manage | View | Manage | Manage | Manage | Manage | Manage | Manage |
  | Board member | Manage | View | View | View | View | Work | Manage | None |
  | Membership | Manage | Work | View | View | View | Work | View | None |
  | Treasurer | View | Manage | View | None | None | None | View | None |
  | Events | View | Work | Manage | View | None | Work | View | None |
  | Instructor, for their own classes | View | None | Work | Work | None | Work | None | None |
  | Shop steward, for their own shop | View | None | View | Manage | Manage | Work | View | None |
  | Communications | View | None | View | None | None | Manage | View | None |
  | Front desk | Work | View | Work | None | None | None | None | None |

  One part of the table is decided (D175): only the treasurer's role creates or changes a plan, its price included. The membership role asks the treasurer.

  The Instructor and Shop steward roles are added when a holding can carry its limit (PRM-5), and not before. Given without a limit, either would reach every person and not only the holder's own classes or shop (R59).

  A starting role keeps a key from the moment it is made, which no change of its name touches and no screen sets. Whatever the system later gives a starting role, a queue declared in a later release among it, finds the role by that key. A role that an admin makes has none (R108). A starting role that the system sends notices to is not retired (NTF-5, R211).

  Of the permissions that stand apart: changing roles and provider keys belong to the system admin; suspending a person, and confirming a no-show fee or an appeal, to the board; opening an identity document to membership and the board; exporting personal data to the system admin and the board; resetting a second factor to the system admin (D118), with merging two records where either has a sign-in; changing another person's sign-in address to membership and front desk, and for a person who holds a role to the system admin (MEM-21). The instructor of an orientation class is also given two single permissions, for the people completing that class: recording that an ID was checked (MEM-18) and binding a card (ACC-18). Who holds these additions is proposed (R35).
- **PRM-4 A person can hold several roles** and has the most that any of them gives.
- **PRM-5 A role can be limited** to one shop area, one course or one mailing list: the shop steward of the wood shop, an instructor for their own classes.
- **PRM-6 A role can be given for a time** and ends by itself, as for a helper at one event.
- **PRM-7 Nobody raises themselves.** A person cannot change their own roles, and the last system admin cannot be removed. A person also cannot raise what a role they hold gives, by a higher level in any area or by one more of the permissions that stand apart: another system admin makes that change. Lowering a level or taking such a permission away on a role one holds is allowed, unless it would leave no system admin (R58). Only a holder of the global admin permission, which the system admin role carries, gives, changes or ends a role, and can give any role, whatever it carries (D141). Nobody else gives a role or a permission. Granting or changing a role asks for a fresh proof (SEC-59), takes effect at once and is in the audit trail, and making someone a system admin is also told to the board afterwards (D127). A key's maker cannot give it a permission they do not hold (PRM-12).
- **PRM-8 Seeing who may do what.** For any person: what they may do, and which role gives it. For any permission: who holds it. For any refusal: which permission was missing. A report lists every admin with their roles and when each was last used, so powers nobody uses can be taken back. The same report lists every key that reads personal data, with its end date and last use (PRM-12), every key whose maker no longer holds what the key holds (PRM-12), every webhook subscription that carries personal data (INT-8), and who may have a shell on the server (OPS-31). The API answers each of these lists, and no screen works one out: a key's answer says whether it reads personal data and whether it has outlived its maker, and the list of keys can be kept to either (API-22, R130); the list of subscriptions can be kept to those that carry personal data; and the shell list is kept as OPS-31 says (R132). A holding is shown only to a caller who may see the name of the person who holds it (SEC-10, R129).
- **PRM-9 Age bands are defined in the same place** (D51): where the lines between them are drawn, and each band's default line for a newly added device, area or course. Age gives and takes nothing at the level of the account (D73). What a band may do at a device, area or course is set there (PRM-13). The reference frontend shows the bands on a page beside the permissions, read only: where the lines are drawn, and which permissions a relationship gives that holds only while a person is under 18. The lines are changed as a setting, on the settings screen, which the page leads to. A band's default line comes with devices, areas and courses (section 18, R234).
- **PRM-10 An age line is a limit; a role is a grant.** A device's, area's or course's line for a person's age says the most they may do there, and no role lifts it: a seventeen-year-old who is made an instructor is still seventeen. An exception for one person is an explicit grant by someone permitted to make it, with a reason and an end, and it is recorded. Nobody changes their own date of birth, whatever they hold, because that would move their own lines: another admin does (PRM-7).
- **PRM-11 One answer.** "May this caller do this, to this record?" is answered by one piece of code (P5), from the person's roles, their age band, any exception, their relationship to the record (PRM-15), and the scope of the credential they came with (API-24). The API asks it before every operation, the screens ask it to decide what to show, and the access decision (section 10.1) asks it for the age part of its answer. Laravel's own permission checks are all passed to it and decide nothing themselves. Because the credential's scope is part of the question from the first day, a narrower credential of a new kind is new rows and no new code.
- **PRM-12 Integration keys use the same catalogue.** A key is given named permissions from it and can be narrowed further to chosen devices and areas (section 5.3). A maker cannot give a key a permission they do not hold, or one that is for a person only (PRM-14), and making or replacing a key asks for a fresh proof (SEC-59). That holds for as long as the key lives, and not only on the day it is made. A key that was given chosen permissions holds, at each call, those of them that its maker's roles still give, and none while its maker is suspended. Nothing is revoked for that: when the maker holds a permission again, so does the key. Replacing a key is checked as making it is, and whoever replaces it becomes its maker. A key of fixed shape, a frontend's, a reader's or the card system's, is not a share of its maker's powers. Its shape is all it can do, so it goes on working when its maker's roles change. The report of PRM-8 then lists it, for a system admin to replace (R71). A key that reads the personal data of more than one person can be made only by someone who holds the permission to export personal data. It is made at once, with no second person and no delay, and the board is told afterwards (D127). It carries an end date, appears in the report of PRM-8 with its last use, and every pull it makes is recorded as an export (REP-7). The card system's key and a reader's key have fixed shapes (ACC-21, ACC-24), and a frontend's key holds one permission (API-17).
- **PRM-13 Granular by device, area and course** (D72). Every device, area and course carries a line for each age band (AGE-4). Whoever is permitted to configure it sets its lines, so a shop steward sets them for the machines in their own shop and an events admin for a course. A newly added one starts from each band's default (AGE-3). Any change to a line is audited like any other permission change, and the screen shows who it lets in and who it shuts out before it is saved.
- **PRM-14 What a delegated credential may never hold.** One list, kept here and applied to every credential that is not a person signed in:
  - **No integration key, personal token or app, whoever makes it:** opening an identity document; changing roles or what a role may do; a provider's keys and settings, and system settings; making or replacing a key; a refund; resetting a second factor; changing a sign-in address. The catalogue marks these permissions as for a person only. Phase 2 adds four to the list: searching the member directory, so that it cannot be harvested by a script (DIR-2); paying out a credit; changing the tax table (PAY-66); and managing the switch of a membership's biller (MIG-14). Each moves money or reads many people at once, as the acts already listed do (R189).
  - **No personal token or app, in addition:** anything that asks for a fresh proof (SEC-59), any export of personal data, the access check, enrolling a badge, and the badge's key itself, which does not leave the member's phone.

  A key reads personal data only under PRM-12.
- **PRM-15 Acting for another person** (D124). A person reaches another person's record only through one of these relationships, each of them on record, and only as far as its row says. PRM-11 answers for each, and the test of SEC-10 has a case for each. The rows give each relationship the least that the other requirements need (R34).

  | Relationship | What it may see | What it may do |
  |---|---|---|
  | Payer of a household (MEM-2) | The entire account (D142) | Pay; change the account's payment method (PAY-9); add a person to the plan or take one off |
  | Any other adult on a household's account (MEM-2) | The entire account (D142) | Nothing on another person's record |
  | A person under 18 on a household's account (MEM-2) | Who is on the account, who pays and which plan it is, and nothing else of it (D187) | Nothing on another person's record |
  | Guardian of a child (AGE-8) | The child's profile, agreements and registrations | Sign their agreements (AGR-8); register them for an event and cancel it (AGE-6); keep their contact details and emergency contact up to date |
  | Child of a guardian (AGE-8) | Who their guardians are, with each guardian's name and contact details (D186) | Nothing on the guardian's record |
  | Instructor of a class (EVT-11) | The roster: each attendee's name, whether they have arrived, and their waiver state | Check in, mark who completed, hand in attendance, send the class a message |
  | The person who registered someone else (AGR-5) | That one registration | Cancel it |

  The entire account is everything recorded for the people on it: their memberships and services, what is charged, owed and paid (PAY-32), their registrations, their certifications and their access record. It never includes another person's sign-in or a stored identity document. It is for the adults on the account: a person under 18 on it sees who is on it, who pays and which plan it is, and their own records like anyone else (D187). A person on the account whose date of birth is not on record is not known to be an adult. Until it is recorded they see what a person under 18 sees (R75). Outside a household's account, nothing else of another person's record is reached. A guardian acts from their own sign-in and never shares the child's (MEM-20), and a guardian's reach ends on the eighteenth birthday (AGE-7).

## 14. Messages, notifications and mailing lists

### 14.1 Transports and channels

- **MSG-1 One messaging interface.** Every message leaves through `messageTransport`, whatever it travels on: email, text or Slack. A transport declares which of these it carries and which kinds of destination it can reach: one person, or a shared place such as a mailing list or a Slack channel. **Amazon SES is the first transport, for email.** Slack is the second (section 14.4). Text is a third, with its own provider (question 34). Another chat service, or another email service, would be one more transport and nothing else. The core knows no product's markup. What it hands a transport is plain text, and a transport whose product reads some characters as markup or as a mention escapes them itself, so that every character shows as it was written (R82).
- **MSG-6 Bounces and complaints.** The transport reports back when an address fails or a recipient marks a message as spam. The address goes on a do-not-send list, and the person's record shows that the channel is not working so admins or the member can fix it. The address listed is the one the message was sent to, read from the message's record. Where mail is forwarded, the address the outside system names as the last recipient can be another, and that one is detail only (R104). The list stops what the system sends by itself. For an address that failed, that is all of it. An address listed for a complaint is still sent the security notices that go everywhere (NTF-9): they are about the person's own account, and are not what the complaint was about. A link that a person asks for on the sign-in pages, to sign in or to confirm an address, is still sent to a listed address, and using it takes the address off the list, because the address has shown that it receives and that its owner wants the mail. Nothing else takes an address off the list, and no admin does it by hand (R79).
- **MSG-8 The message record.** Every message to a person is kept on their page with its channel and delivery state. A test that an admin sent themselves is marked as a test (NTF-1). The record holds the notification, the channel, the state and the plain parameters the wording was filled with (R42). It never holds a body that carries a secret, such as a sign-in link (LOG-3, SEC-32). The record is also the one place that says whether a message was handed to a transport, with the outside system's own id for it, by which a later bounce or complaint finds the message. A transport keeps no answer of its own. The core holds a lock on the message while it hands it over, so two runs at once hand it over once (R101).
- **MSG-9 SMS.** Texts are sent today, so they are needed at launch (D52). The system itself sends a text for three things only (D94): a payment problem that email did not fix (PAY-23), a waitlist place that has to be confirmed soon (EVT-31), and a closure of the building (EVT-27). An admin can also send a blast by text to the people who agreed to texts (MSG-4, D102). Every other notification goes by email and Slack. Sending texts needs recorded consent per person, handling of STOP and HELP replies, and sender registration with the carriers. The consent wording follows the terms the hackerspace already publishes for its text messages. Which service carries texts today is a fact still to find (question 34). Of the three texts, phase 2 declares the one about a payment problem. The other two are declared in phase 3, with the events they belong to (section 18, R170).
- **MSG-10 Sending health.** Before the member system sends its first message to members, which is the invitation to claim their records (MIG-4), the sending domain is set up so mail is trusted (SPF, DKIM, DMARC) and the SES account is approved for production sending.

### 14.2 Notifications

A notification is a message the system sends by itself because something happened. There are many, so they are defined in one place and behave the same way.

- **NTF-1 One catalogue.** Each notification is defined once: the hook that triggers it, who is told (the person concerned, the payer, a role, a channel), the channels it may use, whether the person can turn it off, when it goes (at once, at a decent hour, in a daily summary) and its wording per channel. Admins can read the whole catalogue, edit the wording, preview it and send themselves a test (MSG-2). A test is recorded as a test and counts toward no cap. One that could not be sent is answered as a refusal that says so, and never as sent (R81).
- **NTF-2 Channels.** Email, text, Slack direct message, Slack channel, the portal (POR-13), and the reader's display for the few things worth saying at the door.
- **NTF-3 Preferences.** A person chooses, per kind of notification, which channels they want. Notices about their own money, registrations, waiver, certifications, security and closures cannot be switched off entirely: the person picks the channel, and at least one stays on.
- **NTF-4 Sequences.** A notification can be a series of steps over days that widens its channels as it goes (PAY-23). Each step first checks that its reason still holds, so nobody is chased for something already done.
- **NTF-5 Admin notices go to roles and channels,** never to one named person (P13). A notice that the system itself sends to a starting role, the board's notices of SEC-59 among them, finds that role by the key the role keeps and never by its name, so renaming the role does not silence the notice (PRM-3, R108). Which role such a notice tells is not something an admin changes on the notification. A starting role that the system sends notices to, the board's, is not retired: retiring it is refused. Its holdings may all end. A notice for the board goes to every holder of the role but the person who did the act. Where that leaves nobody, it goes to every other system admin. Where that still leaves nobody, an alert is raised that names the act by the notification's key and the hook's id (LOG-5). The guard against repeated alerts keys on those two, so a second act is a second alert (R211).
- **NTF-6 Falling back.** When the chosen channel fails (an email bounces), the next one the person allows is tried. A person with no working channel appears in the Unreachable queue.
- **NTF-7 No storms.** Repeats are collapsed, optional notices are capped per person per day, and low-urgency ones are gathered into a summary. A notice that a person asked for by their own press, such as a sign-in link, a reset link, a proof link or a security link, is never dropped as a repeat (SEC-20). Texts and push notifications keep to decent hours. An address that is not confirmed has a cap of its own (SEC-14).
- **NTF-8 On the record.** Every notification sent is on the person's page (MSG-8).
- **NTF-9 Some security notices go everywhere.** A new enrollment, a card bound or changed, a changed sign-in address, a reset second factor and a claimed record are told on every channel the person has, whatever they chose (NTF-3), because the one channel they chose may be the one an intruder is reading. An address that is on the do-not-send list for a complaint still gets them (MSG-6).

- **MSG-2 The launch catalogue:**

  | About | The person is told when |
  |---|---|
  | Membership and money | Joined; a step is still to do; payment received; renewal coming (yearly plans); card expiring; payment failed (the sequence in section 8.4); grace ending; lapsed; plan changed; paused, resumed, canceled; an invoice raised that is not charged at once (PAY-13); refund made |
  | Services | Taken; unit assigned; expiring; expired; a unit is free for someone waiting |
  | Waiver | Unsigned before an upcoming event; signature running out, where the agreement is set to expire |
  | Certifications | Granted; expiring, with the next refresher; expired; revoked |
  | Events | Registered; reminder before the event; changed; canceled; a waitlist seat offered, with the time left to confirm; the offer about to run out; the offer passed to the next person; a requested class is scheduled; no-show recorded, with the appeal link; fee due |
  | Instructors | A class needs a teacher; assigned to a class; roster summary before class; attendance due |
  | Access and security | New phone enrolled; credential replaced; sign-in from a new device; password changed; sign-in address changed, sent to the old address; second factor set up, removed or reset; record claimed; identity document opened |
  | Everyone | A closure declared and lifted |

### 14.3 Mailing lists and blasts

- **MSG-3 Mailing lists, two kinds.**
  - A **computed list** follows the roll by itself: all members in good standing, members on a plan, holders of a certification, people registered for an event, instructors. It is derived when used (P6), so it is never out of date and never maintained by hand.
  - A **subscribed list** is one people join and leave: the newsletter, class announcements. The public can join from the website, and an address is added only after its owner confirms it from an email.
- **MSG-4 Blasts.** Admins write a message, preview it, send themselves a test, pick one or more lists and send now or at a set time. A person on several chosen lists gets one copy. Sending is paced to what the transport allows. A blast can go by email, by text to those who agreed to texts, to a Slack channel, or any mix of these, from launch (D102).
- **MSG-5 Consent and unsubscribing.** Every blast carries a one-click unsubscribe, in the message and in the header mail applications use, and the hackerspace's postal address. A person manages their subscriptions in the portal or from the link without signing in. The one-click unsubscribe of mail applications is a request of its own kind. Its secret travels in the query string of its address and never in the path, as every link's secret does (SEC-32, R191). Opening any other link changes nothing until a button on its page is pressed (SEC-32). Notifications about a person's own business (NTF-3) are not blasts.
- **MSG-7 Who may send.** Sending to a list is a permission, and it can be granted per list: a shop steward may write to holders of their shop's certifications and no one else.
- **MSG-11 Moving the lists.** The mailing lists, subscriptions and, above all, the unsubscribe records and the consent to texts come across at migration from wherever each is kept today (MIG-2, MIG-9), so nobody who opted out is contacted again. Where consent to texts cannot be shown, it is asked for again before any text is sent.

### 14.4 Slack

Slack is where members and admins already talk, so the system reaches people there instead of asking them to look somewhere new.

**Slack is not a separate kind of integration. It is one more message transport, beside email and text** (MSG-1, D41). A notification or a blast addressed to a person arrives as a direct message, and one addressed to a shared place arrives in a channel. The core never names Slack.

- **SLK-1 What the Slack transport can do.** Like any transport it declares its abilities (INT-4): delivering to a person, delivering to a channel, and keeping a channel's membership in step with a mailing list. The email transport declares the first two, with a mailing list as its shared place.
- **SLK-2 A person's Slack address.** A person's Slack account is one of their contact points, like their email address and their phone number. The system finds it by itself, by matching the person's email address to the address on a Slack account in the workspace (D149). Looking an account up by an email address is an ability that a transport declares (INT-4), and the core asks through the transport's contract (R103). The match is asked for when a person gains or changes a sign-in address, and by a daily job for people who have an email address and no chat account, a bounded number of them each run. Each transport that declares the ability is asked for the account with that address, and what it finds is tied as a match, under the rule that a chat account belongs to one person. A person who signs in here is matched like anyone else (R206). Only an address known to be the person's is asked about, so an address that somebody typed and nobody confirmed ties no account (SEC-14). The number each run is a setting that starts at 200. The job takes the newest people first and carries on from where the last run stopped, so over the days everyone is asked about (R230). A member whose Slack account id the import brought from Wild Apricot has the account tied from that id, and the match by email serves a member with none (MIG-2, D193). A tie made from that id is recorded as made by the import. Which chat transport the ids belong to is a setting for each import source, so nothing is guessed. A tie made by hand is kept, and a tie the import made follows the source. An id that the import brings wins over a match: the import's tie replaces one that a match made (R206). An id that another person already holds is listed with the run as a difference, and nothing is tied. The import ties nothing for a person who signs in here, since the member system is in charge of that person's contact points (MIG-25). This is proposed (R138). The member does nothing and links nothing. Where no account matches, because the person uses another address in Slack or has not joined the workspace, admins see it on the list of who has an account and who has not, and an admin can tie the two by hand. A chat account belongs to one person: tying one that another person already holds is refused (R78). An account is tied at a transport that is in use, and a transport that is closing or history only refuses a tie. A transport that is off accepts one only while it has never been in use, which is read from a recorded fact: no manifest was ever accepted for it. So accounts can be tied before a transport is first switched on, and a transport that was wound down takes no ties again (INT-15, R212). Whether Slack lets the system look an account up by its email address on the workspace's plan is to confirm (question 33).
- **SLK-3 Invited at joining.** A new member is invited to the workspace as part of joining. Where the Slack plan does not allow that by API (question 33), admins get a one-step prompt to do it.
- **SLK-4 Channels follow the roll.** An automatic channel is one tied to a computed mailing list (MSG-3). The system adds people when they qualify and removes them when they no longer do, with no person involved (D96).
  - **The members' channel** is the one automatic channel at the start, tied to members in good standing or in grace. A person is removed when their membership has lapsed past its grace period, never during it: a failed payment that is still being put right removes nobody. They are removed from the channel, not from the workspace, they are told, and coming back adds them again by the same rule.
  - **A settings screen** lets an admin with the permission make a channel automatic by tying it to a list (an instructors' channel to holders of instructor certifications, an admin channel to a role), or take one off. Taking a channel off stops the adding and removing and leaves the people in it where they are.
  - Where Slack's API does not allow adding and removing on the workspace's plan (question 33), admins get a one-step prompt, as in SLK-3.
- **SLK-5 Notifications addressed to a channel.** A notification's audience can be a channel (NTF-1). Admins choose which channel, with the wording. The launch ones: a class published or with few seats left; a class that needs a teacher; a requested class over the threshold; a device reported broken, out of service or back in service; a closure declared or lifted; a new member's welcome.
- **SLK-6 Admin alerts.** Queue summaries and urgent items go to admin channels: failed payments and cases needing contact, expired services, attendance due, readers offline, provider faults, disputes, security alerts.
- **SLK-7 Direct messages** carry a person's own notifications when they choose Slack as a channel (NTF-3).
- **SLK-8 Acting on a Slack message.** A direct message carries single-purpose links, each doing one thing, exactly as an email does (SEC-32). A post in a channel is read by everyone in it, so a link there carries no authority: it opens the member system at the right page, where the person signs in and acts under their own permission, and the audit trail has a person. That is how an instructor offers to teach from the needs-a-teacher post, an admin marks a recovery case as contacted from the alert, and a member opens the form to report a broken device (ACC-19). Nothing runs inside Slack. Typed commands that answer inside Slack ("what can I use") are Later. A link in a message is made from the address of the frontend, which is a setting. While the setting is empty, a message carries no link (R147).
- **SLK-9 Nothing personal in a channel.** A person's payment state, standing, no-shows or waiver state is only ever sent to that person directly or to a private admin channel.
- **SLK-10 Reports on a schedule** can be sent to a channel like any other message (REP-5).
- **SLK-11 Slack down changes nothing else** (P8). Posts and messages wait and retry; the notification falls back to another channel (NTF-6).
- **SLK-12 A channel for the people who completed a course** (D98). A course's settings ask for a Slack channel, which is optional. It is an automatic channel like any other (SLK-4) and appears on the same settings screen. Everyone who completes a class of that course is added from the moment the instructor hands in the class with them marked as passed (EVT-10). Whether an expired or revoked certification removes a person from the channel is an option on the certification (D135). It starts as no, so the channel follows completion alone and nobody is removed.

What the hackerspace's Slack plan permits through its API, particularly inviting people and managing channel membership, is to confirm (question 33).

## 15. Security, privacy and audit

Registration, joining, checkout and mailing list sign-up are on the public side, open to anyone on the internet. A site that takes card payments from strangers is probed by automated tools within days of going live. Security is therefore part of the design from the first operation, not a later pass (P12).

### 15.1 Who may call, and how often

- **SEC-1 A permission on every operation.** Every API operation declares in its code who may call it (API-10). An operation that declares nothing cannot be deployed: a test fails.
- **SEC-7 A rate limit on every operation, from the start.** Every API operation also declares its rate limit class, and the same test fails without one. The limiter is part of the API layer that every request passes through; no operation can be written around it. The counting is done by Laravel's own rate limiter. The classes, what is counted and the numbers are the system's own, as below.
  - Limits are counted **by source** (network address for the public, the person for a signed-in caller, the token for a personal token, the key for an integration, a reader's key included) and also **by target** (sign-in attempts per account, emailed links per address, seat holds per event). An IPv6 caller is counted by its /64 prefix at least, since one home connection has more addresses than any counter. An attacker who rotates addresses still cannot flood one inbox, guess one password or hold every seat in one class.
  - The classes at launch: public reading, public writing, sign-in, checkout, signed-in member, admin, integration, access check, incoming notification. The numbers are settings, not code.
  - A limit by target is counted on any class whose operation declares one. The signed-in member's class and the admin class count a target too, so the limit on searches of the directory (DIR-2) and the limit on mail to an address a member typed (SEC-14) are counted. A target that an operation declares is never passed over in silence (API-10, R181).
  - A caller over the limit gets HTTP 429 with the time to wait. A real person who trips a limit sees a plain message, never a broken page.
  - Limits hold across every server process, and the caller's address is worked out as SEC-54 says and in no other way.
  - Admins can see what is being limited and can block an address or a range.
- **SEC-10 Only your own records, and what a relationship gives.** A member's token reaches that member's records, and another person's only through a relationship on record (PRM-15).
  - Every operation that takes an id is tested with another person's id and must refuse, with a case for each relationship.
  - A record that is not the caller's is answered as not found, exactly as one that does not exist, so nobody can count records by the answers.
  - Every id that leaves the server, in an API path, an answer, a link or a code, is a long random value, never a counter and never a database key. A person's is the one of SSO-12.
  - Every field of a person is in a visibility class. It is declared on the field, in the typed class that carries the field in a request or an answer (API-1), and nowhere else (D153). A field's audit class is a separate declaration, made where the record's field is declared (AUD-9). One operation returns different fields to different callers by those classes (SEC-6, EVT-11, DIR-1), and lists are filtered and sorted only on fields the caller may see (API-5).
  - Each class is seen with a permission of its own, so that a role sees no more of a person than its work needs (SEC-11). The name is seen at the view level of members. Contact details, the postal address, the emergency contact and the guardians are seen at the work level, and so is how the person signs in. What admins record for their own work, the reason for a suspension among it, is seen at the manage level. The date of birth is SEC-6. This is proposed, and it is asked (R76, question 67).
  - What is charged, owed and paid has a visibility class of its own. It is seen by the person, by the payer and by the adults on the account, and with the permission to view accounts. A person under 18 on the account never sees it (D187, PRM-15). The class is added in phase 2, with the money it covers (R176).
  - A person is named in an answer whole or not at all: their id and their name together. An answer that is about one person, such as a holding of a role, a holder of a permission or a queue's item about a person (QUE-2), is given only to a caller who may see that person's name, asked for that person as for any record. A caller who may not is not given it: it is in no list and no count, and its id in a path is answered as not found. Where an answer only names a person beside its own subject, such as who took a queue's item or who wrote a note on it, that one field is empty for a caller who may not see the name (R129).
- **SEC-11 Least privilege throughout** (section 13.3). Roles carry only the permissions they need. An integration key is limited to chosen permissions, never more than its maker holds (PRM-12). A reader's key can do a reader's operations for its own device or area and nothing else (SEC-22).
- **SEC-32 Single-purpose links.** A link sent to one person, in an email, a text or a Slack direct message, does exactly one thing, and never signs the person in to anything else.
  - **Opening a link never acts.** It shows a page, and the act is a press on that page, because mail scanners and message previews open every link they see. The one exception is the one-click unsubscribe that mail applications use, which is a request of its own kind and not the opening of a link (MSG-5).
  - **No link changes how a person signs in or is recognized:** not a sign-in address, a password, a second factor, an enrollment or an access card. Each of those needs the person signed in (MEM-21, SEC-2, ACC-26, ACC-18).
  - **The secret** in a link has at least 128 random bits and is kept on the server as a fingerprint. On arrival it is exchanged for a token good for that link's one thing, and is taken out of the address (API-19). A page opened from a link sends no referrer, and the secret is never logged (LOG-3). It travels in the query string of the link's address and never in the path, because a request log writes the path and never the query (LOG-1, R191).
  - **A link posted to a shared place,** such as a Slack channel, carries no authority. It leads to sign-in (SLK-8).
  - **Payment attempts** through one link are counted against that link and against the limits of SEC-12.

  Each kind of link, what it may show, the one thing it may do, and how long it lives. The lifetimes are settings, starting as shown (R33):

  | Link | Shows | Does | Lives | Works |
  |---|---|---|---|---|
  | Pay what is overdue (PAY-24), or what restarts a lapsed membership (PAY-29) | What is owed on that one case, and for what | Pays it, in the provider's fields. The method entered becomes the saved one (D130) | While the case is open | Until it is paid |
  | Sign an agreement (AGR-5, AGR-10) | The agreement's text | Records that person's signature | Until it is signed | Once |
  | Manage one registration (EVT-4, EVT-7) | That registration | Cancels it | Until the event ends | Once |
  | Prove a registration's address (EVT-4) | Nothing | Marks the address proven | Until the event ends | Once |
  | A waitlist offer (EVT-31) | The offer and the time left | Confirms, paying if there is a fee, or declines | The offer's own time | Once |
  | Appeal one no-show (EVT-22) | The no-show and its fee | Sends one appeal | The policy's window for appeals | Once |
  | Confirm a mailing list sign-up (MSG-3) | The list's name | Adds that address | Some days | Once |
  | Manage subscriptions, and unsubscribe (MSG-5) | The lists that address is on | Changes them | While the address is on a list | Any number of times |
  | Stop a recurring donation (PAY-18) | The donation's amount and day | Stops it | While the donation recurs | Once |

  No link saves a payment method with nothing owed. A member who is asked to save one is led to the portal's sign-in (PAY-49, R178).

  The links by which a person signs in, resets a password, proves again for a change on the security page, confirms a new sign-in address or undoes a change of it, confirms an address typed for their own messages, claims a record or takes up a place on a Family plan are not of this kind: they lead to the sign-in pages (SEC-20, SEC-59, MEM-21, SEC-14, MIG-4). A hand-over continued on a person's own phone is opened by a one-time code, not by a link (ADM-11).
- **SEC-33 A hand-over is its own narrow session** (ADM-10, R20). Its token is good for a short fixed list of operations, set in code (API-24): the forms of ADM-10, for that one person.
  - It can never change a sign-in address, a password or a second factor, enroll a badge, bind a card, replace a saved payment method, ask for the download of the person's data, open a stored document, or cancel or change a plan.
  - It shows nothing that is already on file. The person types afresh.
  - It cannot read another record or reach an admin screen, and it ends when the person presses Done or after a short time idle, a setting.
  - While a device is handed over it holds the hand-over's token and nothing else. The volunteer's own sign-in session is parked on the server, and only the volunteer's second factor, or their PIN, brings it back.
  - The PIN is kept, and is defined (R36). The volunteer sets it for that device when they hand the device over. It is good only for bringing that one parked session back, on that device, within a short set time, and after a few wrong tries a full sign-in is needed. Like the second factor, it is typed on the sign-in pages (API-13). Its least length, the number of tries and the time are settings.
- **SEC-34 Connected tools** (*Future*, section 5.6) get only what a system admin granted each one, are bound to exact return addresses, must use PKCE, and have their secrets stored hashed.
- **SEC-35 A stored identity document is the most sensitive thing the system can hold** (MEM-18). Where the hackerspace keeps only the record that an ID was checked (D114), there is no image and nothing below applies. Where it keeps the image, a copy of a driver license is exactly what a thief wants. So:
  - Each image is encrypted at rest under a key derived from the master key, with a derived key of its own, in the same way as stored credentials (D114, SEC-4), and is stored outside the web root, through `storageProvider`.
  - An admin opening one needs a permission of its own that few roles carry, and a fresh proof (SEC-59).
  - The member can view their own only after a fresh proof (D123). Otherwise the portal shows that a document is on file, its kind and who checked it.
  - Every opening is recorded, the member's own included: who, when, whose document. The member is told of each.
  - An image never appears in a list, a report, an export, a message, a connected tool or the offline portal, and no key, personal token or link can reach one (PRM-14).
  - The copy of their data that a person can ask for (SEC-5) lists their documents and includes the images, and it too asks for a fresh proof (D123). Nobody else's copy ever does.
  - Images are deleted on a schedule once the membership has ended (question 37), and the deletion is recorded.
  - An image uploaded or viewed from outside the building passes through the front (SEC-56).

### 15.2 The public side

- **SEC-12 Card testing.** Thieves use small payments to test stolen card numbers. Every public payment form counts: an event's checkout, the donation page (PAY-18), joining (MEM-4), a payment link (PAY-24) and paying one invoice another way (PAY-25). Attempts are limited across all of them together, by address, by email and, where the provider gives one, by the payment method's fingerprint, and for each event as well. A burst of declines first puts a challenge on every checkout (SEC-15). Only past a second, higher threshold does public checkout pause by itself. Both alert admins, and both thresholds are settings. The payment provider's own fraud checks stay switched on.
- **SEC-13 Seat hoarding.** Seat holds are short, limited per address and per email, and never outnumber what one person could plausibly want (EVT-6).
- **SEC-14 No mail bombing.** Any form that sends email or a text to an address a stranger typed (a registration, a sign-in link, a list sign-up) is limited per address, and the first message to an unconfirmed address carries no text the stranger supplied. The same holds for an address that a person gave for their own messages and has not confirmed, since it may be anyone's. It is sent at most a set number of messages a day, a setting, whatever the notice, and no message to it carries a value that a person typed (R80). An address that a person types here for their own messages is confirmed by a link sent to it. An address that the import brought counts as confirmed, for notices as it does for matching (MIG-3), because the source it came from is in charge of it and already sends to it (R120). The link is sent by the sign-in pages when a person's record is made with a typed address, and when the address is changed to a typed one. It is a link of a kind of its own, sent as a notice of the pages' own, and it lives for a set time, a setting that starts at seven days. The page it opens names the address, and a press there confirms it, in any browser, signed in or not, because the link shows only that its owner receives mail there. An address that was changed after the link was sent is not confirmed by it. A sign-in address is the person's already and is sent no such link. Neither is an address that the import brought, which is stored as confirmed (R224).
- **SEC-15 A challenge when needed.** Any public form can demand a challenge (a CAPTCHA or similar) once a threshold is passed. The challenge service sits behind the `challengeProvider` interface. Which service fills it is asked. The proposal is the one offered by the company whose filtering front the public already comes through (SEC-52), as a provider like any other. The guard is built against the interface either way, and only the provider waits (R198, question 74).
- **SEC-16 No telling who is a member.** Public answers and the sign-in pages answer the same way, and take the same time, whether or not an email address is on file ("if that address is known, a link has been sent"). That holds for signing in, resetting a password, joining (MEM-4) and adding a person to a household by their address (MEM-2). A form never offers a password field only to the accounts that have one, and a refusal to sign in never says which part was wrong.
- **SEC-17 Every input is checked** against what the operation's request class declares (API-1), before any code acts on it. A field the class does not declare is refused. The checking is Laravel's own validation, working from that declaration. Uploaded files (a scanned waiver, a photo) are checked for type and size, stored outside the web root and never served as a page.
- **SEC-18 The browser.** HTTPS only.
  - A content security policy on every page. No page of the frontend carries an inline script or a `style` attribute, and the kit its pages are built from is used under that rule (section 5.4). On checkout pages the only outside script allowed is the payment provider's. The portal makes no connection to any host but its own (SEC-19).
  - Cookies are unreadable by scripts and are set for the exact host only, in the form a browser refuses to let another host overwrite. The API never accepts a cookie as a credential (API-16).
  - A browser treats every host under one registered name as the same site, so a cookie's site rule is not the protection against forged requests. The protection is Laravel's own forgery check (D176). It is made on every state-changing request to a frontend and to the sign-in pages, and is set so that coming from the same site is never enough. A request that the browser itself marks as coming from the same origin passes. Any other must present the secret value tied to that browser's session, which for a frontend is its entry in the session store, or it is refused. A request from a sibling host name is not marked so and cannot know the secret, so it is refused. The framework switches the check off under its own test tools, so the test that sends one from a sibling host name is a browser test (section 21).
  - No credential is kept in any browser store that a script can read.
- **SEC-19 Two host names, and what a frontend holds.**
  - The system has two host names (D133, D138). One is the frontend's: the public pages, the portal and the admin screens are served on it together. They are not split across names, and the admin screens are not a deployment of their own. The other is the server's: the API, and the sign-in pages that the server itself serves (API-13). The faces can be given host names of their own later, and nothing may be written in a way that prevents it. Whether the two names sit under a registered name of the member system's own is question 57.
  - The frontend's host name is one origin. It holds the badge keys, and a script running on any page served there can ask a key to sign. So no page on that name, a public page included, serves markup or script written by anyone but the system. The one exception is the payment provider's script on a checkout page (SEC-18). A checkout page also runs one small script of the project's own for the payment provider in use. It ships in that provider's folder with the server, the server gives it through an operation, and the frontend serves it from its own host name. It is code of the project, read as the rest is (SEC-25), and it is what keeps a frontend free of code for any one payment company (P3). This is proposed, and it is asked (R179, question 77). Text and pictures that people write (EVT-11, CNT-1, DIR-1) are shown as plain text wherever they appear on it, or are served from another host name.
  - A frontend has no database access (P2) and never sees a password or a second factor (API-13). It is still inside the trust boundary for credentials, because its session store holds the token of everyone signed in through it. That store is Laravel's own session store. It is encrypted with a key of the frontend's own (SEC-4), stays on the frontend's host, and loses an entry when the sign-in session ends, from either side (SEC-21). The cookie that names an entry is replaced at sign-in and at each fresh proof.
- **SEC-62 Nothing private is kept along the way.** Every answer to a signed-in caller or a key, and every file that is not public (an invoice, a members-only file, an export, an image of a document), says that it must not be stored. A test fails without it, and the front's settings never override it. A front stores files of common types by default unless the answer forbids it (section 21), and a stored copy would be served to anyone who asked for the same address.
- **SEC-63 Every automatic brake says who can trip it and what it costs an honest person.**

  | Brake | Who can trip it | What it costs an honest person |
  |---|---|---|
  | Limits by address (SEC-7) | Anyone at that address or, for IPv6, in that /64 | A wait, with a plain message |
  | Sign-in attempts for one account (SEC-20) | Anyone who knows the address | Nothing in a browser that has signed in before as that person, and nothing for a sign-in by an emailed link. Elsewhere, a wait before the next answer, half a minute at most to start with, while the guessing lasts. Never a lockout |
  | Second-factor answers for one person (SEC-2) | Anyone who has passed that person's first factor | Nothing in a sign-in session where the second factor was proven before. At the sign-in step, a wait before the next answer, an hour at most, while the guessing lasts |
  | Emailed links for one address (SEC-14, SEC-20) | Anyone who knows the address | Nothing in a browser that has signed in before as that person. Elsewhere, a wait |
  | Seat holds for one event (SEC-13) | Anyone | A seat that looks taken for a few minutes |
  | The challenge on checkout (SEC-12) | Anyone with a handful of bad cards | One more step when paying |
  | The pause on public checkout (SEC-12) | The same, past a higher threshold | No class sales and no joining until an admin resumes it |
  | The cap on unknown codes at a reader (ACC-25) | Anyone at that reader's scanner, or anyone holding its key inside the building | Nothing for a card or badge that is on record. A code the server does not know gets no answer until the cap resets |

### 15.3 Signing in

- **SEC-2 A second factor** (D110, D117, D123, D170).
  - Every admin signs in with one. That is anyone who holds a role, an instructor, a shop steward and a helper given a role for one event included. A role's powers do not start until its holder has set one up. A person who holds a role and has none is led to the page that sets one up straight after they sign in, before the browser goes back to the client. The client's address is kept meanwhile (R227).
  - It is a code from an authenticator app, or a passkey or security key, whichever the person chooses, for any role. A code sent by email or by text never counts: beside a sign-in link sent by email it would be one factor used twice. A second factor always follows a first, so having the key is enough: a passkey or security key is asked to verify its user where it can, and is not refused where it cannot, so a plain security key works.
  - Wrong answers are counted for the person over a day. The first few cost nothing, and how many is a setting, starting at five. Each wrong answer after that makes the next answer for that person wait, from a minute, doubling, to an hour at most. While a wait runs an answer is refused unchecked, with the time left. A right answer clears the count. A sign-in session in which the second factor was already proven has a count of its own, so someone guessing at the sign-in step cannot keep the owner's signed-in browser from proving again (R98, SEC-63).
  - An answer that arrives twice from one browser within a few seconds is one answer, as a press of a link is one press (SEC-20). The second is answered as the first was, and nothing is checked, counted or started a second time. So a right code pressed twice signs the person in once and leaves that browser signed in (R128).
  - A member may turn a second factor on for their own account, of the same kinds, and from then on signs in with it.
  - Recovery codes are given when a factor is set up, shown once and kept as fingerprints.
  - It is typed only on the server's sign-in pages (API-13). Laravel's own packages make and check the codes and the passkeys there, as building blocks inside the member system's own pages (D170, OPS-18). Recovery codes are the member system's own. A sensitive action asks for the second factor again (SEC-59).
- **SEC-61 A lost second factor** (D118). A system admin resets an admin's lost second factor, and the reset takes effect at once: the person signs in and sets up a new one. No check of the person and no wait is required. The reset asks the system admin for a fresh proof of their own (SEC-59), is recorded (AUD-3), is told to the person on every channel they have (NTF-9), and is told to every system admin. A member's second factor is reset the same way. A reset of a person who has no second factor set up is refused, so nobody is signed out or told of a reset that removed nothing (R100). A system admin's own is reset by another system admin and, where no system admin can sign in, by the command line tool on the server, as part of restoring that person's access (OPS-31).
- **SEC-20 Passwords and links.**
  - Passwords are stored with a modern slow hash and checked against lists of known-breached passwords. The check is asked of one small contract, which answers whether a password is known to be breached, at the moment a password is chosen. Until a source is chosen, a stand-in that knows no breached password fills it, so the check is in place and refuses nothing (R119). Which source fills it is to confirm: a list kept on the server and refreshed by a scheduled job, or an outside lookup, which would be one more provider (P3).
  - A password has a least length and no rules about kinds of character. The length is a setting and starts at 8 characters, and a page that asks for a new password suggests 15 or more (D191). A second setting gives the length for a person who has a second factor, and starts the same.
  - Repeated wrong guesses slow down. They never lock the real member out. Wrong passwords are counted for the address they are typed for, whether or not anyone signs in with it (SEC-16). The first few in a window cost nothing. After them an answer for that address is refused unchecked, with the time left, until a short wait is over, as a wrong second factor is (SEC-2). The wait grows with each further wrong guess, up to a longest wait that is a setting and starts at thirty seconds, so nobody is kept out for longer than that. The refusal is the page's ordinary answer with the time to wait, and it is the same for an address that is on file and one that is not. Nothing makes a request wait inside the server, where a few held answers would hold the pages for everyone. A browser that the person has signed in from before is not held to the wait, and signing in by an emailed link never is (R202). As built, how many guesses cost nothing is a setting that starts at five, counted over fifteen minutes. The wait starts at two seconds and doubles. A browser that has signed in before as the person has a count of its own, kept for its session at the pages, as a session with a proven second factor has (R225).
  - A guess is counted before it is checked, and the count is taken back when the guess was right, so guesses sent together are each slowed by their own place in the count (R97).
  - A password signs a person in, and proves them again, only while it is at least as long as the least length that applies to that person now. This is worked out when the password is checked, from the password typed, and nothing is stored. So where the length for a person with a second factor is set shorter than the other, a password chosen at the shorter length does not stand alone once the second factor is removed or reset, and raising a length stops the shorter passwords until their holders choose new ones. A right password that is too short is not accepted. The page says that it is too short and offers the link that sets a new one, so the person comes in from their mailbox and chooses a longer one (R99). The sample admin of a development machine is not held to it (OPS-37).
  - Emailed sign-in and reset links work once and expire within minutes. A link signs in the browser that opens it, never the one that asked for it, and only after a press on the page it opens, which says what is about to happen (SEC-32). A press that arrives twice from one browser within a few seconds is one press: the second is answered as the first was and starts nothing new. From any other browser, or later, a used link does not work (R96). A link that sets a password, for a person who has a second factor, changes nothing until that factor has been given in the same browser for that link. Until then the link stays unused, the password stands and no sign-in session is ended, so a mailbox alone never replaces the password of a person who has a second factor. A sign-in link is used up at the press, as the first factor, and the second factor is asked next (SEC-2, R141).
  - A change of sign-in address uses up every unused link of the sign-in pages that the person has, of every kind, and so does a merge. A change of password uses up every one but the link that undoes a changed sign-in address (MEM-21). That link stays, because whoever moved the address changes the password first, and the new password must not take the owner's way back with it. The undo, when it is used, uses up every other link and ends every session (R201). The command that signs everyone out uses up everyone's (SEC-29). A link asked for afterwards works (R94).
  - A person who knows only someone's address cannot keep them from signing in. Asking for a new link does not cancel one that has not expired, and a browser that has signed in before as that person is not held to the limit on links for one address (SEC-7). How long a browser is remembered is SEC-21.
- **SEC-21 Sign-in sessions.**
  - A sign-in session lasts while it is used: a member's phone stays signed in for weeks. It ends when it has sat idle for longer than a set time, when it reaches a set greatest age, when the person signs out, or when it is ended from elsewhere. Both times are settings (R27).
  - Tokens are short-lived, and the client that holds one renews it (API-15). A renewal value lasts as long as a session may sit idle, and each renewal brings a new one. So the idle limit is the life of the renewal value.
  - A role's powers are live only for a set time after the second factor was last proven in that session, and for a shorter time idle: about twelve hours and thirty minutes to start with (R27). Outside that time the session is a member's session. The portal goes on working, and using a role again asks for the second factor. A call that a role would allow, made while that role's powers are not live, is refused as needing the second factor and not as lacking the permission, for a list as for one record, so that a client knows to ask for it. So an admin's phone neither carries a role's powers for weeks nor signs them out of their own portal every few hours.
  - A client that is refused that way sends the browser to `/signIn/secondFactor/again` on the sign-in pages (API-13), with its own id, a return address it registered and a random `state`. They travel in the query as `client`, `returnAddress` and `state`, and the `state` is 16 to 256 characters long. A client that is not registered, a return address it did not register exactly, a `state` of another length or any other value in the query is answered with the page that says a link does not work. Nothing is asked and nothing is sent back (R226). The person gives their second factor there. It is recorded on the sign-in session that the browser holds, the role's powers are live again, and the browser is sent back with the `state`, so the client repeats what was refused. A person who holds a role and has no second factor is led to set one up there first (SEC-2). A browser that is not signed in at the sign-in pages is not offered a sign-in there, because that would start a sign-in session the client's token does not name. It is sent back with the `state` and the error `signInNeeded`, and nothing is proven. The client signs the person in again, as for a fresh proof (SEC-59). A call that is still refused straight after the return is shown as refused, and is never sent round again. On a development machine the sample admin, who has no second factor, gives the sample password there, which renews the development sign-in (OPS-37, R127).
  - A person sees their sign-in sessions: the device, when each was first seen and last used, and whether a badge is enrolled there. Their personal tokens and any check-in tablet they set up are listed with them (API-18, API-21). A tablet is listed once check-in is built, and the badge's mark is shown once the badge is (section 18). They can end any one, or sign out everywhere. Signing out everywhere ends no personal token: the member revokes one by itself (API-18).
  - A change of password, a change of sign-in address and a reset of the second factor each end every other sign-in session of that person. A suspension ends them all (MEM-10). A change of role takes effect on the next request.
  - Ending a sign-in session ends every token issued under it at once, and the frontend's copy with it (SEC-19).
  - The browser's own session at the sign-in pages, which the cookie from those pages names (API-16) and which says which sign-in session the browser holds, lives a set time without a visit to the pages. That time is a setting. It starts at a year, and is never taken as less than the greatest age of a sign-in session: a token is renewed without the browser coming back to the pages, so a shorter life would leave a signed-in browser unable to give a fresh proof. Whether the browser is signed in is still read from the sign-in session's record. The mark that a browser has signed in before as a person (SEC-20) is kept in that session and lives as long (R93). Every request to the sign-in pages holds that session from before it is read until after it is written. So two requests from one browser are answered one after the other, and what the session keeps for one use, a second factor given for one change among it, is used once. The hold outlasts the longest that a request may run. A request that cannot get the session in that time is answered with a page that says to try again, and nothing is checked or counted (R128).
- **SEC-59 A fresh proof, declared on every operation** (D123, D127). A fresh proof is a person proving again who they are at the moment of an action: an admin with their second factor, and a member with their second factor where they have one, otherwise with their password or a new emailed link. It is given on the sign-in pages and nowhere else (API-13). It is given in the browser that is signed in to the sign-in session that asked for it, so a proof link opened in another browser gives none (R91). A browser that is not signed in to that session is offered no sign-in on the proof's page. It is sent back to the client with an error, and the client signs the person in again and asks for the proof anew. A change that a person makes on the security page of the sign-in pages (API-13) asks the same proof and offers the same ways to give it, so a person who has no password proves there with an emailed link.
  - Every API operation declares whether it asks for one, beside its permission and its rate limit class (API-10). The test that fails an operation with no permission fails one that says nothing here (SEC-1).
  - An operation declares one of three: no proof; a proof **each time**; or a **recent** proof, for repeats of low risk, where one given in the last few minutes is enough. How many minutes is a setting.
  - A proof given each time is tied to its action. The client asks for it naming the operation and the record, the sign-in page says in the server's own words what is about to be done ("Refund this amount to this person"), and the proof then counts for that one call and no other. It does not count as a recent proof for any other operation. A proof is tied to an operation and a record, and an amount is in neither. So a proof that names an amount is given for an order that holds the amount: a refund, and the payout of a credit, are each two calls, one that records the order and one that confirms it, and the proof is given for the second (PAY-10, R180).
  - A proof is recorded on the token's sign-in session, which is where the API layer reads it (API-15). A token with a narrower scope can never give one, so a personal token, a link, a hand-over and a check-in tablet can never do what asks for one (API-24).
  - No action waits for a second person or for a delay (D127). An admin with the permission and their second factor does it at once, and it is recorded. Five are also told to the board's role afterwards (NTF-5): exporting personal data, changing a provider's keys, sending data to a new outside address, making a key that reads personal data, and making someone a system admin.

  The two tables below are the one home of the list, and any other mention points here. The first holds what a decision names or the requirements call for:

  | Who | Action | Proof |
  |---|---|---|
  | Member | Changing the sign-in email address (D123, MEM-21) | Each time |
  | Member | Replacing or removing the saved payment method, except by a method entered from a failed-payment link (D123, D130, PAY-9) | Each time |
  | Member | Downloading all their data (D123, SEC-5) | Each time |
  | Member | Viewing a stored identity document (D123, SEC-35) | Each time |
  | Member | Changing a password; setting up or removing a second factor (API-13) | Each time |
  | Member | Making a personal token (API-18, D188) | Each time |
  | Admin | A refund | Each time |
  | Admin | Giving, changing or ending a role, making someone a system admin included; changing what a role or an age band may do (PRM-7) | Each time |
  | Admin | Exporting personal data, by any path (REP-7) | Each time |
  | Admin | Changing a provider's keys or settings; changing a system setting | Each time |
  | Admin | Adding or changing an outgoing webhook (INT-8) | Each time |
  | Admin | Making or replacing an integration key, a reader's included; registering or removing a client (PRM-12, ACC-7, API-14, D185) | Each time |
  | Admin | Opening an identity document (SEC-35) | Each time |
  | Admin | Suspending or reinstating a person (MEM-10) | Each time |
  | Admin | Resetting a second factor (SEC-61); changing another person's sign-in address (MEM-21); merging two records where either has a sign-in (MEM-14) | Each time |
  | Admin | Scheduling a job (OPS-12) | Each time |

  The second is proposed (R32): actions that a stolen admin sign-in could otherwise reach with no further proof. Some of its rows are proposed apart. Changing a client asks for a proof each time (R68). Ending an assigned membership early stands beside assigning one (R153). Linking a source's record to a person by hand asks each time (R229). Three rows come with phase 2's operations: the acts that move a membership or a saved method between billers and providers, and the payout of a credit, ask each time; adjusting an invoice asks for a recent proof; and pausing public checkout asks for none (R175). The last two rows are one-step responses of SEC-29, pausing public checkout and blocking an address with its undoing (R46). They ask for none, so that a response is never held up. Signing everyone out is in neither table, because it is not an operation: it is a command on the server (SEC-29).

  | Who | Action | Proof |
  |---|---|---|
  | Admin | Installing or enabling a provider (SEC-25); changing the tax table (PAY-66) | Each time |
  | Admin | Revoking an integration key; binding or unbinding a card; revoking another person's enrollment | Recent |
  | Admin | Granting a certification by hand; changing what a device or area requires, which credentials it accepts or its offline setting; returning a device to service | Recent |
  | Admin | Assigning a membership without charge, or ending one early (MEM-11); recording a payment made outside; raising an invoice that is charged to a saved method; adjusting an invoice | Recent |
  | Admin | Editing a notification's wording; sending a blast | Recent |
  | Admin | Searching the logs; reading the access record; reading the webhook delivery log | Recent |
  | Admin | Changing a client (API-14) | Each time |
  | Admin | Linking a source's record that an import could not place to a person (MIG-3) | Each time |
  | Admin | Switching a membership's biller (MIG-14); adopting saved methods that already exist at a provider (MIG-12); recording saved methods handed over from another provider (PAY-48); paying out a credit | Each time |
  | Admin | Pausing public checkout (SEC-12) | None |
  | Admin | Blocking or unblocking an address or a range (SEC-7) | None |

### 15.4 Readers and the building

- **SEC-22 A reader holds one narrow key.** Its key can do a reader's own operations for what it guards and nothing else (ACC-24), and it works only from the building's own network (SEC-60). A stolen or opened reader gives up that one key, which the shop steward or a system admin revokes in one step. The entries made with the key since it was last known good are then marked doubtful on the access record (ACC-13). A reader on a cached list also gives up its list, which is treated as the cards themselves: every card on it is replaced (ACC-11).
- **SEC-60 A reader's key and the card system's key work only from the building's own network** (D115). The building's own network is a list of network ranges that a system admin sets on purpose. It starts empty, so until it is set those two kinds of key work from nowhere. A request that presents one of them is refused unless it reached the server directly, not through the tunnel, from an address on the list (SEC-54), and a refusal for this reason alerts (SEC-28). This takes away and never gives. Every other key, and every person, works from anywhere (D104, D105), and being on the list grants a request nothing (SEC-44).
- **SEC-23 Guessing at a reader** is capped and reported (ACC-25).
- **SEC-24 Leaving never depends on the system.** The member system controls entry only. Every door opens from the inside by mechanical means, whatever the server, the reader or the power is doing. A device's power fails to off.
- **SEC-36 A class pass is narrow by construction** (EVT-34). It is good for one registration, at the doors and devices one class names, inside a window on the day. It is a long random value, so it cannot be guessed, and the server keeps it as a fingerprint. It is a different value from the link that manages the registration, so a code that is shown to readers, tablets and instructors' phones cannot cancel or refund anything. Unknown codes at a reader are capped like any other (SEC-23). It stops working when the registration does, with nothing to revoke.

### 15.5 Providers, webhooks and dependencies

- **SEC-25 A provider is trusted code.** A provider runs with the server's privileges. Installing or updating one is a system admin's action, recorded in the audit trail, and done only with code the hackerspace has reason to trust. The manifest states what the provider needs, and anything beyond that is a finding in review. A provider is handed only the services its manifest names, and only from one fixed list, none of which gives a way to everything else (R92). Among them are a log of its own and a working memory of its own, kept in the cache under the provider's record and written outside any transaction. The email provider is handed a small contract that builds a mailer, and never Laravel's own mail manager (R137).
- **SEC-26 Incoming calls are proven before anything is done.** An incoming webhook is accepted only with a valid signature and a recent timestamp. Where a provider gives no signature, as PayPal's older notifications do not, the message is proven by asking the provider itself (PAY-54). Any address that a provider's code fetches while proving a message is fixed in that provider's settings and is never read from the message. Amazon's notification service is proven so: the address of its signing certificate is a setting of the email provider. Such a setting can fall out of date when the outside system replaces what its calls are proven with. So a call that names another address, of the outside system's own form, is not answered as a forgery. The provider answers that it cannot prove the call now, so the sender tries again, and logs an error, so an admin corrects the setting. The address in the call is still never fetched (R102). Outgoing webhooks are INT-8.
- **SEC-65 Calls out.** Every call the server makes to an outside system checks the other side's certificate, and no setting turns that off. A call to an address that came from a setting (an outgoing webhook, a provider's settings and its test, a calendar publisher) resolves the name at the time of the call, refuses a private, loopback or link-local result, connects to the address it checked, and follows no redirect. The server is inside the building, so this holds at every call and not only when the address is saved.
- **SEC-27 Dependencies** are pinned and checked for known vulnerabilities on every build. The check is one of the checks of `mh lint` (`codingStandards.md`, Enforcement and review). It reads the committed lock files of both apps and of the browser tests. An advisory that the project has accepted is kept in one place in the code, with its reason, and does not fail the check (R155).

### 15.6 Data and privacy

- **SEC-3 Audit.** Every write is recorded with who, when, before and after, and the credential used. The audit trail cannot be edited through the API. The full requirements are section 15.8.
- **SEC-4 Secrets come from the environment** (D43). No secret is ever written in code, in the repository, or in a file that is committed.
  - The secrets the server starts with are environment variables set on the host: the database credentials and the master encryption key. So the server starts again by itself after a power cut, with nobody needed to unlock it (D129).
  - Every other secret (a provider's keys, signing keys, the private half of the key pair that signs tokens, API-15) is stored encrypted under a key derived from that master key, with a separate derived key for each purpose, so one leak is not all of them. The key that Laravel itself asks for is one of these derived keys, so the server needs no second key to start. A copy of the database without the environment is useless. The machine itself holds both, and what protects them there is OPS-29.
  - Secrets that only need comparing, such as integration keys, are stored hashed.
  - A frontend's own secrets, its key, its client secret and the key that encrypts its session store, come from that frontend's environment and are none of the server's (API-17, OPS-21).
  - Development, test and production each have their own environment and share no secret.
  - A secret never appears in a log, an error message, a report or an export, and a screen shows only whether one is set.
- **SEC-5 Personal data.** A person can get a copy of their data, after a fresh proof (D123, SEC-59), and can ask for deletion. Deletion removes personal details and keeps what the law and the ledger require, detached from the person. It never deletes a signed liability waiver (D147): every waiver the person signed stays on record as it is, with the name as signed and the exact text (AGR-2). How long each kind of record is kept is written policy (question 37). The copy and the deletion are built once every kind of record exists, which is after phase 4, and the deletion after question 37 has said what is kept. Built in phase 2, each would be built again for the records of every later phase, and nothing is released to the public between the phases (D183). Every record built meanwhile declares the audit class of each of its fields, so that the deletion can remove what is sensitive (AUD-9). Until then nothing removes a person's details, and while the mirror runs the source is in charge of the record (MIG-25, section 18, R200).
- **SEC-64 Encryption keys can be replaced.** Every encrypted value names the version of the key that encrypted it. A documented procedure replaces the master key, or one derived key, and encrypts again what it protected. Laravel's own encryption writes no key version, so it protects only cookies and what a session holds. Every value the system keeps is encrypted by the system's own code, which does write one. The key pair that signs tokens (API-15) is made when the system is installed, and is replaced in one step (SEC-29). The one-time sign-in codes and renewal values that Laravel's OAuth 2 server hands out are encrypted by that server, under a key derived from the master key and with no key version. So replacing the master key also ends every renewal value, and each client then gets its tokens again through the sign-in pages (API-14). Replacing the master key encrypts again every store of encrypted values, the values that the audit trail keeps apart (AUD-9) and the kept answers of idempotent calls (API-4) among them. The one-off script that does it is given the version of the master key that the environment now carries. It first says which master key the process it runs in holds, and it refuses to go on in a process that is on another version, as a service that was restarted and not made again is. It says that a retired key can leave only when it holds one and finds nothing left under it, and only then does that key leave the environment (R214). The steps are `workflows.md` W-115, and they are written with the server's configuration too, where an operator finds them (R158).
- **SEC-6 Minors.** A person under 18 has an account like anyone else (D73). Their record names a guardian, who signs the waiver for them, and their date of birth is visible only to the roles that need it. What they may do at a device, a room or a class follows that thing's own line for their age (AGE-4).
- **SEC-8 The access record is personal data.** Who entered when is visible only to the roles that need it and is kept only as long as policy says.
- **SEC-9 Members see members only by choice.** Any member directory shows only what each person has opted to share (question 37).

### 15.7 Staying secure

- **SEC-28 Security events are watched.** Failed sign-ins, rate limit hits, permission refusals, bursts of declined cards and unknown credentials at readers are logged, counted and alerted on. A wrong password given on a sign-in page is counted as an event of a kind of its own, by the address it came from (R134). It is counted a second time, as another kind, for the sign-in address it was typed for, whatever address the guesses come from, so that guessing at one account from many places shows. That count is kept by a fingerprint of the address and never by the address. A refusal for one record counts as a permission refusal, as a refusal for an operation does (R218). So are these:
  - Unusual use of a key (D105): a key used from an address not seen before for it; a reader's key or the card system's key presented from outside the building's own network (SEC-60); a reader's key used for anything but its own operations (ACC-24); a volume far from that key's norm. Each alerts. Revoking the key is a person's step. An address that a key has not called from for a set time, a setting that starts at 90 days, is forgotten, and a call from it afterwards counts as a call from a new address (R136). A key's volume is judged once a day. Its calls on the day just ended are set against its own recent days, and a day of more than a set number of times that norm counts one event, for that key and that day. The number is a setting that starts at ten, and the days looked back are a setting that starts at 28. A key with less than a week of history is not judged, a norm of less than one call a day is taken as one, and a key that goes silent is left to the quiet check (INT-14, R135). Each run judges every whole day of the seven before today, the oldest first, so a day on which the job did not run is judged by the next run, and the claim on a day keeps it from being counted twice (AUD-1). A key's norm is its calls on the days of its history that had a call, a day each, so a key that runs once a fortnight is held to its own runs and not to the empty days between. The purge of a key's daily counts keeps the newest row of each address and the row of the key's first counted day, and never keeps less than the days looked back and seven more (R231).
  - One person's badge accepted at two places closer together in time than a person can walk.
  - A notification that could not be proven (PAY-54).

  The events reach a person through the security events queue, which system admins work (QUE-3). Each kind of event has a number, a setting, and a count that reaches it within one window is an item. The number is from 1 to 1,000, since a higher one would silence the kind (R218). A key that calls from a new address is an item at once, about that key, and so is a key's day of unusual volume: the number of those two kinds is 1 and is not changed. An item is named by an id that is stored with the count, and never by one worked out from a key, so a take or a note on it stays with it when the master key is replaced (SEC-64, R216). An item stays for a set time, a setting that starts at 72 hours, and the queue can post each new item to an admin channel (QUE-4, SLK-6). The queue does nothing by itself: blocking an address and revoking a key stay a person's steps. This is proposed (R144).

  System admins also get a daily summary of the keys made and replaced, and are told at once of a reset second factor (SEC-61). The front's own account log is reviewed with these (OPS-32).
- **SEC-29 One-step responses.** Signing everyone out, revoking a key, disabling a provider, pausing public checkout, blocking an address range, replacing the master key (SEC-64), replacing the key pair that signs tokens (API-15) and taking the system off the internet (SEC-51) are each a single documented action. Signing everyone out is one command, `mh admin sign-everyone-out`, that a system admin runs on the server after a breach (D160, OPS-31). No API operation, no screen and no permission exists for it, so nothing on the internet can trigger it. It ends every sign-in session, and every personal token as well (D177). It ends no key: keys are revoked one by one. Replacing the key pair that signs tokens is one command on the server as well. Every token and every personal token stops at once, because the server checks a token against one public key. Sign-in sessions go on: a client renews and carries on, and a member makes their personal tokens again. The responses are written down in one place, `workflows.md` W-115: which response fits which sign, who may make it, the exact action, what it ends and does not end, and how it is undone.
- **SEC-30 Reviewed before it takes money.** Each area gets a written threat review as it is specified, and the public side gets an independent security test before the first real payment. The review is one document, `threatReview.md`, with a section for each part of the system. The project lead signs it off before the first import of real people (MIG-30), and it is brought up to date before each later phase puts new data at stake: the first real payment, and the first door (R112).
- **SEC-31 A way to report a problem.** The site publishes a security contact. The contact is a setting: an email address or an `https` address. The server publishes it at the standard address for it, `/.well-known/security.txt`, on its own host name, with the day after which the file should be read again. While the setting is empty, nothing is published there (R154). The site that people open is the frontend's. So the public answer that gives the organization's details gives the contact as well, and a frontend publishes the same file at the same address on its own host name, from that answer (SEC-19, R235).

### 15.8 Audit and logs

Everything is audited, and the logs are detailed (D57, P10). The two are different things. The audit trail is the permanent record of what was done and by whom, kept to answer for it later. The logs are the working detail of how the system ran, kept to find out what went wrong.

**The audit trail**

- **AUD-1 Every change is recorded.** For each one: who did it (the person, the integration key or, for a write from the command line, the person it was made for, OPS-31); through which credential and with what scope; when; which record; each field's value before and after, as its class allows (AUD-9); the operation used; and where the request came from. That last is three things: the address stated, the address of the connection itself, and what vouched for the first (SEC-54). Nothing changes a record without leaving an entry, because every write to a record goes through the one path that writes it. A record is a Laravel model that takes that path, and a write to a record's table by any other way is refused. Working state is not a record and stays outside that path (D154). The tables that hold working state are one fixed list, and a change to that list is reviewed. Every other table holds records and is audited. The list is below. It takes in the framework's own tables and the working state of what phase 1 builds, and it is still to be reviewed (R48):
  - Laravel's own tables: its record of the database migrations that have run, the job queue with its claims and its failed jobs, the cache and its locks, where the rate limit counters, the guard against repeated alerts (LOG-5), the place the daily match of chat accounts has reached (SLK-2) and each provider's working memory are kept (SEC-25), and its store of browser sessions.
  - The deferred steps of a database migration and how each went (OPS-11).
  - The scheduler's run rows (OPS-12).
  - Idempotency keys (API-4).
  - One-time sign-in codes, and the records of tokens and of renewal values, which Laravel's OAuth 2 server writes itself (API-14, API-15). A registered client is a record. A personal token made or revoked is still recorded (AUD-3).
  - The stamp of when a key last called (INT-14), and the claim that a day of unusual volume was counted for a key, which lets it be counted once (SEC-28).
  - The addresses each key has called from, and its count of calls for each day, by which unusual use is noticed (SEC-28). They are purged by age, as SEC-28 says (R136, R231).
  - The stamp of when a sign-in session was last used (SEC-21).
  - The claim that a fresh proof was used, which lets it count once (SEC-59).
  - The stamp of when a role a person holds was last used, for the report of PRM-8.
  - The claim that a membership's hook was announced, which lets it be announced once (section 6.3).
  - The claim that the end of a role holding was announced, which lets it be announced once (section 6.3).
  - Security events, as they are counted, each count with a stored id of its own (SEC-28, R216).
  - The hook outbox and the log of hook deliveries (INT-7, INT-8).
  - Stored incoming webhooks (OPS-13).
  - A provider's faults, as they are reported (INT-11).
  - The stored log (LOG-4).
  - The record of each backup run and of each restore test (OPS-35, OPS-36).
  - Import runs, each with its comparison and its list of records not placed (MIG-3). They are purged by age, a setting, and each source's latest finished run is kept whatever its age (R88).
  - Proposed for phase 2, and asked, since each addition is a review point (D154, R199, question 75): the claims that a step of a sequence, a moment of a recovery case, a coming charge and a moment of a service were announced; the counts of checkout attempts (SEC-12); a report's kept result; the rows of a billing run; a join that is not yet paid, purged by age; a blast's worked-out recipients; the marks of a read-in and of a channel's last check; the rows of shadow billing and of the legacy listener's shadow (MIG-15, MIG-37); and a payment company's report that matched no charge yet (INT-16). Two of these hold what an outsider sent: the join not yet paid, and the unmatched report, which holds the report's facts in the system's own terms and never the body of the call.
- **AUD-2 Sensitive reading is recorded too.** Opening an identity document, the member's own included; every export of personal data (REP-7); running a report that contains personal data; looking up who entered the building; an admin opening another person's record; a page of the audit trail that shows a person's sensitive values to a caller who reaches them by a role or a key, and not as the person or through a relationship to them, which is that person's record opened (AUD-7, R236); and each fetch of a cached list (ACC-11).
- **AUD-3 Signing in and security are recorded:** sign-ins that succeed and that fail; each fresh proof and what it was for; a second factor set up, removed or reset; password and sign-in address changes, with the ID that was seen where a volunteer made the change (MEM-21); enrollments made and revoked, and cards bound and unbound; role and permission changes; integration keys and personal tokens made and revoked; a provider's settings changed.
- **AUD-4 What the system does by itself is recorded as the system's doing,** with what caused it: a renewal charged on its due date, a notification sent because of a hook, a record brought in by an import, a membership switched from one biller to the other. A job that a person scheduled is the system's doing at that person's request, and the entry names them (OPS-12).
- **AUD-5 Acting for someone is shown as that.** A hand-over (ADM-10) records both the volunteer who started it and the person who typed.
- **AUD-6 It cannot be altered.** Entries are only ever added. No screen, API operation or admin role can edit or remove one. Each entry carries a fingerprint of the one before it, so a missing or changed entry shows. The fingerprint is taken over the entry without the values that AUD-9 keeps apart, so removing a person's details (AUD-8) breaks no chain. The trail is copied off the server on a schedule, and the copy leaves the way a backup does (D156): a scheduled job encrypts it as the backups are and sends it to a destination set in settings (OPS-3, OPS-34). Which destination that is, and who can read the copy, is the hackerspace's own operating procedure (D139).
- **AUD-7 It can be read.** On any record: its history, field by field. On any person: everything done to their record, and everything they did as an admin. Across everything: search by time, by who, by what kind of change, and export. The before and after of a sensitive field (AUD-9) are read by whoever may see that field on that person today, by the field's visibility class (SEC-10). There is no permission of its own for them (R116). Only a field that is declared as one of a person's fields, with its visibility class, is shown this way. The before and after of a contact point are read with the class of contact details, and with the class of how the person signs in as well only where the point was the person's sign-in address at that entry (R210). The before and after of every other sensitive field are shown to nobody, which errs on the safe side (R159). The export is built in phase 2, with the export of every other list (ADM-1).
- **AUD-8 How long it is kept** is written policy (question 37). Where a person's details must be deleted (SEC-5), the entries stay and the values kept apart from them are removed (AUD-9).
- **AUD-9 What an entry holds depends on the field.** Every field is in one of three classes, declared with the field. For a **secret** field (a password's hash, a second factor's secret, a payment token, a key's hash) the entry records that it changed and never its value. For a **sensitive** field (a date of birth, an access card's number, a contact detail) the value is kept apart from the entry, under a key of its own, so that it can be removed. An **ordinary** field's values are in the entry.

**The logs**

- **LOG-1 Detailed by default.** Every request (who called, which operation, the answer, how long it took), every call to a provider (which one, what for, the outcome, the provider's own reference), every job, every hook delivered, every message sent, every access check. The request log records the operation, and never a query string or a secret that travels in an address. The frontend's web server and the front are set the same way (to confirm for the front). It records the caller's address as AUD-1 does.
- **LOG-2 One id ties it together.** Each request gets an id that appears on every log line, provider call, hook, job and audit entry it led to, so one click can be followed from the screen to the payment company and back. A frontend gives each of its own requests an id and states it when it calls the API. The server keeps that id as a field of its own log, and takes it only from a frontend's key (API-17), so a click is followed from the frontend's log into the server's (R149).
- **LOG-3 Never a secret.** None of these is ever written to a log: a password; a key; a person's token or its renewal value; a one-time sign-in code; a client's secret; a sign-in, reset, claim or single-purpose link; a pass code; a private calendar feed's address; a second factor's secret or code; a webhook's signing secret; the body of an incoming notification; a payment token; a scanned credential; an identity document. Personal details are kept to the id of the record wherever that is enough.
- **LOG-4 Readable by the people who need them.** An admin with the permission can search the logs on a screen by time, by id, by person and by level, without access to the server. What is searched is a stored log (R44): one more destination, a table that the application writes in addition to the destination of LOG-7, at a level that is a setting.
- **LOG-5 Errors are not left in a file.** An error raises an alert and appears in the system faults queue (QUE-3). The alert is posted at once to a shared place at a message transport, such as an admin channel. Which transport and which place are settings, and while they are empty no alert is sent. It is posted from the web, worker and scheduler processes, and waits for neither the scheduler nor the job queue, so it still arrives when one of them is what failed (R145). A guard keeps one fault from being posted again and again. It is shared by every process and kept in the cache, so one fault is posted once in a set time, by whichever process claims it first. The time is a setting that starts at fifteen minutes and is never less than a minute, and no more than ten alerts, of any faults, are posted in one minute. In production an error that is logged while no place is set is said once in that time, since an install with nowhere for its alerts to go is a fault of its own (R217). A logged error has no fact that changes afterwards, so it leaves that queue by age, after a time that is a setting (R40). Each line of the stored log (LOG-4) has an id of its own. The queue's item names that id, and the line is found by it, so the item leads to the error it is about (R107).
- **LOG-6 Kept for a set time,** long enough to investigate a problem reported weeks later, then removed. The time is a setting, and entries of the stored log (LOG-4) older than it are purged. Detail is turned up or down by level, never by leaving information out of an entry.
- **LOG-7 Where the log goes is one setting, decided by the environment** (D59): the process's standard error, a named file or the host's system log. Changing it is changing an environment variable, never code. In a container the log goes to standard error, where the container collects it. That holds in both apps and for every kind of process: a request, a command, the scheduler, a worker, and a job that the scheduler starts in the background, whose output is sent to the container's own standard error. Standard output is a command's answer and nothing else, so an answer that is piped or saved never has a log line in it. A line's level is in the line. The priority that a host's journal gives the stream is not the level (R209). A test run sends it to a file of its own. Every part of the system honors the same setting: the API, the reference frontend, the workers and the command line tool. The stored log (LOG-4) is written as well as this destination, never in its place. How code must log is in the coding standards.

### 15.9 Reaching the system from the internet

The core server runs inside the building (D84). The website, the sign-in pages and the API are all open to the internet from the first day, through a filtering front (D104), which is a Cloudflare tunnel and no other route (D120). Where a request comes from grants nothing: the credential, the permission, the second factor and the rate limit decide. It refuses one thing only, a reader's key or the card system's key used away from the building (SEC-60).

- **SEC-37 Open from the first day, behind a filtering front** (D104). The API and the frontend are reached from the internet through the front of SEC-52. A request from outside is treated as one from inside: it needs the same credential and the same permission, and an admin the same second factor (SEC-2). The one difference is a reader's key or the card system's key, which is refused from outside (SEC-60). A payment company's or PayPal's call arrives the same way and is proven genuine before anything is done (SEC-26).
- **SEC-38 Withdrawn** (D104). It sorted every request into internal or remote.
- **SEC-39 Withdrawn** (D104). It made every operation internal only unless it was opened.
- **SEC-40 Withdrawn** (D104). It listed what was open to remote requests.
- **SEC-41 Withdrawn** (D104). It listed what could never be opened to remote requests. What protects those operations now is SEC-22, SEC-35 and SEC-59.
- **SEC-42 Withdrawn** (D104). It closed admin work from outside unless it was opened role by role. An admin works from anywhere, with the second factor (SEC-2).
- **SEC-43 Withdrawn** (D104). It defined the list of network ranges that counted as internal.
- **SEC-44 Where a request came from is never a credential.** Being on the building's own network gives a request nothing. The credential and the permission decide, wherever it came from. The one rule by address takes away and never gives: a reader's key and the card system's key are refused anywhere else (SEC-60).
- **SEC-45 Outside systems are asked, not listened to, where there is a choice.** The server prefers to fetch a provider's reports, such as bounced emails and payment results, over giving the provider an address to call. Where a provider can only call in, that one address takes its calls, and each is proven genuine (SEC-26).
- **SEC-46 The network is closed as well.** The building's firewall lets nothing in from the internet: the tunnel is opened outward (SEC-53). Inside, the server sits on a part of the network that members' and visitors' devices reach only on the web port, so the database, which also holds the job queue, and a shell cannot be reached from the members' Wi-Fi. The server's own checks rely on neither (SEC-47).

**The API on the internet**

- **SEC-47 The API protects itself.** Permission, rate limit, input checking and audit are applied by the API's own layer to every request, whoever sent it. Nothing is left to the frontend, the front or the firewall to enforce.
- **SEC-48 Limits on size and cost.** A request has a largest size, a list has a largest page, a search or a report has a largest cost, and every request has a time limit, so that one caller cannot wear the server out.
- **SEC-49 The origin rule is a courtesy to browsers, not a control.** It only tells a browser whether a page from another site may read an answer. It stops no request, and no caller that is not a browser, and the control is SEC-47. Public reading answers any origin (EVT-16). An operation that takes a credential answers only an origin that has been registered, and at launch none is (API-16).
- **SEC-50 Tested as a public service.** The independent security test before the first payment (SEC-30) covers the API as well as the public pages, since both are on the internet from the first day.
- **SEC-51 Closing is one step.** Taking the system off the internet is stopping the tunnel's connector, and it is one of the one-step responses (SEC-29). The building's own network still reaches the server, so doors, readers and check-in carry on (SEC-57).

**The filtering front**

- **SEC-52 The public comes in through a filtering front: a Cloudflare tunnel** (D87, D120). From the first day, people outside the building reach the system through a service that stands in front of it and turns away bad traffic and bots before they reach the building. The website, the sign-in pages and the API are all reached through it.
- **SEC-53 One route in: a tunnel that the server opens outward** (D120). A small connector beside the server dials out to the front and keeps that connection open. The building accepts nothing from the internet, its router forwards nothing, and its address is not published. No other route is supported. A router that forwards web traffic and lets in the front's network addresses would not prove that a request came through the hackerspace's own account, because those addresses are shared by all of the front's customers (section 21).
- **SEC-54 One trusted chain for the caller's address.** The caller's address, which the rate limits and the audit trail use, comes from one function:
  - A connection from the tunnel's connector is the front's. The connector reaches the web server on a listener that nothing else can reach, and only there is the front's header believed (Cloudflare's is `CF-Connecting-IP`; its name is a setting). What makes that connection the front's is the tunnel itself, which carries only the traffic of the hackerspace's own account. A range of network addresses is never that proof.
  - Any other connection speaks for itself: the caller's address is the address of the connection, and the header is ignored.
  - Where a frontend calls the API for a person, it states that person's address under its own key, and the API believes a stated address from such a key and from nothing else (API-17). The token address works the caller's address out the same way.

  The audit trail and the logs record the address stated, the address of the connection itself, and what vouched for the first: the front, or which frontend's key (AUD-1). The frontend shares no code with the server (D113), so it works the address out in a function of its own, and both functions pass the same tests. The tests include the header arriving on a connection that is not the connector's, and an address stated by a key that lacks the permission.
- **SEC-55 The front is the first line, never the only one.** The server's own rate limits and challenges (SEC-7, SEC-47) are complete, and are tested, with no front at all. The system is therefore safe if the front's filtering is switched off or changed, and a request from the building's own network, which never passes the front, meets the same protections. Nothing in the code is written for one front: its name appears in settings, never in logic.
- **SEC-56 What the front can see.** A front can only filter what it can read. The encrypted connection from a person's browser therefore ends at the front, and the front's operator can see what passes through: a password or a second-factor code typed on the sign-in pages, the cookies that stand for a sign-in, a personal token or a key sent from outside the building, a member's own pages, and an identity document uploaded or viewed from outside (to confirm for the tunnel). Whoever controls the hackerspace's account at the front could read or redirect all of it, which is why that account is held as OPS-32 says. This is accepted as the price of filtering, and the front is listed among the outside services that handle members' data. Card details never pass this way: they go straight from the person's browser to the payment provider (PAY-2).
- **SEC-57 Inside stays inside.** A request from the building's own network goes straight to the server. It does not go out through the front and back, so doors, readers and check-in keep working when the internet or the front is down (OPS-1). The host names are the same inside and outside. Inside, the building's name service answers them with the server's own address, so the portal is one origin wherever the phone is, and a badge enrolled at home works in the building. The server holds a publicly trusted certificate for those names, renewed automatically, so that a reader can check it and go on checking it after a renewal (section 10.7). How it is renewed with nothing open to the internet is to confirm.
- **SEC-58 The front's own limits.** Cloudflare's lower plans refuse a request larger than 100 MB. The largest request the server accepts (SEC-48) is set below the front's, so that the refusal a person sees is the system's own.

## 16. Leaving Wild Apricot

The goal is to turn Wild Apricot off entirely, with nothing left behind that the hackerspace still depends on.

The order things move in, stage by stage, is `migrationPlan.md`. This section holds the requirements that plan relies on.

- **MIG-1 The checklist first.** List everything Wild Apricot does for the hackerspace today, using the checklist in `overview.md` appendix A, and decide for each item: replaced here, moved elsewhere, or dropped (question 2).
- **MIG-2 An importer behind `importSource`.** It reads people, plans, memberships and renewal dates, invoices and payments, events, registrations and attendance, mailing lists and opt-outs, from Wild Apricot's API and exports. It also brings what later rules depend on: enough membership history to work out past standing (MEM-17), signatures on joining paperwork held there, directory choices, and the payment company's own reference on a payment wherever Wild Apricot holds one. It brings as well the fields the hackerspace keeps on each contact there for its other systems (D193): the member's access card numbers, of which a member can have more than one (D195), each with the member id kept beside it, the member's id at Meetup, the id of their Slack account, and a legacy subscriber's PayPal address and PayPal subscription id. Their names in Wild Apricot and where each goes are in `migrationPlan.md`, stage 2, and the account inventory confirms them (MIG-21). A membership bundle in Wild Apricot becomes a household on a family plan here, and its bundle coordinator becomes the household's payer; a membership there that is in no bundle becomes one person's membership (D194). The import keeps a household in step with its bundle from then on. A person who joins the bundle joins the household, and one who leaves it leaves the household, their place closed with its last day and never deleted (MEM-2). A new coordinator becomes the household's payer, and the household's membership then takes its dates from that person's record. A bundle with no coordinator, or with two, is listed as not placed, with the reason, and nothing is guessed. Where nobody is left in a bundle, everyone leaves the household but its payer, who is listed for an admin to settle (R139). A source gives a membership for each person who holds a plan there. Where the plan here covers a household (MEM-2), those records are one membership here: each is linked to the membership that covers that person's household, its dates come from the record of the person who pays, and no second one is made (R87). The import keys a source's membership record by the source's own id for it where the source gives one, and otherwise by the contact and the level together. A member who changes level at the source is then a new record there: a new membership is opened here, and the membership of the old link ends on the day the source says, through the writer the import uses. That is the source saying that a membership ended, and not a record that is gone (MIG-3). Wild Apricot gives a membership no id of its own, so its records are keyed by the contact and the level (R208). A person's place in a household that the import makes starts on the first day of that household's membership, unless the source gives a day for that person. So a person brought across is not left without a membership for the days before the first import (MEM-2, MEM-17, R118). A person who joins a household that already exists starts on the day of the run that finds them there, unless the source gives a day (R237). Where the source offers it, a run reads the source's list of ids first and then the records by id, so that a contact added or removed while the run reads shifts nothing and no record is read twice or missed (R126).
- **MIG-3 Repeatable and checked.** The import can be run any number of times and only brings changes. It defaults to a dry run. Every run produces a comparison with Wild Apricot: counts by plan and status, totals owed and paid, counts of events, registrations, mailing list members and opt-outs, and every record it could not place. A run also says how many records it made, changed, left unchanged and refused, so a dry run shows what a real run would do, and a failed run says why.
  - **Matching a person.** An email address is the key by which a person at the source is matched to a person here (D189). A match by email is enough, and the name and the date of birth need not agree. The address matched is one known to be that person's: their sign-in address, a contact address they confirmed, or one an import itself wrote. An address that a person typed and never confirmed matches nobody, and neither does an address that two people here hold. The source record is then listed as not placed, for an admin to link by hand, and nothing is guessed (R90). Linking by hand is one operation. It ties the source's record to a person on file, and the next run brings that person up to date from the record. It is made under the permission that runs an import and asks for a fresh proof each time, because the source is then in charge of that person's details, as a run's own link makes it (MIG-25, SEC-59). It is refused while a run is under way (R229). A source record with no email address is matched by name and date of birth.
  - **One run, one job.** A run is one job with a time limit of its own, a setting. It reads the whole source first and then places the records, because a dry run places everything in one transaction and rolls it back. A run that is cut short is failed, and the next run brings what it missed (R86). How the source is read is MIG-2.
  - **A record that is gone from the source.** The import ends nothing by itself. A run lists by name each person and each membership here whose source record the source no longer gives, and an admin settles each one. A read that failed or was cut short settles nothing and lists nothing, so a fault at the source never ends anyone (R117).
  - **A paid period is never changed.** A paid period that the import brought stays as it was written. Where the source later shortens it, the import records a correction that names the period and the day it now ends, and standing reads the correction (MEM-6, R125).
- **MIG-4 Sign-ins.** Passwords cannot be brought across. Each person claims their record through a link sent to the email address on file, in order of need: members in good standing first. Claiming is built in phase 2 (section 18). Until then a sign-in given by hand is enough (D178): a system admin is given one by the command line tool (OPS-31), and any other volunteer by someone with the permission, who checks a photo ID (MEM-21). No invitation feature is built.
  - A claim link works once, for a set number of days, and only sets up the sign-in, on the sign-in pages (API-13). It shows nothing from the record until that is done.
  - A person not seen for longer than a set time is not sent one, since an address abandoned years ago may now be someone else's. They claim at the door.
  - A sign-in address belongs to one person (MEM-20). Of two people who share an address only one can claim with it, and the other gives an address of their own.
  - A person whose address is dead or shared, or who never claims, keeps their record. A volunteer gives them a sign-in at the door after checking a photo ID (MEM-21).
  - A claimed record that holds a saved payment method or a role is told of the claim on every other channel on file (NTF-9).
- **MIG-5 Saved cards stay usable.** Members' cards are saved in an AffiniPay account the hackerspace owns, so no member should have to enter a card again. Proving that, early and in stages, is section 16.1. Only for a card that cannot be taken over is the member asked to re-enter it, using the recovery process in section 8.4.
- **MIG-6 Running side by side.** Before cutover the import runs on a schedule, so the member system mirrors Wild Apricot and can be tested against real data, reports included. Nothing goes live on the mirror alone: billing is the first thing to move (D151). The mirror grows with the phases (D179). After phase 1 it holds people, households, plans and memberships, and each other kind of record is mirrored once its phase has built it.
- **MIG-7 Cutover is where a process ends, not one step.** Billing moves membership by membership, in groups (section 16.1). Cutover is the point at which no membership is billed by Wild Apricot: a last import of memberships with a clean comparison, and members told. The import goes on for whatever is still in Wild Apricot, such as events, until that has moved too (MIG-25).
- **MIG-8 Shutdown.** Old web addresses are redirected, a final export is archived read-only, every integration that read from Wild Apricot is confirmed gone, and the subscription is canceled. The member system has its own web address from the start, and addresses are redirected as each part moves wherever Wild Apricot allows it (to confirm). Where the archive is kept, who may open it and for how long are written down before it is made (question 37).
- **MIG-9 What lives elsewhere today.** Each of these is brought in by its own one-off import, checked by the people who know it: storage paid through the Square store; release forms on a shared drive; certifications and approvals to teach, wherever they are recorded; what the card system holds about access cards beyond their numbers, which Wild Apricot keeps and the importer brings (MIG-2); consent to texts, from the service that sends them; and the tally of no-shows and what instructors are owed.

### 16.1 Taking over the saved cards

Members' saved cards and automatic renewals were set up through Wild Apricot, in an AffiniPay account the hackerspace owns (D25, section 8.2). The cards should therefore keep working under the member system. "Should" is not enough to stake the hackerspace's income on, so this is proven first, in stages, and the rest of the design does not lean on it until it is.

What the vendors' documentation says, and what it leaves open (section 21):

| Point | Documented | Open |
|---|---|---|
| Where cards are | Card details go straight to AffiniPay and are never stored in Wild Apricot | Which of AffiniPay's two kinds of saved method Wild Apricot creates. One of them, the Card Vault, is documented as requiring a partner application |
| Who starts each renewal | AffiniPay can run a recurring charge on a schedule by itself | Whether Wild Apricot uses that, or starts each charge itself. This decides how a double charge is prevented (question 43) |
| Whose credentials work | A partner such as Wild Apricot acts on the merchant's account through an authorization the merchant granted. A card in the Card Vault is charged with the merchant's own secret key, not the partner's token | Whether the hackerspace's key alone can list the saved methods and so learn the ids it would charge |
| Disconnecting | The authorization can be revoked | What revoking does to the saved cards |
| Testing | A charge can be authorized without being captured, then voided, so a card is tested without money moving. Test mode works only on test accounts | So a real saved card can only be proven in live mode, with care |

- **MIG-10 A proof of concept comes first** (D26), before any other payment work. A small script using the hackerspace's own AffiniPay credentials answers four things in order, each step run only after the one before succeeds:
  1. Reading only: can it list the saved payment methods and recurring charges on the account?
  2. Do the ones Wild Apricot created appear in that list?
  3. On each of two or three volunteers who have agreed: can it authorize a small amount on their saved card without capturing it, and void it?
  4. On the same volunteers: can it take one real charge and refund it, and what appears on their statement?

  The script is not part of the member system and is thrown away afterwards. It lives under `proofOfConceptsToTestFirst/savedCardProof/` until its result is written into this section.
- **MIG-11 Written answers from AffiniPay** to the open points above:
  - whether saved methods created through Wild Apricot can be charged by the account's own credentials or by another application;
  - what revoking Wild Apricot's authorization does to them;
  - how they can be reassigned if they cannot be used as they are;
  - how automatic card updating applies;
  - whether a charge Wild Apricot made can be refunded, and a dispute on it answered, with the account's own credentials.

  The answers are kept with the sources.
- **MIG-12 The result picks the path.**
  - It works: the member system adopts the saved methods where they are. No member does anything.
  - It works only through a partner application: the hackerspace registers its own, or AffiniPay reassigns the saved methods.
  - It does not work: members re-enter their cards (MIG-5), and the plan and timetable are revised.
- **MIG-13 Every card matched to its member.** Each member on automatic renewal in Wild Apricot is matched to exactly one saved method at AffiniPay, and each saved method to a member or marked as unused. The match report lists everything unmatched on either side, and cutover does not start with a row unexplained. By its documentation, Wild Apricot's API holds no reference to the saved card, only the last digits of the card on each payment (section 21; the inventory test confirms it for this account). The match is therefore made from the payment side: a saved card's last digits, and the amount and day of its recent charges, against each member's payments. A match is accepted when exactly one member fits. Anything else is settled by a person, and a saved card that fits nobody (a recurring donation, a member who left) is marked as unused, not guessed at.
- **MIG-14 One biller per membership, always.** While both systems are running, every membership records who bills it: Wild Apricot or the member system. The member system refuses to charge a membership that Wild Apricot bills. A membership changes hands in one step that also stops its renewal in Wild Apricot and cancels any schedule AffiniPay holds for it. The same step writes the membership's billing day (PAY-33). This guard is what makes a double charge impossible instead of unlikely. A membership keeps the day its present biller took charge of it, written when the membership is made and by whatever changes who bills it (R66). For a membership the member system bills, that day is its starting point under MIG-23, and nothing dated before it is announced.
- **MIG-15 Shadow billing.** For at least one full monthly cycle before any member changes hands, the member system works out each day what it would have charged and to whom, charges nothing, and is compared with what Wild Apricot really charged. Every difference is explained before anyone is switched.
- **MIG-16 Switched in groups.** Volunteers first, then a small group, then everyone else, each group watched through its first charges before the next begins. A membership can be handed back to Wild Apricot at any point until Wild Apricot's authorization at AffiniPay is revoked (MIG-18). After that there is no way back, which is why that step waits.
- **MIG-17 The first cycle is watched daily.** Expected charges are compared with actual ones, and anyone charged twice or not at all is flagged the same day and put right at once. A yearly member's card cannot be proven by a charge until their renewal comes round, so they are told ahead of it and asked to check their card (PAY-20). If the proof shows that authorizing without capturing works on a saved card (MIG-10), each yearly member's card is checked that way, with the member told first, before the way back closes.
- **MIG-18 Wild Apricot's authorization at AffiniPay is the last billing arrangement removed.** It is not revoked until AffiniPay has answered in writing what that does, nothing in Wild Apricot still takes a payment through it, and a full monthly cycle has run clean without it being used. Billing moves before events (D151), so class fees may still be taken in Wild Apricot through that authorization until events have moved (to confirm). Only the redirects, the archive and canceling the subscription come after it.
- **MIG-27 Members who do not pay by saved card** (an invoice, cash, a check) have no card to match. They are listed and switched as a group of their own, with nothing to stop at AffiniPay. Members who pay through a PayPal subscription are section 16.4.
- **MIG-19 Members are told** before their group is switched: that there is nothing for them to do, what their statement will show (which the proof's last step establishes), whether their charge changes because storage now joins it (MIG-28), and which role to ask.
- **MIG-20 Each stage ends with a short written result** that two people accept before the next stage starts. This holds for every stage of the migration, not only these. For a stage that moves money the two are the treasurer and a second board member; for the others the board names them.

### 16.2 What is in Wild Apricot

- **MIG-21 An inventory, not a feasibility test.** Getting data out of Wild Apricot is well understood: it has a documented API and exports, and nothing needs proving there. What documentation cannot say is what is in this account. A small read-only test (D36) reports:
  - how many people, members, events, invoices and payments there are;
  - every field the hackerspace has added, and how well each is filled;
  - where certifications, access card numbers, consent to email and texts, and directory choices are recorded;
  - whether each member's link to their saved card is exposed. The documentation says it is not, so the card matching is planned from the payment side (MIG-13);
  - whether the fields named for the hackerspace's other systems are there under those names, a legacy member's PayPal subscription id among them, and whether that id agrees with the PayPal payments on record (MIG-2, MIG-33);
  - whether sales tax is charged in Wild Apricot today, on which kinds of invoice, under what names and rates, and how much (MIG-40);
  - what the API will not give at all.

  It prints counts and field names and never a person's data. Its findings set the importer's scope (MIG-2) and answer part of question 38. It lives under `proofOfConceptsToTestFirst/wildApricotInventory/` until its result is written into this section.

  What Wild Apricot's own API documentation already says (section 21), before the test is run:

  | Wanted | Documented |
  |---|---|
  | Each member's link to their saved card | Not there. A payment carries only the last digits of the card. Automatic renewal is a setting on a plan, not a fact about a member |
  | Passwords | Can be set, never read |
  | Email opt-outs | No property of their own. If kept, they are fields the hackerspace or Wild Apricot defined, which the test looks for |
  | Directory choices | There. Each field, and each person's value, carries who may see it |
  | Web page content | No way to read the site's pages |
  | Files and pictures | Only one at a time by id; no list |
  | Requests allowed | A stated number a minute, lowest for the list of people, so a full read takes a while |

### 16.3 While both systems run

From the first import until shutdown the hackerspace runs two systems. These rules keep that from confusing members or corrupting either.

- **MIG-22 An import is silent.** No hook is written for a record brought in by an import, so no notification, no Slack post, no outside listing and no webhook follows. Only what happens in the member system after a record has arrived is announced.
- **MIG-23 History is history.** Each area has a starting point: the moment the member system takes that job over. Anything dated before it is kept as a record and never acted on. A past registration with no check-in is not a no-show, a past event does not wait for attendance, and a member who lapsed long ago gets no come-back messages.
- **MIG-24 Existing members are not treated as new.** A member in good standing at import is granted what a new member would have had to earn: the tour and orientation certifications. Nothing new is required of them on the first day (D39). A waiver already on file counts and is not asked for again. A waiver from a member with none on file, and every member's ID check (MEM-18), are asked for over the following weeks, with reminders, and no paid-up member is refused at the door for lacking them.
- **MIG-25 One system in charge of each kind of record,** and exactly one, at every moment. The import never overwrites what the member system is in charge of, and the member system shows as read-only, with the reason, what Wild Apricot is still in charge of. Proposed:

  | Kind of record | Wild Apricot is in charge until | Then |
  |---|---|---|
  | A person's contact details | That person claims their record | The member system; the import stops bringing them for that person |
  | A membership's dates and standing | That membership's biller changes (MIG-14) | The member system |
  | An event and its registrations | The event ends, if it was opened in Wild Apricot | New events are opened only in the member system |
  | A mailing list and its unsubscribes | That list's final import | The member system, which alone sends to it |
  | Certifications, access, waivers signed here | Never | The member system from the start |

  What is read-only for a person is what the import brings for them, and nothing else: the name, the date of birth, the email address and the phone number. What it does not bring, such as a postal address or an emergency contact, is entered here. Only a source that is in use or closing (INT-15) is in charge of anything. A mailing list's final import is marked by an admin's act: the admin takes the list into this system's charge. Until then the list is still the source's, and no blast is sent to it from here (MSG-4, R185).

- **MIG-26 The order of the move** (D151). Billing moves first, then events, then access. While events, mailing lists, pages or the directory are still in Wild Apricot, a member whose billing has moved is kept active there at no charge, so that they lose nothing they use there: member prices, members-only pages, their place on a list. Wild Apricot still never bills them (MIG-14). How Wild Apricot is made to keep a membership active without charging it is to confirm, and it is tried on the first group before any other is switched. The rest of keeping Wild Apricot's roll right meanwhile is MIG-42. Joining moves at one stated point: after shadow billing is clean and before the first group is switched.
- **MIG-28 Storage comes across by a count.** Who holds which tote and pallet is established from the store's records and from walking the racks, since units that came free with a plan or a role were never in the store. Each member is told before their storage joins their dues charge. The charge at the store is stopped in the same step that the member system starts charging, so a unit, like a membership, has one biller.
- **MIG-29 How fresh the mirror is, is stated.** The import runs on a known schedule. While a member is still billed by Wild Apricot, a payment made there shows in the member system only after the next import, and admins can refresh one person on the spot. A person's answer says when the source last brought that person's details, so a screen can say how fresh they are.
- **MIG-30 Real data needs real protection from the first import.** Before the first import of real people, the server meets the requirements of sections 15 and 17 that protect data: the machine in the building, protected where it stands, and its public front in place (OPS-1, OPS-29, SEC-52), encrypted backups with a tested restore and the keys held as OPS-30 says, a second factor for admins, the audit trail, and a written threat review. The review is `threatReview.md`. The project lead signs it off before that import, and its closing table says what must happen first (SEC-30, R112). The member system makes the backups and the copy of the audit trail itself, and tests the restore with a command of its own (OPS-3, OPS-35, AUD-6).
- **MIG-31 People are told, and volunteers are shown.** Before each stage, the people it affects are told what changes, what does not, and which role to ask. Volunteers and instructors are shown each screen before it replaces the one they use in Wild Apricot.
- **MIG-32 Every door is rehearsed.** Before a door or device changes over, the access decision is asked about every member in good standing (ACC-14), and every refusal is explained or fixed first.
- **MIG-40 Tax carries on, or stops on purpose.** The account inventory reports what Wild Apricot taxes today (MIG-21). Whatever is taxed there on the day of the switch is taxed the same way in the member system from its first charge (PAY-66), unless the treasurer has decided in writing that it should stop. Nothing becomes taxed or untaxed by accident of moving.
- **MIG-41 No tool is left depending on Wild Apricot to sign people in.** Before shutdown, each tool that signs people in (the wiki, the online course site, the hackerspace's Google accounts) is confirmed to do so by itself. One that turns out to sign people in through Wild Apricot is given a sign-in of its own first, since signing in through the member system is a future feature (D100).
- **MIG-42 Wild Apricot's roll is kept in step while it is still used.** From the first switched member until events and access have moved, class prices, members-only pages, mailing lists and the card system at the doors all still read a person's membership in Wild Apricot (section 2.1). So the member system keeps it matching their standing here. A switched member in good standing or in grace is active there at no charge (MIG-26). One who lapses, leaves or is suspended is ended there the same day, so that their card stops working. A person who joins here once joining has moved is added there, unbilled. This is done through Wild Apricot's API where it allows it (to confirm), and otherwise by the membership role from a queue (QUE-3). A daily comparison lists every person whose status differs between the two (MIG-3).

### 16.4 The legacy PayPal subscribers

Members who pay through a PayPal subscription have no card at AffiniPay to take over (section 16.1). What has to move for them is the small legacy program that tells Wild Apricot about each payment (section 8.8).

- **MIG-33 Confirm the field, and prove it** (D90, D193). The Wild Apricot fields that hold a legacy subscriber's PayPal subscription id and PayPal address are named (`migrationPlan.md`, step 2.9). The account inventory test (MIG-21) confirms them: it looks for fields by their names and by the shape of their values. It then checks the subscription id against the payments on record. Nearly every member with PayPal payments should have a value, and the values should all be different. The members who have PayPal payments and no value are the ones matched by email today.
- **MIG-34 Read the legacy program before replacing it.** Its code, its settings and its logs say which notifications it acts on, how it matches, what it writes into Wild Apricot, where it runs and which address PayPal calls. That is written into this section, and the listener (PAY-54) is checked against it.
- **MIG-35 Count at PayPal as well.** The live subscriptions in the hackerspace's PayPal account (how many, what amounts, what intervals) are compared with the field in Wild Apricot. A subscription with no member, and a member with a value but no live subscription, are each explained before the switch.
- **MIG-36 The id comes across with the member.** The importer copies the value onto the person as a legacy subscription (PAY-53). PayPal takes the payment before and after the switch. What changes hands is which system records it: that is the membership's biller in the sense of MIG-14, and it changes in the same one step.
- **MIG-37 Side by side, then one step.** While Wild Apricot is the system of record the legacy program runs unchanged, and the member system learns of the payments through the mirror. Before the switch, the listener is given the same notifications, and what it would have recorded is compared with what Wild Apricot recorded, through a full monthly cycle. The switch is one step: the notifications go to the member system and the legacy program is turned off. Until Wild Apricot is shut down, the way back is to point them at the legacy program again.
- **MIG-38 The old address keeps answering.** PayPal sends to the address set on the account, unless one was fixed on the payment when it was set up, in which case that one wins (section 21). Whether the address fixed on an existing subscription can be changed is not documented, so the plan assumes it cannot. For as long as any subscription notifies the old address, that address goes on answering, either by pointing its name at the member system or by leaving a forwarder there.
- **MIG-39 Nobody is made to move by the migration.** Legacy subscriptions go on being honored after Wild Apricot is gone. Whether and when their holders are asked to move to a saved method is the board's (question 55).

## 17. Operating requirements

- **OPS-1 The server is inside the building** (D84). The API, the database, the workers and the scheduler run on one modest machine on the hackerspace's own network. Doors, readers, check-in and class passes therefore keep working when the internet connection is down. What stops then is whatever needs the outside: taking a payment, sending a message, the public reaching the site. Each waits and is tried again. The machine has a battery to ride out short power cuts. Its backups go to a folder, and whether a copy leaves the premises depends on how that folder is set up (OPS-34). People outside reach the system through a Cloudflare tunnel that the server opens outward (SEC-52, SEC-53).
- **OPS-2 Speed.** The server answers a reader's check in under 300 ms for 95 of 100 checks, so a person waits under a second at the door. A portal page appears within two seconds on a phone connection.
- **OPS-3 Backups** (D156). The member system makes its own backups. A scheduled job (OPS-12) backs up the database every night, encrypts the backup with the backups' own key (OPS-30) and sends it to the destination set in settings, which for now is a folder (OPS-34). A restore is actually tested, on a schedule (OPS-35). Who watches the backups and who holds the keys is the hackerspace's own operating procedure (D139).
- **OPS-34 Where a backup goes is a capability.** The destination is reached through the `backupDestination` interface, with a drop-in provider like every other outside system (section 6.2). Which destination is used is set in settings. The first provider writes to a folder on another disk, and it is the only one built now (D180). Getting a copy off the premises is left to how that folder is set up. A destination off the site is added later. A backup is encrypted before it is handed to a provider. Storing a backup and giving one back are held to a time limit of their own, a setting sized for a whole backup, and not to the limit of an ordinary call to a provider (INT-11, R83). The folder provider uses a folder only when it holds a marker file, which the operator places there once. A drive that is not mounted is then refused, and nothing is written to the server's own disk in its place (R85).
- **OPS-35 The restore test.** One command of the command line tool (OPS-14) restores a backup into a scratch database and checks it. That is the tested restore of OPS-3. Two more commands are proposed, for the day a backup is needed: one restores a named backup into a named empty database and refuses the live one, and one writes a backup's decrypted contents to standard output. Both read a backup with the code the restore test uses (R84).
- **OPS-36 The state of the backups is seen.** An API operation, and an admin screen that uses it, show the last good backup and the last tested restore. A backup that fails or goes stale raises a fault in the system faults queue (QUE-3). A backup is stale when the last good one is older than a set time, a setting.
- **OPS-4 Watching.** A health address for monitoring; admin views of when each integration key last called (readers included), failed jobs, failed hook deliveries, failed renewals and provider faults, and of the backups (OPS-36). The health address says that the server is failing when the database does not answer, when the scheduler has started no run for longer than a set time, or when a job that is due has waited longer than a set time with no worker taking it. Both times are settings that start at five minutes. A scheduler that has never run says nothing, and neither does a job queue with nothing waiting. The address is public, so its answer does not say what failed, and the log does. Every watch the system keeps runs inside the scheduler, so this address is how a stopped scheduler or worker is seen from outside (OPS-10, R148).
- **OPS-5 Upgrades.** One command, `mh update`, pulls the code, applies the pending database migrations and restarts the services (OPS-11, OPS-14). The previous version can be restored: `mh update` takes a backup before it migrates and records the version it left, and restoring is the old code with that backup, by the restore command (OPS-35). A database migration is never undone (OPS-11), so there is no other way back (R124). In production an update is made for a named person, as every write from the command line is, because its first step is the backup (OPS-31). It stops there if the backup fails. Each update leaves one line on the host: when, the version left, the version reached and the person. The steps of going back are written with the production arrangement (OPS-19, R157).
- **OPS-6 Environments.** Development and test use provider sandboxes and fake providers. They cannot send real messages, take real payments, post to the real Slack workspace or reach a real reader. A developer's machine runs on fake providers. A provider that reaches an outside system cannot be switched on there: the registry holds it back and says why. What tells the registry is the provider's manifest. A provider is held back unless it is one made for development, or its manifest declares it local, which says that it reaches nothing beyond the machine, and names none of the services that are a way out. A manifest that says nothing is taken as not local, since a provider can reach an outside system through a library of its own that no manifest names. Review checks the claim. The provider that backs up to a folder is marked local (R221). A message transport made for development carries every message by writing it to a folder as a file, where the developer reads it, and the registry lists it on a developer's machine only (INT-5). This is proposed (R151). How a provider's sandbox is reached from a developer's machine under this rule is to confirm.
- **OPS-7 Size.** Designed for up to 5,000 people on record, 1,000 active members, 100 readers and 50,000 messages a month, with room to spare (question 4).
- **OPS-8 Platform.** Laravel 13 on the most current stable PHP, which is 8.5 (D174), with PostgreSQL 17 (D62, D161), on an ordinary Linux server. Laravel 13 needs PHP 8.3 or later (section 21). The libraries beside it are OPS-18.
- **OPS-9 Nothing about the organization is in the code.** Its name, logo, colors, addresses, time zone, currency, plans, services, rooms, policies, chat channel names and every message's wording are settings or data. No code, page template or built-in text contains the hackerspace's name. A fresh install starts with neutral branding and asks a signed-in system admin for these, so a second instance needs configuration and no code change. The plans are entered by the treasurer's role (PRM-3). No set-up page is open to the web: the first system admin is made from the command line (OPS-31).
- **OPS-10 Availability.** Doors, checkout and sign-in depend on the server, so planned downtime is short, announced and outside busy hours, and an unplanned outage alerts system admins at once. No target figure is set yet. It follows from the machine in the building and its connection (OPS-1).
- **OPS-29 The machine is protected where it stands.** It is kept in a locked enclosure, in a building that members enter at any hour. Its disk is encrypted and is unlocked by the machine's own hardware, so that it still starts by itself after a power cut (D129). What the chosen machine can do is to confirm. The master key is an environment variable on this machine (SEC-4), so whoever can read the running machine can read everything it holds: the lock, and the limit on who has a shell (OPS-31), are what stand in the way. Who holds the key to the enclosure is the hackerspace's own operating procedure (D139).
- **OPS-30 Keys are held in more than one place.** A sealed copy of the master key is kept off the premises, so that a dead disk does not lose every saved payment method and every stored document. Backups are encrypted with a key of their own, which is not the master key and is held the same way, so that a backup alone is not the whole system. The restore test (OPS-35) includes recovering with those copies. Each is held by roles and never by one person (P13). Which roles is the hackerspace's own operating procedure and not part of this design (D139). The backups' key is replaced as any key is (SEC-64). A backup names the version of the key it was made with, a new backup is always made with the current key, and a retired key stays readable beside it until no kept backup was made with it.
- **OPS-31 The command line is for system admins, and it names who it acts for.** A shell on the server is limited to named holders of the system admin role, each signing in to it with a key of their own, and the list is reviewed with the report of PRM-8. The list is kept in the system, as a setting that names the people who have a shell, and a system admin changes it like any setting (OPS-16). The report shows every holder of the system admin role with that mark. It also shows anyone on the list who no longer holds the role, so that their shell is taken away (R132). A brand-new system admin is added by the command line tool on the server (D144), and the first one in no other way. The tool makes the person, gives them the role and prints a one-time link, with which they set their password and second factor on the sign-in pages (API-13). The same tool is the only way to restore access when no system admin can sign in (SEC-61). It is the same command: run for a person on file, it gives them the role and a new one-time link, and where they have a second factor it resets it, after a confirm that says so, so that the link is enough to get in. It also registers a client, for a named system admin, and prints the client's id and its secret once (API-14, D185). Asked to, it makes that frontend's key in the same step and prints it once too, which is how the first frontend's key comes to exist (API-17, R111). A write made from the command line names the person it is made for, and the audit trail records it as: command line, host, operating-system account, for that person (AUD-1).
- **OPS-32 The outside accounts the system stands on.** Whoever controls one of these can read, redirect or speak for the system. So each is owned by a role and never by one person (P13), has a second factor, can be entered by at least two people, and is taken from a person when they leave the role.

  | Account | What its holder could do |
  |---|---|
  | The account at the front (SEC-52) | Read and change every request that passes, or point the names elsewhere (SEC-56) |
  | The registration of the domain, and its name service | Point the names elsewhere |
  | The mail sending account (MSG-10) | Send as the hackerspace |
  | Each payment company's dashboard | Refund, export, and change where money is paid out |

  Which role owns each is the hackerspace's own operating procedure (D139). The front's own account log is reviewed with the security events (SEC-28).
- **OPS-33 No copy of production data is used for development.** A developer looks at production through the log screen (LOG-4) and the reports, under their own permission, and never by taking a copy.

### 17.1 Built on Laravel, with ideas carried over on top

MakerHome is built on Laravel (D161). The server and the reference frontend are each a Laravel application (section 5.1), and what Laravel supplies to them is the first row of OPS-18. Code is named, laid out and formatted as Laravel's conventions say, and a formatter and a code checker hold it to them (D166). The rules of substance in `codingStandards.md` all stay.

Some ways of working are not designed here: the project lead already had them built and proven elsewhere. Their ideas are carried over, and each is built on top of the part of Laravel that does the same job (D66 to D68, as reshaped by D162 to D165). What each one keeps is stated below and is not to be redesigned. How each is written is in `codingStandards.md`.

- **OPS-11 Database changes are migrations, with deferred steps on top** (D162). Every change to the schema is a database migration, which is Laravel's own way of making one. It runs in a single transaction and goes forward only: no migration is written to be undone. A migration that needs slow work also declares deferred steps, in SQL or in PHP, and a cleanup step. The deferred steps run afterwards in the background, in order and outside the migration's transaction, and each is safe to run again. The cleanup step runs only once every deferred step has succeeded. A deferred step states how much free disk it needs, and refuses to run unless the database host reports that much. The host reports it through a function in the database, which a database superuser installs once when production is set up. One command, `mh db disk-probe`, prints the statements for that superuser, with the grant that lets the server's own account use the function. It writes nothing itself (R156). Where the free space cannot be read, the step does not run. The commands that show, schedule again and run deferred steps are artisan commands (OPS-14).
- **OPS-12 Scheduled jobs on Laravel's scheduler, with two additions** (D163). Laravel's scheduler fires the jobs that are due. A built-in job is declared in code by the part of the system that owns it, and may use any frequency the scheduler offers. Two things are added. The first is a row for every run, with its status, host, start and end, and an admin page that shows each job's history and last success. The second is jobs that a person schedules from that page, on one of eight named schedules: every minute, every ten, hourly, daily, at two fixed times of day, weekly, and once at a set time (their names are in `codingStandards.md`). Only a class that declares itself a schedulable job can be put on a schedule, and its parameters are checked against what that job declares, so the page cannot be used to call any method as the system (D134). Running such a job now is scheduling it once. A built-in job that does not declare itself schedulable is not run from the page: a system admin runs it from the command line on the server (`codingStandards.md`, Scheduled jobs and background work). Scheduling asks for a fresh proof (SEC-59), and the run is recorded as the system's doing at that person's request (AUD-4). A database migration's deferred steps are scheduled the same way (OPS-11).
- **OPS-13 Incoming webhooks through the webhook queue** (D164). The webhook queue is the stored deliveries that wait to be processed. A delivery is proven at the door, stored as a row and answered at once. Calls that could not be proven are counted against the address they came from, and the door proves first. A proven call is stored and answered as usual whatever the count for its sending address, because a sender's addresses serve all its customers, and anyone can send calls of their own from them. An unproven call from an address over the number is answered as over the limit and leaves no row (SEC-26, SEC-63, R204). A job on Laravel's queue then processes it (section 5.5). Deliveries for the same record are processed in the order they arrived. That order is read from the stored rows and never from the job queue, and a delivery that fails holds the later ones for its record. A log page lists every delivery and can replay any one (INT-9). A delivery that failed can be given up by an admin (INT-15). A message that can only be proven by asking its sender is stored and answered first, and the job proves it as its first step (PAY-54).
- **OPS-14 One command line: artisan, with `mh` as its short front** (D165). Artisan is Laravel's command line, and the system's own commands are artisan commands: for the database, the standards check, the API contract (API-1, API-2), the scheduler, backups (OPS-3), system admins and clients (OPS-31) and one-off scripts. `mh` is a thin front over it. It runs artisan in the right container and offers a menu of the commands. It keeps two commands of its own, which drive the containers: `mh update` (OPS-5) and `mh test`. Who may use the command line on the server, and how what it writes is recorded, is OPS-31.
- **OPS-15 One-off scripts** are artisan commands (D165). A one-off asks for any parameter it was not given and defaults to a dry run, and a write names the person it is made for (OPS-31). The person named is found before the run, dry or not. A one-off refuses an id that names nobody on file, and a record that was merged into another, so no entry names a person who is not on file (R215).
- **OPS-16 Settings in the database,** read through one class, with secrets encrypted and structured settings changed in place. Laravel's own configuration holds only the wiring that comes from the environment, and nothing about the organization (OPS-9). One master key starts the server, and the key Laravel itself asks for is derived from it (SEC-4). A setting's answer gives the type the setting is declared with: text, a whole number, yes or no, or structured. A screen draws and sends its field by that type and never by the value now stored, so a setting whose value is hidden as a secret is still sent as what it is. A structured value, and the parts sent to change one in place, travel as the JSON they were written as: an object stays an object and a list stays a list, in the server and in a generated client alike. A setting can be put back to its default. The stored value is removed, the setting reads its declared default again, and from then on it is a secret only where its declaration makes it one. That asks for a fresh proof each time, as any change to a setting does (SEC-59, R133).
- **OPS-17 Withdrawn** (D69). A help system for pages and the particulars of how screens are built are not carried over.

- **OPS-18 Laravel, and a short list of libraries beside it** (D161). The system is built on the framework and the parts above, plus a few libraries, each with a reason. Adding one to the list is the project lead's call.

  | For | Library | Why not written by hand |
  |---|---|---|
  | The base of both applications | Laravel 13 (D161). It supplies routing, the container, the database layer and migrations, the queue, the scheduler, the command line, sessions, the forgery check, rate limiting, input checking, logging, password hashing and the questions a command asks on a terminal (D165) | A widely used framework already does these and keeps them secure |
  | A person's sign-in token (D167) | Laravel's OAuth 2 server, `laravel/passport`, which is built on the PHP League's OAuth 2 server, `league/oauth2-server`. It brings the standard's authorization code flow with PKCE, signed tokens, renewal values that rotate, personal tokens, scopes, and registered clients whose secrets are kept hashed. With it come what the League's server needs (`lcobucci/jwt` for signed tokens, `defuse/php-encryption` for encrypting codes, and `league/event`), and `firebase/php-jwt`, `phpseclib/phpseclib`, `symfony/psr-http-message-bridge` and `php-http/discovery` (section 21) | A security protocol is not written by hand. The member system's own rules sit on top: every client uses PKCE, a reused code or renewal value ends the sign-in session, and a token is tied to its sign-in session (API-14, API-15). Integration keys stay the system's own (API-22). Sign-on for other tools is still a future feature, and this is the base of one of its three ways (section 5.6) |
  | The badge's signature | PHP's built-in sodium | Nothing to add |
  | The second factor: codes from an authenticator app, and passkeys and security keys (D117, D170) | Laravel's own packages, used as building blocks inside the member system's own sign-in pages (API-13). Its sign-in package, `laravel/fortify`, makes and checks the codes from an authenticator app. Its passkeys package, `laravel/passkeys`, registers and checks passkeys and security keys. That package has not reached its first full version. It is built on `web-auth/webauthn-lib`, the passkey library the project lead chose after it was checked as maintained (section 21). With them come a library for the codes and one that draws the QR code. Their ready-made pages are not used, because they have no emailed sign-in link and no passkey as a second factor | A security protocol is not written by hand |
  | Calls to outside systems | Laravel's own HTTP client, or a provider's own client where it is small and maintained. For Amazon SES (D157): Amazon's own PHP kit, `aws/aws-sdk-php`, trimmed to SES with the unused services removed, and Amazon's small library that proves a bounce notice is genuine, `aws/aws-php-sns-message-validator` | Decided for each provider. For Amazon SES the client is Amazon's own, and proving that a notice is genuine is security work, which is not written by hand |
  | The look of the reference frontend's pages | The Tabler dashboard kit, `@tabler/core`, with single icons from `@tabler/icons` (D168). Both are open source. The kit is built on Bootstrap, and its built stylesheet and script are committed as they are, so nothing is installed or built for it (`codingStandards.md`, Pages). It is used if it meets the project's needs (section 5.4) | A set of screens that works on a phone is not a job to redo |
  | Formatting the code | Laravel's own formatter, `laravel/pint` (D166). Used in development only | Laravel's conventions are checked by the tool that defines them |
  | Checking the code | A static code checker for Laravel code, `larastan/larastan` (D166). Used in development only. It is kept up by its community and is not Laravel's own | Finding a wrong type by reading every file is not a job to redo |
  | Unit and integration tests | PHPUnit, with Laravel's test tools | The standard |
  | Browser tests | Playwright | The standard |
  | The accessibility check in the browser tests | axe, as `@axe-core/playwright` (D158). It lives in the test folder only and is never part of the running system | Checking a page against the accessibility rules is not a job to redo |
  | The parse check of the standards | A PHP parser | Parsing PHP is not a job to redo |

  Laravel supplies the plumbing in the layer every request passes through: sessions, protection against cross-site requests, rate limiting and input checking. Section 15 states what each must do, and the system's own rule sits on top of the framework's part (SEC-7, SEC-17, SEC-18, SEC-19). The sign-in pages are built on the same parts, with Laravel's password hashing (API-13). People's tokens come from Laravel's OAuth 2 server, with the system's own rules on top (API-14, API-15). What is still this project's own to build is what Laravel does not decide: the audit trail and the one path that writes it (AUD-1), the one permission function (PRM-11), the provider registry (section 6.1) and the rules of signing in (section 15.3). The independent test before the first payment (SEC-30) still applies, to the framework's parts as they are set up here as much as to the project's own.

Also carried over: the rotating badge (section 10.3); test runs that each have their own database, temp directory and log, on top of Laravel's test tools (D162); the parse check of the coding standards; and logging whose destination is set by the environment (LOG-7).

### 17.2 Containers

Development runs in containers defined with Docker Compose, in the arrangement the project lead already uses (D71). A fresh checkout and two commands give a working system: one starts the containers, and one installs the database with sample data. Production runs the same containers under a file of its own, and the folder `production/` holds that arrangement with its written install (OPS-19, proposed under R110). The rules for writing the files are in `codingStandards.md`.

- **OPS-19 A shared compose file, and one on top of it for each environment.** `compose.yml` holds what every environment shares. `compose.override.yml` is the development file, adding the development settings, the published ports and the mounts: Docker Compose merges it by itself, so `docker compose up -d` is all a developer types to start them. Production runs in containers too, and not directly on the host under unit files. Its own file, `production/compose.yml`, is merged on top of `compose.yml` in place of the development file. It runs the same pinned images that development runs. One service account on the host owns the checkout and runs the containers, and a named system admin runs `mh` through that account under their own name (OPS-31). The scheduler is a service of its own, as in development. One worker service works the job queue and another the deliveries to outgoing webhooks. The logs go to the host's journal. There is no debugger, the database's port is not published, and no secret is in any committed file (OPS-26). The folder `production/` holds the arrangement: that file, the entrypoint of the PHP services, the web server's site file, a template for each block of the host's environment, and the written install, `production/README.md`, which goes from nothing to the first system admin signed in and then says how to update and how to go back (OPS-5). This is proposed, and it is asked (R110, question 69). Three things in it are the builder's own choices (R160). The host runs `mh` on a PHP of its own, which needs no database driver and hands every command to the server's container. Composer is a tool service of its own, started only by the install and by `mh update`, and is in no service that runs. The server's four services share one storage volume and run as the account that owns the checkout, which is mounted into them read-only.
- **OPS-20 The services:**

  | Service | What it is | To know |
  |---|---|---|
  | Web server | nginx, serving the API, the sign-in pages and the reference frontend, and handing PHP to the server and frontend services | Publishes one HTTP and one HTTPS port to the host, with a development certificate |
  | Server | `server/` under PHP-FPM, built from the repository's own Dockerfile | Two build stages: a base stage used everywhere, and a development stage that adds the debugger |
  | Frontend | `referenceFrontend/` under PHP-FPM, from the same base stage | Its environment holds the API's address, its own key, its client id and client secret, and the key that encrypts its session store, and nothing of the server's: no database credentials and no master encryption key (P2, API-17, SEC-19). One service serves all three faces |
  | Scheduler | The same image, running Laravel's scheduler as one long-running artisan command, which fires the jobs that are due every minute (OPS-12) | No cron runs in the container. Production runs the same service (OPS-19) |
  | Worker | The same image, running Laravel's queue worker, an artisan command, for the job queue. Its jobs also work the webhook queue (OPS-13). A second worker service takes only the deliveries to outgoing webhooks, so that a slow outside address holds up nothing else (INT-7) | One of each in development. In production more of the first drain the job queue faster |
  | Database | PostgreSQL, with its data in a named volume | Publishes a port to the host, so that tools and tests run from the host can reach it |
  | Browser tests | A Playwright container | Used only by the browser tests. It shares the server container's network and reaches the test server by local host names (OPS-27) |

- **OPS-21 One block of environment for the server's services.** The environment's name, the database's host, name, user and password, where the log goes and the encryption key are written once in the compose file and given to the server, scheduler and worker services alike. The frontend service gets none of it, and has a short block of its own (OPS-20). This is how the settings of SEC-4 and LOG-7 reach the code.
- **OPS-22 The repository is mounted into the containers,** so an edit shows at once with no rebuild. Logs go to standard output, so one command shows every service's log.
- **OPS-23 Long-running services restart by themselves.** A worker that exits on purpose, after a set number of jobs, after a set time or when new code arrives, comes straight back.
- **OPS-24 Fixed, written-down ports** on the host for the web server (HTTP and HTTPS), the database and the debugger, chosen so as not to collide with other projects on the same machine.
- **OPS-25 Every service is commented.** Each service in a compose file, each entrypoint and each stage of the Dockerfile carries a comment saying why it exists and what would trip up a newcomer (`codingStandards.md`, Containers).
- **OPS-26 Development values only.** The committed compose files hold development values and never a real secret: production takes its secrets from the host's environment (SEC-4).
- **OPS-27 Tests fit the same arrangement.** Unit and integration tests run from the host or inside the server container, against the containers' database, each run in a database of its own. The browser tests start their own test server inside the server container and drive it from the Playwright container. That container shares the server container's network and reaches the test server by host names ending in `.localhost`, one for the frontend and one for the server (R41). A browser keeps the sign-in cookies (SEC-18) only in a secure context, which those names are and a service name over plain HTTP is not.
- **OPS-28 The tunnel's connector is one more service.** The connector runs as a container in the same arrangement, commented like the rest (OPS-25), with its credential from the environment (SEC-4). It makes outbound connections only: Cloudflare's connector needs port 7844 allowed out, for TCP and UDP. It reaches the web server on a listener of its own, which nothing else can reach (SEC-54). Development and the tests need no front.
- **OPS-37 A sample admin signs in at once on a development machine** (D192). The sample data makes a system admin who signs in as `admin` with the password `admin`. There is no password to set up, no second factor is asked, and the role's powers are live, so a developer reaches every admin screen straight after installing. It exists on a development machine only, held by two checks that do not depend on each other: the sample data refuses to load anywhere else, and the sign-in pages accept this short sign-in only where the environment is named as a development machine. A real host is anything the system is not told is a development machine or a test run (SEC-4), so a host that says nothing refuses it.

## 18. Phases

The order of building (D151). Question 39 (cutover) may still change the detail. The mirror of Wild Apricot grows with the phases: what it holds after each is MIG-6 (D179). The order in which things move off Wild Apricot is `migrationPlan.md`, whose stages name the phase each depends on.

| Phase | Delivers | Wild Apricot |
|---|---|---|
| 0. Specification | These documents agreed; the interfaces drafted; the saved-card proof of concept run, AffiniPay's written answers received and the Wild Apricot inventory taken, with the PayPal fields confirmed (MIG-10, MIG-11, MIG-21, MIG-33) | In use |
| 1. Foundation | People, sign-in, roles, audit, rate limiting, the provider registry, hooks, notifications by email and Slack, queues, the admin shell, with search and filters on its lists. Plans, memberships, paid-through dates and standing as records, filled by the Wild Apricot importer running as a mirror. The protections real data needs (MIG-30), with the backups, the restore test and the off-server copy of the audit trail among them (OPS-3, OPS-34 to OPS-36, AUD-6) | In use; mirrored |
| 2. Membership and billing | Members claiming their records, the portal, plans, joining, the one-account view, renewals, failed-payment recovery, extra services, hand-over, the payment providers, the listener for legacy PayPal subscriptions, sales at the register read in, donations, discount codes, sales tax, mailing lists and blasts, texts, the directory, members-only pages, the money reports. With the money reports, saved views and export for every list, the audit trail's included (ADM-1, AUD-7). With the portal's profile and the joining form, the file store, a person's photo and the hackerspace's own fields on a person (MEM-13). As scaffolding for joining, the agreement records and signing (MEM-4). The first real payments come after the independent security test (SEC-30). Shadow billing, then members switched in groups (section 16.1) | Billing moves, in groups. A member billed here is kept active in Wild Apricot at no charge while anything they use is still there (MIG-26) |
| 3. Events | Calendar, registration, nonmember checkout, waivers, check-in (teacher card, tablet, web page), certifications and the courses that grant them, no-shows, class requests and needs-a-teacher, instructors' time and pay, rooms, closures, publishing out, the rest of the report catalogue | Events move here |
| 4. Access | Devices, areas, readers, the rotating badge and the portal's badge offline, the card system asking the access check, access after orientation | Until this phase the access cards work through the card system exactly as they do today |
| 5. Shutdown | Redirects, archive, cancel | Gone |

Membership and billing come first because they matter most to the hackerspace (D151). Access is the last of the launch features: until then the access cards go on working through the card system exactly as they do today, so nothing changes at the doors while the money moves. The cost of this order is that billing moves while events and members-only pages are still in Wild Apricot, which MIG-26 covers.

The phases are built back to back, with no release to the public between them (D183). So a phase may lean on something a later phase builds: it builds the scaffolding, and the later phase completes it. Checking in to a class by a member's badge is one such case: check-in is phase 3 and the badge is phase 4. Whether the move off Wild Apricot then goes in stages or in one cutover is decided when the build is done.

Phase 2 leans on phase 3 in three places. Joining asks for signed agreements, so phase 2 builds the agreement records, their versions, signing and what makes a person current, and phase 3 completes them: the waivers that events ask for, check-in, paper with a scan, the reports and the notice of a signature running out (section 7.1, R169). The hand-over is built with the forms phase 2 has, and its photo of an ID and its registration for tonight's event arrive with phase 3 (ADM-10). Of the three texts the system sends, phase 2 declares the one about a payment problem and phase 3 the other two (MSG-9, R170). A new member's access after orientation needs nothing built in phase 2: standing is good at once, and the orientation certification comes with phases 3 and 4 (MEM-5).

Two things wait for every kind of record to exist, and so are built after phase 4: the copy of a person's data, and the deletion of their details (SEC-5, R200).

## 19. Decisions

### Decided

In the order they were made.

| # | Decision |
|---|---|
| D1 | Client and server, API first. PHP server; a reference frontend in PHP that uses only the API. |
| D2 | Integrations are drop-in providers behind PHP interfaces, with hooks and dependency injection. |
| D3 | PayPal and AffiniPay are the first payment providers. |
| D4 | No payment information is held, only tokens. |
| D5 | Wild Apricot is phased out completely. |
| D6 | Access covers devices and areas. A small reader pings a simple API with a member's scanned credential. |
| D7 | Members carry a rotating badge on their phone, usable offline. |
| D8 | Classes are scheduled here and pushed to Meetup and to calendars. |
| D9 | Nonmembers register for classes without joining, and pay when there is a fee, from a public calendar. |
| D10 | The member page is fully responsive and installs on a phone. |
| D11 | Mailing lists and email blasts are part of the system, behind a messaging interface (email, possibly SMS). Amazon SES is implemented first. |
| D12 | Members can request a class, and a class that needs a teacher can find one. |
| D13 | Classes have an order (complete X before Y). Certifications can expire and can require a refresher. |
| D14 | The coding standards in `docs/codingStandards.md` apply: strict types, fully declared functions, lowerCamelCase naming. Naming changed by D166. |
| D15 | Specification and requirements come first. No code yet. Building has since started (D152). |
| D16 | Check-in to a class happens three ways: a teacher card in the phone app, a tablet, and a web page. |
| D17 | The liability waiver is required for nearly all classes and events. The system tracks who is current and which waiver each person signed. |
| D18 | The hackerspace posts both classes and general events, and both are on the calendar. |
| D19 | Extra services a member pays for, such as storage, are tracked, can expire, and are reported on, expired ones included. |
| D20 | Registering for classes and events is on the public side. Security is a primary design concern, and rate limiting is built in from the start. |
| D21 | Reporting and notifications are designed requirements, not afterthoughts. |
| D22 | Failed payments are common. Getting the member to update their payment method, and following through until they do, is critical. |
| D23 | Slack is used for communication, and Slack integrations are required. |
| D24 | The system is built for Tampa Hackerspace alone, one organization per install. It is coded so that name, branding and everything else specific to the organization are settings, so another instance could be started for someone else. (Question 1.) |
| D25 | The hackerspace owns the AffiniPay account in which Wild Apricot holds members' recurring payments. Those saved cards must stay usable under the member system, and that needs a lot of validation. (Questions 11 and 13, in part.) |
| D26 | An early test and proof of concept of using the saved cards happens before the design relies on it. |
| D27 | Wild Apricot is used today for email blasts, board election voting, the member directory and members-only pages. (Question 2, in part.) |
| D28 | The member system is the single sign-on source for the hackerspace's other tools, and implements the OpenID standards. (Question 32, in part.) |
| D29 | Managing what each member pays for across membership, follow-up and their different extra services is a major pain today. Reporting on it must be easy, notifying must be automatic, and members must be able to update their own information easily. |
| D30 | When someone shows up on the night with details to update, a signed-in volunteer can let them fill in their own information, on the volunteer's device or on another. |
| D31 | A member's driver license and similar documents are stored, attached to their profile. (Question 31.) Changed by D114. |
| D32 | Elections are moved to a Future section. That section is there for architecture reasons only: nothing in it is planned. (Question 17.) |
| D33 | The API design must be good enough for a simple device to ask whether a user's barcode id may use a device and get back true or false, and also for the system to act as a sign-on provider to services such as Google's. |
| D34 | Events have waitlists. When a spot opens the next person is notified automatically and must confirm; being sent the message is not acceptance, and without a confirmation the spot goes to the next person. |
| D35 | Reporting shows classes that regularly have too many people on the waitlist: demand that is not being met. |
| D36 | A second read-only test takes an inventory of what can be pulled out of Wild Apricot. |
| D37 | "Sign in with Google" is not wanted. The member system is the provider that tells Google, the wiki and the others that a person is OK: a person signs in to the member system and is signed in everywhere. (Question 48, in part.) |
| D38 | A reader is a regular integration, not a special kind of client. The design carries nothing built for readers alone. |
| D39 | On the day the doors change over, an existing member needs to have done nothing new to keep getting in. (Question 49.) |
| D40 | There is no staff. There are members, and there are admins: the members who run things. Their screens are admin screens, and the word "staff" is not used. |
| D41 | Slack is not a separate thing. It is an expansion of the message interface, alongside email and text. |
| D42 | Accounts have age requirements and limits: under 16, 16 to 17, and 18 and over. (Question 29, in part.) |
| D43 | All secrets use environment variables. |
| D44 | A new member is a member right away. They do not get access until an orientation walk-through happens; then they are granted access and their access card. |
| D45 | The access card looks itself up in a database today. That could be redirected to the member system. (Questions 18 and 21, in part.) |
| D46 | A member is authorized for equipment or a door by their QR code, where the device has a camera to read it, or by their assigned security code card. Card access will most likely be retired as time goes on. |
| D47 | Prorating logic is needed when a plan is changed. (Question 9, in part.) |
| D48 | The feature list becomes the document a person reads first: the proposed plan and the key features people care about, without all the detail. |
| D49 | The current card access system will call the member system's API to get an approval or not, based on the access card number. It does not authenticate any deeper into the API: only the access or no-access answer. (Question 18.) |
| D50 | There is a permission system for admins, with different levels of what each is permitted to do. |
| D51 | The age bands are configurable in the permission system. |
| D52 | The hackerspace uses nearly every feature of Wild Apricot. The overview does not ask which are in use. (Question 2.) |
| D53 | Certifications expire, and there is a concept of renewal. |
| D54 | Equipment booking is a future feature. |
| D55 | The documents carry no survey of what other systems do. That is research, not for the people reading these documents. |
| D56 | Billing by use, such as laser time or 3D printer filament, goes in the Future section. |
| D57 | Everything is fully audited, and logs are detailed. |
| D58 | Admin levels are set per area, not as one ladder. (Question 52, in part.) |
| D59 | Logging works so that it can be redirected easily, in containers and in unit tests. |
| D60 | The coding standards cover logging, how unit tests are written and run, and the Playwright browser tests. |
| D61 | The coding standards are kept under `docs/`, for people to read and review. |
| D62 | The project uses PostgreSQL from the start. (Question 41.) |
| D63 | When a payment fails: retries on days 3 and 7; a 14-day grace period with access continuing; the membership role steps in personally on day 7; access stops when the grace period ends. (Question 10.) |
| D64 | For database names the project sticks to common practice: snake_case, the PostgreSQL convention. Names stay lowerCamelCase in code and in the API. Changed by D166 for names in code. |
| D65 | The project lead's own guidelines are kept: the naming and style in the coding standards stay as they are. No framework: the project maintains its own short list of libraries, and a framework would be brought in only if a major reason were identified. (Question 40.) Replaced by D161, and for naming and style by D166. |
| D66 | The database patch system (SQL patches, PHP patches, deferred files and the rest) is a straight copy of the project lead's existing one. Direct copies of existing work are fine; the documents describe the way it works. Reshaped by D162. |
| D67 | The scheduled-job system is copied the same way. Reshaped by D163. |
| D68 | Other ways of working that the project lead already uses are identified and carried over. Reshaped by D162 for test runs, by D164 for incoming webhooks and by D165 for the command line and one-off scripts. |
| D69 | The help system is not carried over, and neither are the particulars of how screens are built. The first frontend to be tried will be Bootstrap with plain designs. Refined by D168: it uses the Tabler kit, which is built on Bootstrap. |
| D70 | The waiver is signed on screen. A signature cannot expire because the waiver's wording changes. Whether it expires with time is asked of the admin setting it up; most of the hackerspace's insurance would have it not expire. (Question 30, in part.) |
| D71 | Development uses Docker, with Docker Compose creating the containers, arranged and commented the way the project lead's existing setup is. |
| D72 | Age rules are granular. Where a device, a room or a class is defined, its configuration says which age bands get access and which need a guardian present. |
| D73 | An account has an age, and having an account means signing in like anyone else. Age has no effect on the account itself; it matters only where a device, a room or a class is configured to use it. (Question 29.) |
| D74 | The documents carry an example of a reader: an inexpensive 2D scanner on a Raspberry Pi or an Arduino-class board, placed at the laser cutter, where a member walks up and scans the badge on their phone to unlock a socket, a machine or a door. |
| D75 | Extras are billed on the same day as the membership. Where both are monthly they line up in one charge. Otherwise they are billed on the same day but separately: a member can pay for the membership by the year without the tote having to be yearly. |
| D76 | The focus now is the back end. What a front end offers or defaults to is left to whoever designs it, after the test front end, and such questions are not asked now. |
| D77 | The member system owns all aspects of the business, the renewal schedule included. That also lets a member be moved from one payment system to another. (Question 12.) |
| D78 | Everyone is billed on the anniversary of their sign-up date. (Question 9.) |
| D79 | At a device, both ways are supported and each device is set to one: badge on only, or badge on and off. (Question 22.) |
| D80 | Two ways into a class are supported, each with its workflow. The instructor grants access with their badge in order to teach. And when a nonmember registers for a class, the email carries a QR code that grants limited access on the day of the class: to the devices it needs and even the front door, within limits of date and time. (Question 23.) |
| D81 | A person without a membership is called a nonmember everywhere, never a guest. |
| D82 | A class has an instructor, or several. Who they are is recorded, and they have a little more permission over that class: its content and the text about it. |
| D83 | Instructors get a very simple dashboard that fits a phone: the roster, who showed up, who passed, and the instructor's own start and stop time. Reporting on it must be good, because the treasurer pays instructors for some classes. Instructor payments need clear workflows. |
| D84 | The core API server is inside the building. (Question 20.) |
| D85 | Security is also by network address. Requests from inside the building and from outside are told apart, most API operations are locked to inside only, and inside-only is the default. The frontend is what deals with outside requests. Replaced by D104. |
| D86 | The frontend is reachable by the public. Because members of a hackerspace will want to write their own apps, the back-end API will probably have to be public as well one day. It is hardened and ready for that day, even though it is not public on release day. Changed by D104: the API is on the internet from the first day. |
| D87 | People outside come in through Cloudflare from the first day, as a tunnel or another of its offerings, so that bad traffic and bots are filtered before they reach the building. The server supports both routes in, a tunnel or an open address, set per install, and stays safe with no front at all. (Question 53.) Changed by D120: the tunnel is the only route. |
| D88 | Square is a payment provider too, the third. The store stays in Square, and what is taken there is read into the one ledger. (Question 11.) |
| D89 | Legacy members pay through PayPal subscriptions. PayPal's notifications go to a small legacy program that tries to record each payment in Wild Apricot. The member system replaces that program. (Question 11.) |
| D90 | The PayPal subscription value held on a member's Wild Apricot record is the key that ties a subscription to its member, with the email address as the fallback. It is copied across. The Wild Apricot inventory test identifies the field and verifies it. |
| D91 | The member system takes donations itself, at launch: a donate page and a donation line at checkout, with receipts. Donations taken at Square's register are read into the same ledger. (Question 15.) |
| D92 | Replaced by D95. It said the member system collects no sales tax at all. (Question 15.) |
| D93 | The books are kept in QuickBooks Online. It is the first accounting package an export provider is written for, after launch; launch has the plain file export. (Question 16.) |
| D94 | At launch a text message is sent for three things only: a payment problem that email did not fix, a waitlist place that must be confirmed soon, and a closure of the building. Everything else is email and Slack. (Question 34.) Extended by D102. |
| D95 | The member system works sales tax out itself, from a table the treasurer keeps: each kind of charge is taxed or not, with its rates. Everything starts untaxed, and tax shows as its own amount with a report for the return. No payment provider or tax service is asked to work it out. Replaces D92. (Question 15.) |
| D96 | Slack channels that follow the roll add people and remove them automatically, with no admin confirming. At the start that is only the members' channel: a member is removed once their membership has lapsed past its grace period. A settings screen lets an admin add and remove automatic channels. (Question 33.) |
| D97 | At launch a published event is posted to all four: the Meetup group, a Slack channel, a Google calendar and social media. Where a place cannot be posted to by program, the text is prepared and a volunteer posts it. (Question 28.) |
| D98 | A course's settings ask for a Slack channel. Everyone who completes a class of that course is added to it automatically. |
| D99 | The badge signs with Ed25519 only, with no second type. A phone that cannot do it is asked to update its browser, and its owner uses the access card meanwhile. (Question 42.) |
| D100 | Signing members in to the wiki and other tools through the member system moves to Future. The three ways to build it are listed as candidates and none is chosen: a library inside the member system, SimpleSAMLphp, or a separate identity server. The design is prepared so that any of them can be added. Changes when D28 happens, not whether. (Question 51.) Changed by D167: the library of the first way now makes the member system's own tokens. The feature stays in Future, and the rest of that way is not chosen. |
| D101 | The access record holds every scan at a door or a machine, granted or refused. A check made with no scan, such as the member page working out what a person can use or a rehearsal before a door changes over, is not written to it. |
| D102 | An admin can send a blast by text, from launch, to the people who agreed to texts. This adds to D94, which stays the rule for the texts the system sends by itself. |
| D103 | If a rule that works out a price or a tax fails while someone is paying, the payment is stopped. A wrong amount is never charged. |
| D104 | The security rule by network address is removed everywhere. No operation is limited to the building's network, and the website and the API are both open to the internet from the first day, through Cloudflare. Sign-in, permissions, the second factor for admins and rate limits protect them. The server stays in the building (D84), so doors and machines keep working without the internet. Replaces D85 and changes D86. |
| D105 | A key is limited by its permissions and its devices only. It is not tied to network addresses. A stolen key is handled by its rate limit, by noticing unusual use and by revoking it. Narrowed by D115 for reader keys. |
| D106 | Dues and each extra service are always followed up separately when a payment fails, even when they were on the same charge: a recovery case, messages and a link for each. |
| D107 | An instructor cannot cancel their own class. They ask the events role, as for a change of time or room. |
| D108 | A member under 18 with no guardian on record sits in the membership role's queue until a guardian is added, and also appears in the age report. |
| D109 | The shop steward of a shop sets up its devices and also creates and revokes the keys their readers use, with no system admin needed. A system admin can do the same for any shop. |
| D110 | People sign in to the member system with their email address and either a password or a one-time link sent by email. Admins also use a second factor. Passkeys come after launch. (Question 32.) Changed by D117 for a passkey as a second factor. |
| D111 | "Queue" alone always means a role's list of work. The technical ones are always called the job queue and the webhook queue. |
| D112 | A backup payment method, tried when the first one fails, comes after launch. At launch a member has one saved method. |
| D113 | One repository, with a folder for each deployed part, named for its role: `server/` for the PHP API server and `referenceFrontend/` for the PHP and Bootstrap site, with `api/` for the contract, `reader/` for the reference reader, `tests/e2e/` and `dev/`. The server and the frontend share no code. A frontend in React or anything else can be added later as its own folder; none is planned. |
| D114 | What is kept of an identity document is an admin setting with two choices: only a record that the ID was checked, or the image itself, encrypted with the system's own encryption key in the same way as stored credentials. Changes D31. |
| D115 | A reader's key and the card system's key work only from the building's own network. Every other key, and every person, can be anywhere, and being in the building still grants nothing by itself. Narrows D105. |
| D116 | Enrolling a phone as a badge needs only that the member is signed in. No confirmation in the building and no admin approval is asked. |
| D117 | An admin's second factor is either a code from an authenticator app or a passkey or security key, whichever the admin chooses, for any role. This brings passkeys forward to launch as a second factor (D110 left them for later). |
| D118 | A system admin can reset an admin's lost second factor, and it takes effect at once. |
| D119 | Before a volunteer changes a person's sign-in email address for them, the volunteer checks a photo ID. The system records that an ID was seen and by whom, and a notice goes to the old address. |
| D120 | The server is reached from the internet through a Cloudflare tunnel that it opens outward, and by no other route. The open-address route is dropped, because trusting Cloudflare's network addresses does not prove a request came through the hackerspace's own account. Changes D87. (Question 54.) |
| D121 | People type their password, and admins their second factor, only on a sign-in page that the server itself serves. A website or an app sends the person there and receives a one-time code that it swaps for the person's token. No frontend sees a password, and no API operation accepts one. |
| D122 | A class pass opens an outside door only once an instructor of that class has badged in. That is the default, and a class can be set otherwise. |
| D123 | A member may turn on a second factor for their own account, an authenticator app or a passkey. A few actions always ask a member to prove again who they are at that moment: changing the sign-in email address, changing the payment method, downloading all their data, and viewing a stored identity document. |
| D124 | Each person signs in with an email address of their own. Two people cannot share a sign-in address. A guardian acts for a child on the child's record under a stated rule, without sharing a sign-in. |
| D125 | A reader that keeps seeing codes that belong to nobody is capped: past a set number in an hour or a day it stops answering unknown codes and admins are alerted. A real member's card or badge is always answered at once. The numbers are settings. |
| D126 | A shop steward sets up any device or area in their own shop, a door to it and its behavior when the network is down included. A system admin handles what belongs to no shop, such as the front door. Extends D109. |
| D127 | The highest-impact admin actions need no second person and no delay: exporting personal data, changing a provider's keys, sending data to a new outside address, making a key that reads personal data, making someone a system admin. An admin with the permission and their second factor does them at once. Each is recorded and the board is told afterwards. |
| D128 | From launch a member can create a personal token for their own scripts. It can read that member's own records and the public calendar, and act for the member: register for a class, cancel, update their details. The member can revoke it at any time. This brings part of the members' apps feature forward. |
| D129 | The master encryption key is kept as an environment variable on the server, like every other secret (D43). The server therefore starts again by itself after a power cut, with nobody needed to unlock it. |
| D130 | From a failed-payment link, the card a member enters pays what is overdue and becomes their saved card in one step, with no re-check. The re-check of D123 still applies to changing a payment method any other way. |
| D131 | The phone badge stays exactly as copied. It works offline with no limit, and the phone does not have to check in with the server. The review's weekly check-in is declined. |
| D132 | The email fallback for a legacy PayPal payment stays as first decided (D90): a payment whose payer email matches exactly one person is recorded against that person, with no further condition and no confirmation by the treasurer. The review's narrowing is declined. |
| D133 | Everything is served on one web address: the public pages, the member portal, the admin screens and the sign-in pages. Separate addresses are not required. The review's requirement of a host name for each, with the admin screens as their own deployment, is declined. Refined by D138. |
| D134 | Of the two changes the review made to parts that are carried over as they stand, one is kept: the scheduling page can schedule only jobs marked as schedulable. Incoming notifications are handled exactly as carried over, with no separate holding area and no change to how they are stored. Reshaped by D164 for incoming notifications. |
| D135 | Whether an expired certification removes a person from the course's Slack channel is an option on the certification. It starts as no. |
| D136 | The rules for keeping the specification documents live in `docs/documentStandards.md`, for people to read, in the same way as the coding standards. The files under `.claude/rules/` are pointers and hold no rules. Replaced by D145. |
| D137 | Where several payment providers are available, AffiniPay is the first choice. |
| D138 | There are two domain names: one for the entire frontend (the public pages, the member portal and the admin screens together) and one for the back end (the API and the sign-in pages the server serves). Refines D133. (Question 57, in part.) |
| D139 | Who holds each key and each outside account is the hackerspace's own operating procedure, not a question for the design. (Question 58.) |
| D140 | A waiver signed at an unattended tablet is accepted. (Question 59.) |
| D141 | Only a holder of the global admin permission gives, changes or ends a role, and can give any role. Nobody else gives a role. (Question 60.) |
| D142 | On a family account, any adult on the account can view the entire account. (Question 61.) |
| D143 | The system is called MakerHome. (Question 7.) |
| D144 | A brand-new system admin is added with the command line tool. |
| D145 | There is no separate document standards file. The rules for keeping the documents are in `CLAUDE.md`. Replaces D136. |
| D146 | Honorary memberships are dropped from the memberships an admin can assign. Sponsored, scholarship and volunteer memberships stay. |
| D147 | Deleting a person's private information does not delete the liability waivers they signed. |
| D148 | Members are not asked once a year to confirm their details. The project lead never asked for it, and PAY-37 is withdrawn. |
| D149 | A member's Slack account is found automatically, by matching on email address or something similar. Members do not link their account themselves. |
| D150 | Confirmed as wanted, where the draft had added them unasked: the warning before a card expires or a yearly renewal, the daily summary of failed payments, come-back messages after a lapse and the report on recovery (PAY-20, PAY-27, PAY-29, PAY-31); reports with written definitions, for any past date, sent on a schedule (REP-1, REP-2, REP-5, SLK-10); each person's choice of channel and falling back to another channel (NTF-3, NTF-6); admin alerts in Slack and links on posts (SLK-6, SLK-8); the warning before a sign-off expires and telling the people who asked for a class when it is scheduled (CERT-8, EVT-17). |
| D151 | Membership and billing is the most important part. It is built and moved first, after the foundation. Events follow, and access is the last of the launch features, not the first. The order is: foundation, membership and billing, events, access, shutdown. |
| D152 | Start the project and implement the design. Building begins, in the order of D151. This ends the "no code yet" of D15. |
| D153 | Code first. The API is implemented in PHP code, and the contract file is generated from the code, as is usual practice in PHP. The hand-written contract is not the source. Replaces the "specification first" of P1 and API-1, and the home R47 gave the catalogues. Extended by D171: every field and type in the file is declared, and none is worked out by a tool. |
| D154 | Housekeeping rows skip the audit trail. A short, fixed list of working tables is written without audit entries (AUD-1 holds the list). Everything else is always audited. Adding a table to the list is a review point. Confirms R39. |
| D155 | Which roles work a queue is kept on the queue. Each queue has its own list of roles, starting from the design's table (QUE-3). An admin with the permission changes it on the queue. A person sees a queue when they hold one of its roles. A role stays levels and permissions only. (Question 64.) |
| D156 | MakerHome makes the backups itself. A scheduled job backs up the database every night, encrypts it and sends it to a destination set in settings. An `mh` command restores a backup into a scratch database and checks it. The audit trail's copy goes off the server the same way. An admin screen shows the last good backup. Who watches it stays the hackerspace's own procedure (D139). (Question 63.) Refined by D180: for now the destination is a folder only. |
| D157 | MakerHome talks to Amazon SES with Amazon's own PHP kit, trimmed to SES (`aws/aws-sdk-php` with the unused services removed), plus Amazon's small library that proves a bounce notice is genuine (`aws/aws-php-sns-message-validator`). |
| D158 | The browser tests use axe (`@axe-core/playwright`) for the automated accessibility check. It lives in the test folder only and is never part of the running system. |
| D159 | The command line tool keeps the small prompts library it was carried over with. Overtaken by D165. |
| D160 | Signing everyone out is a command on the server and nothing else: `mh admin sign-everyone-out`, which a system admin runs on the server after a breach. There is no API operation, no admin button and no permission for it. Changes R46, which keeps only blocking and unblocking an address. |
| D161 | MakerHome is built on Laravel, both the server and the reference frontend. The server is an API-only Laravel application. The reference frontend is a second, thin Laravel application with Blade templates and Bootstrap. They stay separate applications that share only the generated API client. Replaces D65. (Question 40.) |
| D162 | Database changes are Laravel's migrations, with the deferred steps, the disk-space guard and the cleanup step of the copied patch system added on top. A migration that needs slow work also declares deferred steps, in SQL or PHP, a free-disk requirement and a cleanup step, and they run in the background as the patch system's did. The patch system's commands are artisan commands. Every test run keeps its own database, temp directory and log, on top of Laravel's test tools. Reshapes D66, and D68 for test runs. |
| D163 | Scheduled jobs use Laravel's scheduler, with two additions kept from the copied system. One is a row for every run, with its status, host, start and end, shown on the admin page with history and last success. The other is jobs a person schedules from that page, limited to jobs marked schedulable (D134). Reshapes D67. |
| D164 | Incoming webhooks use Laravel's queue and workers. Three things are kept: every delivery is proven and stored as a row before it is answered, deliveries for the same record are processed in the order they arrived, and the log page lists every delivery and can replay one. Reshapes D68, and D134 where it has incoming notifications handled exactly as carried over. |
| D165 | The command line is artisan underneath, with `mh` as the short front. MakerHome's own commands are artisan commands. `mh` is a thin front that runs artisan in the right container and keeps the menu, `mh update` and `mh test`. One-off scripts are artisan commands and keep their rules: parameters are asked for, a dry run is the default, and a write names the person it is for. Reshapes D68. Overtakes D159: Laravel's own prompts are part of the framework, so no prompts library is chosen. |
| D166 | Naming, folder layout and formatting follow Laravel's conventions, checked by a formatter and a code checker. The rules of substance all stay: everything typed, a doc comment on every function, derived not stored, one audit path, prevention not janitors, nothing names the organization, no dates or names in code. Changes the naming in code of D14, D64 and D65. |
| D167 | People's sign-in tokens are made and checked by Passport, Laravel's OAuth 2 server. A token is a signed token, and no longer a random value kept as a fingerprint, as API-15 had it. The sign-in calls follow the OAuth standard's addresses and names, outside the API's own style. A signing key pair is added. Readers and integrations still use the system's own keys. Changes D100, where none of the three ways to sign people in to other tools was chosen: the library of the first way now makes the member system's own tokens. That feature stays in Future. |
| D168 | The reference frontend uses the Tabler open-source dashboard kit, if it meets the project's needs. Refines D69: Tabler is built on Bootstrap. |
| D169 | Many different clients are to connect to MakerHome. The reference frontend is not the only thing the API has to match: it is only the first-party example. |
| D170 | The second factor is built with Laravel's own packages, as building blocks inside MakerHome's own sign-in pages. Fortify checks the codes from an authenticator app, and Laravel's passkeys package registers and checks passkeys. Their ready-made pages are not used, because they lack the emailed sign-in link and a passkey as the second factor (D117). |
| D171 | The API contract file is written from what each operation declares, with nothing guessed, and a check fails any change that would break an existing client. The reason is D169's: many clients connect, and the frontend is only the first-party example. Extends D153, which stands: the file is still generated from the code. Confirms R49. |
| D172 | Strict typing is required without exception and is enforced, not only stated: strict types in every file, a declared type on every parameter and every return, a doc comment on every function, on PHP 8.2 or later with its newer features used. It extends to every property and every class constant (`codingStandards.md`, Functions). The version is set by D174. |
| D173 | Every method that replaces one of the framework's or a parent's, or implements an interface's, carries PHP's override marker, and the code checker fails one that does not. It makes a framework upgrade that renames a method fail loudly. |
| D174 | MakerHome runs on whatever the most current stable PHP is, which is 8.5 as building starts. It replaces the "8.2 or later" of D172. |
| D175 | Membership plans are created and changed by the treasurer's role only, price included. The membership role asks the treasurer. (Question 65.) |
| D176 | Forgery protection is Laravel's built-in check. A request passes if it carries the session's secret, or if the browser itself reports that it came from the same origin. Confirms R50. |
| D177 | The server command that signs everyone out also ends every personal token. A member's own change of password, or their signing out everywhere, does not. Confirms R55. |
| D178 | In phase 1 a sign-in given by hand is enough. A system admin is given one by the command line tool, and any other volunteer by someone with the permission, who checks a photo ID. There is no invitation feature. (Question 66.) |
| D179 | The mirror grows with the phases. After phase 1 it holds people, households, plans and memberships, and each other kind of data is mirrored when its phase has built its records. (Question 62.) |
| D180 | Backups go to a folder only, for now. Getting a copy off the premises is left to how that folder is set up, and an off-site destination is added later. Refines D156. |
| D181 | MakerHome's code is open source, under the GNU Affero General Public License. Who holds the copyright is decided later. (Question 6.) |
| D182 | An instructor takes the roster on their phone, in the installed portal, by scanning each attendee's QR code, and that code is the attendee's ticket to the class. A member shows their personal badge. A nonmember shows the pass emailed with their registration, on their phone or printed on paper. |
| D183 | All the phases are built back to back, and nothing is released to the public between them. Where an earlier phase needs something a later phase builds, the earlier one builds the scaffolding and it is completed when the later phase is done; nothing is moved between phases for that reason. How the move off Wild Apricot then goes, in stages or in one cutover, is decided when the build is done: the migration plan stands until then, and what only a staged move needs is still built. |
| D184 | The license of D181 is version 3 of the GNU Affero General Public License or any later version. |
| D185 | A client can be registered from the server's command line, with `mh client add`, run by a system admin. It prints the client's id and its secret once, and it is how the first client comes to exist. Removing a client through the API asks for a fresh proof each time. Confirms R61. |
| D186 | A child sees who their guardians are on their own record, with each guardian's name and contact details. The person a guardian answers for is called their child, and no other word is used for it. |
| D187 | A person under 18 on a family account sees who is on the account, who pays and which plan it is. They do not see what is charged, owed and paid, or the other people's memberships, registrations, certifications and access record. The adults on the account see all of it, as D142 has it. |
| D188 | Making a personal token asks the member for a fresh proof each time: their second factor where they have one, otherwise their password or a new emailed link. Being signed in is not enough. Confirms R63. |
| D189 | An email address is the key by which the import matches a person from the other system to a person here. An email match is enough, and the name and the date of birth need not agree. |
| D190 | The reference frontend shows its kit's dark theme by default. |
| D191 | A password is at least 8 characters, and a page that asks for a new password suggests 15 or more. Replaces R28, which had 15 as the least. |
| D192 | On a development machine a sample system admin signs in as `admin` with the password `admin`, with no password to set up and no second factor asked. It exists on a development machine only. |
| D193 | The import brings the fields the hackerspace keeps on each Wild Apricot contact for its other systems: the member's access card numbers, a first and a second, each with a member id beside it, the member's Meetup id, their Slack account id, and a legacy subscriber's PayPal address and PayPal subscription id. The account inventory confirms the names. |
| D194 | A membership bundle in Wild Apricot becomes a household on a family plan here, and its bundle coordinator becomes the household's payer. A membership there that is in no bundle becomes one person's membership. |
| D195 | A person can hold more than one access card at once, and the system remembers each. Some members have two today. |

### Proposed in this draft, not yet confirmed

These are the drafter's choices where the brief was silent. Each stands until someone objects. From R37 on they are choices made as building started, where the specification was silent or two requirements disagreed. R134 to R160 are what the coders of phase 1's last two rounds chose where no ruling had named the thing. R161 to R200 are what the review of the plan for phase 2 asks of this specification. R201 to R213 are the rulings on the two reviews of the build that followed. R214 to R237 are what the coders of the three rounds after them chose where no ruling had named the thing.

| # | Proposal | Where |
|---|---|---|
| R1 | One hackerspace per install | Confirmed as D24 |
| R2 | Standing is derived from dates, never a stored status | MEM-6 |
| R3 | Confirmed as D77: the member system owns the renewal schedule; providers charge when told | PAY-6 |
| R4 | A certification is the one record of "completed and current"; class order, refreshers, the tour, orientation and who-may-teach are all certifications | Section 9 |
| R5 | Calendar things are "events"; announcements are "hooks" | Section 4 |
| R6 | The device, not the reader, is what access is granted to; a reader's key is limited to it on the server | ACC-7 |
| R7 | Offline: refuse by default, cached list for chosen doors, never open | Section 10.5 |
| R8 | Confirmed as D45 and D46: the access cards members already carry keep working beside the badge | ACC-21, ACC-22 |
| R9 | Sign-ups on Meetup do not hold a seat; the listing links here | Section 11.3 |
| R10 | Withdrawn (D151). It proposed that access go live before billing moves | Section 18 |
| R11 | Confirmed as D65, which D161 has replaced: no full framework; small libraries and the project's own guidelines | Question 40 |
| R12 | Badge code prefix `mb.v1.` | Section 10.3 |
| R13 | Storage moves from the separate store into the member system as a service tied to standing | Section 7.2 |
| R14 | Work for people sits in queues that empty by fact, not by ticking | Section 13.1 |
| R15 | Withdrawn by D41. Slack is one more message transport, not a provider of two interfaces | Section 14.4 |
| R16 | A failed renewal is a recovery case that exists until it is resolved | PAY-22 |
| R17 | Everything a payer owes is collected in one charge on one date (PAY-33). Its second half, that a failure is one case, is withdrawn (D106) | PAY-33, PAY-34 |
| R18 | During migration every membership has exactly one biller, and the member system refuses to charge the other's | MIG-14 |
| R19 | Members-only pages are plain pages with an audience, not a website builder | Section 12.1 |
| R20 | A hand-over is a narrow session of its own, not the volunteer's session with things hidden | ADM-10, SEC-33 |
| R21 | Identity documents sit behind their own permission, are opened only with the second factor, and every opening is recorded | SEC-35 |
| R22 | Withdrawn (D100). It proposed building sign-on for other tools inside the member system on an established library. That is now one of three candidates for a future feature, with none chosen (section 5.6). D167 has since put that library in place for the member system's own tokens, and the feature itself stays in Future | SSO-8, SSO-10 |
| R23 | While both systems run: an import is silent, history is not acted on, existing members are not treated as new, and each kind of record has one system in charge | Section 16.3 |
| R24 | Cards are matched to members from the payment side, by last digits, amount and day, since Wild Apricot holds no reference to them | MIG-13 |
| R25 | Levels per area is confirmed as D58. Still proposed: three levels (view, work, manage) with a few permissions that stand apart; an age band is a limit that no role lifts; the starting table of roles | Section 13.3, question 52 |
| R26 | Because nearly every Wild Apricot feature is in use, discount codes, donations and texts are planned for launch, not after | PAY-17, PAY-18, MSG-9 |
| R27 | A member's sign-in session lasts for weeks while it is used. A role's powers last about twelve hours after the second factor, and thirty minutes idle. Those two figures are from NIST SP 800-63B and are to confirm against its current text | SEC-21 |
| R28 | Replaced by D191. It proposed that a password be at least 15 characters where it is the only factor and 8 where a second factor is always used, with no rules about kinds of character, from NIST SP 800-63B | SEC-20 |
| R29 | Withdrawn (D131). It proposed that a badge work for about a week without the phone going online | ACC-27 |
| R30 | Ending every sign-in session of a person also revokes their enrollments | ACC-28 |
| R31 | The caps on unknown codes at a reader are set so that a guesser gets a few hundred tries at most. The figures are chosen once each door's real traffic is known | ACC-25 |
| R32 | The second table of actions that ask for a fresh proof: those that no decision names | SEC-59 |
| R33 | The lifetime of each kind of single-purpose link | SEC-32 |
| R34 | What a guardian, an instructor and a person who registered someone else may see and do on another person's record: the least that the other requirements need. What an adult on a family account sees is decided (D142) | PRM-15 |
| R35 | Who holds the permissions added to those that stand apart, and the two single permissions given to an orientation's instructor | PRM-3, question 52 |
| R36 | The PIN that brings a volunteer's parked sign-in back after a hand-over is kept and defined, where it could have been removed | SEC-33 |
| R37 | The sign-in pages are at `/signIn` and `/signIn/security`. A fresh proof is asked for through an operation. The headers are `MH-Integration-Key`, `MH-Caller-Address` and `MH-Request-Id`. Changed by D167 for signing in: a client sends the browser to the standard's authorization address with the standard's names, in place of the four this proposed (`client`, `returnAddress`, `secretFingerprint` and `state`), and the one-time code's life is no longer a setting (R53). `/signIn/security` still takes `client` and `returnAddress` | API-13, API-14, section 5.3 |
| R38 | Hooks for the security notices: a sign-in from a new device, a changed password or sign-in address, a second factor set up, removed or reset, a role given or ended, and an integration key made or revoked | Section 6.3 |
| R39 | Confirmed as D154: working state is outside the audit path. The working tables are a fixed, reviewed list, and everything else is a record and is audited. The list itself is AUD-1's, as R48 adds to it | AUD-1 |
| R40 | A logged error leaves the system faults queue by age, a setting | LOG-5, QUE-2 |
| R41 | The browser tests reach the test server by local host names on the server container's own network, because a browser keeps the sign-in cookies only in a secure context | OPS-20, OPS-27 |
| R42 | The record of a message holds the notification, the channel, the state and plain parameters, never a body that carries a secret | MSG-8 |
| R43 | Entry-point files and the Dockerfile have named places, and a patch's PHP file is a typed closure. Overtaken in part by D162 and D166: entry-point files are where Laravel's layout puts them, and a change to the database is a migration (OPS-11). The Dockerfile keeps its named place | `codingStandards.md` |
| R44 | The log an admin can search is one more log destination: a table the application writes in addition to the configured destination, at a level that is a setting, purged after the time LOG-6's setting gives | LOG-4, LOG-6 |
| R45 | The command that generates the API contract (D153) is `mh api generate`: it writes `api/openapi.json` from the code, and then the reference frontend's client from that file. `mh test phpunit` runs the server's suites and then the frontend's (`codingStandards.md`) | API-1, `codingStandards.md` |
| R46 | Blocking or unblocking an address asks for no fresh proof, and is listed in the second table. Its other half, a recent proof for signing everyone out, is withdrawn (D160): that is a command on the server and not an operation | SEC-59 |
| R47 | Replaced in part by D153. It proposed one home for the catalogues, the hand-written API contract, with a record's class in the code declaring its audit class only. The catalogues' home is the code (API-10), and a field's visibility class is declared in the typed class that carries it (SEC-10). Still proposed: a limit by target has no declaration yet, and `x-rateLimitTarget` is held for phase 2 | API-10 |
| R48 | The working tables as they now stand: Laravel's own tables, and the tables that hold the working state of what phase 1 builds. Each addition to the list is a review point (D154), and these are still to be reviewed | AUD-1 |
| R49 | Confirmed by D171. How an operation declares itself and how the contract is written, taken from D169: the contract is what every client builds against, so it is exact. Operations are listed in ordinary Laravel route files, one for each part. A route names its single-action controller and carries the four declarations as route middleware, and a test fails a route that lacks one. Requests and answers are typed classes. The project's own generator writes the contract from them. The reference frontend's client is generated from the contract, as any client's can be with standard tools | API-1, API-10, `codingStandards.md` |
| R50 | Confirmed as D176: forgery protection is Laravel's own. It accepts a state-changing request that the browser itself marks as coming from the same origin, or one that carries the session's secret. Before this, every such request had to carry the secret. The test that a request from a sibling host name is refused stays, as a browser test | SEC-18, `codingStandards.md` |
| R51 | Nothing reaches a record's table around the audit path. So a foreign key on a record's table never cascades and never sets null, a schema statement runs only inside a migration, and no code outside the audit part touches the database driver directly. Tests fail a break of any of the three | AUD-1, `codingStandards.md` |
| R52 | A personal token carries an end. How long it lasts is a setting, read when the token is made | API-18 |
| R53 | The one-time code that a client exchanges for a token lives ten minutes. The figure is the library's, and it is fixed and not a setting | API-14 |
| R54 | A token names its sign-in session, by that session's id, and never the person | API-15, SSO-12 |
| R55 | Confirmed as D177: the command that signs everyone out also ends every personal token. A change of password and a person signing out everywhere do not end that person's personal tokens | API-18, SEC-29 |
| R56 | The token of a single-purpose link, a hand-over or a check-in tablet names a record of its own of the sign-in-session kind, as a personal token does, and an operation of the API issues it. A link's record may hold an address and no person. At the authorization address a client asks only for the scope of everything the person may do, and every other scope is given by the operation that issues its token | API-19 to API-21, API-24 |
| R57 | What the teacher card answers when a code is scanned. It follows from D182, since a ticket needs an answer for every scan. A code that is accepted: the person's name and their waiver state, and "showed up" is set. A person already checked in: it says so, with the time, and changes nothing, so a copy of a pass shown by a second person is seen. A pass for another class or another day: it says which, and checks nobody in. A registration canceled or refunded: it says so. The badge of a member who is not registered: it says so, and offers to add them if a seat is free. A code that cannot be read or is not known, or a badge that has run out: it says so. The confirmation is laid out so that the pass prints clearly. A pass is kept only as a fingerprint, so it is printed from the confirmation, and a lost one is replaced by a new pass, at which the old one stops working | POR-12, EVT-9, EVT-33 |
| R58 | A person cannot change what a role they hold gives in a way that raises it: a higher level in any area, or one more of the permissions that stand apart. Another system admin makes that change. Lowering is allowed, unless it would leave no system admin. It applies "nobody raises themselves" to what a role holds, as well as to who holds it | PRM-7 |
| R59 | The Instructor and Shop steward starting roles are added when a holding can carry its limit, and not before, so that neither is ever held over everyone | PRM-3, PRM-5 |
| R60 | A one-time code or a renewal value counts as used only when tokens were issued for it. The claim and the issuing are one transaction, and a failure of any kind undoes both. Only a value whose tokens were issued, presented again, ends the sign-in session | API-14, API-15 |
| R61 | Confirmed as D185: a client can also be registered from the server's command line, with `mh client add`, for a named system admin. That is how the first client comes to exist. Removing a client asks for a fresh proof each time | API-14, OPS-31, SEC-59, `codingStandards.md` |
| R62 | A return address is `https`, has no fragment and no user part, and is compared exactly. One whose host is a loopback IP address is not accepted, because the standard has such an address matched whatever its port. A host name is compared exactly like any other. One rule, where a client is registered or changed and at the authorization address | API-14 |
| R63 | Confirmed as D188: making a personal token asks for a fresh proof each time, so that a stolen token cannot make one that outlasts it | API-18, SEC-59 |
| R64 | A repeat of a call that has a kept answer is answered with it before a fresh proof is asked for. The order of the API layer's steps changes with it | API-4, `codingStandards.md` |
| R65 | A removed webhook subscription's signing secret is erased in the change that removes it | INT-8 |
| R66 | A membership keeps the day its present biller took charge of it, written when it is made and by whatever changes who bills it. Nothing dated before that day is announced | MIG-14, MIG-23 |
| R67 | The hook `membership.ended` marks a membership that reaches its end with the clock: an assigned one passing its end date, or a canceled one passing its last paid day. A scheduled job announces it once, like the other hooks that arrive with the clock | Section 6.3, MEM-6 |
| R68 | Changing a client asks for a fresh proof each time, as registering one does: a changed return address is the same power as a new client | API-14, SEC-59 |
| R69 | At the token address, a caller over the rate limit is answered with status 429, a `Retry-After` header and the OAuth error `slow_down`, so that a refusal there keeps the standard's shape | API-14 |
| R70 | Changing an outgoing webhook subscription's address makes a new signing secret, shown once in the answer to that change, so that whoever received at the old address cannot sign for the new one | INT-8 |
| R71 | A key that was given chosen permissions holds, at each call, those its maker's roles still give, and none while its maker is suspended. A key of fixed shape, a frontend's, a reader's or the card system's, goes on working and is listed for a system admin to replace. Whoever replaces a key becomes its maker. Asked of the project lead (question 68) | PRM-12, PRM-8, API-22 |
| R72 | The hook `integrationKey.replaced` marks a key that was replaced. It is announced in the change that replaces the key | Section 6.3, SEC-28 |
| R73 | A merged record's id goes on leading to the person kept. The merged record names the person kept and is never removed, an answer that names a person by a merged id names the person kept, the kept person's history holds what was written under either id, and a call that names a merged id is answered as not found | MEM-14 |
| R74 | A merge fills what the record kept lacks from the merged one: a date of birth, a postal address, an emergency contact. Where both hold a date of birth and the two differ, the merge is refused until one is corrected | MEM-14 |
| R75 | A person on a household's account whose date of birth is not on record sees what a person under 18 sees, until it is recorded | PRM-15, AGE-9 |
| R76 | Each visibility class of a person's fields is seen with a permission of its own: the name at the view level of members; contact details, the emergency contact, the guardians and how the person signs in at the work level; what admins record for their own work, the reason for a suspension among it, at the manage level. Asked of the project lead (question 67) | SEC-10 |
| R77 | A person who is suspended is not suspended again. That is refused, so that no reason is dropped unseen | MEM-10 |
| R78 | A chat account belongs to one person. Tying one that another person already holds is refused | SLK-2 |
| R79 | The do-not-send list stops what the system sends by itself. An address listed for a complaint still gets the security notices that go everywhere. A link a person asks for on the sign-in pages is still sent to a listed address, and using it takes the address off the list. Nothing else does, and no admin does it by hand | MSG-6, NTF-9 |
| R80 | An address that a person gave for their own messages and has not confirmed is sent at most a set number of messages a day, a setting, whatever the notice, and no message to it carries a value a person typed. A confirmed address has no such cap on the notices that cannot be switched off | SEC-14, NTF-7 |
| R81 | A test send is recorded as a test and counts toward no cap. One that could not be sent is answered as a refusal, with the refusal the send itself gave | NTF-1, MSG-8 |
| R82 | The core hands a transport plain text and knows no product's markup. A transport escapes what its own product would read as markup or as a mention | MSG-1, `codingStandards.md` |
| R83 | Storing a backup at its destination and giving one back are held to a time limit of their own, a setting sized for a whole backup | OPS-34 |
| R84 | Two new server commands, to be confirmed by the project lead: `mh backup restore`, which restores a named backup into a named empty database and refuses the live one, and `mh backup decrypt`, which writes a backup's decrypted contents to standard output | OPS-35, `codingStandards.md` |
| R85 | The folder provider for backups uses a folder only when it holds a marker file that the operator placed there once, so a drive that is not mounted is refused | OPS-34 |
| R86 | An import run is one job with a time limit of its own, a setting. It reads the whole source first and then places the records. A run that is cut short is failed, and the next run brings what it missed | MIG-3, `codingStandards.md` |
| R87 | A source gives a membership for each person who holds a plan there. Where the plan here covers a household, each is linked to the one membership that covers that person's household, its dates come from the record of the person who pays, and no second one is made | MIG-2 |
| R88 | Import runs, with each run's comparison and its list of records not placed, are working state. They are purged by age, a setting, and each source's latest finished run is kept whatever its age | AUD-1, MIG-3 |
| R89 | A hook's payload is the same for every listener and every outside subscriber, and carries nothing that only the server's own listeners need. Such a thing is kept on the record the hook names | Section 6.3 |
| R90 | The address by which the import matches a person (D189) is one known to be that person's: their sign-in address, a contact address they confirmed, or one an import itself wrote. An address a person typed and never confirmed matches nobody, and neither does one that two people here hold: the source record is listed as not placed | MIG-3 |
| R91 | A fresh proof is given only in the browser that is signed in to the sign-in session that asked for it. A proof link opened in another browser gives none | SEC-59, API-13 |
| R92 | A provider is handed only the services its manifest names, from one fixed list. A message transport may take the report of deliveries, and the email provider Laravel's mailer | SEC-25, INT-11 |
| R93 | The browser's own session at the sign-in pages lives a set time without a visit, a setting that starts at a year and is never taken as less than the greatest age of a sign-in session. Whether the browser is signed in is still read from the sign-in session's record, and the mark that a browser has signed in before lives as long | SEC-21, SEC-20 |
| R94 | A change of password or of sign-in address, and a merge, use up every unused link of the sign-in pages that the person has. The command that signs everyone out uses up everyone's. Narrowed by R201 for a change of password | SEC-20, SEC-29 |
| R95 | The undo of a person's own change of sign-in address is a link in a message that the sign-in pages send to the old address. A press on the page it opens puts the old address back, ends every sign-in session of the person and uses up their unused links. It works once, for a time that is a setting starting at seven days, and only while that change is the person's latest | MEM-21, SEC-32 |
| R96 | A press of a sign-in page's link that arrives twice from one browser within a few seconds is one press: the second is answered as the first was and starts nothing new | SEC-20 |
| R97 | A guess at a password or at a second factor is counted before it is checked, and the count is taken back when the guess was right, so guesses sent together are each slowed or refused by their own place in the count | SEC-20, SEC-7 |
| R98 | Wrong second-factor answers are counted for the person over a day. After the first few, a setting, each one makes the next answer wait, from a minute to an hour at most, and a right answer clears the count. A sign-in session in which the second factor was already proven has a count of its own | SEC-2, SEC-63 |
| R99 | A password signs a person in, and proves them again, only while it is at least as long as the least length that applies to them now. It is worked out when the password is checked and nothing is stored. A right password that is too short is not accepted, and the person sets a new one from an emailed link. The sample admin of a development machine is not held to it (D192) | SEC-20, OPS-37 |
| R100 | A reset of the second factor of a person who has none set up is refused | SEC-61 |
| R101 | Whether a message was handed to a transport, and the outside system's id for it, are kept in one place, the message's record. A transport keeps no answer of its own, and the core holds a lock on the message while it hands it over | MSG-8, `codingStandards.md` |
| R102 | A call that a provider cannot prove because the setting it proves with may be out of date is answered as one it cannot prove now, never as a forgery, so the sender tries again and an admin is told. The first case is a notice from Amazon that names another address for its signing certificate | SEC-26 |
| R103 | Two abilities a provider can declare: a receiver may have a call it has proven answered with a short plain text, which is how an outside system's check of the address is passed, and a message transport may look a person's account up by an email address | INT-9, SLK-2 |
| R104 | The address that a bounce or a complaint puts on the do-not-send list is the one the message was sent to, read from the message's record | MSG-6 |
| R105 | A take on a queue's item holds for a set time, a setting that starts at seven days, and the taker renews it by taking the item again | QUE-2 |
| R106 | A queue's item about a person is given only to a caller who may see what the item tells of that person. A caller who may not is not given the item, and it is not in the count they see | QUE-2, SEC-10 |
| R107 | Each line of the stored log has an id of its own, which the system faults queue's item names and by which the line is found | LOG-5, LOG-4 |
| R108 | A starting role keeps a key from the moment it is made. What the system gives a starting role later, a queue declared in a later release among it, finds the role by that key and never by its name | PRM-3, QUE-3 |
| R109 | A frontend presents its key and states the browser's address at the token address too, and the limit there is counted by that address. This changes API-17, which had the key not shown there. Narrowed by R203: the count there is one of its own, and nothing is checked before the credential | API-17, API-14, SEC-54 |
| R110 | Production runs in containers, under a compose file of its own beside `compose.yml`: the same pinned images as development, one service account that owns the checkout and runs them, a named system admin running `mh` through it under their own name, the scheduler as a service of its own, one worker service for the job queue and one for webhook deliveries, logs to the host's journal, no debugger and no published database port. It is built, in the folder `production/`, with a written install. Asked of the project lead (question 69) | OPS-19, OPS-20, `codingStandards.md` |
| R111 | `mh client add` takes an option that also makes the frontend's key, and prints it once with the client's id and its secret. That is how the first frontend's key comes to exist. Asked of the project lead (question 70) | API-17, OPS-31 |
| R112 | The written threat review is a document of its own, `threatReview.md`, with a section for each part of the system. The project lead signs it off before the first import of real people, and it is brought up to date before each later phase puts new data at stake | MIG-30, SEC-30 |
| R113 | Saved views and export for lists, the audit trail's export included, are built in phase 2, with the money reports. Phase 1 builds search and filters | ADM-1, AUD-7, section 18 |
| R114 | A person's photo and the fields the hackerspace defines for itself are built in phase 2, with the portal's profile, the joining form and the file store | MEM-13, section 18 |
| R115 | Whoever may assign a membership may end an assigned one early, with a reason that is recorded and is for admins only. A wrong one is ended and assigned again. The end is announced as `membership.ended` | MEM-11, MEM-6, section 6.3 |
| R116 | The before and after of a sensitive field in the audit trail are read by whoever may see that field on that person today, by the same visibility class. No permission is added for it | AUD-7, AUD-9 |
| R117 | The import ends nothing by itself. A run lists by name each person and each membership whose source record is gone, and an admin settles each. A read that failed or was cut short settles and lists nothing | MIG-3 |
| R118 | A person's place in a household that the import makes starts on the first day of the household's membership, unless the source gives a day for that person | MIG-2, MEM-2 |
| R119 | The check for breached passwords is asked of one small contract when a password is chosen, and a stand-in that knows none fills it until a source is chosen. Which source fills it, a list kept on the server or an outside lookup behind a provider, is still to confirm | SEC-20 |
| R120 | An address the import brought counts as confirmed, for notices as for matching. An address a person types here for their own messages is confirmed by a link sent to it | SEC-14, NTF-7 |
| R121 | Replaced by R200. It had the erasing of a person's details built in phase 2, with the copy of their data, after question 37 has said what is kept | SEC-5, section 18 |
| R122 | A provider is a directory under `server/providers`. Installing one as a Composer package is not built now | INT-2 |
| R123 | A version of the API keeps working for twelve months after its replacement is announced, and the contract's description says so | API-2, APP-2 |
| R124 | `mh update` takes a backup before it migrates and records the version it left. Restoring the previous version is the old code with that backup, by the restore command | OPS-5 |
| R125 | A paid period that the import brought is never changed. Where the source shortens it, the import records a correction that names the period and the day it now ends, and standing reads the correction | MEM-6, MIG-3 |
| R126 | A run of the import reads the source's list of ids first and then the records by id, where the source offers it, so that a contact added or removed during the read shifts nothing | MIG-2 |
| R127 | A client whose call is refused because a role's powers are not live sends the browser to a third address on the sign-in pages, `/signIn/secondFactor/again`, with its id, a return address it registered and a `state`. The second factor given there is recorded on the sign-in session the browser holds, and the browser is sent back. A browser that is not signed in at the pages is sent back with an error | API-13, SEC-21 |
| R128 | Every request to the sign-in pages holds the browser's session at those pages while it runs, so two requests from one browser are answered one after the other and what that session keeps for one use is used once. A second factor's answer that arrives twice within a few seconds is one answer: the second is answered as the first was | SEC-21, SEC-2, `codingStandards.md` |
| R129 | A person is named in an answer whole or not at all. An answer about one person, a holding of a role among them, is given only to a caller who may see that person's name. Where an answer only names a person beside its own subject, that field is empty for a caller who may not | SEC-10, PRM-8 |
| R130 | An integration key's answer gives how the key stands, worked out when asked: whether it is working, ended or revoked, the permissions it holds now, whether it has outlived its maker, and whether it reads personal data. The list of keys can be kept to the last two, and the list of webhook subscriptions to those that carry personal data, which is what the report of PRM-8 lists | API-22, PRM-8 |
| R131 | A key's end is set when the key is made and is not changed afterwards. A key that needs another end is a new key | API-22 |
| R132 | Who has a shell on the server is kept as a setting, a list of people. The report of PRM-8 shows every holder of the system admin role with that mark, and anyone listed who no longer holds the role | OPS-31, PRM-8 |
| R133 | A setting can be put back to its default by an operation of its own, which removes the stored value and asks for a fresh proof each time. The setting is then a secret only where its declaration makes it one | OPS-16, SEC-59 |
| R134 | A wrong password given on a sign-in page counts a security event of a kind of its own, counted by the address it came from | SEC-28 |
| R135 | A key's calls on a day are set against its own recent days. A day of more than a set number of times that norm, a setting that starts at ten, counts one security event for the key and the day. A key with less than a week of history is not judged, a norm of less than one call a day is taken as one, and a key that goes silent is left to the quiet check | SEC-28, PRM-12 |
| R136 | An address that a key has not called from for a set time, a setting that starts at 90 days, is forgotten. A call from it afterwards counts as a call from a new address | SEC-28, AUD-1 |
| R137 | A provider is given a log of its own and a working memory of its own, kept in the cache under the provider's record and written outside any transaction. The email provider is given a small contract that builds a mailer, and never Laravel's mail manager | SEC-25, AUD-1 |
| R138 | The id of a chat account that the import brings is tied as a tie made by the import. Which chat transport the ids belong to is a setting for each source. A tie made by hand or by a match is kept, an id that another person holds is listed as a difference and not tied, and nothing is tied for a person who signs in here. Narrowed by R206: an id the import brings wins over a tie made by a match | SLK-2, MIG-2 |
| R139 | The import keeps a household in step with its bundle. A person who joins or leaves the bundle joins or leaves the household, a leaver's place closed with its last day. A new coordinator becomes the payer, and the household's membership takes its dates from that person's record. A bundle with no coordinator, or with two, is listed as not placed. Where nobody is left in a bundle, everyone leaves the household but its payer, who is listed | MIG-2, MEM-2 |
| R140 | A correction of a paid period is a record of its own. It only shortens the period, a period can be corrected more than once, and the latest correction stands | MEM-6 |
| R141 | A link that sets a password, for a person who has a second factor, changes nothing until that factor has been given in the same browser for that link. A sign-in link is used up at the press, as the first factor | SEC-20, SEC-2 |
| R142 | The hook `provider.changed` marks a provider first recorded, a change of its state and a change of its settings. It carries the provider's id, its capability, its state, whether it is installed and whether its keys changed, and no value of a setting. The board is told only where the keys changed | Section 6.3, INT-6, SEC-59 |
| R143 | The hook `webhookSubscription.changed` marks an outgoing webhook subscription added or changed. It carries whether it was added, whether it carries personal data and whether personal data now goes to an address it did not go to before, with the names of the changed fields. The board is told in that last case | Section 6.3, INT-8, SEC-59 |
| R144 | Security events reach a person through a queue of their own, worked by system admins. An item is a count of one kind of event that reached that kind's number, a setting, within one window. A key that calls from a new address is an item at once. An item leaves by age, a setting that starts at 72 hours, and the queue can post each new item | SEC-28, QUE-2, QUE-3 |
| R145 | An error's alert is posted at once to a shared place at a message transport, both named by settings, from the web, worker and scheduler processes. While the settings are empty no alert is sent | LOG-5, `codingStandards.md` |
| R146 | Until the setting that names the transport for email is set, the first transport in use that carries email sends it | INT-13 |
| R147 | The address of the frontend that a link in a message opens is a setting. While it is empty a message carries no link. A queue's post ends with a link to that queue's page | SLK-8, QUE-4 |
| R148 | The health address says that the server is failing when the database does not answer, when the scheduler has started no run for longer than a set time, or when a due job has waited longer than a set time with no worker taking it. Both times are settings that start at five minutes. A scheduler that has never run says nothing. The answer does not say what failed, and the log does | OPS-4, OPS-10 |
| R149 | The id that a frontend gives its own request is kept as a field of the server's log, taken only from a frontend's key | LOG-2 |
| R150 | A provider is not switched off while incoming calls for it wait, while chat accounts are tied at it, while backups go to it, or while an import run from it is under way. Completed by R213 | INT-15 |
| R151 | A developer's machine runs on fake providers. A provider that reaches an outside system cannot be switched on there. A message transport made for development writes each message to a folder as a file, and is listed on a developer's machine only | OPS-6, INT-5 |
| R152 | The four hooks about a person carry ids and the names of the fields that changed, and no personal value, for every subscriber alike. `person.merged` also names the merged record and the change of sign-in address the merge made | Section 6.3, INT-8 |
| R153 | Ending an assigned membership early is one operation. It takes the reason and, where wanted, the last day, not later than the end the membership has and not earlier than the day before. With no day it ends at once. An end at once is announced in the change that makes it, a later one by the daily job. A membership that no admin assigned is refused, and so is one the import source is in charge of. It asks for a recent proof | MEM-11, SEC-59 |
| R154 | The security contact is a setting, an email address or an `https` address. The server publishes it at `/.well-known/security.txt`, and publishes nothing there while the setting is empty | SEC-31 |
| R155 | `mh lint` also checks the pinned dependencies of both apps and of the browser tests for known vulnerabilities, from their committed lock files, as `mh lint dependencies`. An advisory the project has accepted is kept in one place in the code with its reason, and does not fail the check | SEC-27, `codingStandards.md` |
| R156 | A new server command, to be confirmed by the project lead: `mh db disk-probe` prints the statements by which a database superuser installs the disk probe and lets the server's account use it. It writes nothing itself | OPS-11, `codingStandards.md` |
| R157 | In production `mh update` is made for a named person, with `--for`, since its first step is a backup, and it stops if the backup fails. Each update leaves one line on the host with the version it left | OPS-5, OPS-31, `codingStandards.md` |
| R158 | Replacing the master key encrypts again every store of encrypted values, the values the audit trail keeps apart and the kept answers of idempotent calls among them. The retired key leaves the environment only when the one-off script reports nothing left under it | SEC-64, `workflows.md` W-115 |
| R159 | In the audit trail, the before and after of a sensitive field are shown only for a field declared as one of a person's fields. A contact point asks for the class of contact details and the class of how a person signs in together. Every other sensitive field's values are shown to nobody. Narrowed by R210 for a contact point | AUD-7 |
| R160 | Production as built adds three choices to R110. The host runs `mh` on a PHP of its own, which needs no database driver and hands every command to the server's container. Composer is a tool service of its own and is in no service that runs. The server's four services share one storage volume and run as the account that owns the checkout, which is mounted into them read-only | OPS-19, `codingStandards.md` |
| R161 | A charge is ordered in the operation's own transaction and carried out afterwards by a worker, and the operation answers that it is pending. A refund and the removal of a saved method go the same way. Beginning a checkout is the one call to a provider made inside an operation. Asked of the project lead (question 71) | PAY-16, P8, section 5.5 |
| R162 | Every charge and refund carries the system's own id as the provider's reference, and a charge can be read at the provider by it. A charge that was sent and whose answer is not known is never recorded as failed and never tried again as a new charge: it is settled by reading it, or by repeating the same call with the same key | Section 8.2, PAY-16 |
| R163 | What follows a payment cannot refuse it. Whatever could refuse is checked and reserved when the charge is ordered. A payment received is never rolled back: where what follows still fails, the payment stands and the payer holds a credit for the treasurer's role to decide on | PAY-24 |
| R164 | A refund moves no paid-through day by itself. Where the membership should also stop, ending it is a second act. Asked of the project lead (question 72) | PAY-10 |
| R165 | A join that is paid makes a new record every time, and the form never looks an address up. Where the address is on file the pair is flagged for the membership role to merge, and an address that is another record's sign-in address is told. Asked of the project lead (question 73) | MEM-4, SEC-16 |
| R166 | Adding a person to a Family plan, or taking one off, moves no money and is not a proration, because a plan has one price whatever the number of people on it | PAY-43, MEM-3 |
| R167 | A page's body is plain text with a fixed set of marks, which the frontend draws as markup of its own. No page carries markup that a person wrote | CNT-1, SEC-19 |
| R168 | A page is not a person's record. A person without the right to one is refused with the audience it is for, and not answered as not found | CNT-2, SEC-10 |
| R169 | The agreement records, their versions, signing and what makes a person current are built in phase 2, as scaffolding for joining. The waivers that events ask for, check-in, paper, the reports and the notice of a signature running out stay phase 3 | Section 18, MEM-4 |
| R170 | A hand-over's photo of an ID and its registration for tonight's event arrive with phase 3. Of the three texts the system sends, phase 2 declares the one about a payment problem and phase 3 the other two | ADM-10, MSG-9, section 18 |
| R171 | A recurring donation is charged on its own day, the day it was first given. Where that is the payer's billing day it joins the one charge | PAY-18, PAY-33 |
| R172 | The recovery queue shows whether the case's link was opened. Nothing tracks whether a message was read | PAY-26 |
| R173 | A member who was asked to save a payment method and has not is an item of the queue for failed payments. A join that waits for approval and a chat invitation to make by hand are notices to a role, and not queues | QUE-3, PAY-49 |
| R174 | A personal token moves no money: its scope includes no operation that orders a charge, pays an invoice, takes a paid service or changes a plan | API-18 |
| R175 | Fresh proofs for phase 2's operations. Each time: switching a membership's biller, adopting saved methods, recording saved methods handed over, paying out a credit. Recent: adjusting an invoice. None: pausing public checkout, a one-step response | SEC-59 |
| R176 | What is charged, owed and paid has a visibility class of its own, seen by the person, the payer and the adults on the account, and with the permission to view accounts, and never by a person under 18 on the account | SEC-10 |
| R177 | One more ability a payment provider can declare: ending a subscription that the provider runs itself. Whether PayPal allows it is to confirm | Section 8.2, PAY-59 |
| R178 | A member who is asked to save a payment method with nothing owed is led to the portal's sign-in, and is sent no link that saves one. Asked of the project lead (question 76) | PAY-49, SEC-32, `workflows.md` W-73 |
| R179 | A checkout page also runs one small script of the project's own for the payment provider in use, which ships in the provider's folder and is served from the frontend's own host name. Asked of the project lead (question 77) | SEC-19 |
| R180 | A proof that names an amount is given for an order that holds the amount. So a refund, and the payout of a credit, are each two calls, and the proof is given for the one that confirms | SEC-59, PAY-10 |
| R181 | The signed-in member's class and the admin class count a limit by target too, where an operation declares one. A declared target is never passed over in silence | SEC-7 |
| R182 | An invoice that is raised and not charged at once is told to its payer when it is raised | PAY-13, MSG-2 |
| R183 | A failure of the kind "the payer must act" is not retried, and the member is told at once. One of the kind "provider fault" is retried as "try again later" is | PAY-21 |
| R184 | What moves a legacy subscriber is the member's own act, made with a saved method on file. Nothing moves them by itself, and no admin moves them | PAY-59 |
| R185 | A mailing list's final import is marked by an admin taking the list into this system's charge. No blast is sent to it from here before that | MIG-25, MSG-4 |
| R186 | The billing day is counted from the payer's first paid membership term here. For a membership the source bills none is kept: it is read from the mirror as the day after the paid-through day, and the step that switches the membership writes it from that same day | PAY-33, MIG-14 |
| R187 | A reduced charge on an assigned membership is not built for launch. An assigned membership is one without charge. Asked of the project lead (question 78) | MEM-11 |
| R188 | An agreement holds a membership at pending only until each agreement required on the day its cover began has been signed once. A signature that later stops counting leaves the member not current and still in good standing | MEM-6 |
| R189 | Four more permissions are for a person only: searching the member directory, paying out a credit, changing the tax table and managing the switch of a membership's biller | PRM-14 |
| R190 | The contract's catalogue of permission keys carries two more marks: held by being in good standing, and may be limited to one record | API-10 |
| R191 | A link's secret travels in the query string of its address and never in the path, the one-click unsubscribe's included | SEC-32, MSG-5 |
| R192 | A checkout that the public starts is read and completed with a secret of its own, shown once. The checkout's id is no credential | PAY-24, SEC-12 |
| R193 | A payment company's report that matches no charge yet is kept, in the system's own terms, and answered as processed. It is never refused | INT-16 |
| R194 | Calls to a payment company are kept apart on the job queue and have a worker of their own, as deliveries to outgoing webhooks have | Section 5.5, PAY-16 |
| R195 | An offer of a freed unit lasts a set time, a setting, and then passes to the next person waiting | SVC-10 |
| R196 | The installed portal's icon is the project's own, one that names no organization, until a setting can hold a file | POR-2 |
| R197 | An admin ending a membership on a named day is one operation, the one phase 1 builds for an assigned membership, under the permission that assigns one. Phase 2 builds no second one and lets it end a paid membership too | MEM-9, MEM-11 |
| R198 | The challenge in front of the public forms is the one offered by the company whose filtering front the public comes through, as a provider like any other. Asked of the project lead (question 74) | SEC-15 |
| R199 | The working tables that phase 2 adds: claims that something was announced, the counts of checkout attempts, a report's kept result, a billing run's rows, a join not yet paid, a blast's recipients, the marks of a read-in and of a channel's last check, the rows of shadow billing and of the legacy listener's shadow, and a report that matched no charge yet. Asked of the project lead (question 75) | AUD-1 |
| R200 | The copy of a person's data and the deletion of their details are built once every kind of record exists, after phase 4, and the deletion after question 37 has said what is kept. Replaces R121 | SEC-5, section 18 |
| R201 | A new password uses up every unused link of the person but one. The link that undoes a changed sign-in address stays, because whoever moved the address changes the password first. The undo, when used, uses up every other link and ends every session. Narrows R94 | SEC-20, MEM-21 |
| R202 | Nothing makes a request wait inside the server. A wrong password is slowed as a wrong second factor is: after the free guesses for one address, an answer for that address is refused unchecked, with the time left, until a short wait is over. The wait grows with each further wrong guess up to a longest wait, a setting that starts at thirty seconds. A browser the person has signed in from before is not held to it, and a sign-in by an emailed link never is. The refusal is the same for an address on file and one that is not | SEC-20, SEC-63 |
| R203 | The token address checks the credential before any check of the browser's address. It is counted under a count of its own, apart from the sign-in pages, and a call is taken back off it when tokens are issued. An address over the pages' count still exchanges and renews. Narrows R109 | API-14, API-17 |
| R204 | The door for incoming webhooks proves first. A proven call is stored and answered as usual whatever the count for its sending address. An unproven call from an address over the number is answered as over the limit and leaves no row | OPS-13, SEC-26 |
| R205 | A stored incoming call carries the sender's own id for it where the provider reads one, unique for that provider. A second arrival of the same call is answered as taken and is neither stored nor worked again | INT-9 |
| R206 | A chat account is matched by email when a person gains or changes a sign-in address, and by a daily job for people with an email address and no chat account, a bounded number each run. A person who signs in here is matched like anyone else, and an id the import brings wins over a match. Narrows R138 | SLK-2 |
| R207 | A household's membership belongs to the household. A person's standing through it is read from their place in the household on the day asked, the payer's included. A payer who leaves loses standing through it from their last day, and the membership stays with the household and its new payer | MEM-2, MEM-6 |
| R208 | The import keys a source's membership record by the source's own id for it where there is one, and otherwise by the contact and the level together. A member who changes level at the source is a new record there, and the old link's membership ends on the day the source says | MIG-2 |
| R209 | A process's log goes to standard error, in both apps and in every kind of process, a job that the scheduler starts in the background included. Standard output is a command's answer and nothing else. A line's level is in the line, and is not the journal's priority | LOG-7, `codingStandards.md` |
| R210 | In the audit trail the before and after of a contact point are read with the class of contact details, and with the class of how a person signs in as well only where the point was the person's sign-in address at that entry. Narrows R159 | AUD-7 |
| R211 | A starting role that the system sends notices to, the board's, cannot be retired, though its holdings may all end. A notice for the board goes to every holder but the person who did the act, then to every other system admin. Where that still leaves nobody, an alert names the act by the notification's key and the hook's id | NTF-5, PRM-3 |
| R212 | A chat account is tied at a transport that is off only while that transport has never been in use, which is read from a recorded fact. A transport that was in use and is now off refuses a tie, as one being wound down does | SLK-2 |
| R213 | One rule says which change of a provider's state asks which check: whether it fits, for a state that takes on new work; what depends on it by a setting, for any state that takes on none; waiting calls and ties, for off. A provider that does not fit can always be changed, and an admin can give up a failed incoming call by an operation that marks it refused. Completes R150 | INT-15, OPS-13 |
| R214 | The one-off script that encrypts secrets again is given the version of the master key the environment now carries. It refuses to run in a process that is on another version, and it says that a retired key can leave only when it holds one and finds nothing left under it | SEC-64, `workflows.md` W-115, `codingStandards.md` |
| R215 | Every one-off script finds the person it is run for before it runs, dry or not, and refuses one who is not on file or whose record was merged into another | OPS-15, `codingStandards.md` |
| R216 | A count of security events has a stored id of its own, and the security events queue names its item by it. A take or a note on an item then outlives a replacement of the master key | SEC-28, AUD-1 |
| R217 | The guard against repeated alerts is shared by every process. One fault is posted once in a set time, a setting that starts at fifteen minutes and is never less than a minute, and no more than ten alerts are posted in one minute. In production an error logged while no place for alerts is set is said once in that time | LOG-5, `codingStandards.md` |
| R218 | A wrong password is also counted as a security event of a second kind, for the sign-in address it was typed for, by a fingerprint of that address. A refusal for one record counts as a permission refusal. A kind's number is from 1 to 1,000, and a key's two kinds are always 1 | SEC-28 |
| R219 | The hook `webhookSubscription.changed` also marks a subscription removed, and carries whether it was | Section 6.3 |
| R220 | A provider's answer says whether the registry hands it out, and why not. A provider in use that is handed to nothing is logged as an error, and a new server command, `mh providers waiting`, lists each one with the reason and fails while there is one | INT-12, `codingStandards.md` |
| R221 | A provider's manifest can declare it local, which says it reaches nothing beyond the machine. On a developer's machine the registry holds back every provider that is neither made for development nor declared local with no way out named | OPS-6 |
| R222 | An end of an assigned membership only moves earlier. A later day, and any day for a membership that has ended, is refused by rule with the code `endOnlyEarlier`. An end at once that is sent again is answered with the membership as it stands | MEM-11 |
| R223 | `mh client add`, asked to make the frontend's key, also registers the address the frontend's fresh proof comes back to beside each return address given. Where the name is already a client's or a working frontend's key's, it asks on a terminal and refuses off one | API-17, `codingStandards.md` |
| R224 | The link that confirms a typed message address is a link of a kind of its own, sent by the sign-in pages when a record is made with a typed address or the address is changed to one. It lives a set time, a setting that starts at seven days, and a press on its page confirms the address in any browser. An address the import brought is stored as confirmed | SEC-14, SEC-32 |
| R225 | The wait after wrong passwords, as built: five guesses in fifteen minutes cost nothing, a setting; the wait starts at two seconds and doubles to the longest wait; and a browser that has signed in before as the person is counted by its own session at the pages | SEC-20 |
| R226 | The address where a second factor is given again takes `client`, `returnAddress` and a `state` of 16 to 256 characters in its query. A browser not signed in at the pages goes back with the `state` and the error `signInNeeded`. A client not registered, an address not registered exactly, or any other value in the query is answered with the page that says a link does not work | SEC-21, API-13 |
| R227 | A person who holds a role and has no second factor is led to set one up straight after signing in, before the browser goes back to the client | SEC-2 |
| R228 | The tests of two requests sent at once are a group of their own, `races`, which the default run leaves out and which is run by naming it | `codingStandards.md` |
| R229 | Linking a source's record that an import could not place to a person is one operation, under the permission that runs an import, with a fresh proof each time. It is refused while a run is under way | MIG-3, SEC-59 |
| R230 | The daily match of chat accounts asks about a set number of people each run, a setting that starts at 200, the newest first and in turn from where the last run stopped. Only an address known to be the person's is asked about | SLK-2 |
| R231 | A key's volume is judged for every whole day of the seven before today, so a missed run is caught up. Its norm is its calls on the days that had a call. The purge of its daily counts keeps the newest row of each address and its first counted day, and never less than the days looked back and seven more | SEC-28, AUD-1 |
| R232 | A scheduled job's run that failed is shown in the system faults queue as the error line it logged, and leaves by age | QUE-2 |
| R233 | The reference frontend lists every queue and gives each a settings screen, where an admin with the permission sets the roles that work it and whether and where it posts | QUE-3, QUE-4 |
| R234 | The reference frontend shows the age bands on a page beside the permissions, read only. The lines are changed as a setting, and a band's default line comes with devices, areas and courses | PRM-9, AGE-2 |
| R235 | The public answer that gives the organization's details gives the security contact, and a frontend publishes the contact's file at the standard address on its own host name | SEC-31 |
| R236 | A page of the audit trail that shows a person's sensitive values to a caller who reaches them by a role or a key is recorded as that person's record opened | AUD-2, AUD-7 |
| R237 | A person who joins a household that already exists, through the import, starts on the day of the run that finds them there, unless the source gives a day | MIG-2 |

## 20. Open questions

Most have a recommendation. An answered question becomes a decision in section 19 and keeps its number here, so references to question numbers never shift.

The work now is the back end (D76), so each open question carries a mark saying whether the back end waits on it:

| Mark | Meaning |
|---|---|
| **Back end** | The answer shapes how the back end is built. These are asked first. Twelve are open: questions 67 to 78 |
| **Setting** | The back end allows every answer, and the choice is made later: by an admin configuring the system, or by whoever designs the front end. Not asked now |
| **Migration** | Needed before or during the move off Wild Apricot, not to design the back end |
| **Project** | About the project itself: who, where, what it is called |

**About the project**

1. **One hackerspace, or a product any hackerspace can install?** Answered (D24): Tampa Hackerspace alone, with nothing about it hard-coded.
2. **Which Wild Apricot features are in use today?** Answered (D27, D52): nearly every one, so every row of the checklist in `overview.md` appendix A is treated as in use (MIG-1). Still worth listing: anything outside Wild Apricot that reads from it through its API.
3. (**Project**) **What are the three worst problems with Wild Apricot today?** Answered in part (D151): membership and billing matter most and are built first, and access is the last of the launch features. Still worth knowing, to order the work inside each phase: the worst problems as the people who do the work see them.
4. (**Project**) **How big?** Members, people on record, doors and devices to control, people who will act as admins.
5. (**Project**) **Who builds it, who runs it, and on what budget?** Volunteers, a contractor, hosting costs.
6. **Is the code open source?** Answered (D181, D184): yes, under version 3 of the GNU Affero General Public License or any later version. The license's text is the file `LICENSE` at the root of the repository. Who holds the copyright is decided later. Every page of the reference frontend links to the source (POR-17).
7. **What is the system called?** Answered (D143): MakerHome. Its command line tool is `mh` and its settings begin `MH_` (`codingStandards.md`).

**Membership and money**

8. (**Setting**) **Plans.** Confirm the list in section 2.1 (Regular, Family, Supporting; monthly and yearly) and what each includes. Is the order tour, paperwork, payment, orientation fixed? Is there a minimum age?
9. (**Setting**) **When are members charged, and how is a plan change settled?** Answered (D47, D78): on the anniversary of sign-up, with a plan change prorated (section 8.6). Left as a setting: whether a move to a cheaper plan takes effect at once, leaving a credit, or at the next billing day. It starts as the next billing day.
10. **Failed payments.** Answered (D63): two retries, a 14-day grace period and a personal follow-up (section 8.4).
11. **Payment accounts.** Answered (D25, D88, D89): AffiniPay in the hackerspace's own account, PayPal for legacy subscriptions (section 8.8) and Square as the third provider (section 8.9). To confirm with PayPal, which is a fact to find and not a decision: whether its account can charge a saved method without the payer present, and whether it can cancel a member's subscription for them (PAY-59).
12. **Who owns the renewal schedule?** Answered (D77): the member system (PAY-6).
13. (**Migration**) **Can the saved cards be used?** Answered in principle (D25, D26): they must stay usable, which is proven by the stages in section 16.1, not assumed.
14. (**Setting**) **Extra services.** Answered in part (D75): an extra is billed on the membership's billing day and keeps its own term (PAY-33). Still to answer: which extra services exist besides totes and pallets, and how many units of each? For a member who pays by the year, is a tote offered by the year by default, with monthly as a choice? What happens to a tote or pallet when its service expires, and after how long? *Recommend:* yearly by default for a yearly member, to avoid twelve small charges; a 14-day grace period; admins told at expiry.
15. **Donations and tax.** Answered (D91, D95): the member system takes donations itself at launch (PAY-18) and works sales tax out itself (section 8.10). What is taxed is question 56.
16. **Which accounting package** receives the export? Answered (D93): QuickBooks Online, after a plain file export at launch (PAY-15).
17. **Voting.** Answered (D32): the system produces the voting roll. Running the vote is kept in section 22 and is not planned.

**Access**

18. **What controls doors today?** Answered (D45, D49): the card system, which will ask the member system's API for a yes or no and reach nothing else (ACC-21). Facts to find before that is built, since ACC-21 waits on them: the type of card in use and the length of its number, and where the card system would keep its key. Known: the card system follows membership status in Wild Apricot automatically (section 2.1, MIG-42). Also useful to know when it is connected: what the card system is, who looks after it, and whether anything on a machine is controlled today.
19. (**Project**) **What will new readers be?** *Recommend:* the example in section 10.7. The first one is a Raspberry Pi with a 2D scanner module at the laser cutter, since it is the easiest to build and to change. A microcontroller version follows for the rest once the first is proven.
20. **Where does the server live, and what must still work when the internet is down?** Answered (D84): inside the building, so doors, readers and check-in work without the internet (OPS-1). How the public reaches the public pages is answered under question 53.
21. **Do today's access cards keep working?** Answered (D45, D46): yes, beside the badge (ACC-21, ACC-22).
22. **Device sessions.** Answered (D79): each device is set to one of two ways, on only or on and off (ACC-9). Billing for time is not planned (section 22.3).
23. **Does a nonmember in a class get into the room or onto the device during the class?** Answered (D80): two ways, both supported: the instructor's badge, or the pass in the registration's confirmation (section 11.7).

**Certifications and classes**

24. (**Setting**) **Certifications.** Who may grant one by hand? Which expire, after how long? Does an expired first certification switch off the one built on it? How long before it runs out can a certification be renewed, and how long after? Should regular use of a device count as a refresher? Does the online course site stay? *Recommend:* renewal opens 60 days before and stays possible for 90 days after, then the full course again; instructors and shop stewards grant for their own shop; expiry set per certification; an expired prerequisite does not switch off what was built on it; use does not renew at launch; the online course site stays and reports passes.
25. (**Setting**) **Class requests and teachers.** Can nonmembers ask for a class or only members? How does a person become approved to teach a course? Are instructors paid a share of class fees? *Recommend:* anyone can ask; admins grant the instructor certification; what instructors are owed is recorded here and paid outside.
26. (**Setting**) **No-shows.** Is a fee issued automatically, or only after a board member confirms each one? *Recommend:* the system records the no-show and prepares the notice; a board member confirms with one press for the first while, then it becomes automatic.
27. (**Setting**) **Class money.** The standard refund policy, and what happens when too few sign up.
28. **Meetup and other listings.** Answered (D97): events are posted to Meetup, a Slack channel, a Google calendar and social media at launch (EVT-38). The Meetup group is on the standard plan, which gives no API access, so the Meetup listing is posted by hand (section 11.3). Fact still to find: which social networks the hackerspace posts to.
29. **Age limits.** Answered (D42, D72, D73): lines at 16 and at 18, and what each band may do is set on each device, area and class (section 7.4).
30. (**Setting**) **The liability waiver.** Answered in part (D70): signed on screen, and a signature never expires because the wording changed (AGR-3). Still to answer: where are the signed ones kept today? Which events do not need one? How long must signed waivers be kept after a person leaves? *Recommend:* forms on paper today are scanned in.
31. **The identity check.** Answered (D31, D114): what is kept is an admin setting, either a record that the ID was checked or the image itself, encrypted (MEM-18).

**Sign-in, messages and privacy**

32. **Sign-in.** Answered (D100, D110, D117, D121, D123, D124): people sign in to the member system only, and sign-in for the hackerspace's other tools is a future feature (section 5.6). How people sign in here is answered too (section 5.3): email with a password or an emailed one-time link at launch, on the server's own sign-in pages; a second factor for every admin, which a member may also turn on; one sign-in address for each person; and signing in with a passkey in place of a password next.
33. **Slack.** Answered (D96): channels that follow the roll add and remove people automatically, the members' channel first (SLK-4). A fact still to find: which plan the workspace is on, since that decides what Slack's API allows (SLK-3, SLK-4). Which notifications go to which channel is set in the catalogue, not decided here (SLK-5, SLK-6).
34. **Text messages.** Answered (D94, D102): at launch the system texts for payment problems, waitlist offers and closures only, and an admin can send a blast by text to people who agreed. A fact still to find, in the first stage of the migration: which service sends texts today, and what it sends.
35. (**Setting**) **Mailing lists.** Which lists exist today and who may send to each?
36. (**Setting**) **Reports.** What do the board and the treasurer look at each month today? Those come first.
37. (**Setting**) **Privacy.** A member directory exists today (D27): is being listed each member's choice? How long is the access record kept? How long are identity documents kept after a person leaves? Where is the final archive of Wild Apricot kept, who may open it, and for how long? *Recommend:* directory by opt-in only; access record kept 12 months; identity documents deleted once the membership has ended and nothing is owed, unless an obligation says longer.

**Migration**

38. (**Migration**) **What history comes across?** How many years of payments and events? Where are certifications recorded today?
39. (**Migration**) **Cutover.** Answered in part (D151, D183): billing moves first, in groups, then events, then access. Whether the move goes in those stages or in one cutover is decided when the build is done, and the migration plan stands until then (section 18). Still to answer: is there a point in the year that matters, such as Wild Apricot's own renewal?

**Technical**

40. **Framework.** Answered (D161): Laravel, for both the server and the reference frontend, with a short list of libraries beside it (OPS-18). This replaces the first answer, which was no framework (D65). What the framework supplies, and which of the project lead's own ways of working are kept on top of it, is section 17.1.
41. **Database.** Answered (D62): PostgreSQL, from the start.
42. **Badge signature type.** Answered (D99): Ed25519 only. To check before launch, as a fact and not a decision: how many of the phones members carry are left out.

**Added later**

43. (**Migration**) **Who starts each renewal today?** In the AffiniPay dashboard, do members' renewals appear as recurring charges on a schedule, or only as separate charges against saved cards? If AffiniPay holds schedules, each one must be canceled as its member is switched (MIG-14). *Expect:* Wild Apricot starts each charge itself; confirm by looking.
44. **Which tools sign in through the member system first?** Not needed now (D100): the feature is future. For that day the recommendation stands: the wiki, then the online course site.
45. (**Setting**) **What is on the members-only pages today,** and roughly how many pages and files?
46. (**Migration**) **Who volunteers for the saved-card proof?** Two or three members on automatic renewal who agree to a test authorization and one charge that is refunded (MIG-10). *Recommend:* board members.
47. (**Setting**) **Waitlist offers.** How long does a person have to confirm a seat? After how many missed offers are they taken off the list? How close to the start does the offer go to everyone at once? *Recommend:* 24 hours to confirm; they stay on the list however many they miss; everyone at once inside the last 24 hours.
48. **Sign-on for outside services.** Answered (D37, D100): members do not sign in here with a Google account, and outside services signing in through the member system is a future feature (section 5.6). For that day: the wiki first, then the online course site, then Google accounts for the volunteers who have one.
49. **Existing members on the first day.** Answered (D39): nothing new is required of them (MIG-24).
50. (**Migration**) **Elections after Wild Apricot.** The vote is not part of the member system (D32). How will the board run an election once Wild Apricot is gone, and can shutdown be kept clear of an election?
51. **Technical: the sign-on library.** Answered (D100, D167): none is chosen for sign-on to other tools, which is a future feature. The three ways to build it are listed in section 5.6, and the library of the first now makes the member system's own tokens.
52. (**Setting**) **Admin levels.** Answered in part (D58): a level per area, not one ladder. Still to answer: which roles should exist on the first day, and what level each has in each area? *Recommend:* the starting table under PRM-3, corrected by the board.
53. **How do people outside the building reach the public pages, and later the API?** Answered (D87, D104, D120): through a Cloudflare tunnel from the first day (SEC-52 to SEC-58). The website and the API are both on the internet from the first day (SEC-37).
54. **Which Cloudflare offering carries the public traffic?** Answered (D120): the tunnel, and only the tunnel. To confirm before it is set up: what it costs on the plan the hackerspace would use, and what Cloudflare can read on it (SEC-56).
55. (**Migration**) **Legacy PayPal subscribers.** Are they asked to move to a saved card by a date, or left until they stop of their own accord? Is a rate from years ago honored? *Recommend:* invite them with no deadline, and honor what they pay, until few are left; then the board sets a date.
56. (**Setting**) **What is taxed.** For the treasurer's accountant, using the table in section 8.10: is a class's materials fee taxable, is the hackerspace registered to collect, and does anything else it charges need tax? *Recommend:* start with what Wild Apricot taxes today (MIG-40) and nothing else, and switch on class materials once the accountant confirms.
57. (**Project**) **Does the member system get a registered name of its own, and what are its host names?** Answered in part (D133, D138): there are two host names, one for the whole frontend and one for the server, which serves the API and the sign-in pages (SEC-19). The server's is never changed afterwards (API-13). Still to answer: what the two names are, and whether they sit under a registered name of the member system's own. A browser treats every host under one registered name as the same site, so a fault in the wiki or the public website could reach into the member system if they share a name with it. *Recommend:* a registered name of its own, apart from the wiki and the public website, chosen with the system's name (question 7).
58. **Who holds the keys?** Answered (D139): not a question for the design. Who holds each key and each outside account is the hackerspace's own operating procedure. The design requires only that each is held by roles and never by one person (OPS-30, OPS-32).
59. **Is a waiver signed at an unattended tablet good enough?** Answered (D140): yes. The record still says that it was signed at a tablet and who set the tablet up (ADM-7, AGR-2).
60. **Who gives a role that carries more than the giver holds?** Answered (D141): only a holder of the global admin permission gives roles, and can give any role (PRM-7).
61. **What more may a payer see of another adult on their account, and a guardian of a child?** Answered (D142, D186, D187): on a family account, any adult on it can view the entire account, a person under 18 on it sees less, and a child sees who their guardians are (PRM-15).
62. **What does the mirror hold while only phase 1 is built?** Answered (D179): the mirror grows with the phases. After phase 1 it holds people, households, plans and memberships, and each other kind of record is mirrored once its phase has built it (MIG-6). What that means for each step of the move is `migrationPlan.md`, stage 3.
63. **How are the backups, the tested restore and the off-server copy of the audit trail made, and which role answers for each?** Answered (D156, D180): the member system makes them itself, and for now sends them to a folder (OPS-3, OPS-34 to OPS-36, AUD-6). Who watches them and who holds the keys is the hackerspace's own operating procedure (D139).
64. **How is a queue given to a role?** Answered (D155): the roles that work a queue are data on the queue (QUE-3). A role stays as PRM-3 has it.
65. **Who enters the plans?** Answered (D175): the treasurer's role, and no other. It creates and changes plans, price included, and the membership role asks the treasurer (PRM-3). Entering the plans as they are today is the treasurer's step (`migrationPlan.md`, step 3.2).
66. **Is a sign-in given by hand enough while the mirror runs?** Answered (D178): yes. Claiming a record is built in phase 2. In phase 1 a system admin is given a first sign-in by the command line tool (OPS-31), and any other volunteer by someone with the permission, who checks a photo ID (MEM-21). No invitation feature is built (MIG-4).
67. (**Back end**) **Which volunteers see a person's contact details, how they sign in, and the reason for a suspension?** As first built, every role that can look a person up sees all of it. *Recommend:* three steps (R76, SEC-10). Every volunteer role finds a person by name. The roles that do everyday membership work also see contact details, the emergency contact, the guardians and how the person signs in. Only the roles that manage membership see what admins record for their own work, the reason for a suspension among it. The proposal is built meanwhile.
68. (**Back end**) **Does a key stop working when the volunteer who made it steps down or is suspended?** *Recommend:* only a key that carries a share of that volunteer's own powers (R71, PRM-12). A key given chosen permissions holds only what its maker still holds. A key with one fixed job, a frontend's, a reader's or the card system's, goes on working, and admins see it on a list to replace. The proposal is built meanwhile.
69. (**Back end**) **Does production run in containers under a compose file of its own, or directly on the host under unit files?** *Recommend:* containers, under a production compose file (R110, OPS-19). The images are pinned to exact versions and are the ones development runs every day, the command line tool already expects containers outside development, and the host then needs little installed: Docker, git, and PHP's command line program for `mh` alone (R160). One service account owns the checkout and runs them, and a named system admin runs `mh` through it under their own name. The proposal is built, in the folder `production/`, and has not yet been tried on a real host.
70. (**Back end**) **May the reference frontend's first integration key be made from the server's command line, as its client is?** *Recommend:* yes (R111, API-17). `mh client add` makes the key with the client and prints both once, for the named system admin. Without it a frontend on a new install can never make its first call, because a key is otherwise made only from the admin screens, and those are the frontend's. The proposal is built meanwhile.
71. (**Back end**) **Is a card charged by a background worker, and not while the member's request waits?** *Recommend:* yes (R161, PAY-16). The request records the order and answers "pending", a worker charges the card, and the page shows the result a moment later. A crash then cannot lose a charge or make a second one. A charge whose answer was lost stays marked as sent, and is settled by asking the payment company about it, never by charging again. If no: every operation that charges has to prove by itself that a retry cannot charge twice. The plan for phase 2 is drawn on the recommended answer, as it is for questions 72 to 78.
72. (**Back end**) **When dues are refunded, does the member's paid-through day move?** *Recommend:* no, not by itself (R164, PAY-10). A refund is money going back. Where the membership should also stop, the treasurer ends it as a second act.
73. (**Back end**) **Someone pays to join with an email address that is already on file. What happens?** *Recommend:* they become a new record and a member at once, and the membership role is told to merge the two (R165, MEM-4). The other way holds a paid membership until the address's owner confirms by email.
74. (**Back end**) **Which challenge service stands in front of the public forms?** *Recommend:* the one from the same company as the filtering front (R198, SEC-15). The guard is built either way, and only the provider waits.
75. (**Back end**) **Yes to the working tables that phase 2 adds?** Each addition to that list is a review point (D154). *Recommend:* yes (R199, AUD-1). They are claims that something was announced, counts, a kept report, a billing run's rows, an unpaid join that is purged by age, a blast's recipients, read-in marks, shadow billing's rows, and a payment company's report that matched no charge yet.
76. (**Back end**) **A member is asked to save a card when nothing is owed. Does the message carry a one-tap link, or lead to sign-in?** *Recommend:* sign-in (R178, PAY-49). A one-tap link would let whoever holds the message put their own card on a member's account. The one-tap link for a payment that failed stays as it is (PAY-24).
77. (**Back end**) **May a checkout page run a small script of the project's own for each payment company, served from the frontend's own address?** *Recommend:* yes (R179, SEC-19). The design allows one outside script on a checkout page, the payment company's. This second one ships with the server in the provider's folder, and is what keeps each frontend free of code for any one company. If no: each frontend carries code for each payment company.
78. (**Back end**) **Is a reduced charge on an assigned membership needed at launch?** A sponsored, scholarship or volunteer membership is assigned at no charge or a reduced one (MEM-11). As built, an assigned membership is one without charge, and nothing holds a reduced amount. *Recommend:* no (R187). Where a lower price is wanted meanwhile, a discount code takes an amount or a share off a membership (PAY-17).

## 21. Sources

Where the facts about the hackerspace and about outside systems came from. Anything not listed here is to confirm.

| Fact | Source |
|---|---|
| Plans and prices; the joining path; what membership includes | https://member.tampahackerspace.com/join-us and https://tampahackerspace.com/membership/ |
| Shop areas and equipment; storage prices | https://tampahackerspace.com/our-facilities/ |
| Nonmembers, kids, identification, family memberships, conduct | https://wiki.tampahackerspace.com/Member_Policies |
| Storage rules; totes included for supporting members, shop stewards and instructors | https://wiki.tampahackerspace.com/Member_Storage |
| The no-show policy | https://wiki.tampahackerspace.com/Class_No-Show |
| Text message terms | https://wiki.tampahackerspace.com/SMS_Terms_of_Use_%26_Privacy_Policy |
| Slack channels and how people join | https://wiki.tampahackerspace.com/Using_Slack |
| Closure procedure | https://wiki.tampahackerspace.com/Hurricane_Preparations |
| The board, elections and eligibility | https://wiki.tampahackerspace.com/Board_of_Directors |
| The laser cutter's class and online course | https://wiki.tampahackerspace.com/Tools:_Universal_PLS6.75_Laser_Cutter |
| Events are hosted on the membership site; Meetup promotes public ones | https://www.meetup.com/tampa-hackerspace/ and https://member.tampahackerspace.com/events |
| AffiniPay hosted fields keep card details off the merchant's server (SAQ A) | https://developers.affinipay.com/collect/create-payment-form-hosted-fields |
| AffiniPay's API supports recurring charges and changing the payment method on one | https://developers.affinipay.com/charge/recurring-charge |
| Card information is not stored in Wild Apricot; it is sent to AffiniPay | https://supportcenter.affinipay.com/en/articles/9458067-payment-processing-in-wild-apricot |
| AffiniPay's saved cards and its Card Vault, which requires a partner application | https://developers.8am.com/charge/charge-card-vault |
| Recurring charges the gateway runs on a schedule; canceling one; changing its payment method | https://developers.8am.com/charge/recurring-charge |
| A partner application's authorization on a merchant account can be revoked | https://developers.8am.com/connect/deauthorize-oauth |
| Test mode works only on test accounts; authorizing without capture; voids | https://developers.8am.com/reference/api |
| Failed scheduled payments are reported through events and webhooks | https://developers.8am.com/resources/notifications |
| The gateway's address, the key presented as the HTTP Basic user, the list addresses and paging used by the saved-card test | https://developers.8am.com/reference/api |
| Google accepts an outside sign-in provider configured with a client id, an issuer address and a client secret (from a search summary; to confirm on the page itself) | https://knowledge.workspace.google.com/admin/apps/setting-up-sso |
| The wiki software signs people in through an outside OpenID Connect provider with a maintained extension, and can take group membership from it (from a search summary) | https://www.mediawiki.org/wiki/Extension:OpenID_Connect and https://www.mediawiki.org/wiki/Extension:PluggableAuth |
| Slack offers sign-on through an outside provider only on its Business+ and Enterprise plans (from a search summary) | https://slack.com/help/articles/203772216-Single-sign-on |
| The PHP League's OAuth 2 server has no OpenID Connect of its own; separate packages add it (from a search summary) | https://packagist.org/packages/ronvanderheijden/openid-connect and https://packagist.org/packages/charithar/oauth2-openid-connect-server |
| SimpleSAMLphp's OpenID Connect module is built on the same library and documents how to run the conformance tests | https://simplesamlphp.org/docs/contrib_modules/oidc/1-oidc.html |
| Wild Apricot's API: address, limits on requests a minute | https://gethelp.wildapricot.com/en/articles/182 |
| Wild Apricot's API: how a key is exchanged for a token | https://gethelp.wildapricot.com/en/articles/484 |
| Wild Apricot's API: who can make a key, and the read-only setting | https://gethelp.wildapricot.com/en/articles/180 |
| Wild Apricot's API: the list of people, its filters and paging | https://gethelp.wildapricot.com/en/articles/502 and https://gethelp.wildapricot.com/en/articles/2911 |
| Wild Apricot's API: every address and field, including what a payment and a person's field carry | https://api.swaggerhub.com/apis/WildApricot/wild-apricot_public_api/9.6.1-oas3?resolved=true |
| Meetup's table of organizer plans lists API access under Pro and not under Standard; the API is a new version at a new address, and its guide shows creating an event as a draft and publishing it. Meetup+ is a separate subscription and is not listed with API access (to confirm what it includes) | https://help.meetup.com/hc/en-us/articles/28677808413197-Organizer-Subscription-prices-overview and https://www.meetup.com/api/general/ and https://www.meetup.com/api/guide/ |
| Cloudflare's tunnel connector dials out, so the building needs no public address and opens nothing inbound; it needs port 7844 allowed out, TCP and UDP | https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/ and https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/configure-tunnels/tunnel-with-firewall/ |
| Cloudflare tells the server the caller's address in the `CF-Connecting-IP` header | https://developers.cloudflare.com/fundamentals/reference/http-headers/ |
| Cloudflare's lower plans refuse a request body over 100 MB | https://developers.cloudflare.com/support/troubleshooting/http-status-codes/4xx-client-error/error-413/ |
| The certificate Cloudflare shares between all its accounts proves only that a request came from Cloudflare's network, not from one account; a program run at Cloudflare can set the headers that carry the caller's address on a request to an address that is not a Cloudflare customer's; the tunnel has neither fault | https://developers.cloudflare.com/ssl/origin-configuration/authenticated-origin-pull/ and https://developers.cloudflare.com/fundamentals/reference/http-headers/ and https://developers.cloudflare.com/fundamentals/security/protect-your-origin-server/ |
| Cloudflare stores files of common types by default, PDF, picture, CSV and office files among them, unless the answer says not to | https://developers.cloudflare.com/cache/concepts/default-cache-behavior/ |
| PayPal's notifications: how one is proven genuine, how long PayPal goes on resending, where the address is set and which address wins, the kinds of notification for subscriptions, what each field means, and that PayPal calls the method legacy | https://developer.paypal.com/api/nvp-soap/ipn/IPNIntro/ and https://developer.paypal.com/api/nvp-soap/ipn/IPNImplementation/ and https://developer.paypal.com/api/nvp-soap/ipn/IPNSetup/ and https://developer.paypal.com/api/nvp-soap/ipn/IPNandPDTVariables/ |
| Square's payment form gives the server a single-use token; a card can be saved on file with permission and charged later with no buyer present | https://developer.squareup.com/docs/web-payments/overview and https://developer.squareup.com/docs/cards-api/overview and https://developer.squareup.com/docs/payments-api/take-payments/card-payments |
| A Square seller can use its own account with its own access token; the sandbox is separate | https://developer.squareup.com/docs/build-basics/access-tokens |
| Payments taken at Square's register can be read through the same API | https://developer.squareup.com/docs/payments-api/retrieve-payments |
| Square's notifications are signed | https://developer.squareup.com/docs/webhooks/overview |
| Florida exempts dues, membership fees and admission charges imposed by a 501(c)(3) | https://www.leg.state.fl.us/statutes/index.cfm?App_mode=Display_Statute&URL=0200-0299/0212/Sections/0212.04.html and https://www.flrules.org/gateway/ruleNo.asp?id=12A-1.005 and https://floridarevenue.com/TaxLaw/Documents/24A-011.pdf |
| A Florida nonprofit's exemption certificate covers what it buys; to sell goods it registers and collects tax | https://floridarevenue.com/rules/pdf/DR-5_0725.pdf |
| Instruction is not a service Florida taxes (an advisement about painting classes) | https://floridarevenue.com/TaxLaw/Documents/14A-007.pdf |
| Florida's tax on renting commercial property is repealed, and self-storage is named as no longer taxed | https://floridarevenue.com/taxes/tips/Documents/TIP_25A01-04.pdf |
| Florida's state rate, and the county surtax for Hillsborough | Section 212.05 of the Florida Statutes, and the Department of Revenue's surtax table (form DR-15DSS) |
| Wild Apricot's taxes: up to two, at rates an admin types in, on membership, event, store and manual invoices and never on donations; its API gives the tax on each invoice line | https://gethelp.wildapricot.com/en/articles/44-taxes and the API specification above |
| AffiniPay's charge takes an amount and has no tax field; Square's payment call takes an amount; PayPal's takes the tax it is given | https://developers.8am.com/reference/api and https://developer.squareup.com/reference/square/payments-api/create-payment and https://developer.paypal.com/api/orders/v2/schema.json |
| Tax calculation is offered as a separate kind of service | https://docs.stripe.com/tax/custom and https://developers.taxjar.com/api/reference/ |
| Laravel 13 needs PHP 8.3 or later and supports PHP up to 8.5; each release gets security fixes for two years | https://laravel.com/docs/13.x/releases |
| Laravel's forgery check passes a request that the browser marks as coming from the same origin, asks any other for the session's secret, lets the same site pass only where it is set to, and is switched off under the framework's own test tools | https://laravel.com/docs/13.x/csrf |
| Laravel's queue can be kept in a database table, and a job put on it inside a transaction is not held back until the commit unless it is set to be | https://laravel.com/docs/13.x/queues |
| Laravel's sign-in package makes and checks authenticator-app codes with an established library, and requires Laravel's passkeys package, which is built on `web-auth/webauthn-lib` | https://packagist.org/packages/laravel/fortify and https://packagist.org/packages/laravel/passkeys |
| Laravel's OAuth 2 server is built on the PHP League's. It gives the authorization code flow with PKCE, signed tokens, refresh tokens that rotate, personal access tokens, scopes and hashed client secrets. It asks PKCE only of a client that has no secret, fixes a code's life at ten minutes, refuses a reused code or refresh token and does nothing more about it, and its documentation has no OpenID Connect. What it requires is listed on its package page | https://laravel.com/docs/13.x/passport and https://packagist.org/packages/laravel/passport, and the two packages' own repositories, https://github.com/laravel/passport and https://github.com/thephpleague/oauth2-server |
| The Tabler kit is open source under the MIT licence, is built on Bootstrap 5, and ships a built stylesheet and script, so it needs no build step. Its icons are a separate package under the same licence | https://github.com/tabler/tabler and https://www.npmjs.com/package/@tabler/core and https://www.npmjs.com/package/@tabler/icons |
| The GNU Affero General Public License asks that a changed copy offer its source, at no charge, to everyone who uses it over a network | The file `LICENSE` at the root of the repository, section 13 |

Not yet checked against a vendor's own documentation:

- PayPal charging a saved method without the payer present.
- Amazon SES sending limits and approval steps.
- What Slack's API allows on each plan.
- Browser versions that support Ed25519 signing.
- Phone browsers' storage-clearing behavior.
- What Cloudflare's tunnel costs on each plan, and exactly what Cloudflare can read on the offering chosen.
- Whether the address an existing PayPal subscription notifies can be changed, and whether the hackerspace's PayPal account can cancel a member's subscription.
- Whether Square's payment form keeps the lightest level of card-security obligations.
- Whether a class's materials fee is taxable in Florida, which no source read settles.
- Whether QuickBooks Online accepts a tax amount worked out elsewhere.
- NIST SP 800-63B's current figures for how long a sign-in may last and sit idle (R27).
- Where lists of known-breached passwords come from, and how they are kept current (SEC-20).
- The type of access card in use today and the length of its number (question 18).
- What Cloudflare logs of a request's address on the tunnel, and whether that can be switched off (LOG-1).
- Whether Amazon's notification service names the address of its signing certificate inside each message (SEC-26).
- How a publicly trusted certificate is renewed for a server that accepts nothing from the internet (SEC-57).
- Whether the machine chosen for the server can unlock an encrypted disk by itself at start (OPS-29).

Not documented anywhere that was read, and so to be proven (section 16.1):

- Whether saved methods created through Wild Apricot can be charged with the hackerspace's own AffiniPay credentials.
- Who starts each renewal.
- What revoking Wild Apricot's authorization does.

Wild Apricot's own pages on automatic renewals could not be read.

Not read on the hackerspace's side: the membership agreement and bylaws, the storage policy document, the release forms.

## 22. Future

Nothing in this section is planned, scheduled or counted in any phase. It is here only so that the architecture leaves room for it: if a choice made now would make one of these hard to add, that is worth knowing before the choice is made. A requirement here has an id only so that it can be referred to. Section 5.6, sign-in for the hackerspace's other tools, is future in the same sense (D100). It stays in the architecture chapter because that is where what it needs is kept open.

### 22.1 Board elections

The hackerspace votes for its board electronically today, in Wild Apricot (D27). The member system produces the voting roll from launch (MEM-17). Running the vote is not planned (D32), so once Wild Apricot is turned off an election is run by other means from that roll until this is built.

What an election would need:

- **VOT-1 An election** has the seats being filled, a nomination period, a voting period and the point at which its roll is taken.
- **VOT-2 Eligibility is derived** (MEM-17). Who may vote and who may stand are worked out from recorded standing at the moment the roll is taken, including any requirement of continuous good standing. Each member of a household votes for themselves.
- **VOT-3 Nominations.** A member is nominated, accepts, and adds a statement. Where there are no more candidates than seats, no ballot is needed and the result is declared.
- **VOT-4 One member, one ballot.** An eligible member votes once, signed in, in the portal.
- **VOT-5 The ballot is secret.** The system records that a member voted, and separately what was voted, with nothing that connects the two.
- **VOT-6 Told and reminded.** Eligible members are told when voting opens, and those who have not voted are reminded. Nobody is told how anyone voted.
- **VOT-7 Two tellers.** Results are released only after two named members who are not candidates each confirm the tally.
- **VOT-8 The record.** The roll, the turnout, the counts and both confirmations are kept.

What the architecture keeps open for it:

| An election needs | So the architecture must |
|---|---|
| The roll at a past moment | Work out standing for any past date. It does, from launch (P6, REP-2). |
| A vote stored with no link to the voter | Let the audit trail record that a person did something without recording what, for a declared kind of record. "Every write is audited" (P10) must not force the voter onto the ballot row. |
| A result that two people must confirm | Let a permission require two different people before an action takes effect. The same would suit a large refund. |
| Reminders to those who have not voted | Send to a computed list (MSG-3) without revealing anything else about its members. It does. |
| A ballot page for signed-in members | Nothing new: the portal and the API are enough. |

### 22.2 Equipment booking

A member reserving time on a machine ahead of using it (D54). Today a courtesy rule covers it: the laser is left free during a class and shortly before one.

What booking would need:

- **BKG-1 A device can be bookable,** with the length of a slot, how far ahead it can be booked, and how much time one person may hold.
- **BKG-2 Only someone who could use the device can book it.** The same access decision is asked, for the time of the booking.
- **BKG-3 A booking is honored at the reader.** During a booked slot the device starts for its holder. Whether anyone else is refused or only warned is a setting.
- **BKG-4 An unused booking is released** a set time after it starts, and bookings repeatedly left unused are handled like no-shows.
- **BKG-5 A class holds the devices it uses** for its time, ahead of any booking.

What the architecture keeps open for it:

| Booking needs | So the architecture must |
|---|---|
| To know whether a person could use a device at a future time | Let the access decision be asked about a moment other than now. It already takes a moment (ACC-1). |
| A device that is held for someone | Keep "free" and "in use" as things worked out from sessions, never a stored switch (P6), so bookings can join the sum. |
| The reader to treat the holder of a booking differently | Keep the access check as it is (API-11). A booking adds a reason to the answer, not a second call. |
| A calendar of a device's time | Refuse clashes for a room in a way that would serve a device too (EVT-25). |
| A consequence for bookings left unused | Keep the no-show policy as settings (EVT-21), so it can cover bookings. |

### 22.3 Billing by use

Charging a member for what they use, on top of dues (D56): time on the laser, filament on a 3D printer. The hackerspace does not charge this way today.

What billing by use would need:

- **USE-1 A device can have a rate:** an amount for each minute of a session, or for each unit of a material it consumes (a gram of filament).
- **USE-2 Use is measured, not typed in.** Time comes from the session, which is recorded from launch (ACC-9). A material comes from whatever ends the session reporting how much was used, or from a person entering a weight where nothing can measure it.
- **USE-3 A plan can include an allowance:** so many minutes or grams in each term, before any charge.
- **USE-4 Use is added to the account,** each line showing the device, the time and the amount, and is collected with the member's next charge (PAY-33). The member can see it building up in the portal.
- **USE-5 A member can be told, or stopped, at a limit** they or the hackerspace set.

What the architecture keeps open for it:

| Billing by use needs | So the architecture must |
|---|---|
| How long each person used a device | Record every session with its start and end. It does, from launch (ACC-9). |
| How much material a session used | Let the call that ends a session carry measurements (a name, a number, a unit) that are stored even though nothing reads them yet. |
| A charge that is neither dues nor a class | Let an invoice line be of any kind, with its own description (PAY-5, PAY-19). |
| A price that depends on the plan, and an allowance | Work prices out through `priceRule` (INT-10), never in the code that records the session. |
| One bill | Collect everything on an account in one charge (PAY-33). |

### 22.4 Other ideas

The ideas in `overview.md` appendix C are held under the same rule: not planned, and listed so that nothing built now rules them out.
