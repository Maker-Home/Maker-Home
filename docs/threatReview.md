# MakerHome, the Tampa Hackerspace member system: threat review

**Status: draft, not yet signed off.** The project lead signs this review off before the first import of real people (`design.md` MIG-30, SEC-30). It is brought up to date, and signed off again, before each later phase puts new data at stake: the first real payment, and the first door or device the system opens.

## 1. What this is

`design.md` asks for a written threat review before the mirror of Wild Apricot holds real people (MIG-30). A threat review says what is protected, from whom, how, and what is left unprotected. This one is written for the board, which answers for the members' data, and for whoever carries out the independent security test before the first real payment (SEC-30, SEC-50).

It reviews the system as it is specified in `design.md` and as it is built. What is built is phase 1, Foundation (`design.md` section 18): people, sign-in, roles, the audit trail, rate limits, providers, hooks, notifications, queues, the admin screens, backups, and the import that mirrors Wild Apricot. Of phase 2, Membership and billing, these parts are built: its ground, which is its catalogues, the contract that a payment provider fulfils and the arithmetic of billing; the ledger; pricing, with the tax table and discount codes; stored files; and three payment providers (rows 58 and 65 to 80). No operation takes a payment yet. Taking a payment, the portal, events, identity documents, readers and doors are specified and not built. A section says where its protections belong to a later phase, and the review of that part is written when its phase is built.

Nothing here restates a requirement. A protection is named by its requirement id, with one line that says what it does. The rule itself is in `design.md`, and the words used are the vocabulary of its section 4.

## 2. How to read it

There is one section for each part of the system that a person or an attacker can reach. Each has the same four parts.

- **At stake.** What would be lost.
- **Who, and from where.** The attackers that matter for that part, from the list below.
- **Protections.** A table: the requirement, what it does, and how it is checked.
- **What is left.** Each thing that is not protected, with a mark from the second list below.

Section 17 gathers everything that is left into one table, and says for each what must happen before real people's data is imported.

**The attackers**

| Named here | Who it is |
|---|---|
| A stranger | Anyone on the internet with no sign-in and no key. An automated tool is a stranger |
| A member | A person signed in as themselves, with no role |
| An admin | A person signed in with a role, who looks at or does more than the role is for |
| A stolen sign-in | Someone who holds another person's password, mailbox, phone or signed-in browser |
| A stolen key | Someone who holds an integration key, a client's secret, a personal token or a link from a message. A frontend's marked key is one, and it passes on what people type to sign in (section 6) |
| An outside system | A provider, or a system the server calls or is called by, that is compromised or simply wrong |
| The server or a backup | Someone with a shell on the server, the machine itself, its disk, or a copy of a backup |
| A mistake | An admin who does the wrong thing with a permission they rightly hold |

**How a protection is checked**

- **Test.** An automated test fails when the protection is broken. The folder is named. The server's tests are under `server/tests`, the reference frontend's under `referenceFrontend/tests`, the browser tests under `tests/e2e`, and each provider's in its own `Tests` folder under `server/providers`.
- **Review.** A reviewer read it. No test holds it.
- **Procedure.** People do it, and no code can check that they did. Who does it is the hackerspace's own operating procedure (D139).

**The marks on what is left**

- **Accepted.** A risk taken on purpose, with the decision or requirement that takes it.
- **Not built.** Specified, and not in the code yet.
- **Closed.** It was left when this review was first written, and the code as it now stands closes it. The line says by what. It stays listed so that the sign-off sees it was checked.
- **Open defect.** A review found it, and the code as it stands still has it.
- **Reported.** The last review found it and rated it medium. Its fix is in the round in hand, and this review did not check it against the code again.
- **To confirm.** A fact nobody has checked yet.
- **Asked.** A proposal that is built meanwhile and waits for the project lead's answer.
- **Procedure.** It depends on people and not on code.
- **Independent test.** Only the independent security test can show it.

**The trust boundary.** It is decided that a person signs in on the frontend's own pages, which pass what is typed to the server (`design.md` D199, API-13). A first-party frontend is then inside the trust boundary for passwords, second-factor answers and the secrets of links, as it already is for tokens: whoever controls its host, its process or its key reads every password typed there (sections 6 and 15). That is not built yet. As built, a typed secret reaches the server's own pages and no frontend. Sections 4, 6, 15 and 16 say what the decision changes, each under the mark Not built, and rows 59 to 64 of section 17 are what it adds.

**The reviews of the code.** Independent reviews have read the code of phase 1, part by part, for security and for correctness. Later reviews have read the fixes, and then the fixes to those. Most of what they found is fixed. This review was first written against earlier code. Its lists of what is left and its closing table have since been read again against the code as it now stands, with every round of fixes joined. The code and its tests were read for it, and nothing was run. A line that was left then and is closed now is marked Closed and says by what. Where a defect that a review rated high is still in the code, section 17 has a row for it. Rows 45 to 48 are the four that the reviews of two rounds of fixes found: three are closed, and row 48 is closed in part. The rulings on those reviews are R296 to R305 of the design, and they are built. The reviews rated many more defects medium or low, and this review checked none of those one by one (rows 21, 43, 57 and 80). The ground of phase 2 has been built, reviewed, corrected and reviewed again, and the eight defects that its two reviews rated high are fixed (rows 58 and 65). The ledger, pricing, stored files and three payment providers have been built and reviewed, and nothing that those two reviews found is fixed in the code yet. Rows 66 to 80 hold the defects they rated high, and the others that a person who decides on a payment provider should know. What the builders chose where no ruling named a thing is in the design as R134 to R160, R214 to R237 and R278 to R294, and the rulings on the reviews are R201 to R213, R238 to R261 and R296 to R365. Most of those from R332 on are not built yet, and the lines they bear on say so.

## 3. The public side

**At stake.** That honest people can use the system, that a stranger cannot fill someone's mailbox through it, and that nobody can learn from it who is a member.

In phase 1 the public side is small. It is the public pages of the reference frontend, the sign-in pages (section 4), three public operations of the API (health, the specification and the organization's details), the token address (section 5) and the address where a provider calls in (section 11). No public form takes a payment, a registration or a membership yet.

**Who, and from where.** A stranger, through the front. A stranger or a member on the building's own network, who does not pass the front.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-1, API-10 | No operation exists without a declared permission, rate limit class, proof and scope | Test: `server/tests/Unit/Api` walks every route and fails one that lacks a declaration. Tables written by hand there hold each operation's declarations, and each catalogue's facts, to known values, and one test walks them (R255, R285) |
| SEC-7 | Every operation is limited by source and, where it matters, by target. An admin can block an address or a range | Test: `server/tests/Feature/RateLimits`, `server/tests/Unit/RateLimits` |
| SEC-14 | A page that sends a message to an address a stranger typed is limited for each address | Test: `server/tests/Feature/SignInPages`, `server/tests/Feature/Notifications` |
| SEC-16 | The pages answer the same way whether or not an address is on file | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn`. They compare the answer and the work done. The time taken is not measured |
| SEC-17 | Every input is checked against what its operation declares, and a field it does not declare is refused | Test: `server/tests/Feature/Api`, `server/tests/Unit/Contract` |
| SEC-48 | A request has a largest size and a list a largest page | Test: `server/tests/Unit/Api`. Tests hold the numbers around the time limit on a request. None ends a request at its limit |
| SEC-10 | Every id that leaves the server is a long random value. A record that is not the caller's is answered exactly as one that does not exist | Test: `server/tests/Feature/Api`, `server/tests/Feature/People` |
| SEC-62 | An answer to a signed-in caller or a key says that it must not be stored along the way | Test: `server/tests/Feature/Api`, `referenceFrontend/tests/Unit/Http/Middleware` |
| SEC-55 | The server's own limits are complete with no front at all | Test: `server/tests/Feature/RateLimits`, which runs with no front |
| SEC-63 | Every automatic brake states who can trip it and what it costs an honest person | Review |

**What is left**

- **Not built.** The defenses against card testing and seat hoarding, and the challenge on public forms (SEC-12, SEC-13, SEC-15). The forms they protect are phases 2 and 3. The interface for a challenge provider and a stand-in for it exist.
- **Not built.** The origin rule (SEC-49). The server sends nothing about origins. That keeps an answer to a credential unreadable from another site, which is the rule at launch. Public reading from another site waits for it.
- **Closed.** A published security contact (SEC-31). The server and the frontend each publish it at the standard address, with a test on each side (R154, R235). Nothing is published until the setting is set.
- **Closed.** Two of the pages that email a link did not count by the address the link goes to. Both now count by the person's own sign-in address, with a test for each (SEC-14).
- **Closed.** Links to one typed address were bounded by the minute alone. They are counted by the hour and the day as well, whoever asks, with tests (R296). What that count now costs an owner is the open defect of section 4.
- **Accepted.** The costs in the table of SEC-63: a person who shares an address with an attacker waits, and anyone who knows a person's address can slow that person's sign-in. Nobody is locked out.
- **Independent test.** Whether the answers of SEC-16 take the same time. Whether the limits hold against many addresses at once. What the front's own settings let through (section 16).

## 4. Signing in

**At stake.** A person's account. Through an admin's account, everything that admin's roles may do.

**Who, and from where.** A stranger who guesses passwords or asks for links. Anyone who knows a person's email address. A stolen sign-in: a password, a mailbox, or a browser left signed in. An admin who may change how another person signs in. The front's operator, who can read what is typed (section 16). Once a person signs in on the frontend, whoever holds that frontend's marked key, its host or its process (sections 6 and 15).

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| API-13 | A password, a link and a second factor are checked by the sign-in part alone. As built they are given only on the server's own sign-in pages, and no frontend and no operation takes one. As decided (D199), a first-party frontend passes them on to operations that only its marked key may call | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn`, for the pages. The operations are not built, and nothing tests them yet |
| SEC-20 | A password is kept under a slow hash and has a least length. Wrong guesses slow down and never lock the person out. A link works once, within minutes, after a press, and signs in the browser that opened it | Test: `server/tests/Feature/SignInPages`, `server/tests/Unit/SignInPages` |
| SEC-2 | Everyone who holds a role gives a second factor, and a role's powers do not start without one. Wrong answers are counted for the person | Test: `server/tests/Feature/SecondFactor`, `server/tests/Feature/SecondFactorPages`, `tests/e2e/signIn` |
| SEC-21 | A sign-in session ends when it sits idle too long, at a greatest age, on signing out and when it is ended from elsewhere. A role's powers are live only for a set time after the second factor | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SecondFactor` |
| SEC-59 | A sensitive action asks the person to prove again who they are. The proof counts for that one action, and only the browser of the session that asked can give it | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SecondFactorPages`, `referenceFrontend/tests/Feature/Admin` |
| SEC-61 | A lost second factor is reset by a system admin, with a fresh proof of their own. It is recorded, and the person and every system admin are told | Test: `server/tests/Feature/SecondFactor`, `referenceFrontend/tests/Feature/Admin` |
| MEM-21 | A sign-in address is changed by the person with a fresh proof, or by an admin who first checks a photo ID. The old address is told | Test: `server/tests/Feature/People`, `server/tests/Feature/SignInPages` |
| MEM-10, SEC-21 | A suspension ends every sign-in session of the person. A changed password, a changed address and a reset second factor end every other one | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/People` |
| NTF-9 | A change to how a person signs in is told to them on every channel they have | Test: `server/tests/Feature/Notifications` |
| SEC-18 | The pages set one cookie, for their exact host and unreadable by scripts, carry a content security policy, and refuse a form that lacks the session's secret | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn` |
| AUD-3 | Each sign-in, each proof and each change to how a person signs in is recorded | Test: `server/tests/Feature/SecondFactor`, for a second factor set up, removed or reset. A sign-in or a proof that is refused is logged and counted as a security event: `server/tests/Feature/SignInPages` |
| OPS-37 | The sample admin of a development machine, who signs in with a known password and no second factor, exists nowhere else. Two checks that do not depend on each other hold that | Test: `server/tests/Feature/SignInPages`, `server/tests/Feature/SecondFactorPages` |

**What is left**

- **Closed.** A link that confirms a new sign-in address still worked after the session that asked for it had ended, or after the password had been changed. It now changes nothing in either case, with a test for each.
- **Closed.** A merge of two people's records took no account of either person's second factors. The record kept now holds the factors of the sign-in that is kept, and the other's are removed, with tests.
- **Closed.** The sign-in pages' own browser session lasted two hours, and an admin whose role powers had lapsed had no page on which to give the second factor again. The session's life is a setting that starts at a year (R93). The page exists, and the frontend's screens send a person to it and bring them back (R127, R226).
- **Open defect.** When a person's address for messages is changed, the address it replaced is not told. The change is told to the new address and to the address the person signs in with.
- **Closed.** Anyone who knows a person's address could spend, each day, that address's number of emailed links and its ceiling of wrong passwords, and a person with no browser that signed in before then had neither a password nor a link. Past those numbers one link in each set interval now still goes to the address, whoever asks, with a test (R296, row 45).
- **Closed.** After an undo of a moved sign-in address, the password that stood at the undo still signed in, and a second factor added since the move stayed. An undo now removes both, until a reset link sent to the restored address sets a new password, with tests (R297, row 49).
- **Open defect.** The page where a fresh proof is given shows the payer, the amount and the method of any order to pay out a credit to any signed-in person who names the order, and so tells a real order from a made-up one. The fix is ruled (R334). A review rated it high (row 72).
- **Closed.** Four things that reviews reported, each with a test now. For some seconds after a sign-in with a second factor, the cookie value the browser held before could sign in any browser that sent it. A person who typed another person's address for their own messages was matched by it (R242). A second move of a sign-in address made the owner's undo void (R241). One wrong guess every half minute kept the owner's right password unchecked (R240).
- **Not built.** Signing in on the frontend (D199). The sign-in form, the second factor's step, the pages a link opens, the reset and the security settings move to the frontend, and the server still checks everything. The rules of this section are then kept by flows that the server's page and the frontend's operation both call (R270), and every test of this section has to hold on both paths. Four emailed links still open a page of the server: to confirm a new sign-in address, to undo a change of it, to confirm an address for messages, and a new system admin's first link.
- **Not built.** A passkey bound to the address it was made at (SEC-2, R274). Once a person signs in on the frontend, a passkey is made and checked for the frontend's address, and one made at the server's address works only there. A system admin's first set-up is on the server's pages, where a passkey would be of no use on the frontend. The page says so, and a recovery code is the way through for a person whose passkeys belong elsewhere.
- **Closed.** Six things that a review reported, each with a test now. A person's unused links outlived a change of password or of sign-in address, and the command that signs everyone out (R94, R201). Guesses sent together were not slowed, for a password or for a second factor, and an authenticator's code could be guessed at a steady rate with no end (R97, R98, R202). A typed password was kept in the session the pages hold for that browser when a form failed its checks, and so was a link's secret. A sign-in or a proof that was refused left no record of any kind (AUD-3, SEC-28). A sign-in from a new device was not announced. A reset or a removal of a second factor could leave a short password as the only factor (R99).
- **To confirm.** The check against known-breached passwords is in place and is asked when a password is chosen, through a stand-in that knows none (R119). Which source fills it is to confirm (row 16).
- **Closed.** A person given a role was not led to set a second factor up. A role holder who has none is now led to the set-up page straight after signing in (R227).
- **Closed.** The screen on which an admin gives a person a sign-in address after checking a photo ID is built, on the person's page, with a test.
- **Closed.** The link that confirms an address a person typed for their own messages is built (R120, R224).
- **Accepted.** A member who has no second factor is as safe as their mailbox, because a link sent by email signs them in (D110). An admin is not, because of SEC-2.
- **Accepted.** The passkeys package the second factor is built on has not reached its first full version (OPS-18).
- **Independent test.** Guessing and flooding against the pages as a stranger would. Whether a sign-in can be fixed on a victim's browser or carried to another. The passkey exchange. Once they are built, the operations a first-party frontend signs people in by: with a marked key, with an unmarked one, and with a handle and a key that do not belong together (row 62).

## 5. Tokens, clients and personal tokens

**At stake.** A token stands for a signed-in person at the API. A client's secret lets a program receive people's tokens. The key pair that signs tokens lets tokens be made.

**Who, and from where.** A stolen key: a token or a renewal value copied from a frontend's session store, a client's secret, a member's personal token left in a script. A stranger at the token address. An admin or a stolen sign-in that registers a client of their own. The server or a backup.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| API-14 | A token is issued only through a registered client, by a one-time code, with PKCE, to a return address that is registered exactly. A code used twice ends the sign-in session | Test: `server/tests/Feature/SignIn`, `server/tests/Unit/SignIn`, `tests/e2e/signIn` |
| API-15 | A token is short-lived. Every call checks its signature, its record and its sign-in session. A renewal value is replaced at each use, and an old one presented again ends the session | Test: `server/tests/Feature/SignIn` |
| API-16 | A browser never holds a token, and the API never takes a cookie as a credential | Test: `server/tests/Feature/SignIn`, `referenceFrontend/tests/Feature` |
| API-18 | A personal token has a fixed scope, none of the person's roles and an end. It can do nothing that asks for a fresh proof, and making one asks for a proof each time | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SecondFactor` |
| API-24 | A token that may do less than its person carries a scope fixed in code, and a narrower token can never give a fresh proof | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/Api` |
| SEC-59 | Registering, changing or removing a client asks for a fresh proof each time | Test: `server/tests/Feature/SignIn`, `referenceFrontend/tests/Feature/Admin` |
| SEC-4, SEC-64 | The private half of the signing key pair is kept encrypted under the master key, and the pair is replaced by one command | Test: `server/tests/Feature/SignIn`, `server/tests/Unit/SignIn` |
| SEC-29 | One command on the server ends every sign-in session and every personal token | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SignInPages` |
| SEC-7 | The token address carries the rate limit of the sign-in class | Test: `server/tests/Feature/SignIn` |

**What is left**

- **Closed.** At the token address a frontend's allowance was one count, shared by everyone who signed in through it. It is counted by the browser's address now (R109), under a count of its own that a call is taken back off when tokens are issued, and the credential is checked before any count (R203).
- **Closed.** Anyone who named a client's public id could make the server check a secret for it at full cost, and a refused client secret was not counted as a refused credential. A client's secret is now compared as a key's is, with no slow check, and a refusal is counted, each with a test.
- **Accepted.** A frontend's session store holds the token of everyone signed in through it (SEC-19). Whoever reads that store acts as those people until their sessions end. The response is to sign everyone out (`workflows.md` W-115).
- **Not built.** Consent, scopes for apps and clients that run wholly in a browser. They come with members' apps, which are marked Later.
- **Independent test.** The exchange at the two standard addresses as an attacker would try it: a return address that nearly matches, a request with no PKCE, a code or a renewal value replayed, a token signed with another key.

## 6. Integration keys and the frontend's key

**At stake.** An integration key acts with no person present, from anywhere, for as long as it lives. The frontend's own key is believed when it states the address a person is calling from. Once a person signs in on the frontend, its key also carries the mark, and passes on what people type to sign in (D199).

**Who, and from where.** A stolen key, pasted somewhere public or taken with the program that holds it. An admin who makes a key that outlasts their role. A stolen admin sign-in that makes a key to keep a way in.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| API-22 | A key is long and random, has a prefix that a search can find, is shown once, and is kept as a hash | Test: `server/tests/Unit/IntegrationKeys`, `server/tests/Feature/IntegrationKeys` |
| PRM-12 | A key never holds more than its maker. At each call it holds only what its maker's roles still give, and nothing while its maker is suspended | Test: `server/tests/Feature/IntegrationKeys` |
| PRM-14 | A permission that is for a person only never goes to a key | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/Permissions` |
| SEC-59 | Making or replacing a key asks for a fresh proof each time, and revoking one asks for a recent proof | Test: `server/tests/Feature/IntegrationKeys`, `referenceFrontend/tests/Feature/Admin` |
| API-17, SEC-54 | A frontend's key holds one permission, stating the caller's address. It reads no record. A stated address is believed from such a key and from nothing else. As decided (D199), a first-party frontend's key also holds the mark and names the one client it serves, and every address it can cause to be used is that client's own | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/RateLimits`. The mark is not built, and nothing tests it yet |
| PRM-12, REP-7 | A key that reads the personal data of more than one person needs the export permission and an end date, and each pull it makes is recorded as an export | Test: `server/tests/Feature/IntegrationKeys` |
| INT-14 | Each key shows when it last called, and a key that goes quiet is announced | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/Queues` |
| SEC-28 | A call from an address not seen before for that key is counted as a security event | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/RateLimits` |
| D127, NTF-5 | The board is told when a key that reads personal data is made | Test: `server/tests/Feature/Notifications` |

**What is left**

- **Asked.** The first frontend's key is made on the command line, with the first client (R111, R223). It is built, and the proposal waits for the project lead's answer (question 70).
- **Closed.** The daily summary to system admins of the keys made and replaced is built, with tests (SEC-28).
- **Closed.** The written recovery of a lost server left the lost host's key live beside its replacement. The command that makes the new frontend's key offers to revoke the old one in the same change, and the written recovery says so, with a test (R250).
- **Closed.** A key used from a new address, and a key whose volume is far from its norm, each become an item of the security events queue, which system admins work and which can post each new item (R135, R144).
- **Closed.** The report of PRM-8 lists the keys that read personal data, the keys that have outlived their maker and the subscriptions that carry personal data (R130).
- **Not built.** A reader's key, the card system's key and the rule that they work only from the building's own network (SEC-22, SEC-60). They are phase 4.
- **Accepted.** A key works from anywhere (D105). A stolen key works until someone revokes it, and revoking is a person's step.
- **Asked.** Whether a key stops when its maker steps down is question 68. The proposal, R71, is what is built.
- **Not built.** A stolen marked key (D199, API-17). A frontend's key states the source address, so everything that is counted by source is in its holder's hands. Whoever holds a marked key gets past seven things:
  1. The sign-in class's count by source, on every first-party operation. The rate of calls has no bound by source.
  2. The wait after wrong passwords, which is kept for the address and the source together.
  3. The day's ceiling for one address, as a guard against trying one password on many addresses: one try for each address never reaches it.
  4. The cost of that ceiling: the holder can spend 100 wrong guesses a day for every address they know, which turns password sign-in off in every browser not yet known to that address.
  5. The limits on links by source. Links by address still hold, so the most is one address's own hour and day.
  6. The bound on new sessions, which the pages count by source before a session is opened.
  7. The watch on many guesses from one source, and the stated address in the audit trail, which the holder now writes.

  What still holds, whatever the key states: three counts kept by the key itself, each with an alert, for password checks and link requests made with no known browser and for browsers opened (SEC-7, R266); the day's ceiling of wrong passwords by address (SEC-20); the second factor's counts by person (SEC-2); and the alert on a connection address not seen before for that key (SEC-28). A marked key cannot reach another client's address, for a link or for a passkey, and cannot be given a code for another client (R263). What is left: within those counts the holder can still try one password on many addresses, can turn password sign-in off for addresses they know in browsers not yet known, and can stand up a copy of the sign-in form. The response is a new key and the old one revoked (`workflows.md` W-115). Still open, as a tightening: a fixed list of connection addresses that a marked key works from, which D105 would have to allow (row 60).
- **Accepted.** The development key is published in the repository and, once the frontend signs people in, it passes sign-ins. Where a development site is reached from other machines (OPS-24), anyone there can call the first-party operations with it. This is accepted for a development machine, and it is said where the samples are loaded (row 64).
- **Procedure.** A marked key that has outlived its maker keeps working, or nobody could sign in on its frontend when one admin leaves. It is reported, once, as an item of the security events queue and an alert (R276). Answering the report, with a new key and the old one revoked, is a person's step (row 63).

## 7. Permissions and roles

**At stake.** What each admin can see and do. One wrong grant of the system admin role gives a person the whole system.

**Who, and from where.** A member who calls an operation meant for admins. An admin who tries to raise themselves. A stolen sign-in of an admin. A mistake by a system admin.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| PRM-1, SEC-1 | Every operation requires one named permission | Test: `server/tests/Unit/Api` |
| PRM-11 | One piece of code answers whether this caller may do this to this record | Test: `server/tests/Feature/Permissions`, `server/tests/Feature/Api` |
| SEC-10, PRM-15 | A member reaches their own records, and another person's only through a relationship on record | Test: `server/tests/Feature/Permissions`, `server/tests/Feature/People`, `server/tests/Feature/Memberships` |
| PRM-7 | Nobody changes their own roles or raises what a role they hold gives. The last system admin cannot be removed. Only a holder of the global admin permission gives a role | Test: `server/tests/Feature/Permissions` |
| SEC-2, SEC-21 | A role's powers are live only after the second factor, and only for a set time | Test: `server/tests/Feature/SecondFactor`, `server/tests/Feature/SecondFactorPages` |
| SEC-59 | Giving, changing or ending a role, and changing what a role gives, each ask for a fresh proof | Test: `server/tests/Feature/Permissions`, `referenceFrontend/tests/Feature/Admin` |
| PRM-8 | A report shows what each person may do, which role gives it, who holds each permission, and when each role was last used | Test: `server/tests/Feature/Permissions`, `tests/e2e/admin/roles` |
| MEM-14 | A merge that would move a role belongs to a holder of the global admin permission, and nobody merges their own record | Test: `server/tests/Feature/Permissions`, `server/tests/Feature/People` |
| D127, NTF-5 | The board is told when someone is made a system admin | Test: `server/tests/Feature/Notifications` |

**What is left**

- **Closed.** A role that a merge moves to the record kept is announced, and the job that announces a role ending by its date no longer stops at one week back, each with a test.
- **Closed.** Who may have a shell on the server is kept as a setting, and the report of PRM-8 shows it (R132). Keeping the list true is procedure (section 14).
- **Not built.** A role limited to one shop, one course or one mailing list (PRM-5). The instructor's and the shop steward's starting roles are left out until it is, so that neither is held over everyone (R59).
- **Not built.** A screen that changes the age bands. They are shown on a page beside the permissions (R234), and are still changed as one setting, which invites a mistake.
- **Closed.** Where the board's role is held by nobody but the person who did an act, the notice of that act goes on to the other system admins, and the board's role cannot be retired (R211), with tests. Where the person who did the act is the only one who could be told, the notice goes to that person and no alert is raised (R248). Nobody independent is told then, which is accepted for an install with one admin.
- **Closed.** A notice for the board could be reworded, by the people it oversees, to drop the values that say what was done, and a holder of the board's role whom no message can reach still counted as told. A wording that drops a parameter its default names is now refused (R299). A holder with no address that can be sent to no longer counts: the notice goes on to the other system admins and then to the person who did the act, and where nobody can be reached an error is logged, which alerts. Each has a test (row 51).
- **Closed.** The rule that a person is named whole or not at all (R129) was not kept by several writes, by two lists and for a caller whose role's powers have lapsed. Each keeps it now, with a test (row 34). Two writes that name a person have no such test: merging two records where one signs in, and undoing a link made by hand. The ledger's operations are row 76.
- **Accepted.** No action waits for a second person (D127). A system admin, or whoever holds a system admin's password and second factor, can do everything at once. The board is told afterwards of five acts.
- **Asked.** Which admins see which fields of a person is question 67. The proposal, R76, is what is built.

## 8. People's data and who sees which field

**At stake.** The name, contact details, date of birth, emergency contact and guardians of every member and former member, people under 18 among them, and what admins have written about them.

**Who, and from where.** A member who asks for another person's record. An admin who looks at more than their work needs. A stolen sign-in of an admin, which reads the roll a page at a time. A key or a webhook through which data leaves. A mistake: two records merged that are not one person.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-10, SEC-6 | Every field of a person is in a visibility class, and each class is seen with a permission of its own. A list is filtered and sorted only on fields the caller may see | Test: `server/tests/Feature/People`, `server/tests/Feature/Api` |
| PRM-15 | A guardian, a payer and the people on a family account see of each other what the relationship gives and no more | Test: `server/tests/Feature/People`, `server/tests/Feature/Permissions` |
| AUD-2 | An admin opening another person's record is recorded | Test: `server/tests/Feature/People`, `tests/e2e/admin/audit` |
| REP-7, INT-8 | Any path by which the data of more than one person leaves is an export. It needs the export permission and is recorded. A webhook carries personal values only when it is marked to | Test: `server/tests/Feature/Hooks`, `server/tests/Feature/IntegrationKeys` |
| MEM-14 | A merge is refused where the two dates of birth differ, and a merged id is answered as a record that does not exist | Test: `server/tests/Feature/People` |
| MIG-25 | What the source is in charge of is read-only here, so the two copies of a person cannot drift by an edit | Test: `server/tests/Feature/People`, `referenceFrontend/tests/Feature/Admin` |
| LOG-3 | A log line holds the id of a record wherever that is enough, and not the person's details | Test: `server/tests/Feature/System`, `server/tests/Feature/Notifications` |
| SEC-62 | Nothing private is stored between the server and the person | Test: `server/tests/Feature/Api`, `referenceFrontend/tests/Feature` |

**What is left**

- **Not built.** A copy of a person's data, and the removal of their details (SEC-5). Both are built once every kind of record exists, after phase 4 (R200). Until then a request to be forgotten cannot be carried out here. While the mirror runs, Wild Apricot is in charge of the record.
- **Not built.** Export of a list (R113). Until it is, no list leaves through a screen.
- **Not built.** Stored identity documents, the access record and the member directory (SEC-35, SEC-8, SEC-9). They are later phases, and the first of them is the most sensitive thing the system will hold.
- **Closed.** A list of people filtered by standing and sorted by when each was made could repeat or skip a row from page to page. A page's position is now kept to the full moment, with a test.
- **Closed.** A queue's item about a person gave that person's id to a caller who may not see them, and a note on an item named its writer the same way. An item is given, and a writer named, only to a caller who may see the person (R106, R129), with tests.
- **Open defect.** The ledger's answers do not all keep the rule that a person is named whole or not at all. The fixes are ruled or in hand (R336, row 76).
- **Accepted.** Every admin role can find any person by name (R76).
- **To confirm.** How long each kind of record is kept is written policy that does not exist yet (question 37).
- **Independent test.** Reaching another person's record by every way an id travels: a path, a filter, a sort, a queue's item, a message's record, the audit trail.

## 9. The audit trail and the logs

**At stake.** The record of who did what, which is the evidence after a breach. The logs, which hold ids and addresses and must never hold a secret.

**Who, and from where.** An admin who wants an act not to show. The server or a backup: someone with the database itself. A stolen sign-in of an admin, reading the logs. A mistake that writes a secret into a log.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| AUD-1 | Every write to a record goes through the one path that records it, and a write by any other way is refused | Test: `server/tests/Feature/Audit`, `server/tests/Unit/Audit`. The standards test under `server/tests/Unit` fails code that reaches around the path |
| AUD-6 | Entries are only added. Each carries a fingerprint of the one before, so a changed or missing entry shows. The trail is copied off the server, encrypted | Test: `server/tests/Feature/Audit`, `server/tests/Feature/Backups` |
| AUD-9 | A secret field's value is never recorded. A sensitive field's value is kept apart from the entry, under a key of its own | Test: `server/tests/Feature/Audit`, `server/tests/Feature/Settings` |
| AUD-4, OPS-31 | What the system does by itself is recorded as the system's doing. A write from the command line names the person it was made for, the host and the account | Test: `server/tests/Feature/Audit`, `server/tests/Unit/Audit`, `server/tests/Feature/Scheduling` |
| AUD-7 | The trail is read with a permission, and the before and after of a sensitive field are withheld | Test: `server/tests/Feature/System`, `server/tests/Feature/Audit` |
| LOG-3 | No secret is written to a log | Test: `server/tests/Feature/SignInPages`, `server/tests/Feature/Backups`, `server/tests/Unit/System`. Each test holds one case, and no test holds the rule as a whole |
| LOG-4, SEC-59 | The logs are searched on a screen, with a permission and a recent fresh proof, and not on the server | Test: `server/tests/Feature/System`, `tests/e2e/admin/log` |
| LOG-6 | A log entry is purged after a set time | Test: `server/tests/Feature/System`, `server/tests/Unit/System` |
| SEC-28 | Refused credentials, rate limit hits and a key's call from a new address are counted | Test: `server/tests/Feature/RateLimits` |

**What is left**

- **Closed.** The secret of every link of the sign-in pages travels in the query of its address and never in the path, and a test fails a path parameter of those pages that is not a record's id (R191). The web server's own request log, in development and in production, writes the path without the query. The written install has the tunnel's connector log nothing of a request, with a row in its checks. One thing is left, of low weight: the line that PHP-FPM itself writes when it ends a request at its limit holds the request's address with its query (LOG-3).
- **Closed.** Nobody was alerted. An error now raises an alert that is posted to a shared place (R145, R217), and security events reach a queue that system admins work and that can post each new item (R144). Permission refusals and refused sign-ins are counted (R134, R218). The alert posts nothing until its place is set, which is a step of the install. The daily summary of keys is built (section 6).
- **Closed.** An error that was logged inside a request whose database transaction had failed was not posted, and stopped every process's alerts for a minute. Such a line is now posted once the transaction has ended, and a failed read pauses only the process it happened in, with tests (LOG-5).
- **Closed.** That fix waits for the transaction to end, and a process that is ended at its time limit never ends it. One step at shutdown now rolls the transaction back and posts the lines that waited, or counts them as missed, with tests (R303, row 47).
- **Closed.** A queue's item that began before a line of "more items" was posted, and reached the queue after it, was never posted and never counted. Each item that such a line counted is now recorded against the line, so an item that arrives later is still posted or counted, with a test (row 46).
- **Closed.** The daily summary that a queue posts to an admin channel was never posted, because the job needed someone to be acting. The job now acts as the system. No test holds it.
- **Closed.** The before and after of a sensitive field are read by whoever may see that field on that person today (R116, R159, R210), and a page that shows them is recorded as that person's record opened (R236), with tests.
- **Not built.** Export of the trail (R113). The server finds every entry about one person. The person's page still leads to the history of their record and to what they did as two lists, and not to that one.
- **Closed.** One id ties a click in the frontend's log to the server's (LOG-2, R149), and a provider call that succeeds, a job that runs and a scheduler's run each leave a log line (LOG-1), each with a test.
- **Accepted.** Someone with the database itself can rewrite the trail. The fingerprints and the copy show it only while the copy is out of that person's reach, and the copy goes to a folder (D180).
- **To confirm.** The list of tables that are working state, and so outside the trail, is still to be reviewed (R48).
- **Procedure.** Who may read the copy of the trail. Who reads the alerts, the security events queue and the system faults queue, and how soon.

## 10. Providers and outgoing calls

**At stake.** A provider is code that runs with the server's privileges and holds a key to an outside account: the mail sender, the chat workspace, Wild Apricot and, from phase 2, a payment company. A call the server makes to an address from a setting could be turned on the building's own network.

**Who, and from where.** An outside system, compromised or wrong. A provider or a library whose update carries something it should not. A stolen sign-in of an admin that adds a webhook to carry data out. A mistake in a provider's settings.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-25 | Installing or enabling a provider is a system admin's recorded act. A provider is handed only the services its manifest names | Test: `server/tests/Feature/Integrations` |
| INT-11 | A provider that throws, times out or answers nonsense is caught at the boundary and reported as a fault | Test: `server/tests/Feature/Integrations`, `server/tests/Unit/Integrations` |
| INT-6, SEC-4 | A provider's secrets are stored encrypted and never shown again. Its manifest states the least authority its key needs at the outside system | Test: `server/tests/Feature/Integrations`. That the real key has no more authority than that is procedure |
| SEC-65 | Every call out checks the other side's certificate. A call to an address from a setting refuses a private address, at each call, and follows no redirect | Test: `server/tests/Unit/Hooks`, `server/tests/Feature/Hooks`, `server/tests/Unit/Integrations` |
| INT-8 | An outgoing webhook is signed with a secret of its own subscription, and a changed address gets a new secret | Test: `server/tests/Feature/Hooks`, `server/tests/Unit/Hooks` |
| SEC-59 | Changing a provider's settings or state, and adding or changing a webhook, each ask for a fresh proof | Test: `server/tests/Feature/Integrations`, `server/tests/Feature/Hooks` |
| INT-15 | A provider is wound down in steps and switched off | Test: `server/tests/Feature/Integrations` |
| INT-5 | Every interface has a conformance suite and a fake | Test: `server/tests/Support/Integrations/Conformance`, `server/tests/Unit/Integrations` |
| SEC-27 | Dependencies are pinned | Review: the committed lock files and the exact image versions |

**What is left**

- **Closed.** No call to the chat service worked, because the locked HTTP library refused one option the provider passed, and a real send ended in a fault after the outside system had taken the message. The option is gone, the chat provider has a test through the real HTTP client, and an answer that comes late from a transport that took the message is kept (R101). One real message sent from the real host is still row 9.
- **To confirm.** The chat provider and the Wild Apricot provider each have a test that goes through the real HTTP client now. The mail provider has none.
- **Closed.** The mail provider was handed a service that reaches the whole application, and its fetch of the mail service's signing certificate went around the one checked call. It is handed a small contract that builds a mailer (R137), and the certificate is fetched through the checked call (SEC-65), each with a test.
- **Closed.** The check of dependencies for known vulnerabilities is one of the checks of `mh lint`, for both apps (SEC-27, R155). The part for the browser tests' packages runs where npm is, on the machine or in the browser tests' container, and its report is handed to the check (R293). With no npm and no report the check fails and says so. It needs the network to reach the list of advisories.
- **Closed.** The board is told when a provider's keys are changed, and when a webhook starts to carry personal data to an outside address (R142, R143), each with a test. What is left of the board's notices is in section 7.
- **Closed.** A development machine cannot switch on a provider that reaches an outside system (OPS-6, R151, R221), with tests.
- **Closed.** Chat accounts tied to a provider, the backup setting that names it and an import under way each stop it from being switched off, as waiting incoming calls do (INT-15, R150), each with a test.
- **Closed.** The rule that says which change of a provider's state asks which check is built, with tests (R213). A provider that email or the alert goes by, or that a queue posts to, cannot be set to closing, to history only or to off until the setting names another. A provider that no longer fits can always be changed. A failed incoming call can be given up (R289). A chat account cannot be tied at a transport that was in use and is now off (R212).
- **Open defect.** One way is left by which email or the alert can go dark. A provider that does not fit is switched off with no check of the settings that name it, so that an admin always has a way out of a broken one (INT-15). What that strands is listed by a check that `mh update` runs, and nothing alerts. The other way is closed, with a test: the setting that names a transport now refuses one that does not fit or is not in use (row 52).
- **Open defect.** Three payment providers are built: AffiniPay, Square and PayPal. Their review found defects that are not fixed, and the fixes are ruled (R359 to R365). Those that bear most are rows 66, 70, 71 and 77.
- **Accepted.** A provider is trusted code (SEC-25). A provider or a library that turns hostile has the whole server. Review and pinning are what stand in the way.
- **Accepted.** The mail sender, the chat service and the front each handle members' addresses and what is sent to them.
- **Procedure.** Each outside account is owned by a role, has a second factor, and is taken from a person who leaves the role (OPS-32).
- **Independent test.** Whether an address in a setting can be made to reach inside the building after it passed the check.

## 11. Incoming webhooks

**At stake.** A call that looks like a provider's could put a person's address on the do-not-send list, and so silence what is sent to them. In phase 2 it could say that a payment was made. A flood of calls could fill the disk.

**Who, and from where.** A stranger: the address is public. An outside system that is compromised. Someone who replays a genuine call they captured.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-26 | A call is accepted only with a valid signature and a recent timestamp. An address fetched while proving it comes from the provider's settings and never from the call | Test: `server/tests/Feature/IncomingWebhooks`, `server/providers/SesEmail/Tests`, `server/providers/Slack/Tests` |
| OPS-13, INT-9 | A call is proven at the door, stored and answered at once. Calls for one record are worked in the order they came, and each can be seen and replayed. A second arrival of a call that its sender names is answered as taken | Test: `server/tests/Feature/IncomingWebhooks` |
| SEC-7 | Unproven calls are counted against their address, and a proven call is stored whatever that count. A body has a largest size, a refused body is kept only in part, and stored calls are purged | Test: `server/tests/Feature/IncomingWebhooks`, `server/tests/Feature/RateLimits` |
| SEC-45 | Where there is a choice the server fetches a provider's reports and gives it no address to call | Review |
| MSG-6, NTF-9 | A bounce or a complaint lists the address. A security notice that goes everywhere still reaches a listed address | Test: `server/tests/Feature/Notifications` |

**What is left**

- **Closed.** The mail service's signing certificate could never be fetched, so no bounce or complaint notice was proven. It is fetched through the checked call now, with a test that fetches over a real connection. One real notice proven from the real host is still row 9.
- **Closed.** A malformed notice with no signature is refused, and a bounce is listed for the address the message was sent to (R104), each with a test.
- **Open defect.** Payment notifications, and proof by asking the provider back (INT-16, PAY-54), raise what is at stake here from a silenced address to money. Three payment providers now receive calls, and the conformance suites have a path for a receiver that proves every call by asking back. Nothing records what they report yet: the reports are still handed to a stand-in that refuses. A review found defects here that are not fixed, and the fixes are ruled (R350 to R358). Those that bear most are rows 67 to 69, 78 and 79.
- **Independent test.** Forged, replayed, oversized and malformed calls at the public address.

## 12. The import from Wild Apricot

**At stake.** The roll itself. The import writes people, households, memberships and paid periods for everyone, so a wrong match overwrites a person and a wrong date changes their standing. The key it holds can read every contact in Wild Apricot.

**Who, and from where.** The outside system: Wild Apricot's data may be wrong, and anyone who can make or change a contact there changes what arrives here. A stolen key to Wild Apricot's API. A mistake: a run started against the wrong account, or a plan mapped to the wrong plan.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| MIG-2, INT-6 | The import reads through one interface, and its key at the source is read-only | Test: `server/providers/WildApricot/Tests`. That the real key is read-only is procedure |
| MIG-3 | A run is a dry run unless told otherwise, and ends with a comparison. A person is matched by an address known to be theirs. A record that cannot be placed is listed, and nothing is guessed | Test: `server/tests/Feature/Imports`, `server/tests/Unit/Imports` |
| MIG-22 | An import is silent: no hook, so no message and no webhook follows from it | Test: `server/tests/Feature/Imports`, `server/tests/Feature/Hooks` |
| MIG-25 | The import never overwrites what the member system is in charge of | Test: `server/tests/Feature/Imports`, `server/tests/Feature/Memberships` |
| AUD-4 | A record brought by an import is recorded as the system's doing | Test: `server/tests/Feature/Imports` |
| SEC-1 | Starting a run needs a system permission. It asks for no fresh proof | Test: `server/tests/Feature/Imports` |
| OPS-33 | No copy of production data is used for development | Procedure |

**What is left**

- **To confirm.** The Wild Apricot provider no longer passes the option that the HTTP library refuses, and a test reads through the real client. One real dry run against the real account is still to be made (row 11).
- **Closed.** The mirror follows a change of household at the source (R139). A person who leaves a family membership there loses standing through it from their last day, the person who pays included (R207), with tests.
- **Closed.** Settling a record that is gone from the source (R117), following a change of plan (R208), linking a record by hand (R229), and a comparison that names the records that differ are built, each with a test. A review has read this code since, and rows 48 and 54 are what it found that bears on the roll.
- **Closed.** Three rules are built, each with a test: a paid period is never changed (R125), a run reads by id (R126), and a place in a household starts with the household's membership (R118).
- **Accepted.** A source record that carries an address known to be a person's is taken to be that person, whatever its name and date of birth (D189). So whoever can make or change a contact in Wild Apricot can change the name and date of birth here of the person with that address. They gain no sign-in, no role and no second factor by it.
- **Accepted.** While the mirror runs the roll is in two systems, and a breach of either exposes it.
- **To confirm.** The account inventory has not been run, so the names of the fields at the source are not confirmed (MIG-21).
- **Not built.** Claiming a record, which is phase 2. A claim link goes to the address the source gives (MIG-4), so whoever controls a contact in Wild Apricot at that moment controls who claims the record. The update of this review before phase 2 takes that up.

## 13. Backups and keys

**At stake.** A backup is the whole database. The master key opens every secret the database holds. Someone with both has everything. Someone who loses both has nothing.

**Who, and from where.** The server or a backup: the folder the backups go to, the drive it is on, a disk that is thrown away. A mistake: a key that is lost, or a backup that fails for weeks unseen.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| OPS-3, OPS-34 | The database is backed up every night. A backup is encrypted before it is handed to its destination, and a folder is used only when it holds the operator's marker file | Test: `server/tests/Feature/Backups`, `server/providers/FolderBackup/Tests` |
| OPS-30 | Backups are encrypted with a key of their own, which is never the master key. Outside development the server does not start without it, or on the development key | Test: `server/tests/Unit/Backups` |
| OPS-35 | One command restores a backup into a scratch database and checks it. The restore command refuses the live database | Test: `server/tests/Feature/Backups` |
| OPS-36 | A screen shows the last good backup and the last tested restore, and a failed or stale backup raises a fault | Test: `server/tests/Feature/Backups`, `tests/e2e/admin/backups` |
| AUD-6 | The copy of the audit trail leaves the same way, and the restore test compares the restored trail with it | Test: `server/tests/Feature/Backups` |
| SEC-4 | The server starts from secrets in its environment. Every other secret is stored encrypted under a key derived for its one purpose, and a secret that only needs comparing is stored hashed | Test: `server/tests/Unit/Support`, `server/tests/Feature/Settings`, `server/tests/Feature/Integrations`, `server/tests/Feature/Hooks` |
| SEC-64 | Every encrypted value names the version of its key, so a key can be replaced | Test: `server/tests/Feature/Settings`, `server/tests/Unit/Backups`, `server/tests/Feature/SignIn` |
| LOG-3 | A key is in no log line, audit entry, record or answer | Test: `server/tests/Feature/Backups`, `server/tests/Unit/Backups` |
| OPS-29, OPS-30 | The machine is locked away with its disk encrypted, and a sealed copy of each key is held off the premises by roles | Procedure |

**What is left**

- **Closed.** Replacing the master key can be finished. The values the audit trail keeps apart are encrypted again, and the one-off script is given the key's version and says when the retired key can leave (SEC-64, R158, R214, `workflows.md` W-115). It has not been tried.
- **Closed.** The run that encrypts again held a lock for every record with a value kept apart until its one commit, and would have failed past a few thousand of them. It commits a set number of values at a time, keeps what earlier turns wrote when one fails, and walks the stores again before it says that a key can leave, with a test. The test with more values than the lock table holds is in a group that the default run leaves out.
- **Closed.** The same run stopped at the first value that does not decrypt. It now records such a value and goes on, and ends as failed, so one damaged value no longer keeps the others under the retired key. Before a key is retired, every worker and the scheduler are checked for the key they are on. Each has a test (row 53).
- **Open defect.** Stored files are in no backup. A restore brings back the record of every file and the key of every encrypted one, and no file. No file is kept yet. The fix is ruled (R346). A review rated it high (row 74).
- **Closed.** The restore test could not run under the database account production uses. `mh db disk-probe` now prints the statements that a database superuser runs once, and the written install has the step (R156). The tested restore that MIG-30 asks for has not been made on a real host (row 3).
- **Closed.** A backup that has gone stale stays in the system faults queue for as long as it is stale, with a test, and an error now raises an alert (section 9).
- **Closed.** `mh update` takes a backup before it migrates, and records the version it left (R124, R157), with tests.
- **Closed.** An update that was abandoned, or that finished without marking its record, was resumed by the next update, which then migrated with no backup of its own. An update now holds a lock, so a second one is refused before it stops anything. An unfinished record is resumed only on a host whose services are all stopped. Otherwise it is closed as abandoned, and the run takes its own backup before it pulls and migrates, with tests (OPS-5).
- **Accepted.** Backups go to a folder (D180). Whether a copy leaves the building depends on how that folder is set up. A fire or a theft can take the server and its backups together.
- **Accepted.** The master key is in the environment of the machine, so that the server starts by itself after a power cut (D129). Whoever can read the running machine reads everything it holds.
- **Procedure.** Where the sealed copies are, which roles hold them, and a restore tested with those copies and not with the keys on the machine (OPS-30).

## 14. The command line and the host

**At stake.** A shell on the server is above every permission. It reaches the database, the master key, and the command that makes a system admin.

**Who, and from where.** The server or a backup: the machine stands in a building that members enter at any hour. A person who has left the system admin role and still has a shell. A member's device on the building's network. A mistake at the command line. A convenience meant for development that is left on.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| OPS-31 | A shell is limited to named system admins. A write from the command line names the person it is made for, and the trail records the host and the account | Test: `server/tests/Feature/Audit`, `server/tests/Unit/Audit`, `server/tests/Feature/SignInPages`, `server/tests/Feature/SignIn`. Who has a shell is a setting that the report of PRM-8 shows. Keeping it true is procedure |
| SEC-29 | Signing everyone out is a command on the server, with no operation, screen or permission, so nothing on the internet can trigger it | Test: `server/tests/Feature/SignIn` |
| OPS-9 | No set-up page is open to the web. The first system admin is made from the command line | Test: `server/tests/Unit/Api` holds every route on the server to a known list |
| OPS-15 | A one-off script is a dry run unless told otherwise | Test: `server/tests/Unit/Console` |
| OPS-12 | Only a job that declares itself schedulable can be scheduled from a screen, and scheduling asks for a fresh proof | Test: `server/tests/Feature/Scheduling` |
| OPS-37, SEC-4 | A host that does not say it is a development machine or a test run is production. The sample admin, the sample data and the browser tests' fixture address exist nowhere else | Test: `server/tests/Feature/SignInPages`, `server/tests/Unit/Stage`, `server/tests/Unit/Backups` |
| OPS-26 | The committed container files hold development values and no real secret | Review |
| OPS-29 | The machine is in a locked enclosure and its disk is encrypted | Procedure |
| SEC-46 | Members' and visitors' devices reach the server on the web port only | Procedure |

**What is left**

- **Closed.** What runs the system on a real host is built, in `production/`: the arrangement, the environment it needs, and written steps to install from nothing (OPS-19, R110, R160). A live server runs the system in containers, and that is the one supported way to run it (D196). It has not been run on a real host (row 1).
- **Closed.** The command line resets a lost second factor when it restores a system admin's access (SEC-61, OPS-31), with a test.
- **Closed.** `mh update` records the version it left, and the written install says how to go back to it. The health address says that the server is failing when the database does not answer, or when the scheduler or a worker has stopped (R148), with tests. Something outside the building has to watch that address, which is a step of the written install.
- **To confirm.** On the real host, that it is not named a development machine: signing in as the sample admin is refused, the fixture address does not exist, and errors show no detail.
- **Procedure.** The enclosure and who holds its key. The encrypted disk. The list of who has a shell, and taking it from a person who leaves the role. The firewall and the part of the network the server sits on.
- **Independent test.** The host and the building's network are outside the code. The test should take them in.

## 15. The reference frontend

**At stake.** The frontend holds the token of everyone signed in through it. Its pages are what admins trust, and a script that ran on any of them could act as the person looking at it. Once a person signs in on the frontend (D199), every password, second-factor answer and link's secret passes through it as well.

**Who, and from where.** A stranger or a member whose text is shown on a page an admin opens. A stranger whose own site sends a request with the victim's cookie. A stolen key: the frontend's key, its client secret or the key of its session store. The server or a backup, here meaning the frontend's own host.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| P2 | The frontend has no database and no private way in. It uses only the published API | Test: `referenceFrontend/tests/Feature` |
| SEC-18 | Every page carries a content security policy with nothing inline and no other host. The one cookie is for the exact host and unreadable by scripts. A state-changing request passes Laravel's forgery check. As decided (D199), a second cookie holds the browser's handle, set the same way and encrypted with the frontend's key | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Http/Middleware`. Every spec under `tests/e2e` fails on a breach of the policy or a request to another host |
| SEC-19 | The session store is encrypted with a key of the frontend's own. The cookie names an entry and holds no token, and is replaced at sign-in. Text that people write is shown as plain text | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Services/SignIn` |
| SEC-62 | A signed-in person's pages are not stored along the way | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Http/Middleware` |
| SEC-59 | As built, a fresh proof is given on the server's pages, and the frontend only carries the person there and back. As decided (D200), the frontend draws one dialog and passes the answer on in the request that sends the kept form, and a kept form never holds a sign-in secret | Test: `referenceFrontend/tests/Feature/Admin`, for the round trip as built. The dialog is not built |
| SEC-19, LOG-3 | As decided (D199), what a person types to sign in travels in a body and never in an address, is in no log, alert, trace or error page of either app, and is never put in the frontend's session | Not built. A test for each operation and each screen is to search the log, the alert, the reported exception, the session's entry and the drawn page for every such value |
| SEC-54 | The frontend works out the caller's address in a function of its own, held to the same cases as the server's | Test: `referenceFrontend/tests/Unit/Services/Api` |
| API-3 | A refusal shows the sentences meant for the person, escaped, and never the developer's message | Test: `referenceFrontend/tests/Feature` |
| SEC-47 | What the admin menu offers is a convenience. The API decides every call again | Test: the server's, in sections 3 and 7 |

**What is left**

- **Not built.** The browser test that SEC-18 asks for, which sends a state-changing request from a sibling host name and expects a refusal.
- **To confirm.** The whole browser run has passed: 130 cases over the 38 spec files. Three rounds of building and fixes have been joined since, with no spec added, and the run has not been made on the code as it stands.
- **Closed.** Every signed-in layout of the frontend leads to the page where a person changes their password, sign-in address or second factor. A call that is refused because a role's powers have lapsed sends the person to give the second factor again and brings them back (R127, R226), with a test on each side.
- **Accepted.** The frontend is inside the trust boundary for credentials (SEC-19). Its host is protected as the server's is.
- **Not built.** Once a person signs in on the frontend (D199), it is inside the trust boundary for passwords, second-factor answers and the secrets of links too, which it is not as built. Whoever controls its host, its process or its key reads every password typed there. That is taken on with the decision, and it is for the sign-off to accept (row 59).
- **Not built.** The browser's handle (API-16). It crosses the hop to the server on every first-party call, and sits in the frontend's memory while a request runs. Read there, it works only under the key it was opened through, and it is of no use at the server's pages. The cookie that holds it brings a browser back into its sign-in for as long as the sign-in session lives.
- **Not built.** A script on the frontend's origin could read a password as it is typed. The rule that no page there carries script written by anyone but the system (SEC-19) then guards passwords too, and a payment provider's script must be allowed on checkout pages only.
- **Not built.** The hop from the frontend to the server. A password then crosses it, so it is HTTPS with the server's certificate checked, or a network that never leaves the host (SEC-19, section 16).
- **Closed.** Where the server cannot be reached at a sign-out, the frontend forgot the browser and said nothing, while the sign-in session lived on at the server. The page now says that the sign-out was not finished and that the browser may still be signed in, and leads to the server's own sign-out, with tests (row 55). The decision gives signing out an operation of its own (SEC-21), which is not built.
- **Not built.** The portal, the public forms, the checkout pages that load the payment provider's script, and the badge keys a browser holds. Each widens what a script on this origin could reach, and each is reviewed with its phase.
- **Independent test.** Text that carries script, on every page that shows what a person wrote. Forged requests from another site and from a sibling host name.

## 16. Reaching the system from the internet

**At stake.** The server stands inside the building. The front is the one route in from outside, and the address it reports for each caller feeds the rate limits and the audit trail.

**Who, and from where.** A stranger who goes round the front, or who sends the front's header on a request of their own. The front's operator, and whoever controls the hackerspace's account there or the registration of its names. A member on the building's network, who never passes the front.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-52, SEC-53 | The public comes in through a tunnel that the server opens outward. The building accepts nothing from the internet | Procedure. The connector is a service in `compose.yml`, which a reviewer read. No test |
| SEC-54 | The caller's address comes from one function. The front's header is believed only on the listener the connector reaches, and a stated address only from a frontend's key | Test: `server/tests/Feature/RateLimits`, `server/tests/Unit/RateLimits`, `server/tests/Feature/IntegrationKeys`, `referenceFrontend/tests/Unit/Services/Api` |
| SEC-44, SEC-47 | Where a request came from grants nothing. The API's own layer applies permission, limit, input check and audit to every request | Test: `server/tests/Feature/Api` |
| SEC-55 | The system is safe with the front's filtering switched off | Test: `server/tests/Feature/RateLimits`, which runs with no front |
| SEC-58, SEC-48 | The largest request the server takes is below the front's own limit | Test: `server/tests/Unit/Api` for the server's limit. That it is below the front's is a setting to check |
| SEC-51 | Taking the system off the internet is stopping the connector | Procedure: `workflows.md` W-115 |
| SEC-57 | A request from inside the building goes straight to the server, under the same host names | Procedure: the building's name service |
| SEC-46, OPS-32 | The firewall lets nothing in. The accounts at the front and at the registrar are owned by roles, with a second factor | Procedure |

**What is left**

- **Accepted.** The front ends the encrypted connection, so its operator can read what passes: a password, a second-factor code, a cookie, a key sent from outside (SEC-56). Card details will never pass this way.
- **To confirm.** What the tunnel can in fact read, and what it costs (question 54). How the server's certificate is renewed with nothing open to the internet (SEC-57).
- **To confirm.** The two host names, and whether they sit under a registered name of the member system's own (question 57). If they share a name with the wiki or the public website, a fault in either could reach into the member system.
- **Not built.** The tunnel has not been run on a real host, and stopping it has not been tried there (section 14).
- **Closed.** Through the tunnel the server took every request for plain HTTP, so its redirects to the sign-in pages carried plain addresses. Both apps now mark a request that arrives on the connector's listener as HTTPS, with tests.
- **Closed.** That mark was set whatever scheme reached the front, so a request sent to the front over plain HTTP was answered as if it were HTTPS. The scheme is now read from what the front states, a plain request is answered with a redirect to HTTPS in both apps, and the written install requires the front to redirect, with a row in its checks. Each has a test (R302, row 50). It has not been seen on the real host.
- **Not built.** Once a person signs in on the frontend, a password also crosses the hop from the frontend to the server (section 15).
- **Not built.** The rule that a reader's key works only from the building's own network (SEC-60). It is phase 4.
- **Procedure.** The firewall, the name service inside the building, and the accounts of OPS-32.
- **Independent test.** The whole public face through the front, and the same from inside the building where the front is not in the way (SEC-50).

## 17. What is left, and what must happen before the first import

Every row is from a section above. The fourth column is what this review proposes must happen before real people's data is imported, and the sign-off is where each is agreed or changed. "Nothing" means the import need not wait for it. The last column says how the row stands in the code now: closed, and by what; open; or new, for a row added since this review was first written. No row is removed. Rows 29 to 43 are from two reviews that read the code after the sections were first written, and row 44 is from the review of the contract generator. Rows 45 to 57 are from the reviews of two rounds of fixes, and row 58 is the review of the ground of phase 2. Rows 59 to 64 are what the decision to sign people in on the frontend adds (D199), which is not built yet. Row 65 is the second review of that ground. Rows 66 to 80 are from the reviews of the ledger, pricing and stored files, and of three payment providers and the calls they send. None of them holds the first import back, so the fourth column of those rows also says what must happen before a payment provider is switched on or the ledger holds real money. A row from a review names the section it belongs to, and that section's own list does not always hold it.

| # | What is left | Section | Before the first import of real people | How it stands now |
|---|---|---|---|---|
| 1 | No production arrangement and no written install. The tunnel has not been run or stopped on a real host | 14, 16 | Built, written down and tried on the real host. Question 69 answered | Open in part. Built and written down, in `production/`. Question 69 is answered: a live server runs the system in containers (D196). Not run on a real host. Rows 25, 26 and 50 were defects in it and are closed |
| 2 | The first frontend's key cannot be made on a new install | 6 | Built. Question 70 answered | Closed in the code: `mh client add` makes it (R111, R223). Question 70 is not answered |
| 3 | The restore test cannot run under the production database account | 13 | Built, and one restore tested on the real host with the sealed copies of the keys | Closed in the code: `mh db disk-probe`, and the install's step (R156). Open: the restore tested on the real host |
| 4 | Replacing the master key cannot be finished | 13 | Built, and tried once before real data is there | Closed in the code (R158, R214). Open: it has not been tried, and row 27 can stop it on real data |
| 5 | Open defects of signing in: an address link that outlives its session, a merge that ignores second factors, and no way to give a proof or the second factor again once a time has run out | 4 | Fixed, each with a test in the default run | Closed: each has a test in the default run, and the page where the second factor is given again is built (R93, R127) |
| 6 | A sole system admin who loses their second factor cannot be let back in from the command line | 14 | Built. Until then at least two people hold the system admin role | Closed: the command line resets it, with a test |
| 7 | One browser can spend a frontend's whole allowance at the token address | 5 | Fixed | Closed: counted by the browser's address, under a count of its own (R109, R203) |
| 8 | The web server's log holds the secret of every sign-in link | 9 | Fixed, and no such log kept from before the fix | Closed. Every link's secret travels in the query, and a test fails a path parameter of the sign-in pages that is not a record's id (R191). The web server's logs write the path without the query, and the written install has the connector log nothing of a request. Left, of low weight: the line that PHP-FPM writes when it ends a request at its limit |
| 9 | Sending by email and chat faults, and no bounce or complaint notice is proven | 10, 11 | Fixed. One real message sent and one real notice proven from the real host | Closed in the code, with tests through the real HTTP client for the chat provider and for the certificate's fetch. Open: the real message and the real notice from the real host |
| 10 | Nobody is alerted: security events, errors and the daily summaries reach no person, a stale backup leaves its queue, and nothing reports a scheduler or a worker that has stopped | 6, 9, 13, 14 | Built and fixed, and one alert seen to arrive. Until then a named role reads the screens each day, by written procedure | Closed for the most part: errors alert (R145, R217), security events reach a queue (R144), a stale backup stays in its queue, the health address reports a stopped scheduler or worker (R148), and the daily summary of keys is built. Open: one alert seen to arrive, and a monitor on the health address. Rows 46 and 47 were defects in it and are closed |
| 11 | Whether the Wild Apricot provider can make a real call at all | 12 | One real dry run, read through the real client | Closed in the code: the refused option is gone, with a test through the real client. Open: the real dry run |
| 12 | The mirror does not follow a household change or settle a record gone from the source | 12 | Built before a comparison is relied on. The first import may be made without it | Closed: both are built, with linking by hand and a change of level (R117, R139, R207, R208, R229). A review has read that code since: rows 41, 48 and 54 |
| 13 | Dependencies are not checked for known vulnerabilities, and nothing stops a development machine sending through a real provider | 10 | The check built and run clean. No real key is typed into a development machine, by procedure | Closed for both apps, for a development machine and for the browser tests' packages, whose check runs where npm is (R155, R151, R221, R293) |
| 14 | The board is not told of a changed provider key or a webhook that starts to carry personal data | 7, 10 | Built | Closed (R142, R143). The rules for a board held by nobody but the person who did the act are built too, with tests (R211, R248). Where that person is the only one who could be told, the notice goes to them and no alert is raised, so nobody independent is told, which is accepted. Row 51 is what that left, and it is closed |
| 15 | Who has a shell on the server is recorded nowhere, and the report of who may do what is not complete | 6, 7, 14 | The list of shell holders written down and reviewed, by procedure. The report completed | Closed: the shell list is a setting, and the report shows it with the keys and the subscriptions (R130, R132). Keeping the list true is procedure |
| 16 | The check for breached passwords knows none | 4 | Accepted for the import, while only admins sign in and each role needs a second factor. A source chosen before members claim their records | Open, as accepted. The check is in place and asks a stand-in (R119) |
| 17 | The host, the keys and the outside accounts: the enclosure, the encrypted disk, the sealed copies, a backup folder on another disk, each account owned by a role | 13, 14, 16 | Done and written down as step 3.1 of `migrationPlan.md` | Open: procedure |
| 18 | To confirm on the real host: it is not a development machine, the host names are chosen, and what the tunnel reads is known | 14, 16 | Confirmed. Questions 54 and 57 answered | Open |
| 19 | Tests not written or not known to pass: a request forged from a sibling host name, each provider through the real HTTP client, the browser specs of the admin screens | 10, 15 | Written, and run green | Open in part. The chat and Wild Apricot providers have a test through the real HTTP client. The mail provider's is in a group that is run on purpose against the mail service's sandbox, and never in the default run. The forged request is not written. The whole browser run has passed, 130 cases over the 38 spec files, and has not been made again on the three rounds joined since |
| 20 | Risks accepted: a member with no second factor is as safe as their mailbox, the front's operator reads what passes, a match by email alone, a provider is trusted code, no second person for a system admin's act, backups in a folder, the master key on the machine | 4, 7, 10, 12, 13, 16 | The board reads them and accepts them with the sign-off | Open: for the sign-off |
| 21 | The medium and low findings of the three reviews, which this review did not check one by one | 2, and each section that marks one Reported | Each closed, or accepted in writing | Open. Their fixes are joined, and the reviews of those fixes are rows 43 and 57 |
| 22 | Not built, and not needed for the mirror: the origin rule, reading sensitive values in the trail, export, removing a person's details, the security contact | 3, 8, 9 | Nothing. The security contact is published before the site is announced | Closed in part: reading sensitive values in the trail and the security contact are built (R116, R154, R235). The origin rule, export and removing a person's details are not, and need not be |
| 23 | The independent security test | All | Nothing. It comes before the first real payment (SEC-30) | Open |
| 24 | Later phases: payments and their notifications, claiming a record, identity documents, public forms, readers and doors | 3, 8, 11, 12, 15, 16 | Nothing. This review is brought up to date before each | Open |
| 25 | Through the tunnel the server takes every request for plain HTTP, so its redirects to the sign-in pages carry plain addresses | 16 | Fixed, with a test, and the sign-in pages seen to load over HTTPS through the tunnel on the real host | Closed: both apps mark a request that arrives on the connector's listener as HTTPS, with tests. Not seen on the real host. Row 50 is what that fix left, and it is closed |
| 26 | An update that was abandoned, or that finished unmarked, is resumed by the next one, which then migrates with no backup of its own | 13 | Fixed, with a test | Closed, with tests: an update holds a lock, an unfinished one is resumed only with every service stopped and is otherwise closed as abandoned, and the run then takes a backup of its own |
| 27 | The run that encrypts again after a new master key holds a lock for every record with a value kept apart, and fails past a few thousand of them | 13 | Fixed, and the replacement tried once with as many records as the import brings | Closed in the code: the run commits a set number of values at a time, with a test. Open: the replacement tried once with as many records as the import brings. Row 53 was a defect in it and is closed |
| 28 | An error logged inside a request whose database transaction has failed is not posted, and stops every process's alerts for a minute | 9 | Fixed, with a test | Closed, with tests: such a line is posted once the transaction has ended. Row 47 is what that fix left, and it is closed |
| 29 | A stranger can have any address sent many sign-in and reset links. The one bound on links to one address is five a minute, which is thousands a day, with no count over an hour or a day | 3, 4 | Fixed, with a test | Closed, with tests: links to one address are counted by the hour and the day as well, whoever asks. Row 45 is what that count cost an owner, and it is closed |
| 30 | For some seconds after a sign-in with a second factor, the cookie value that the browser held before the sign-in signs in any browser that sends it, whatever answer is sent with it. Whoever read that cookie beforehand, as on a shared computer, needs neither factor | 4 | Fixed, with a test | Closed, with a test: the note that answers a double press is keyed by the session, the way and the answer together, and is written after the sign-in has committed |
| 31 | A household's membership is still read through its first holder. A person who paid for a household and has left it still stands as a member in every list of people, and still reads the membership as their own. The new payer and the people in the household cannot read it | 8, 12 | Fixed, with a test, before a list of members or a comparison is relied on | Closed, with tests: a household's membership is answered as its payer's, and a person reads it through their place in the household (R207, R292). Row 54 held what a later review found, and it is closed |
| 32 | A field name in the import's field map that is mistyped, or that the account does not carry, reads as an empty value. A wrong name for the last paid day then gives every membership a paid span with no end, on a scheduled run too | 12 | Fixed, and the map's names checked against the account's own fields before the first real run | Closed in the code, with a test: a name in the map that the account does not carry refuses the read, and nothing is read until the map is corrected. To confirm on the real account: the map's names against the account's own fields, and whether a contact that lacks one mapped field, as a contact who is not a member may, then stops every run |
| 33 | The public answer that gives the security contact may be kept by a shared cache for an hour, and it sets one browser's session cookie. A cache that keeps it hands that one session to every visitor, who then share a sign-in in progress | 3, 15 | Fixed, with a test, before the site is reached through the front | Closed, with a test: the answer that a cache may keep opens no session and sets no cookie, and the server's own answer says that it must not be stored |
| 34 | The rule that a person is named whole or not at all (R129) is not kept everywhere. One answer gives every role and permission of a person whose name the caller may not see. Others tell such a person's id from an unknown one, let the holdings they hide be counted, and record an export of people whose records never left | 7, 8 | Fixed, each with a test | Closed, each with a test: the answers about roles and permissions, the writes, the two lists, and a caller whose role's powers have lapsed. No export is recorded for records that never left. Two writes that name a person have no such test: merging two records where one signs in, and undoing a link made by hand. The ledger's operations are row 76 |
| 35 | The form that links a source's record to a person by hand takes a typed person id and shows nothing of who that is, and nothing undoes a link. One wrong id puts the source in charge of another person's details, and every later run overwrites them | 12, 15 | Fixed: the person is chosen by a search and named before the proof, and a link can be undone (MIG-3) | Closed, with tests: the person is found by a search and named before the proof, and a link is undone by an operation of its own (R253, R289). Row 48 is what the undo still leaves |
| 36 | Saving a secret setting's page with its field left blank replaces the stored secret with an empty one, and the page still says that the secret is set | 15 | Fixed, with a test | Closed, with tests: a field left blank keeps the stored secret, and clearing it is a tick of its own. The rule is kept by the frontend's screens. The operation itself still stores whatever it is sent |
| 37 | A person who types another person's email address as their own address for messages is matched by it once its owner presses the confirming link. The import then ties a source record with that address to the typist, and the match by email can tie the owner's chat account. Nothing refuses an address that another person signs in with | 4, 12 | Fixed as R242 rules, with tests | Closed as R242 rules, with tests |
| 38 | Whoever takes an account and moves its sign-in address a second time makes the owner's undo void. The link at the first address no longer works, and the new undo goes to the address the intruder chose | 4 | Fixed as R241 rules, with a test | Closed as R241 rules, with a test. Row 49 is what an undo left, and it is closed |
| 39 | One wrong guess every half minute keeps the owner's right password unchecked for as long as the guessing lasts, in any browser that has not signed in before as that person. An emailed link still signs the person in | 3, 4 | Fixed as R240 rules, or accepted in writing for the import, since an emailed link still works | Closed as R240 rules, with tests. Row 45 is what the day's ceiling cost an owner, and it is closed |
| 40 | One signed-in person, or one stolen personal token, can have the system mail a confirming link to any number of addresses, enough to have the mail account suspended. Nothing counts such links for each person | 3, 10 | Fixed, with a test, before members sign in. The first import may be made without it | Closed, with tests. Links that confirm an address for messages are counted for each person by the day, and so are a person's asks for a new sign-in address. Links to a signed-in person's own address are counted by the day for each browser |
| 41 | Three moves at the source are still followed wrongly. A member who joins another person's bundle keeps their own old membership alive. A person who moves to a bundle that cannot be placed is taken out of their household and left in none. A refresh of a person merged from two source records ends the other record's membership | 12 | Fixed before a comparison is relied on. The first import may be made without it | Closed, each with a test. Row 54 holds what a later review found beside them, and it is closed |
| 42 | The written recovery of a lost server makes a new frontend's key and leaves the lost host's key live. Whoever holds that key states callers' addresses that the API believes | 6, 14 | Fixed: the command offers to revoke the old key, and the written recovery says so (API-17) | Closed, with a test: the command offers to revoke the working key of that name in the same change, and the written recovery says so (R250) |
| 43 | The medium and low findings of the two reviews since, which this review did not check one by one. The two found 138 defects: 3 rated high, 67 medium and 68 low. Rows 29 to 42 are those that bear most on the first import | 2 | Each closed, or accepted in writing | Open. Their fixes are joined and have been reviewed in turn: rows 45 to 57 |
| 44 | The tests that held each operation's permission and fresh proof to a known value were removed when the contract became generated from the code. A protection can be taken off an operation and no test fails | 3, 7 | Fixed: each operation's declarations held to a known value by a test in the default run (API-10, R255) | Closed: tables written by hand hold each operation's declarations and each catalogue's facts to known values, and one test in the default run walks them (R255, R285) |
| 45 | Anyone who knows a person's address can spend, each day, that address's number of emailed links and its ceiling of wrong passwords, about 120 requests in all. A person who has no browser that signed in before then has neither a password nor a link, day after day | 3, 4 | Fixed as R296 rules, with a test | New. Closed as R296 rules, with a test: past the hour's or the day's number, one link in each set interval still goes to the address. A review rated it high |
| 46 | A queue's item that began before a line of "more items" was posted, and reached the queue after it, is never posted and never counted. A count of security events that reaches its number late is one such, so a new item of the security events queue can go unannounced | 9 | Fixed, with a test. Until then a named role reads the security events queue each day, by written procedure | New. Closed, with a test: each item that a line of "more items" counted is recorded against the line, so an item that arrives later is still posted or counted. A review rated it high |
| 47 | An error logged inside a transaction, by a process that then dies at its time limit or for want of memory, is never posted as an alert and never counted | 9 | Fixed as R303 rules, with a test | New. Closed as R303 rules, with tests. A review rated it high |
| 48 | Undoing a link made by hand ends the link alone. The membership and the place in a household that the record brought stay with the wrong person, and the right person never gets them on any later run | 12 | Fixed, with a test, before a link made by hand is relied on. The first import may be made without it | New, and open in part. A review rated it high. The undo now also ends the links of the memberships that the record brought, and answers which memberships and which place in a household it left with the wrong person, with a test. Those stay with that person for an admin to settle, and no operation ends a membership left so while the source still bills it |
| 49 | After an undo of a moved sign-in address, the password that stood at the undo still signs in, and a second factor added since the move stays. Whoever moved the address can come back with the password they set | 4 | Fixed as R297 rules, with a test, before members sign in. The first import may be made without it, while only admins sign in and each gives a second factor | New. Closed as R297 rules, with tests. A review rated it medium |
| 50 | A request that a browser sends to the front over plain HTTP is answered as if it were HTTPS, and nothing turns it to HTTPS. Unless the front itself redirects, a page where a password is typed can load, and its form can post, over plain HTTP as far as the front | 16 | Fixed as R302 rules. The front set to redirect plain HTTP, and seen to do so on the real host | New. Closed as R302 rules, with tests in both apps and a row in the written install's checks. Not seen on the real host. A review rated it medium |
| 51 | A notice for the board can be reworded, by the people it oversees, to drop the values that say what was done. A holder of the board's role whom no message can reach still counts as told, so the notice stops there with no alert | 7 | Fixed, the first as R299 rules, each with a test | New. Closed, each with a test: a wording that drops a parameter its default names is refused (R299), and a holder whom no message can reach no longer counts as told. A review rated both medium |
| 52 | Email or the alert can still go dark by two ways: a provider that does not fit is wound down with no check of the settings that name it, and the setting that names a transport accepts one that is not in use | 10 | Fixed, with a test, and one alert seen to arrive (row 10) | New, and open in part. A review rated both medium. Closed, with a test: the setting that names a transport refuses one that does not fit or is not in use. Open: a provider that does not fit is still switched off with no check of the settings that name it, so that a broken one can always be switched off. A check that `mh update` runs lists what that strands, and nothing alerts |
| 53 | The run that encrypts again after a new master key stops at the first value that does not decrypt. One damaged value then keeps every value after it under the retired key, and that key can never leave | 13 | Fixed, with a test, and the replacement tried once (row 4) | New. Closed, with tests: the run records a value that does not decrypt, goes on and ends as failed, and every worker and the scheduler are checked for the key they are on before a key is retired. A review rated it medium |
| 54 | Three things the mirror still gets wrong for a household. Its membership reads as suspended from the person first written on it, and not from its payer. A refresh of a person merged from two source records can take them out of their household. Settling a person's record that is gone from the source does not end their place in a household | 8, 12 | Fixed before a comparison is relied on. The first import may be made without it | New. Closed, each with a test. A review rated them medium |
| 55 | Where the server cannot be reached at a sign-out, the frontend forgets the browser and says nothing, while the sign-in session lives on. On a shared computer the next press of Sign in is then that person again | 15 | Fixed, with a test, before members sign in | New. Closed, with tests: the page says that the sign-out was not finished, and leads to the server's own sign-out. A review rated it medium. The change of row 61 gives signing out an operation of its own |
| 56 | The day's count of confirming links tells whether an address is somebody's sign-in address: such an address is set aside before anything is counted, so the answer past the number differs for it | 3, 4 | Fixed, with a test, before members sign in | New. Closed, with a test: a link is counted before the address is looked at. A review rated it medium |
| 57 | The medium and low findings of the reviews of the last two rounds of fixes, which this review did not check one by one. The two found 168 defects: 4 rated high, 69 medium and 95 low. Rows 45 to 56 are those that bear most on the first import | 2 | Each closed, or accepted in writing | New, and open. Their fixes are joined, with the rulings R296 to R305, and have not been reviewed. Two findings about a screen, and one that needs a real contact of the organization's account, still wait |
| 58 | The ground of phase 2: its catalogues, the contract that a payment provider fulfils, and the arithmetic of billing. A review found 83 defects there: 6 rated high, 48 medium and 29 low | 2 | Nothing. This review is brought up to date before the first real payment (row 24) | New. The six rated high are fixed, each read in the code (R306 to R316), and the fixes have been reviewed: row 65. The three payment providers that were held back are built: rows 66 to 80 |
| 59 | Once a person signs in on the frontend (D199), the frontend is inside the trust boundary for passwords, second-factor answers and the secrets of links. Whoever controls its host, its process or its key reads every password typed there | 2, 4, 15 | The board reads it and accepts it with the sign-off. The frontend's host is protected as the server's is (step 3.1 of `migrationPlan.md`) | New. Decided, and not built |
| 60 | A stolen marked key gets past everything that is counted by source (section 6). What holds is three counts by the key with their alerts, the counts by address and by person, and an alert on a new connection address. A fixed list of the connection addresses that a marked key works from is still open | 6 | The three counts and their alerts built, with tests, and the response written down (`workflows.md` W-115). Whether a marked key works only from listed addresses is the project lead's to decide, since D105 would have to allow it | New. Decided, and not built |
| 61 | The operations by which a first-party frontend signs people in, and the step that guards them, are new code that no review has read | 4, 6, 15 | Built, with each rule of the sign-in pages shown by a test to hold on the new path, and reviewed, before a real person signs in through it | New. Not built |
| 62 | The independent security test tries the first-party operations with a marked key, with an unmarked one, and with a handle and a key that do not belong together | 4, 6 | Nothing. It comes before the first real payment (row 23) | New, and open |
| 63 | A marked key that has outlived its maker keeps working and is reported. Answering the report, with a new key and the old one revoked, is a person's step | 6 | Written down as a procedure, with the role that answers | New. Procedure |
| 64 | The development key is published in the repository and, once the frontend signs people in, passes sign-ins. On a development site that is reached from other machines, anyone there can call the first-party operations with it | 6, 14 | Nothing. Accepted for a development machine, which holds no real key and no real data (row 13, OPS-33) | New. Accepted |
| 65 | The review of the corrections to phase 2's ground and to the contract generator found 58 defects: 2 rated high, 26 medium and 30 low. The two rated high: the check that keeps a card number out missed a number against a letter or run on into more digits, and a membership that ended long ago counted as running where its holder is suspended | 2 | Nothing. This review is brought up to date before the first real payment (row 24) | New. Closed for both, with tests (R317, R320). A step taken off a route is now reported (R325), and `mh update` runs the check of what still stands at its stand-in (R328). Left: the three payment providers' suites do not yet run the case of a payment company that takes the money and does not answer, and the fixes have not been reviewed |
| 66 | No payment provider has been run against a real account or its sandbox. The three that are built are written to their payment companies' published documentation, and their recorded fakes answer what the code expects | 10 | Nothing. Before a payment provider is switched on: its tests run in the payment company's sandbox, and each point that is still to confirm settled (R365) | New, and open. To confirm |
| 67 | The whole body of every incoming call is stored as it arrived, unencrypted. It is in every backup, and it is shown under a permission. Square's notices carry a card's first six and last four digits, its expiry and a fingerprint, and AffiniPay's carry the cardholder's name, address and expiry. So the rule that nothing of a card is held but display hints is not kept for the calls a payment company sends | 11 | Nothing, while no payment provider is in use. Before one is switched on: fixed as R350 rules, with the suites holding every receiver to it | New, and open. A review rated it high. Ruled, and the fix is in hand |
| 68 | A genuine call whose sender cannot be asked in five tries, about an hour and a half, is refused for good. A large one loses its body, the sender was already answered and does not send again, and nothing alerts. A payment received can be dropped so | 11 | Nothing. Before a payment provider is switched on: fixed as R354 rules, with a test | New, and open. A review rated it high. Ruled, and the fix is in hand |
| 69 | A notice that is proven by asking back and names no id of its sender's is worked again each time it is posted, and PayPal's legacy notices are so. A sender's id is also removed with its row after the days a row is kept, so an event that has one can be replayed after that | 11 | Nothing. Before the legacy listener is switched on: fixed as R353 and R356 rule, with tests | New, and open. A review rated the first high and the second medium. Ruled, and the fix is in hand |
| 70 | A provider answers that nothing was done where it cannot tell. PayPal's does for a conflict answered to a capture or a refund. AffiniPay's does where the gateway says that a charge exists and the read that follows misses. Square's does for an accepted call whose answer lacks the payment. The core would then take money that may have moved as not moved | 10 | Nothing. Before a payment provider is switched on: fixed, each with a test | New, and open. A review rated the first high and the others medium |
| 71 | AffiniPay's provider refuses, as forged, a genuine event about a transaction that the system did not make, such as a refund made in the gateway's own dashboard. The refund is never reported, and each such event is counted against the gateway's address | 10, 11 | Nothing. Before the provider is switched on: fixed, with a test | New, and open. A review rated it high |
| 72 | The page where a fresh proof is given shows the payer, the amount and the method of any order to pay out a credit to any signed-in person who names the order, and so tells a real order from a made-up one | 4, 8 | Nothing. Before an order to pay out a credit is made for a real person: fixed as R334 rules, with a test | New, and open. A review rated it high. Ruled, and the fix is in hand |
| 73 | Recording a payment made outside fails, with a fault of the server, on an invoice that has a line that gives back or a line priced at nothing. Cash cannot be recorded against an invoice for a change of plan | 2 | Nothing. Before the ledger holds real money: fixed, with a test | New, and open. A review rated it high |
| 74 | Stored files are in no backup. A restore brings back the record of every file and the key of every encrypted one, and no file | 13 | Nothing, while no file is kept. Before the first file is kept: fixed as R346 rules, and one restore tested with files | New, and open. A review rated it high. Ruled, and the fix is in hand |
| 75 | Three things the ledger's writes get wrong. A write of money made by hand that is sent twice without an idempotency key is recorded twice. An amount waived or a void that finishes a line runs nothing of what follows the line, so a term finished that way is never recorded. And what a credit paid of a line cannot be given back | 2 | Nothing. Before the ledger holds real money: fixed as R332 and R333 rule, each with a test | New, and open. A review rated them medium. Ruled, and the fix is in hand |
| 76 | The ledger's answers do not all keep the rule that a person is named whole or not at all (R129). A caller who may not see a person's money can count that person's invoices and payments. A caller who may not see a payer's name still reads invoices, payments and balances by the payer's id. Raising an invoice answers a payer whom the caller may not be given differently from an id that names nobody | 8 | Nothing. Before the ledger holds real people's money: fixed, each with a test (R336) | New, and open. A review rated them medium |
| 77 | Two things about Square. The token that the provider asks for has full authority over the Square account, and the manifest says that it holds a short list of permissions. A refund is not checked against the charge it names, so any payment of the account, a sale at the register included, can be refunded through the provider | 10 | Nothing. Before the Square provider is switched on: the board reads the first and accepts it, or waits for a scoped token (R364), and the second is fixed, with a test | New, and open. A review rated both medium. The first is ruled |
| 78 | A stranger can make the door for incoming calls work for them. A call to be asked back is stored whole, and its sender is asked, before anything counts it. At PayPal's address each unproven call can make the door fetch a certificate, a form with very many fields makes the provider fault and alert, and a call that names a certificate at any of PayPal's hosts raises the error alert. Another PayPal account's genuine notices can put PayPal's own address over the limit, so that the hackerspace's notices are turned away | 3, 11 | Nothing. Before a payment provider is switched on: fixed, each with a test (R355) | New, and open. A review rated three of them medium and two low |
| 79 | A saved method's token is stored and queued unencrypted as a call's record key, since AffiniPay names a saved card's event by the card's id. The provider's list of saved cards also gives a card's token as its customer reference | 11 | Nothing. Before the AffiniPay provider is switched on: fixed, the first as R352 rules, each with a test | New, and open. A review rated the first medium and the second low |
| 80 | The medium and low findings of the reviews of the ledger, pricing and stored files, and of three payment providers and the calls they send, which this review did not check one by one. The two found 131 defects: 9 rated high, 62 medium and 60 low. Rows 67 to 79 are those that bear most on the ledger and on switching a payment provider on | 2 | Nothing. Each closed, or accepted in writing, before the first real payment | New, and open. Their fixes are ruled (R332 to R365) and in hand, and are not in the code yet |
