# Permissions

How the system decides who may do what: where a permission comes from, how the catalogue is made, what a role, a certification, a key and a relationship each give, how one request's check runs, and how a screen draws what a person may not do. The rules are the PRM ids in `requirements/admin.md`; this page explains how they fit together and why, and cites them.

## The endpoint declares, the catalogue follows

Nothing in the system keeps a hand-written list of permissions. Every operation declares, on its route, four things: the permission it requires, its rate limit class, whether it asks a reauthentication, and the token scope it is open to (PRM-1, SEC-1, SEC-7, SEC-59, API-18). The permission is declared by rule and not by key: the route says that the permission follows the path, or names the one part of it that the path does not say, or says that it is a preview of another act, or that it asks the global admin permission, or that it is public. From that rule and the route itself the key is worked out: the area is the area of the API group the controller is filed under, the resource is the last resource the path names, and the action is the method's, view for a GET, create for a POST, edit for a PUT or PATCH and delete for a DELETE, or the verb the path ends in, which is how the API's paths say an act that no standard method says (PRM-1). Publishing a session is a POST to the session's path ending in its verb, so its permission is the events area, the session, and publish.

The catalogue is then generated, with the contract, from what every operation declares: one entry for each key some operation asks, with the words a screen shows for it, grouped by area and then by the API's own groups (API-1, API-10). It is written as a PHP enum that the code reads and nobody edits, so a permission that no operation declares does not exist, and a key that an operation works out but the catalogue lacks is a permission nobody holds. The same generation writes the contract's statement of who each operation is built in for (PRM-15), so a developer reads from the contract alone what a call asks and whom it is open to.

Two consequences follow. There are no levels: a role, a certification and a key hold permissions one by one, and an operation asks exactly one. And a screen that shows permissions has nothing of its own to keep: it reads the catalogue, draws a row for each of the API's groups with a cell for each of the four actions and a tick for each verb, and that is why every screen that sets or shows permissions looks the same (ADM-3).

## How a route declares its permission

By default an operation declares nothing beyond its route, and the key follows from the rule above. A route writes something only where the operation departs from the rule, in one of these departures, each a form of the one middleware `CheckPermission`.

| Departure | The route says | What it asks |
|---|---|---|
| **A part of the record.** A path below a record that names one of its own facts or files (a photo, an area's hours), or a note or a picture added to it | "A part of" its record, or nothing where the part is given apart and has its own name | The record's view for a GET and its edit otherwise, or the part's own |
| **A preview.** A GET that says what an act would do, or a POST whose path ends in `preview` | The act it previews, with whom it is built in for, none whom that act is not | What that act asks |
| **A small act that shares its record's permission.** A custom method with no consequence of its own, as a test of a notification, a link sent again or a plugin's test | The action it asks of its resource | That action of its resource, which another operation of the resource asks by its method or its verb |
| **A second path of a row.** A GET that answers a row's own records another way: its neighbors in a list, its pictures, a list kept with it | The resource's name | View |
| **The resource has another name than the path's last word** | The resource's name | The method's action, or the verb |
| **A person's own sign-in.** One resource, `signIn`, over its paths | The resource's name | The method's, or the verb |
| **All permissions** | All permissions | None |

The route writes one of these:

| The route writes | Meaning |
|---|---|
| `CheckPermission::byPath()` | The rule alone: the path's last resource; the method's action, or the verb the path ends in; the group's area; every record |
| `CheckPermission::byPath(resource: 'roster')` | The resource has another name than the path's word: a second path of a row, a thing the API names two ways, a create of a record read under another name, a person's own sign-in |
| `CheckPermission::partOf('session')` | A part of the record: view for a GET, edit otherwise. Held by the census of parts. Never on a path that ends in a verb |
| `CheckPermission::byPath(action: 'edit')` | A custom method that asks an action of its resource other than its verb, one another operation of the resource asks by its method or its verb |
| `CheckPermission::preview('retireArea')`, `CheckPermission::preview('changeMembershipPlan', alsoFor: [Relationship::Own, Relationship::Payer])` | A preview: what the act it names asks, built in for whom that act is and for no one else. On a GET, or a POST whose path ends in `preview` |
| `CheckPermission::allPermissions()` | All permissions |
| `CheckPermission::public()` | No permission |
| `CheckPermission::byPath(alsoFor: [Relationship::Own, Relationship::Payer])` | Built in as well: beside its permission, the operation is open to whoever stands in one of the relationships named |
| `CheckPermission::byPath(onlyFor: [Relationship::Own, Relationship::Guardian])` | Built in alone: it asks the mine key and nothing a role is given |
| `CheckPermission::byPath(alsoForEach: ['programId' => Relationship::ProgramInstructor, 'personId' => Relationship::Own])`, `byPath(onlyForEach: [...])` | Built in for a caller who stands in every relationship named, each to the record of its path parameter: both at once |
| `CheckPermission::byPath(inGoodStanding: true)` | Built in for a member in good standing |
| `byPath(ownRecords: true)`, `byPath(eachRecord: true)`, `byPath(addressesPerson: [VisibilityClass::Money])` | What a route says beside its permission |
| `AlsoAsks::using('events.session.create')` | A permission the operation's own code asks a second time, or one that no path names because only a field, a report or a page reads it |

A route never names an enum case. It names a resource by its word, and only where the rule does not; a word the catalogue lacks is a permission nobody holds, so the operation fails closed and the new case shows in the generated enum's change. A verb is never written on a route as a permission, and no form gives a verb's path another action: a verb is a case of the catalogue `Verb`, kept by hand with the words a screen shows for it, so adding a verb is adding a case, which is a line a reviewer reads. A part of a record is the one thing a route declares "a part of", and the standards test holds it by a census, `PathCensus::PARTS`, its own list of every route declared so with the type of part: a route declared so and not in the list fails, and so does a line whose route no longer declares it, so a new part is a line a reviewer reads. The checks the standards test makes of these forms are `PermissionRuleWalk`'s header.

## Two types of permission

Where ownership matters a resource has two permissions for one action. The permission for every record is the one a role, a certification or a key holds. The permission for a record that is the caller's own, with mine in its key, is held by nobody through a role: a relationship to the record gives it, and the operation names on its route which relationships those are, the person themselves, their guardian, the payer of their household, the instructor of the session (PRM-15). Such a permission is built in: the code decides who holds it, the contract says who, and a screen that sets permissions shows it only in one closed list, Advanced, as a fact about the system and not a choice an admin makes (ADM-3).

An operation says which it asks. Most ask the every-record permission alone; one that a member uses on their own record asks the mine permission alone; and one that both an admin and the person use, as reading a person's registrations, asks the every-record permission and is open to the mine one, either answering. The two questions are never mixed: a question about every record is answered from roles, certifications and a key's grant, and a question about one's own record from relationships, so a relationship can never be read as a grant, and a grant can never be read as a relationship (PRM-11).

## Where a permission for every record comes from

| Source | Who gets it | How long it counts | What narrows it |
|---|---|---|---|
| A role | A person appointed to it by a holder of the global admin permission (PRM-7) | Until the holding ends or is ended, and only while each certification the role needs counts for the holder (PRM-7) | A limit to one area, program or mailing list, set when the role is given (PRM-5); an end date (PRM-6) |
| A certification that carries permissions | A person granted the certification, by someone who holds what it carries through a role (PRM-7) | While the certification counts: current or due for renewal, and not expired, lapsed or revoked (CERT-6) | Its reach, everywhere, its area or its program, which is worked out from the certification's own area and class and never stored (PRM-5) |
| An integration key | The key, given by its maker from what the maker holds for every record (PRM-12) | For the key's life, whatever becomes of its maker | What it was given; chosen tools and areas; and, for a key tied to hardware, where its hardware is located (HW-3) |
| Good standing | Every person whose membership is in good standing or in grace now | While the standing holds | Nothing: it is marked on the permission itself, and no role or second factor is involved |

A person has the most that any source gives (PRM-4). The global admin permission is one more permission a role gives: a holder passes every check of a permission a role or a certification can give, at every record, money included, and it is still a permission and nothing more, so what the code refuses a person on their own record, changing their own date of birth or raising their own roles, it refuses a system admin too (PRM-3). It is never attached to a certification, because a certification can expire and the power that gives everything must not rest on something that does (PRM-7).

The starting roles are seeded by code, each with the permissions of its work, and are read back on the roles screens and in the report of who may do what (PRM-8); what each holds is the board's to correct. Nothing about a role is in code but that seed: an admin makes, changes and retires roles on a screen (PRM-3).

| Starting role | For |
|---|---|
| System admin | Everything, by the global admin permission |
| Board member | Oversight: reading across the system, the sensitive decisions of the board, exporting personal data |
| Membership | People, memberships, agreements, onboarding, the admins' notes, messages to a person |
| Treasurer | Money: plans and prices, invoices, payments, refunds, instructor pay, the accounting export |
| Events | Programs, sessions, registrations, check-in, instructors |
| Communications | Notifications, mailing lists, broadcasts, documents |
| Employee | The desk: making a person, their names and contact details, the two fields onboarding sets, access cards |

Why a certification can carry permissions at all: a shop steward is a steward because they were trained, and a class's instructor may need to grant its certification or record a step of onboarding. Letting a certification carry those permissions, within its area or its class, puts the power where the training is and takes it away when the training lapses, with no admin remembering to end a role. The guards keep it from becoming a way to raise oneself: only a holder of the global admin permission sets what a certification carries; it is granted only by a person who holds what it carries through a role, never to themselves, so every such power traces back to an appointment; and a holder cannot grant it onward (PRM-7).

## The second factor and the live powers

A permission held through a role or a certification is an admin's power, and an admin's powers are live only after the second factor, and only for a set time (SEC-2, SEC-21). Before that, and after the time runs out, the same person is answered as a member: their relationships still open their own records, and the first permission that only a role would give is refused with the one answer that the second factor is needed, which the frontend turns into the dialog that asks for it over the page (W-62). A personal token carries the roles' permissions only when it was made with the admin work in its scope, and a token issued for one record, as a signing link's is, carries no role at all (API-18, API-24).

## One request's permission check

The API asks the permission function before every operation, as one step among the steps every request goes through, in this order:

```
  request with a credential
       |
       v
  identify the caller          a sign-in session, a personal token, an integration key, or nobody
       |
       v
  rate limit                   counted under the operation's declared class (SEC-7)
       |
       v
  token scope                  a personal token's chosen areas, read or change (API-18)
       |
       v
  permission                   the operation's key, asked of the permission function:
       |                       roles and certifications that count now, a key's grants,
       |                       the global admin permission; or the relationships of a
       |                       mine permission; a refusal is a security event (SEC-28)
       v
  the records in the path      each resolved and asked of the same function for this caller:
       |                       a record outside a limited holding, or a person the caller
       |                       may not see, is answered as an id that names nobody (SEC-10)
       v
  input, version tag, idempotency, reauthentication (SEC-59), transaction
       |
       v
  the operation                which may ask the function again for records its body names
```

The function itself answers "may this caller do this, to this record?" from the caller's roles, the certifications of theirs that count now, their age band, their relationship to the record and the scope of the credential they came with (PRM-11). It is asked three times over in a request, once for the operation, once for each record the path names, and again by the operation for records its body names or lists, and it answers the same way each time, so no path reaches a record that the first question would have refused. The screens ask the same function to decide what to show, and the access decision asks it for the age part of its answer (ACC-2); Laravel's own permission checks are all passed to it and decide nothing themselves.

Each yes that a role or a certification gives stamps the holding's last use, at most once an hour and outside the call's transaction, so that the report of who may do what can show powers nobody uses (PRM-8). The stamp is a fact and never a decision: nothing reads it to allow or refuse.

## What a key may do

A key does whatever its permissions allow, money and an admin's work included (PRM-12, PRM-14). Its maker cannot give it a permission they do not hold for every record, so a key is never wider than the person who made it was at that moment; after that it keeps what it was given for as long as it lives, when its maker leaves, is suspended or loses a role. That is on purpose: a reader at a door or a nightly script must not stop because the admin who set it up moved on. The cost is a key that has outlived its maker, which the list of keys marks and the report of PRM-8 lists for a system admin to replace. A key tied to hardware holds what it was given only where its hardware is located, which is why a reader's key opens the one door its reader stands at (HW-3, HW-5).

The one closure holds for a key and a personal token alike: thirteen operations that change how a person signs in or make a credential refuse them, and nothing else does (PRM-14). No permission is marked as for a person only, and an operation that records who did it records the key. Each operation of the closure declares `ChangesCredentials::using(CredentialChange::…)` on its route, with the case `password`, `signInAddress`, `secondFactor` or `tokenOrKey`; the contract carries it as `x-credentialChange`, and the layer refuses a personal token and a key alone there as `scopeExcludes`. No other code refuses a token for being one, and one route step refuses a key: `NoKeyYet`, declared on an operation that records who did it as a person and does not yet record a key, which comes right after the permission step and answers a key alone `noCredential`, "A key can't do this yet. Sign in as a person to do it.", before anything is read or written. Its operations are one table, `server/tests/Support/Api/KeyCensus.php`: each row is an operation that will record the key, or a fact, an operation whose permission no role gives, so no key holds it, which declares nothing; each type has a count, and a count is only lowered. When an operation records the key, its route line and its row go in the same change. A key alone, and a personal token, stand for a reauthentication.

## Limits and who sees what

A holding limited to an area reaches that area and every area inside it, and gives only the permissions that may be limited to an area; the rest of its role gives nothing, and the holding never counts as the role held, so a limited holding makes nobody a system admin (PRM-5). A list keeps to the areas the caller's limits reach, and a record outside them is answered exactly as an id that nobody has, with the same status and the same words, so a steward cannot learn how many tools stand outside their shop by probing ids. The same shape answers a person the caller may not see (SEC-10): the question "may this caller address this person?" is asked in one place, by the rule that reads a person, and a no is indistinguishable from a person who does not exist.

## How a screen draws what the person may not do

A control the person lacks the permission for is drawn disabled, never left out: an entry of the menu, a tab, a button, a field, a filter. It cannot be pressed, and it says in a few words that the person does not have permission for it, the same sentence everywhere. A control is left out only where it does not apply, as when the record's state rules it out. A record or a field the person may not see is still left out whole: disabling is for acts, not for data (`frontend.md`, Controls a person may not use).

The frontend learns what to disable from the one read of who is calling, which answers the permission keys the caller holds now (API-25). The page's frame asks nothing else, and it decides nothing: a screen still calls the API, which refuses what the person may not do, so a frontend that drew a control enabled by mistake would be refused and would show the refusal. A refusal for a missing permission names the permission in a field of its own, and the refused page draws it with the sentence that a system admin can give a role that holds it, so the person and the admin who helps them see what was missing without reading a log (PRM-8).
