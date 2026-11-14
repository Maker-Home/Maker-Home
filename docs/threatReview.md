# MakerHome, the Tampa Hackerspace member system: threat review

**Status: draft, not yet signed off.** The project lead signs this review off before the first import of real people (`design.md` MIG-30, SEC-30). It is brought up to date, and signed off again, before each later phase puts new data at stake: the first real payment, and the first door or device the system opens.

## 1. What this is

`design.md` asks for a written threat review before the mirror of Wild Apricot holds real people (MIG-30). A threat review says what is protected, from whom, how, and what is left unprotected. This one is written for the board, which answers for the members' data, and for whoever carries out the independent security test before the first real payment (SEC-30, SEC-50).

It reviews the system as it is specified in `design.md` and as it is built. What is built is phase 1, Foundation (`design.md` section 18): people, sign-in, roles, the audit trail, rate limits, providers, hooks, notifications, queues, the admin screens, backups, and the import that mirrors Wild Apricot. Payments, the portal, events, identity documents, readers and doors are specified and not built. A section says where its protections belong to a later phase, and the review of that part is written when its phase is built.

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
| A volunteer | An admin: a person signed in with a role, who looks at or does more than the role is for |
| A stolen sign-in | Someone who holds another person's password, mailbox, phone or signed-in browser |
| A stolen key | Someone who holds an integration key, a client's secret, a personal token or a link from a message |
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
- **Open defect.** A review found it, and the code as it stands still has it.
- **Reported.** The last review found it and rated it medium. Its fix is in the round in hand, and this review did not check it against the code again.
- **To confirm.** A fact nobody has checked yet.
- **Asked.** A proposal that is built meanwhile and waits for the project lead's answer.
- **Procedure.** It depends on people and not on code.
- **Independent test.** Only the independent security test can show it.

**The reviews of the code.** Three independent reviews read the code of phase 1, part by part, for security and for correctness. Most of what they found is fixed. The fixes from the last of the three are in hand, and are not in the code this review read. Where a defect that a review rated high is still in that code, the section it belongs to says so. The reviews rated many more defects medium or low. Those of the last review that weaken a protection named here are marked Reported in their sections. This review checked none of the medium and low findings against the code one by one (section 17). The design also holds rules that were proposed while those reviews were settled (R91 to R109), and the code that follows some of them is in the same fix round. Two rounds of work came after the code this review read: that fix round, and one that closes gaps this review lists as not built. What they chose is in the design as R134 to R160. This review's lists of what is left, and rows 1 to 4, 6, 7, 10, 12 to 15 and 22 of its closing table, are read again against that code before the sign-off.

## 3. The public side

**At stake.** That honest people can use the system, that a stranger cannot fill someone's mailbox through it, and that nobody can learn from it who is a member.

In phase 1 the public side is small. It is the public pages of the reference frontend, the sign-in pages (section 4), three public operations of the API (health, the specification and the organization's details), the token address (section 5) and the address where a provider calls in (section 11). No public form takes a payment, a registration or a membership yet.

**Who, and from where.** A stranger, through the front. A stranger or a member on the building's own network, who does not pass the front.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| SEC-1, API-10 | No operation exists without a declared permission, rate limit class, proof and scope | Test: `server/tests/Unit/Api` walks every route and fails one that lacks a declaration. Each part has a declarations test of its own under `server/tests/Feature` |
| SEC-7 | Every operation is limited by source and, where it matters, by target. An admin can block an address or a range | Test: `server/tests/Feature/RateLimits`, `server/tests/Unit/RateLimits` |
| SEC-14 | A page that sends a message to an address a stranger typed is limited for each address | Test: `server/tests/Feature/SignInPages`, `server/tests/Feature/Notifications` |
| SEC-16 | The pages answer the same way whether or not an address is on file | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn`. They compare the answer and the work done. The time taken is not measured |
| SEC-17 | Every input is checked against what its operation declares, and a field it does not declare is refused | Test: `server/tests/Feature/Api`, `server/tests/Unit/Contract` |
| SEC-48 | A request has a largest size and a list a largest page | Test: `server/tests/Unit/Api`. The time limit on a request has no test |
| SEC-10 | Every id that leaves the server is a long random value. A record that is not the caller's is answered exactly as one that does not exist | Test: `server/tests/Feature/Api`, `server/tests/Feature/People` |
| SEC-62 | An answer to a signed-in caller or a key says that it must not be stored along the way | Test: `server/tests/Feature/Api`, `referenceFrontend/tests/Unit/Http/Middleware` |
| SEC-55 | The server's own limits are complete with no front at all | Test: `server/tests/Feature/RateLimits`, which runs with no front |
| SEC-63 | Every automatic brake states who can trip it and what it costs an honest person | Review |

**What is left**

- **Not built.** The defenses against card testing and seat hoarding, and the challenge on public forms (SEC-12, SEC-13, SEC-15). The forms they protect are phases 2 and 3. The interface for a challenge provider and a stand-in for it exist.
- **Not built.** The origin rule (SEC-49). The server sends nothing about origins. That keeps an answer to a credential unreadable from another site, which is the rule at launch. Public reading from another site waits for it.
- **Not built.** A published security contact (SEC-31).
- **Reported.** Two of the pages that email a link do not count by the address the link goes to, so SEC-14 does not hold on them yet.
- **Accepted.** The costs in the table of SEC-63: a person who shares an address with an attacker waits, and anyone who knows a person's address can slow that person's sign-in. Nobody is locked out.
- **Independent test.** Whether the answers of SEC-16 take the same time. Whether the limits hold against many addresses at once. What the front's own settings let through (section 16).

## 4. Signing in

**At stake.** A person's account. Through an admin's account, everything that admin's roles may do.

**Who, and from where.** A stranger who guesses passwords or asks for links. Anyone who knows a person's email address. A stolen sign-in: a password, a mailbox, or a browser left signed in. A volunteer who may change how another person signs in. The front's operator, who can read what is typed (section 16).

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| API-13 | A password, a link and a second factor are given only on the server's own sign-in pages. No frontend and no operation takes one | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn` |
| SEC-20 | A password is kept under a slow hash and has a least length. Wrong guesses slow down and never lock the person out. A link works once, within minutes, after a press, and signs in the browser that opened it | Test: `server/tests/Feature/SignInPages`, `server/tests/Unit/SignInPages` |
| SEC-2 | Everyone who holds a role gives a second factor, and a role's powers do not start without one. Wrong answers are counted for the person | Test: `server/tests/Feature/SecondFactor`, `server/tests/Feature/SecondFactorPages`, `tests/e2e/signIn` |
| SEC-21 | A sign-in session ends when it sits idle too long, at a greatest age, on signing out and when it is ended from elsewhere. A role's powers are live only for a set time after the second factor | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SecondFactor` |
| SEC-59 | A sensitive action asks the person to prove again who they are. The proof counts for that one action, and only the browser of the session that asked can give it | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/SecondFactorPages`, `referenceFrontend/tests/Feature/Admin` |
| SEC-61 | A lost second factor is reset by a system admin, with a fresh proof of their own. It is recorded, and the person and every system admin are told | Test: `server/tests/Feature/SecondFactor`, `referenceFrontend/tests/Feature/Admin` |
| MEM-21 | A sign-in address is changed by the person with a fresh proof, or by a volunteer who first checks a photo ID. The old address is told | Test: `server/tests/Feature/People`, `server/tests/Feature/SignInPages` |
| MEM-10, SEC-21 | A suspension ends every sign-in session of the person. A changed password, a changed address and a reset second factor end every other one | Test: `server/tests/Feature/SignIn`, `server/tests/Feature/People` |
| NTF-9 | A change to how a person signs in is told to them on every channel they have | Test: `server/tests/Feature/Notifications` |
| SEC-18 | The pages set one cookie, for their exact host and unreadable by scripts, carry a content security policy, and refuse a form that lacks the session's secret | Test: `server/tests/Feature/SignInPages`, `tests/e2e/signIn` |
| AUD-3 | Each sign-in, each proof and each change to how a person signs in is recorded | Test: `server/tests/Feature/SecondFactor`, for a second factor set up, removed or reset. A sign-in or a proof that is refused is not recorded yet (below) |
| OPS-37 | The sample admin of a development machine, who signs in with a known password and no second factor, exists nowhere else. Two checks that do not depend on each other hold that | Test: `server/tests/Feature/SignInPages`, `server/tests/Feature/SecondFactorPages` |

**What is left**

- **Open defect.** A link that confirms a new sign-in address still works after the session that asked for it has ended, or after the password has been changed. Someone who held an account for a moment can ask for the change, and finish it after the owner has taken the account back.
- **Open defect.** A merge of two people's records takes no account of either person's second factors. What the record kept then holds is not decided by any rule.
- **Open defect.** The sign-in pages' own browser session lasts two hours. After that the browser can give no fresh proof until the person signs out and in again. An admin whose role powers have lapsed has no page on which to give the second factor again. Both stop an honest admin from working. Neither lets anyone in.
- **Open defect.** When a person's address for messages is changed, the address it replaced is not told.
- **Reported.** A person's unused links outlive a change of password or of sign-in address, and the command that signs everyone out. Guesses sent together are not slowed, for a password or for a second factor, and an authenticator's code can be guessed at a steady rate with no end. The rules that close this are R97 and R98. A typed password is kept in the session the pages hold for that browser when a form fails its checks, and so is a link's secret. A sign-in or a proof that is refused leaves no record of any kind (AUD-3, SEC-28). A sign-in from a new device is not announced. A reset or a removal of a second factor can leave a short password as the only factor, which R99 closes.
- **Not built.** The check against known-breached passwords. The seam for it and a stand-in that knows none are proposed (R119). Which source fills it is to confirm.
- **Not built.** A person given a role is not led to set a second factor up. The role's powers are held back until they do, so the gap costs time and gives nothing away.
- **Not built.** The screen on which a volunteer gives a person a sign-in address after checking a photo ID. The operation exists. Until the screen does, only a system admin can be given a first sign-in.
- **Not built.** The link that confirms an address a person typed for their own messages (R120).
- **Accepted.** A member who has no second factor is as safe as their mailbox, because a link sent by email signs them in (D110). An admin is not, because of SEC-2.
- **Accepted.** The passkeys package the second factor is built on has not reached its first full version (OPS-18).
- **Independent test.** Guessing and flooding against the pages as a stranger would. Whether a sign-in can be fixed on a victim's browser or carried to another. The passkey exchange.

## 5. Tokens, clients and personal tokens

**At stake.** A token stands for a signed-in person at the API. A client's secret lets a program receive people's tokens. The key pair that signs tokens lets tokens be made.

**Who, and from where.** A stolen key: a token or a renewal value copied from a frontend's session store, a client's secret, a member's personal token left in a script. A stranger at the token address. A volunteer or a stolen sign-in that registers a client of their own. The server or a backup.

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

- **Open defect.** At the token address a frontend's allowance is one count, shared by everyone who signs in through it. One browser can spend it and keep everyone else from signing in or renewing for a time. The design's answer is R109, and its code is in the fix round.
- **Reported.** Anyone who names a client's public id can make the server check a secret for it at full cost, hundreds of times a minute from one address, and a refused client secret is not counted as a refused credential.
- **Accepted.** A frontend's session store holds the token of everyone signed in through it (SEC-19). Whoever reads that store acts as those people until their sessions end. The response is to sign everyone out (`workflows.md` W-115).
- **Not built.** Consent, scopes for apps and clients that run wholly in a browser. They come with members' apps, which are marked Later.
- **Independent test.** The exchange at the two standard addresses as an attacker would try it: a return address that nearly matches, a request with no PKCE, a code or a renewal value replayed, a token signed with another key.

## 6. Integration keys and the frontend's key

**At stake.** An integration key acts with no person present, from anywhere, for as long as it lives. The frontend's own key is believed when it states the address a person is calling from.

**Who, and from where.** A stolen key, pasted somewhere public or taken with the program that holds it. A volunteer who makes a key that outlasts their role. A stolen admin sign-in that makes a key to keep a way in.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| API-22 | A key is long and random, has a prefix that a search can find, is shown once, and is kept as a hash | Test: `server/tests/Unit/IntegrationKeys`, `server/tests/Feature/IntegrationKeys` |
| PRM-12 | A key never holds more than its maker. At each call it holds only what its maker's roles still give, and nothing while its maker is suspended | Test: `server/tests/Feature/IntegrationKeys` |
| PRM-14 | A permission that is for a person only never goes to a key | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/Permissions` |
| SEC-59 | Making or replacing a key asks for a fresh proof each time, and revoking one asks for a recent proof | Test: `server/tests/Feature/IntegrationKeys`, `referenceFrontend/tests/Feature/Admin` |
| API-17, SEC-54 | A frontend's key holds one permission, stating the caller's address. It reads no record. A stated address is believed from such a key and from nothing else | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/RateLimits` |
| PRM-12, REP-7 | A key that reads the personal data of more than one person needs the export permission and an end date, and each pull it makes is recorded as an export | Test: `server/tests/Feature/IntegrationKeys` |
| INT-14 | Each key shows when it last called, and a key that goes quiet is announced | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/Queues` |
| SEC-28 | A call from an address not seen before for that key is counted as a security event | Test: `server/tests/Feature/IntegrationKeys`, `server/tests/Feature/RateLimits` |
| D127, NTF-5 | The board is told when a key that reads personal data is made | Test: `server/tests/Feature/Notifications` |

**What is left**

- **Not built.** The first frontend's key cannot be made on a new install. A key is made only from the admin screens, and the frontend that serves them makes no call without a key. The command line makes it under R111, which is asked (question 70).
- **Not built.** The daily summary to system admins of the keys made and replaced (SEC-28). A key used from a new address is counted and alerts nobody (section 9). The alert on a key whose volume is far from its norm is not built.
- **Not built.** The report of PRM-8 does not list the keys that read personal data, or the keys whose maker no longer holds what the key holds.
- **Not built.** A reader's key, the card system's key and the rule that they work only from the building's own network (SEC-22, SEC-60). They are phase 4.
- **Accepted.** A key works from anywhere (D105). A stolen key works until someone revokes it, and revoking is a person's step.
- **Asked.** Whether a key stops when its maker steps down is question 68. The proposal, R71, is what is built.

## 7. Permissions and roles

**At stake.** What each volunteer can see and do. One wrong grant of the system admin role gives a person the whole system.

**Who, and from where.** A member who calls an operation meant for admins. A volunteer who tries to raise themselves. A stolen sign-in of an admin. A mistake by a system admin.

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

- **Open defect.** A role that a merge moves to the record kept is announced by no hook, so the notice that a role was given is not sent for it. The job that announces a role ending by its date looks back one week and no further.
- **Not built.** Who may have a shell on the server is recorded nowhere in the system (PRM-8, OPS-31).
- **Not built.** A role limited to one shop, one course or one mailing list (PRM-5). The instructor's and the shop steward's starting roles are left out until it is, so that neither is held over everyone (R59).
- **Not built.** The age bands have no screen of their own. They are changed as one raw setting, which invites a mistake.
- **Accepted.** No action waits for a second person (D127). A system admin, or whoever holds a system admin's password and second factor, can do everything at once. The board is told afterwards of five acts, and two of the five are not told yet (section 10).
- **Asked.** Which volunteers see which fields of a person is question 67. The proposal, R76, is what is built.

## 8. People's data and who sees which field

**At stake.** The name, contact details, date of birth, emergency contact and guardians of every member and former member, people under 18 among them, and what admins have written about them.

**Who, and from where.** A member who asks for another person's record. A volunteer who looks at more than their work needs. A stolen sign-in of an admin, which reads the roll a page at a time. A key or a webhook through which data leaves. A mistake: two records merged that are not one person.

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
- **Open defect.** A list of people filtered by standing and sorted by when each was made can repeat or skip a row from page to page. Nothing leaks by it.
- **Reported.** A queue's item about a person gives that person's id to a caller who may not see them, and a note on an item names its writer the same way. The rule that closes it is R106.
- **Accepted.** Every volunteer role can find any person by name (R76).
- **To confirm.** How long each kind of record is kept is written policy that does not exist yet (question 37).
- **Independent test.** Reaching another person's record by every way an id travels: a path, a filter, a sort, a queue's item, a message's record, the audit trail.

## 9. The audit trail and the logs

**At stake.** The record of who did what, which is the evidence after a breach. The logs, which hold ids and addresses and must never hold a secret.

**Who, and from where.** A volunteer who wants an act not to show. The server or a backup: someone with the database itself. A stolen sign-in of an admin, reading the logs. A mistake that writes a secret into a log.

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

- **Open defect.** The web server's own log writes the address of every request, and the secret of a sign-in link is in its address. So that log holds every link's secret (LOG-3).
- **Not built.** Nobody is alerted. Rate limit hits are shown on a screen. Every other security event is counted and shown nowhere, and none sends a message (SEC-28). An error raises no alert of its own (LOG-5). Permission refusals are not counted, and neither is a refused sign-in (section 4). System admins get no daily summary of keys.
- **Open defect.** The daily summary that a queue posts to an admin channel is never posted. The job needs someone to be acting, and when the scheduler runs it nobody is.
- **Not built.** Reading the before and after of a sensitive field. They are withheld from everyone, which errs on the safe side. The rule proposed is R116.
- **Not built.** Export of the trail (R113), and finding the entries about one person from that person's page.
- **Not built.** One id that ties a click in the frontend's log to the server's (LOG-2), and a log line for a provider call that succeeds or a job that runs (LOG-1).
- **Accepted.** Someone with the database itself can rewrite the trail. The fingerprints and the copy show it only while the copy is out of that person's reach, and the copy goes to a folder (D180).
- **To confirm.** The list of tables that are working state, and so outside the trail, is still to be reviewed (R48).
- **Procedure.** Who may read the copy of the trail. Until alerts are built, who reads the limits screen, the stored log and the system faults queue, and how often.

## 10. Providers and outgoing calls

**At stake.** A provider is code that runs with the server's privileges and holds a key to an outside account: the mail sender, the chat workspace, Wild Apricot. A call the server makes to an address from a setting could be turned on the building's own network.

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

- **Open defect.** No call to the chat service works: the locked HTTP library refuses one option the provider passes. A real send by email or chat ends in a fault after the outside system has taken the message. So a security notice may be recorded as failed although it was sent, and a notice by chat is not sent at all.
- **To confirm.** No provider's tests go through the real HTTP client, which is why that defect passed them. Each provider needs one test that does.
- **Reported.** The mail provider is handed a service that reaches the whole application, which is more than a manifest should be able to name (SEC-25). Its fetch of the mail service's signing certificate goes around the one checked call (SEC-65).
- **Not built.** The check of dependencies for known vulnerabilities (SEC-27).
- **Not built.** Telling the board when a provider's keys are changed, and when a webhook starts to carry personal data to an outside address. They are two of the five acts of D127.
- **Not built.** Anything that stops a development machine from sending through a real provider once real keys are typed into it (OPS-6).
- **Not built.** Only waiting incoming calls stop a provider from being switched off. Chat accounts tied to it, the backup setting that names it and an import under way do not (INT-15).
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
| OPS-13, INT-9 | A call is proven at the door, stored and answered at once. Calls for one record are worked in the order they came, and each can be seen and replayed | Test: `server/tests/Feature/IncomingWebhooks` |
| SEC-7 | Refused calls are counted against their address. A body has a largest size, a refused body is kept only in part, and stored calls are purged | Test: `server/tests/Feature/IncomingWebhooks`, `server/tests/Feature/RateLimits` |
| SEC-45 | Where there is a choice the server fetches a provider's reports and gives it no address to call | Review |
| MSG-6, NTF-9 | A bounce or a complaint lists the address. A security notice that goes everywhere still reaches a listed address | Test: `server/tests/Feature/Notifications` |

**What is left**

- **Open defect.** The mail service's signing certificate can never be fetched, for the same refused option as in section 10. So no bounce or complaint notice is ever proven, and none is acted on. Nothing is let in by it. Bounces and complaints go unlearned.
- **Reported.** A malformed notice with no signature makes the mail provider fault where it should be refused. A bounce is listed for an address read from the notice, and not for the address the message was sent to, which is what R104 asks.
- **Not built.** Payment notifications, and proof by asking the provider back (INT-16, PAY-54). They are phase 2, and they raise what is at stake here from a silenced address to money.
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

- **To confirm.** The Wild Apricot provider passes the HTTP library the same option that makes every call of the chat provider fail (section 10), and its tests use a recorded account and not the real client. So a real read may be refused at its first call. One real dry run settles it.
- **Not built.** The mirror does not follow a change of household at the source. A person who left a family membership there keeps its standing here.
- **Not built.** Settling a record that is gone from the source (R117), following a change of plan, linking a record by hand, and a comparison that names the records that differ. Until they are built a comparison cannot come out clean.
- **Not built.** Three rules that are proposed and in hand: a paid period is never changed (R125), a run reads by id (R126), and a place in a household starts with the household's membership (R118).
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

- **Not built.** Replacing the master key cannot be finished. The values the audit trail keeps apart are counted and not encrypted again, so the retired key has to stay in the environment (SEC-64, `workflows.md` W-115).
- **Not built.** The restore test cannot run under the database account production uses. It needs a function that a database superuser installs once, and nothing hands that person the statements. So the tested restore that MIG-30 asks for cannot pass on a real host yet.
- **Open defect.** A backup that has gone stale leaves the system faults queue after a set number of hours although it is still stale. With no alert built (section 9), a backup can fail unseen.
- **Not built.** `mh update` takes no backup before it migrates (R124).
- **Accepted.** Backups go to a folder (D180). Whether a copy leaves the building depends on how that folder is set up. A fire or a theft can take the server and its backups together.
- **Accepted.** The master key is in the environment of the machine, so that the server starts by itself after a power cut (D129). Whoever can read the running machine reads everything it holds.
- **Procedure.** Where the sealed copies are, which roles hold them, and a restore tested with those copies and not with the keys on the machine (OPS-30).

## 14. The command line and the host

**At stake.** A shell on the server is above every permission. It reaches the database, the master key, and the command that makes a system admin.

**Who, and from where.** The server or a backup: the machine stands in a building that members enter at any hour. A person who has left the system admin role and still has a shell. A member's device on the building's network. A mistake at the command line. A convenience meant for development that is left on.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| OPS-31 | A shell is limited to named system admins. A write from the command line names the person it is made for, and the trail records the host and the account | Test: `server/tests/Feature/Audit`, `server/tests/Unit/Audit`, `server/tests/Feature/SignInPages`, `server/tests/Feature/SignIn`. Who has a shell is procedure |
| SEC-29 | Signing everyone out is a command on the server, with no operation, screen or permission, so nothing on the internet can trigger it | Test: `server/tests/Feature/SignIn` |
| OPS-9 | No set-up page is open to the web. The first system admin is made from the command line | Test: `server/tests/Unit/Api` holds every route on the server to a known list |
| OPS-15 | A one-off script is a dry run unless told otherwise | Test: `server/tests/Unit/Console` |
| OPS-12 | Only a job that declares itself schedulable can be scheduled from a screen, and scheduling asks for a fresh proof | Test: `server/tests/Feature/Scheduling` |
| OPS-37, SEC-4 | A host that does not say it is a development machine or a test run is production. The sample admin, the sample data and the browser tests' fixture address exist nowhere else | Test: `server/tests/Feature/SignInPages`, `server/tests/Unit/Stage`, `server/tests/Unit/Backups` |
| OPS-26 | The committed container files hold development values and no real secret | Review |
| OPS-29 | The machine is in a locked enclosure and its disk is encrypted | Procedure |
| SEC-46 | Members' and visitors' devices reach the server on the web port only | Procedure |

**What is left**

- **Not built.** Anything that runs the system on a real host: a production arrangement, the environment it needs, and written steps to install from nothing (OPS-19, R110, question 69).
- **Not built.** The command line does not yet reset a lost second factor (SEC-61, OPS-31). A sole system admin who loses theirs cannot be let back in.
- **Not built.** `mh update` cannot restore the version it replaced. The health address cannot say that the server is failing, and nothing reports a scheduler or a worker that has stopped.
- **To confirm.** On the real host, that it is not named a development machine: signing in as the sample admin is refused, the fixture address does not exist, and errors show no detail.
- **Procedure.** The enclosure and who holds its key. The encrypted disk. The list of who has a shell, and taking it from a person who leaves the role. The firewall and the part of the network the server sits on.
- **Independent test.** The host and the building's network are outside the code. The test should take them in.

## 15. The reference frontend

**At stake.** The frontend holds the token of everyone signed in through it. Its pages are what admins trust, and a script that ran on any of them could act as the person looking at it.

**Who, and from where.** A stranger or a member whose text is shown on a page an admin opens. A stranger whose own site sends a request with the victim's cookie. A stolen key: the frontend's key, its client secret or the key of its session store. The server or a backup, here meaning the frontend's own host.

**Protections**

| Protection | What it does | How it is checked |
|---|---|---|
| P2 | The frontend has no database and no private way in. It uses only the published API | Test: `referenceFrontend/tests/Feature` |
| SEC-18 | Every page carries a content security policy with nothing inline and no other host. The one cookie is for the exact host and unreadable by scripts. A state-changing request passes Laravel's forgery check | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Http/Middleware`. Every spec under `tests/e2e` fails on a breach of the policy or a request to another host |
| SEC-19 | The session store is encrypted with a key of the frontend's own. The cookie names an entry and holds no token, and is replaced at sign-in. Text that people write is shown as plain text | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Services/SignIn` |
| SEC-62 | A signed-in person's pages are not stored along the way | Test: `referenceFrontend/tests/Feature`, `referenceFrontend/tests/Unit/Http/Middleware` |
| SEC-59 | A fresh proof is given on the server's pages and the frontend only carries the person there and back, so a typed secret never reaches one of its pages | Test: `referenceFrontend/tests/Feature/Admin` |
| SEC-54 | The frontend works out the caller's address in a function of its own, held to the same cases as the server's | Test: `referenceFrontend/tests/Unit/Services/Api` |
| API-3 | A refusal shows the sentences meant for the person, escaped, and never the developer's message | Test: `referenceFrontend/tests/Feature` |
| SEC-47 | What the admin menu offers is a convenience. The API decides every call again | Test: the server's, in sections 3 and 7 |

**What is left**

- **Not built.** The browser test that SEC-18 asks for, which sends a state-changing request from a sibling host name and expects a refusal.
- **To confirm.** That the browser specs for the admin screens and for the second factor's pages have been run and pass. They were written with those screens.
- **Not built.** A way from the frontend to the page where a person changes their password, sign-in address or second factor, and the step that brings back lapsed role powers (section 4).
- **Accepted.** The frontend is inside the trust boundary for credentials (SEC-19). Its host is protected as the server's is.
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
- **Not built.** The rule that a reader's key works only from the building's own network (SEC-60). It is phase 4.
- **Procedure.** The firewall, the name service inside the building, and the accounts of OPS-32.
- **Independent test.** The whole public face through the front, and the same from inside the building where the front is not in the way (SEC-50).

## 17. What is left, and what must happen before the first import

Every row is from a section above. The last column is what this review proposes must happen before real people's data is imported, and the sign-off is where each is agreed or changed. "Nothing" means the import need not wait for it.

| # | What is left | Section | Before the first import of real people |
|---|---|---|---|
| 1 | No production arrangement and no written install. The tunnel has not been run or stopped on a real host | 14, 16 | Built, written down and tried on the real host. Question 69 answered |
| 2 | The first frontend's key cannot be made on a new install | 6 | Built. Question 70 answered |
| 3 | The restore test cannot run under the production database account | 13 | Built, and one restore tested on the real host with the sealed copies of the keys |
| 4 | Replacing the master key cannot be finished | 13 | Built, and tried once before real data is there |
| 5 | Open defects of signing in: an address link that outlives its session, a merge that ignores second factors, and no way to give a proof or the second factor again once a time has run out | 4 | Fixed, each with a test in the default run |
| 6 | A sole system admin who loses their second factor cannot be let back in from the command line | 14 | Built. Until then at least two people hold the system admin role |
| 7 | One browser can spend a frontend's whole allowance at the token address | 5 | Fixed |
| 8 | The web server's log holds the secret of every sign-in link | 9 | Fixed, and no such log kept from before the fix |
| 9 | Sending by email and chat faults, and no bounce or complaint notice is proven | 10, 11 | Fixed. One real message sent and one real notice proven from the real host |
| 10 | Nobody is alerted: security events, errors and the daily summaries reach no person, a stale backup leaves its queue, and nothing reports a scheduler or a worker that has stopped | 6, 9, 13, 14 | Built and fixed, and one alert seen to arrive. Until then a named role reads the screens each day, by written procedure |
| 11 | Whether the Wild Apricot provider can make a real call at all | 12 | One real dry run, read through the real client |
| 12 | The mirror does not follow a household change or settle a record gone from the source | 12 | Built before a comparison is relied on. The first import may be made without it |
| 13 | Dependencies are not checked for known vulnerabilities, and nothing stops a development machine sending through a real provider | 10 | The check built and run clean. No real key is typed into a development machine, by procedure |
| 14 | The board is not told of a changed provider key or a webhook that starts to carry personal data | 7, 10 | Built |
| 15 | Who has a shell on the server is recorded nowhere, and the report of who may do what is not complete | 6, 7, 14 | The list of shell holders written down and reviewed, by procedure. The report completed |
| 16 | The check for breached passwords knows none | 4 | Accepted for the import, while only volunteers sign in and each role needs a second factor. A source chosen before members claim their records |
| 17 | The host, the keys and the outside accounts: the enclosure, the encrypted disk, the sealed copies, a backup folder on another disk, each account owned by a role | 13, 14, 16 | Done and written down as step 3.1 of `migrationPlan.md` |
| 18 | To confirm on the real host: it is not a development machine, the host names are chosen, and what the tunnel reads is known | 14, 16 | Confirmed. Questions 54 and 57 answered |
| 19 | Tests not written or not known to pass: a request forged from a sibling host name, each provider through the real HTTP client, the browser specs of the admin screens | 10, 15 | Written, and run green |
| 20 | Risks accepted: a member with no second factor is as safe as their mailbox, the front's operator reads what passes, a match by email alone, a provider is trusted code, no second person for a system admin's act, backups in a folder, the master key on the machine | 4, 7, 10, 12, 13, 16 | The board reads them and accepts them with the sign-off |
| 21 | The medium and low findings of the three reviews, which this review did not check one by one | 2, and each section that marks one Reported | Each closed, or accepted in writing |
| 22 | Not built, and not needed for the mirror: the origin rule, reading sensitive values in the trail, export, removing a person's details, the security contact | 3, 8, 9 | Nothing. The security contact is published before the site is announced |
| 23 | The independent security test | All | Nothing. It comes before the first real payment (SEC-30) |
| 24 | Later phases: payments and their notifications, claiming a record, identity documents, public forms, readers and doors | 3, 8, 11, 12, 15, 16 | Nothing. This review is brought up to date before each |
