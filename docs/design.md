# MakerHome

The specification is moving to the files `README.md` names, one area at a time. A section whose text has moved holds one line saying where.

Companion documents: `overview.md` gives the plan in brief, with every feature and everything Wild Apricot does for the hackerspace now. `workflows.md` walks every workflow step by step. `migrationPlan.md` is the order of the move off Wild Apricot. `codingStandards.md` is how the code is written. `threatReview.md` is the written threat review: what is protected, from whom, how, and what is left (MIG-30).

## 1. Purpose

Tampa Hackerspace runs its membership on Wild Apricot and wants to stop. The member system replaces it completely and adds what Wild Apricot cannot do: decide, at a door or a machine, whether the person standing there may use it.

It does six jobs:

1. **Members.** Who they are, which plan they hold, whether they are in good standing, which liability waiver they signed and whether it is still current, and which extra services (storage, for one) they pay for. With the roll come the things that depend on it: the voting roll, the website directory and members-only pages.
2. **Payments.** Dues, service fees, class fees and donations, collected through outside payment companies. The system holds tokens and never card numbers. Failed payments are common, so getting a member to fix one and following through until it is fixed is designed as carefully as taking the payment.
3. **Certifications.** Which person is signed off on which tool, how they earned it, and when it expires.
4. **Access.** A small reader at a tool or a door sends a scanned credential and gets back yes or no.
5. **Events and classes.** A public calendar where members and nonmembers register and pay, promoted in Slack, on other calendars and on social media. Members can ask for a session of a class, and a session without a teacher can find one.
6. **Messages.** Notifications, mailing lists, email broadcasts and Slack, reaching each person on the channel that works for them.

Two requirements run across all six:

- **Every outside system is connected by a plugin** (P3). A payment company, a calendar, an email service, Slack or a door controller is reached through a piece of code that meets a published PHP interface.
- **It is secure from the first operation** (P12), because registration and payment are open to the public internet.

## 2. Scope

**Built for Tampa Hackerspace, and nothing in the code says so** (`reference/architecture.md`). One organization per install. Its name, branding, addresses, plans, policies and wording are settings or data, never code, so another organization could start its own instance by configuring it (OPS-9). The one exception is the sample set that a development site loads, which at this stage is styled after the hackerspace (OPS-38). The code is open source, under version 3 of the GNU Affero General Public License or any later version. The license's text is the file `LICENSE` at the root of the repository, unaltered.

**Open source, not open contribution.** The project takes no code from outside: the project lead writes the base. Bug reports, ideas, forks and plugins are welcome. A fork is a copy that someone else keeps and changes apart from the project. When the project opens to contributions, each one comes in under a contributor agreement, which is the signed terms on which a person's code is taken in. The agreement follows the Harmony Agreements, version 1.0 (section 21). The contributor keeps the copyright in their contribution, and gives the project a permanent license to use it as part of MakerHome. The project may license the contribution under any license, open source or commercial. In return, the project also licenses it under the license MakerHome is under on the day the contribution is given. Whoever takes over the project's rights must agree in writing to keep these terms.

**In scope:** the six jobs above; a server with a published API; a reference web frontend with public pages, a member portal that installs on a phone, and admin screens; a website directory; members-only pages; reporting; an import from Wild Apricot, including each member giving a card again; the specification of the access check a reader makes, and a reference reader.

**Out of scope:**
- Holding card numbers or bank details in any form.
- Double-entry accounting. The system keeps a ledger of what members owe and paid, and exports to an accounting package.
- A website builder. The public website stays where it is and links to or embeds the calendar. Members-only documents (section 12.1) are plain documents with an audience, nothing more.
- Reader hardware as a product. Any hardware that can make the access check works; the project supplies the API and one reference build.
- Hosting several organizations in one install (`reference/architecture.md`). A second organization means a second instance.
- Running board elections. The system produces the voting roll; the vote itself is kept in section 22, which exists only so the architecture leaves room for it.
- Signing members in to the wiki and the hackerspace's other services. It is a future feature, kept in section 5.6 so the architecture leaves room for it.

**Assumed until answered:** a few hundred members and a few thousand people on record; tens of readers; unpaid admins and one paid one (questions 4 and 5).

### 2.1 How the hackerspace runs today

Moved: `reference/hackerspaceToday.md`.

## 3. Principles

Moved: `reference/principles.md`.

## 4. Vocabulary

Moved: `reference/glossary.md`.

## 5. Architecture

### 5.1 Components

Moved: `reference/architecture.md`.

### 5.2 The API

Moved: `requirements/api.md`, `reference/architecture.md`.

### 5.3 Signing in and API credentials

Moved: `requirements/security.md`, `requirements/api.md`, `reference/identityAndSignIn.md`.

### 5.4 The reference frontend

Moved: `reference/architecture.md`.

### 5.5 Background work

Moved: `reference/architecture.md`.

### 5.6 Sign-in for the hackerspace's other services (*Future*)

Moved: `docs/futureIdeas.md` (SSO-1 to SSO-11), `requirements/api.md` (SSO-12 to SSO-20).

### 5.7 Building on the API

Moved: `requirements/api.md`, `reference/architecture.md`.

## 6. Integrations: plugins, hooks and rules

Moved: `requirements/integrations.md`, `reference/pluginsAndHooks.md`

## 7. People and memberships

Moved: `requirements/members.md`, `workflows/members.md`.

### 7.1 Agreements and the liability waiver

Moved: `requirements/members.md`, `workflows/members.md`.

### 7.2 Store items

Moved: `requirements/store.md`, `workflows/store.md`.

### 7.3 The website directory

Moved: `requirements/members.md`, `workflows/members.md`.

### 7.4 Age

Moved: `requirements/members.md`, `workflows/members.md`.

### 7.5 Referrals

Moved: `requirements/members.md`, `workflows/members.md`.

### 7.6 Violations

Moved: `requirements/members.md`, `workflows/members.md`.

## 8. Payments

Moved: `requirements/payments.md`, `reference/ledger.md`

## 9. Certifications

Moved: `requirements/certifications.md`, `workflows/certifications.md`.

## 10. Access to tools and areas

Moved: `requirements/access.md`, `reference/accessDecision.md`, `reference/hardware.md`, `workflows/access.md`.

## 11. Events and classes

Moved: `requirements/events.md`, `reference/programsAndSessions.md`, `workflows/events.md`.

## 12. The member portal

Moved: `requirements/portal.md`

### 12.1 Documents and files

Moved: `requirements/portal.md`

## 13. Admin screens

Moved: `requirements/admin.md`, `reference/permissions.md`, `workflows/admin.md`.

## 14. Messages, notifications and mailing lists

Moved: `requirements/messages.md`, `reference/messages.md`, `workflows/messages.md`.

## 15. Security, privacy and audit

Moved: `requirements/security.md`, `reference/identityAndSignIn.md`.

## 16. Leaving Wild Apricot

Moved: `requirements/migration.md`, `workflows/migration.md`.

## 17. Operating requirements

Moved: `requirements/operations.md`.

## 18. Phases

The phases say what belongs together and what the move off Wild Apricot waits for (D151). The launch features of phases 2, 3 and 4 are built side by side, and not one phase after another (D304): each is built when the files it touches are free, features that share files are built one after another, and nothing marked Next, Later or Future is built (section 22). Question 39 (cutover) may still change the detail. The mirror of Wild Apricot grows with the phases: what it holds after each is MIG-6. The order in which things move off Wild Apricot is `migrationPlan.md`, whose stages name the phase each depends on. This section says what each phase is. Whether a feature is built is the Built column of `overview.md` section 1, and is recorded nowhere else.

| Phase | Delivers | Wild Apricot |
|---|---|---|
| 0. Specification | These documents agreed; the interfaces drafted; AffiniPay's written answers on refunds received and the Wild Apricot inventory taken, with the PayPal fields confirmed (MIG-11, MIG-21, MIG-33) | In use |
| 1. Foundation | People, sign-in, roles, audit, rate limiting, the plugin registry, hooks, notifications by email and Slack, task lists, the admin shell, with search and filters on its lists. Plans, memberships, paid-through dates and status as records, filled by the Wild Apricot importer running as a mirror. The protections real data needs (MIG-30), with the backups, the restore test and the off-server copy of the audit trail among them (OPS-3, OPS-34 to OPS-36, AUD-6) | In use; mirrored |
| 2. Membership and billing | The portal, plans, joining, a payer's billing in one place, renewals, failed-payment recovery, extra services, the payment plugins, the listener for legacy PayPal subscriptions, sales at the register read in, donations, discount codes, referrals and free months, sales tax, mailing lists and broadcasts, texts, the website directory, members-only pages, the money reports. With the money reports and saved views for every list (ADM-1). With the portal's profile and the joining form, the file store, a person's photo and the hackerspace's own fields on a person (MEM-13). As scaffolding for joining, the agreement records and signing (MEM-4). The first real payments come after the independent security test (SEC-30). Members asked in person for a card, shadow billing, then switched in groups (section 16.1) | Billing moves, in groups. A member billed here is kept active in Wild Apricot at no charge while anything they use is still there (MIG-26) |
| 3. Events | Calendar, registration, nonmember checkout, agreements, check-in (teacher card, tablet, web page), certifications and the classes that grant them, no-shows, session requests and needs-a-teacher, instructors' time and pay, the areas that sessions are held in, closures, publishing out, the rest of the report catalogue | Events move here |
| 4. Access | Tools, areas, hardware of each type, the rotating badge and the portal's badge offline, the door readers in place asking the access check, access after orientation | Until this phase the access cards work through the card system exactly as they do today |
| 5. Shutdown | Redirects, archive, cancel | Gone |

Membership and billing come first because they matter most to the hackerspace (D151). Access is the last of the launch features: until then the access cards go on working through the card system exactly as they do today, so nothing changes at the doors while the money moves. The cost of this order is that billing moves while events and members-only pages are still in Wild Apricot, which MIG-26 covers.

The phases are built back to back, with no release to the public between them (D183). So a phase may lean on something a later phase builds: it builds the scaffolding, and the later phase completes it. Checking in to a session by a member's badge is one such case: check-in is phase 3 and the badge is phase 4. Whether the move off Wild Apricot then goes in stages or in one cutover is decided when the build is done.

Phase 2 leans on phase 3 in two places. Joining asks for signed agreements, so phase 2 builds the agreement records, their versions, signing and what makes a person current, and phase 3 completes them: the agreements that programs ask for, check-in, paper, the reports and the notice of a signature running out (section 7.1). Of the three texts the system sends, phase 2 declares the one about a payment problem and phase 3 the other two (MSG-9). A new member's access after orientation needs nothing built in phase 2: status is good at once, and the orientation certification comes with phases 3 and 4 (MEM-5).

A slice is a part of a phase that can be built and used before the rest. Phase 3's first slice is the ground of events, beside phase 2, so that the calendar on the landing page shows real sessions: categories, programs and sessions for admins, the public list of sessions and the page of one session. It keeps five types of record, each a row for a fact the design names, and no working table: categories, programs, a program's age lines, the categories a program names, and sessions (EVT-1, AUD-1). Three slices follow it, in this order. A member registers, paying with a saved method. A nonmember registers and pays, with a held seat, a price, a checkout and a confirmation, and a member pays by another card the same way, each as a purchase, with the two pages that the confirmation's links open (EVT-3, EVT-4, EVT-6, PAY-24). Then the waitlist (EVT-6, EVT-31). Instructors are in the rest of phase 3, and nothing is released to the public before it (EVT-11, D183). Who teaches a session is recorded, and a session of a class is published only with an instructor (EVT-18). A session is held in areas, and no list of rooms stands beside them (EVT-25). The screens of programs and sessions follow the look of section 5.4, with the sample set that gives a development site a year of sessions to show (OPS-38).

One slice of phase 4 is built now as well, for the reference reader, so that a reader on a bench scans a code, asks the real server and acts on a real answer. It builds the one decider asked about a person at a moment (ACC-1), the first steps of what it checks, with ten of the reasons (ACC-2, ACC-3), the access check with its full answer (ACC-8), the tool sessions on the server and in the reference reader (ACC-9), a record of each check (ACC-13), a read by which any integration key learns its own state, and what a key last said of itself (INT-14, API-22). All of it but the last two is scaffolding that phase 4 completes. The badge is built beside the slice (section 10.3), and what is built of each requirement is section 10's opening. The screens of tool sessions, cards, offline decisions, the hooks of the access row and the portal's part keep their place in phase 4, and until then the access cards work through the card system as they do today. For the reader's bench, the development site is published on the building's network (OPS-24), and its samples make a sample reader and sample people, one in each status (OPS-38).

A second slice of phase 4 is decided, and each part of it is landed as soon as it passes. It is built in this order. First, hardware: the record, the catalogue of types with the reader, setting hardware up with its key, revoking and retiring, the heartbeat with one state for a piece, what hardware shows, the Hardware page, and a key's allowed networks (HW-1 to HW-4, HW-6, HW-7, HW-9, ADM-16, SEC-60). A database change makes a reader of each working key that was given the access check, and keeps the key's text. Then tools and areas as records, with areas that nest, a steward's limit to their own area, hardware located at a tool or an area, and out of service (ACC-29, HW-5, ACC-12, PRM-5). Nobody passes an out-of-service mark until phase 4. Then hardware that is a browser and who is in the building (HW-13, HW-10, SEC-67), and then the wall display (HW-14). All of these are built. The check-in tablet and the entrance station come with check-in and with signing at the entrance (HW-11, HW-12, ADM-8, EVT-9), and both are built.

The deletion of a person's details waits for every type of record to exist, and so is built after phase 4 (SEC-5, R200).

Three things belong to no one phase and are built beside phase 2.

- **Search across the system** (ADM-13 to ADM-15). Its ground is the interface with its fake and its suite, the registry of what can be found, the listener point in the audit path (AUD-1), the core service that reaches a service of the system's own (SEC-65), and the permission to search. On that ground a search is answered and the copy is kept current, by the engine's code, which is the system's own, with the service's files. The groups are people, sessions and programs, then money, pages and the system's own records, and the box has its results page. An invoice or a payment is found by an identifier alone (ADM-14). A page for admins, Search, says how search stands and orders the copy rebuilt (ADM-15). Left for later: a service's units by number, registrations, certifications and tools, each with its own part.
- **Stepping through a list** (ADM-1) is one round: the shared pager's answer and the four reads on the server, and then the links and the one part of the kit on the lists of people and of memberships. Stepping through a search follows search's third round.
- **A person's activity as one list** (ADM-2) is built: the activity part itself, with its registry, its permissions and its operation, the nine types that come from what is built, and the Activity section of the person's page. The types of the later phases arrive with their parts.

Whether a feature is built is not recorded in this section. It is the Built column of `overview.md` section 1. What has been reviewed, what each review found and what is still open are `threatReview.md`: the money side in its section 21, and buying before there is an account in its section 22. Nothing has taken money: no real payment has been taken through any payment plugin, not at a real account and not in a sandbox, and the first real payments come after the independent security test (SEC-30). No real restore of stored files has been run on a host, and no whole import of a real account has been run. The check of what still stands at its stand-in lists what is left of phase 2, and the phase is not declared whole (SEC-12, `codingStandards.md`).

## 19. Decisions

### Decided

The rows left here are each one area's, to be written into its requirements by that area's package. Every other decision is written where it belongs: a choice that runs across features in `reference/principles.md` or `reference/architecture.md`, a choice of one feature in its requirement.

| # | Decision |
|---|---|

### Waiting for the project lead

Moved: `docs/questions.md`

## 20. Open questions

Moved: `docs/questions.md`

## 21. Sources

Moved: `docs/sources.md`

## 22. Future

Moved: `docs/futureIdeas.md`
