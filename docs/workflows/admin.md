# Workflows: admins

The workflows of the admin's own work: the task lists, the reports, roles and permissions, the system admin's tools and the one-step responses when something has gone wrong. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/admin.md`, and the mechanism of a permission check is `../reference/permissions.md`.

### W-62 An admin sits down to work
1. They sign in with their second factor (W-107) and see their role's task lists with a count on each (QUE-1).
2. They open a task list, a table of its tasks, assign a task to themself so nobody else duplicates the work, and act on it. Anyone who works the list can reassign or unassign it (QUE-2).
3. The task leaves the list when the fact behind it changes. A system fault or a security event leaves when they resolve it, and comes back marked if it happens again (QUE-2).
4. The admin's powers stay live for a set time after the second factor was last given, and for a shorter time when they sit idle. After that the sign-in is a member's: the portal goes on working, and using those permissions again asks for the second factor, in a dialog over the page they are on; on a right answer the page is shown or the form is sent, with no further press. Where the action also asks for a reauthentication, the one answer does both (W-108, SEC-2, SEC-21). A browser that is no longer signed in is shown the sign-in form.
5. An action that asks for a reauthentication asks only where none stands: one that was given covers, for a set time, every other action that asks for one. The actions that change how a person signs in ask each time (W-108, SEC-59).

Which roles work a task list, and whether and where it posts, are set on the list's settings screen, by an admin who holds the permission for it (QUE-3). A screen refused for a missing permission says which permission was missing, and that a system admin can give a role that holds it (PRM-8).

**Needs:** QUE-1 to QUE-4, API-13, SEC-2, SEC-21, SEC-59, PRM-8.

### W-63 The monthly board summary
1. An admin who holds the permissions for it makes the schedule once: the report or a saved view of it, monthly, to the board role and to the board's channel (REP-5). A saved view's parameters are copied onto the schedule, so a later change to the view changes nothing that is sent. Where the report holds personal data, making the schedule asks for a reauthentication (W-108), and the board's role is told (REP-7).
2. On its schedule the summary is built and sent to the board role and posted to the board's channel. Who is in the role is worked out when it is sent. A post to the channel for a report that holds personal data carries the report's name and its day, and no count (REP-5).
3. At every send the schedule checks its maker again: on file, not suspended, and still holding the permissions the schedule needs (REP-5).
4. Each number links to the report behind it, which can be run for any past date (REP-2, REP-4).

**Goes wrong:** the schedule's maker has left, is suspended or no longer holds a permission it needs (nothing is sent, the list of schedules shows that the schedule has outlived its maker, and each send that was due is a fault on the system faults list, W-62).
**Needs:** REP-1, REP-2, REP-4, REP-5, REP-7, SEC-59. **Open:** question 36.

### W-64 The voting roll
1. A board member runs the roll for the day of the meeting: who may vote and who may stand, by the rules on continuous good standing (MEM-17, REP-2).
2. They export it. The roll is personal data about many people, so the export needs the permission for that and a reauthentication (W-108), and it is recorded (REP-7).
3. The vote itself is run outside the member system (`../futureIdeas.md`).

**Goes wrong:** the rule reaches back to days before the mirror (the history here then holds the terms the import rebuilt from Wild Apricot's paid membership invoices, or from the payment company's record for a legacy subscriber, each marked so; a day that neither saw is held by nobody, R494).
**Needs:** MEM-17, MIG-2, REP-2, REP-7, SEC-59, R494.

### W-113 The first system admin, and restoring access
**Who:** whoever installs the system; afterwards, a system admin who has a shell on the server. **Starts when:** the system is freshly installed, or no system admin can sign in.
1. A fresh install has no admin, and no set-up page is open to the web.
2. On the server, the command line tool adds the system admin, naming the person, and prints a one-time link for them; a first system admin is made in no other way, and a later one can be added the same way. The same tool registers the first client, the frontend, for that person, and prints the client's id and its secret once; asked to, it makes the frontend's own key in the same step and prints that once too, and with a further option gives that key the mark that lets the frontend sign people in (API-17). Where a working frontend's key already has that name, as after a lost server, the tool says so and offers to revoke it in the same step.
3. The audit trail records it as done from the command line: the host, the operating-system account, and the person it was done for (AUD-1).
4. That person opens the link on the website, chooses their password and is signed in. The home then asks them to set up a second factor (W-107, W-109), and the admin's powers wait for it (SEC-2). Only a link printed before any website was registered, on a fresh install, opens the server's own pages, where they set their password and a second factor; run again for the same person once the website is registered, the tool prints a new link that opens on the website, and resets nothing while they have no second factor.
5. Signed in, they are asked for what makes the install the hackerspace's own: its name, its logo and the rest (OPS-9). They give the other roles (W-65). The plans are entered by the treasurer's role, which alone creates and changes them (PRM-3).
6. Later, when no system admin can sign in, as when the only one has lost their second factor, the same tool restores access: run for that person, it asks to confirm, resets their second factor and prints a new one-time link (SEC-61). Only the named holders of a shell on the server can run it (OPS-31), and it is recorded the same way.

A frontend whose key has no mark cannot sign anyone in, and nobody can then sign in on it to make a new key on a screen: on the server, the command line makes a marked key for the client on file, for a named system admin, and offers to revoke that client's other frontend keys in the same step (OPS-31, API-17). Every system admin is told the first time a marked key is used, and from where (SEC-28), and the board's role is told when a marked key is made (SEC-59). A later client is registered, changed or removed by a signed-in system admin, with a reauthentication (W-108, API-14). On a development machine the sample data makes a sample system admin, who signs in at once with nothing to set up (OPS-37). On a real host these steps are part of the install, written in the folder `production/` (OPS-19).

**Ends with:** a system admin who can sign in, and a record of how that came about.
**Goes wrong:** the last system admin is about to be removed (refused, PRM-7); a person who has left the role still has a shell (the list of who has one is reviewed with the report of roles and their last use, PRM-8, OPS-31).
**Needs:** OPS-9, OPS-14, OPS-19, OPS-31, OPS-37, API-13, API-14, API-17, SEC-2, SEC-28, SEC-59, SEC-61, AUD-1, PRM-3, PRM-7, PRM-8.

### W-114 The nightly backup, and testing a restore
**Who:** the system; a system admin who has a shell on the server. **Starts when:** each night, by itself; and when a restore is to be tested.
1. Every night a scheduled job backs up the database, encrypts the backup and sends it to the destination set in settings, a folder. The copy of the audit trail leaves the server the same way, and the stored files go with the backup (OPS-3, AUD-6). Old backups are rotated out by the destination's retention policy (OPS-3).
2. As soon as a night's backup is made, the system restores it into a scratch database and checks it (OPS-35).
3. An admin screen shows the last good backup and the last tested restore.
4. To test a restore by hand, a system admin runs the command for it on the server: it restores a backup into a scratch database and checks it, and checks that each restored record of a file has its file (OPS-35).
5. When a backup is needed for real, as after a lost server, a system admin restores it with the command for that, into a new and empty database and never over the live one (OPS-35).

Getting a copy off the premises is left to how that folder is set up (OPS-34). Who watches the backups and who holds the keys is the hackerspace's own procedure (OPS-30).

**Ends with:** a backup in the folder every night, and a restore of it that is known to work.
**Goes wrong:** a backup fails, or the last good one is older than the set time (a fault on the system faults list, W-62, OPS-36); a restore test fails (a fault of its own, and the backup is still recorded as good, OPS-35); the drive the folder is on is not mounted (the backup is refused and reported, and nothing is written to the server's own disk in its place); one stored file cannot be read (the database still gets its backup, the backup of the stored files is recorded as failed and names the files, and the newest backup that holds every file whole is never rotated out, OPS-3); the backup to be tested was made by an earlier version of the code (the test stops before it reads a row and says so, OPS-35).
**Needs:** OPS-3, OPS-12, OPS-14, OPS-30, OPS-31, OPS-34 to OPS-36, AUD-6, QUE-3.

### W-65 Giving a person a role
1. A system admin opens the person and adds a role. Only a holder of the global admin permission gives, changes or ends a role, and can give any role (PRM-7).
2. The screen shows what the role allows: a card for each area, with a row for each of the API's groups and its ticks (ADM-3).
3. They limit it to one shop, program or mailing list if that is all it is for, and give it an end if it is temporary; later, the holding's Change changes the limit or the end in place (PRM-5, PRM-6). A steward is also given from the area's page: Add steward finds the person and gives the role chosen limited to that area, and Remove on a steward's row ends that holding (ACC-29).
4. They reauthenticate (W-108). The role is given at once and recorded, and when the role is system admin the board is told afterwards (PRM-7).
5. The person sets up a second factor before the admin's powers start (W-109, SEC-2).

When a role ends or its holder is suspended, an integration key they made keeps what it was given, and the report of who may do what lists it; a system admin who holds those permissions replaces the key to take it over (PRM-12). The person's own personal tokens hold only what the person may still do (API-18).

**Goes wrong:** someone without the global admin permission tries to give, change or end a role (refused); the admin tries to change their own roles (refused, PRM-7); the role is to be limited to a type of record that none of its permissions can be limited to (refused, PRM-5); a role held with a limit is taken for the role itself (it never counts as the role held and makes nobody a system admin, PRM-5).
**Needs:** PRM-3 to PRM-7, PRM-12, ACC-29, ADM-3, SEC-2, SEC-3, SEC-11, SEC-59.

### W-88 Changing what a role or an age band may do
**Who:** a system admin. **Starts when:** the board changes who is permitted what.
1. They open the role's page, which is its form and holds its permissions as ADM-3 draws them. The age bands are on a page of their own beside it (PRM-9).
2. For a role, they tick the cells and the extra ticks it holds, or open a row and tick its single permissions. They may also say which certifications the role needs: it then counts only while they do, and the screen names the holders who would stop now (PRM-7).
3. For the age bands, they set where the lines between them fall and each band's default for a newly added tool, area or program (PRM-9, AGE-3). The lines for one particular tool, area or program are set on that thing (W-34, PRM-13).
4. Save first shows who is affected and what each gains or loses, listing only what changes, and nothing is saved until they save there; going back keeps what they ticked. They confirm with a reauthentication (W-108).
5. The change applies at once, everywhere: screens, the API and the readers (PRM-11).

For the bands' default lines, the Age groups page shows each band's default and links to the setting; a new tool, area or program copies them into its own lines when it is made, and a default changed later changes nothing already made (AGE-3).

**Ends with:** one place that says who may do what, and a record of who changed it.
**Goes wrong:** the system admin raises what a role they hold themselves gives (refused: another system admin makes that change, PRM-7); a change would leave no system admin (refused).
**Needs:** PRM-1 to PRM-3, PRM-7 to PRM-11, AGE-2, AGE-3, SEC-59. **Open:** question 52.

### W-76 Someone shows up on the night and fills in their own details (*Future*)
**Who:** an admin and a person at the door. **Starts when:** someone arrives for a class or Open Make Night and their details are missing or out of date: no waiver, an old phone number, a card that failed.

The hand-over, in which the admin passes their device to the person, is a future feature and is not designed (ADM-10). The person is served by what exists:
1. The admin finds the person or makes the record and, where the person is joining, assigns the membership (W-13, MEM-11).
2. The person is sent the link that sets up their sign-in (W-107, API-13). Signed in on their own device, they bring their details up to date, sign and pay (W-8).
3. A person with no device signs the waiver on paper, and an admin records it (W-19, AGR-7).
4. The person is checked in (W-45).

**Needs:** ADM-10, MEM-11, API-13, AGR-7.

### W-83 Who is behind on what
**Who:** the membership role or the treasurer. **Starts when:** they open the payments board.
1. One list shows everyone who owes anything, dues or a recurring item: the amount, how many days, what is affected, and where the recovery case stands (W-6, PAY-35).
2. They filter and open the Billing section of the person's page (ADM-2).
3. They log a contact, send a message from a template, or record a promise to pay. While a membership is in grace, they can extend its grace to a day with a reason, from the case's page (PAY-26).

**Ends with:** nothing owed that nobody is looking at.
**Needs:** PAY-32, PAY-35, PAY-26, QUE-3.

### W-66 Adding a plugin
1. A volunteer developer writes the plugin against the interface, starting from the fake, until the conformance suite passes, and may describe its page, sections and actions, as data (INT-6). Its manifest states the least authority its key needs at the outside system, and where the outside system gives no narrower key it says that in plain words (INT-6). A plugin tried against no real account lists what is still to confirm.
2. A system admin installs it and enters its settings and secrets, with a reauthentication (W-108). The set-up screen says what authority the key should have (INT-6).
3. They run its test and enable it. Nothing in the core changed (INT-1).
4. A change to a plugin's keys is told to the board's role afterwards (INT-12).

**Goes wrong:** an address in its settings points at a private address, such as one inside the building (the call is refused, in the test and at every call after it, SEC-65); a setting that its manifest says is needed is unset (the plugin cannot be switched on, and the refusal names each one, INT-6).
**Needs:** INT-1 to INT-6, INT-12, INT-15, SEC-25, SEC-59, SEC-65.

### W-67 Telling an outside system when something happens
1. A system admin adds a webhook, with a reauthentication (W-108): the address and the hooks it should receive (INT-7).
2. A delivery carries ids and the names of the fields that changed, and never a value of the record, whatever the hook; the outside system reads the details through the API with a key of its own, which reads only what its permissions allow (INT-8, PRM-12).
3. Each delivery is signed with a secret of that subscription, over the body and the time, and is retried on failure. It is listed in the delivery log, where an admin with the permission can replay it. Changing the subscription's address makes a new secret, which is shown once (INT-8).

A piece of hardware has a subscription of its own, which nobody adds here: it is made with the hardware's key and shown on the hardware's page (W-32, HW-7).

**Goes wrong:** the address resolves to a private address, such as the server itself or something inside the building (refused, at every delivery and not only when it is saved, SEC-65); the address answers with a redirect (not followed).
**Needs:** INT-7, INT-8, HW-7, PRM-12, SEC-59, SEC-65.

### W-68 A person asks to be forgotten
1. The person asks for the deletion of their details.
2. A system admin reviews what must be kept and confirms. Personal details are removed, and what the ledger and the law require remains, detached from the person; every liability waiver the person signed is kept as it is, with the name as signed (SEC-5). The audit trail keeps its entries, without the values that were kept apart from them (AUD-8).

**Needs:** SEC-5, SEC-3, AUD-8. **Open:** question 37.

### W-69 Someone is testing stolen cards on the checkout
1. Declines pile up. Every decline on a public payment form is counted: a session's checkout, the donation page, joining, a payment link and paying one invoice another way (SEC-12).
2. Each source has a count of its own: an address, a typed email address, a link, a signed-in payer. A source that reaches the number for one source is refused checkout until the window passes, and nobody else is touched; no alert is posted for it, and it shows on the list of alerts (SEC-12).
3. Every public checkout form draws the challenge from the first attempt, while the challenge plugin is on; most people pass it without being asked anything, and Pay waits for it (SEC-15).
4. One more count holds all the sources together, with a pause number of its own above the number for one source. When it reaches it, public checkout pauses by itself and admins are alerted in Slack; nobody can buy a seat or join until an admin resumes it (SEC-12, SEC-28).
5. A system admin reads the list of alerts, blocks the range, reviews what got through, refunds any successful test charges, and resumes checkout (W-115).

A signed-in member paying their own invoice is never asked a challenge and never paused. The challenge is Cloudflare Turnstile's, a plugin that is off until an admin gives it its keys, asked only of a caller who is nobody (SEC-15).

**Goes wrong:** no challenge plugin is on (no form draws a check, and the limits and the pause stand alone); the challenge service cannot be reached (that checkout is refused, and a security event of its own type alerts at once); the tester spreads the tries over many addresses (every decline still adds to the count of all together, and an address held at its own number posts no alert, so the alert of a pause is not buried); someone types another person's email address until it is held (that typed address is refused until the window passes); a signed-in payer's own card keeps being declined (past the number their own checkouts are refused, and theirs alone).
**Needs:** SEC-7, SEC-12, SEC-15, SEC-28, SEC-29, SEC-63.

### W-70 A reader is stolen or a key leaks
1. The key is revoked in one step, as any key is, by a person who may manage keys: for hardware, with Revoke key on the hardware's page or on the key's page. Its next call is refused (HW-6, API-22).
2. The audit trail shows what the key did (AUD-1).
3. The reader is set up again when it is back in place: Set up makes a new key tied to it and shows it once (W-32, HW-4).

A device's key made with its type's preset names the building's network as its allowed network, so one carried away opens nothing from outside (W-99, SEC-60); the same holds for a photograph of its QR code, which is a working key until the key is revoked. A key that has not been taken, and whose secret is to change, is replaced and not revoked, in one step, with a reauthentication (W-108); whoever replaces it becomes its maker, and system admins see the replacement in their daily summary (PRM-12, SEC-28).

**Needs:** SEC-22, SEC-28, SEC-29, SEC-3, SEC-59, SEC-60, ACC-13, ACC-18, HW-6, PRM-12.

### W-112 Someone tries codes at a reader
**Who:** the system; admins when the alert comes. **Starts when:** a reader keeps sending codes that belong to nobody: someone is holding made-up codes to its scanner, or is using its key from inside the building.
1. Each unknown code is refused, and is a failure of that reader's key. A refusal for a person's status is not a failure (SEC-7).
2. Past the failures or the checks a minute allows, that reader is stopped for the rest of the minute: every check of its key is answered as over the limit, a member's included, and none of them is written in the access record (ACC-13). Admins are alerted once for the minute (SEC-28). No other door is touched.
3. Admins decide what to do. Revoking the key, if it may have been taken, is a person's step (W-70).
4. The reader is answered again when the minute ends.

**Ends with:** a guesser held to the minute's tries at one door, and every other door answering as before.
**Goes wrong:** the code is of a type that the reader does not read (answered as a code that belongs to nobody, and a failure, ACC-24); the codes being guessed are session passes (a failure like any other unknown code).
**Needs:** ACC-13, ACC-24, SEC-7, SEC-23, SEC-28, SEC-36, SEC-63.

### W-115 Something has gone wrong: the one-step responses
**Who:** a system admin. Four of the responses are made on the server, by a system admin who has a shell there. **Starts when:** there is a sign that a credential, a key, a plugin or the server is in the wrong hands, or that the system is under attack.
1. The system admin reads the sign and picks the response that fits it:

   | The sign | The response |
   |---|---|
   | One integration key has leaked, is used from an address not seen for it before, or the program that holds it was taken (W-70) | Revoke the key |
   | One personal token has leaked, or the script that holds it was taken | Revoke the token |
   | Tokens or sign-in sessions may have been copied: a frontend's host or its session store was read, or a fault let one person act as another | Sign everyone out |
   | The key pair that signs tokens may have been read, or a token is accepted that the server never issued | Replace the key pair that signs tokens |
   | The master key may have been read: the server's environment was seen by someone who should not have, or a sealed copy is missing | Replace the master key, then the key pair that signs tokens |
   | A plugin's account at the outside system was taken, the plugin sends what it should not, or it faults without end | Disable the plugin |
   | Requests flood in, or guesses are made, from one address or one range | Block the address range |
   | Stolen cards are tested on the checkout (W-69) | Pause public checkout |
   | An attack from the internet that none of these stops, or the server itself is not trusted | Take the system off the internet |

   One person's sign-in in the wrong hands is not one of these: that person is suspended, which ends every sign-in session they have, or their second factor is reset (W-14, W-109).
2. They make the response, the narrowest one first. Each is one action, and none waits for a second person (PRM-7).
   - **Revoke a key.** *Who:* a system admin, with a reauthentication (W-108). *Action:* the key's page, Revoke the key (API-22). *Ends:* that key, at once and for good; it stays on the list as revoked. *Does not end:* any other key, token or sign-in session. *Undone:* it is not; a new key is made and put where the program keeps it. For a frontend's key the new one is made first, on the server, by the command that offers to revoke the old one in the same step (W-113).
   - **Revoke a personal token.** *Who:* its member, or an admin who holds the permission for it, on the Sign-ins and tokens card of the person's page, which lists the person's tokens and sign-in sessions and never a secret (API-18). *Action:* the token's Revoke; each is in the audit trail and the person is told. *Ends:* that token, at once. *Does not end:* the member's sign-in sessions or other tokens. *Undone:* it is not, and what it did stays done.
   - After a key or a token is revoked, the admin reads in the audit trail what it did, since each entry names the credential (AUD-1), and undoes by hand whatever should not stand. Resetting a person's second factor, changing their sign-in address and ending their sign-in sessions leave that person's personal tokens working, and the screens say so; the person revokes them, or an admin with the permission does (API-18). The system revokes none by itself.
   - **Sign everyone out.** *Who:* a system admin with a shell on the server; no screen, operation or permission does it. *Action:* the command for it, naming the system admin it is run for, which asks to confirm, ends the sign-in sessions first, and is run again where it stops with a failure or people were using the site while it ran (SEC-29). *Ends:* every sign-in session and every personal token, with every token, renewal value and one-time code issued under them, every phone enrolled for a badge (ACC-28) and every unused link of the sign-in pages (SEC-20). *Does not end:* any integration key, a frontend's included, any client's secret or any plugin's keys. *Undone:* it is not; everyone signs in again, admins with their second factor, and a member makes their personal tokens again.
   - **Replace the key pair that signs tokens.** *Who:* a system admin with a shell on the server. *Action:* the command for it (API-15). *Ends:* every token and every personal token, at once, since the server checks a token against the one public key. *Does not end:* sign-in sessions, renewal values or keys; a client renews and carries on. *Undone:* it is not; a member makes their personal tokens again.
   - **Replace the master key.** *Who:* a system admin with a shell on the server, and the roles that hold its sealed copies (OPS-30). *Action:* the steps written with the server's configuration (SEC-64): a new key of the next version is made and a sealed copy kept before it is used, it is put in the server's environment with the old key beside it as the previous one, every server service is made again, the run that encrypts every stored secret again under the new key is made as a dry run and then for real, each process that can write a secret is seen on the new version, and only then does the old key leave the environment and the sealed copies are replaced. *Ends:* every renewal value, so each client gets its tokens again through the sign-in pages. *Does not end:* anything the old key already opened in a copy that was taken with it, so each secret it protected is replaced where it came from as well: a plugin's keys at the outside system, a webhook's signing secret, and the key pair that signs tokens. *Undone:* it is not, and the old key is kept beside the new one until the run succeeds. The backups' key is a key of its own and is replaced the same way (OPS-30).
   - **Disable a plugin.** *Who:* a system admin, with a reauthentication (W-108). *Action:* the plugin's page, Disable, which first asks whether to. *Ends:* everything the plugin does, at once; its settings and records are kept. *Refused:* while something still depends on it, and the refusal names what to change first; a plugin that does not fit is refused none of this, so a broken one can always be switched off (INT-15). A failed call that nothing will settle is given up by an admin on the call's own page, which clears what was kept of it (INT-9). *Does not end:* the keys the plugin holds at the outside system, which are replaced there and entered in its settings (W-66). *Undone:* Enable, on the same page.
   - **Block an address range.** *Who:* a system admin, their token, or a key given the permission, whose block records the key (API-22); no reauthentication is asked. *Action:* Rate limits, Blocked addresses, Block an address: one address or a range, a reason, and an end if it is to lift by itself (SEC-63). *Ends:* every request from that range, from then on; a range that holds the admin's own address is refused unless they say to block it anyway. *Does not end:* a sign-in session or a key already in the attacker's hands, which work from any other address. *Undone:* Lift the block on the same screen, or the block's own end.
   - **Pause public checkout.** *Who:* an admin who holds the permission to manage checkout; no reauthentication is asked, so the response is never held up (SEC-59). *Action:* the operation that pauses public checkout, which pauses the checkout of joining, of a seat at a session and of a pay link, and leaves free registration open (W-69, SEC-12). *Does not end:* a signed-in member paying their own invoice. *Undone:* the operation that resumes it, which ends the pause that holds, whether an admin or the guard made it.
   - **Take the system off the internet.** *Who:* a system admin with a shell on the server. *Action:* stopping the tunnel's connector, which is one service of the containers (SEC-51, OPS-19). *Ends:* every request from outside the building, calls from outside systems included. *Does not end:* anything inside the building, where requests go straight to the server, so the admin screens, doors, readers and check-in carry on; it ends no sign-in session and no key. *Undone:* the connector is started again.
3. They read what was done with the credential while it was in the wrong hands, in the audit trail and the logs, and tell the board. Where a frontend's host was read, a one-off command lists from the audit trail every person who signed in, set a password or was shown a new secret or recovery codes through that frontend's key since a moment (SEC-29).
4. They put back what the response took away: a new key in its program's settings, a frontend given its new key, people told to sign in again.

**Ends with:** the credential, the key or the route that was in the wrong hands no longer works, and the record says who closed it and when.
**Goes wrong:** the only system admin cannot sign in (the command line restores access and resets their second factor, W-113); the admin blocks a range that holds their own address (refused unless they say to, and a block made by mistake is lifted from another address); a plugin cannot be switched off yet (what the refusal names is settled first, and the plugin's keys are replaced at the outside system meanwhile); a response made on the server is needed and nobody who has a shell can be reached (the list of who has one is kept short on purpose, and is reviewed with the report of roles, OPS-31).
**Needs:** SEC-29, SEC-4, SEC-7, SEC-12, SEC-20, SEC-21, SEC-51, SEC-59, SEC-63, SEC-64, API-15, API-17, API-22, INT-9, INT-15, OPS-14, OPS-19, OPS-28, OPS-30, OPS-31, AUD-1, AUD-9, PRM-12, PRM-14.

### W-121 An admin checks how search stands and rebuilds its copy
**Who:** an admin who may see how search stands. Rebuilding asks the permission to manage search. **Starts when:** a record that should be found is not, or the search box says that search is not working.
1. The admin opens Search, in the system part of the menu. The page says Working, Not working or Not set up, and lists each type of record with how many records there are and how many the search copy holds (ADM-15).
2. Where the two numbers of a type differ and stay so, the admin presses Rebuild for that type, or Rebuild all, and confirms.
3. The rebuild runs in the background, and search keeps working meanwhile; the page says that the copy is being brought up to date.
4. The admin opens the page again, and the numbers agree.

**Goes wrong:** a rebuild or the hourly catch-up is already at work (the order is refused, and the page says to try again when that is done); the engine is down (the page says Not working and gives no number for the copy, and a rebuild that was ordered is tried again from the job queue); search is not set up on this server (the page says so and offers no rebuild, OPS-21).
**Needs:** ADM-13, ADM-14, ADM-15.

### W-99 A request from outside the building
**Who:** a member or an admin who is not at the hackerspace. **Starts when:** they do something from home or from their phone.
1. Their request goes through the filtering front, which turns away bad traffic and bots: a Cloudflare tunnel that the server opens outward, the only route in, since the building accepts nothing from the internet (SEC-51 to SEC-58).
2. The request reaches the server in the building and is handled exactly as it would be from inside: the same sign-in, the same permission and the same rate limit decide, and where it came from grants nothing (SEC-44).
3. An admin gives their second factor at sign-in (W-107), and a reauthentication for a sensitive action such as a refund (W-108).

**Ends with:** people doing from anywhere what they are allowed to do.
**Goes wrong:** the internet or the front is down (people outside wait; inside, requests go straight to the server, so doors, readers and check-in carry on); a key is used from outside its allowed networks (refused, not slowed; the refusal alerts, and the key is revoked, W-70, SEC-60); the system has to come off the internet (a system admin stops the tunnel's connector, which is one step, and everything inside the building carries on, W-115).
**Needs:** SEC-2, SEC-37, SEC-44, SEC-47, SEC-51 to SEC-60.

### W-106 The treasurer sets what is taxed
**Who:** the treasurer. **Starts when:** the accountant has confirmed what is taxable, or a rate changes.
1. The treasurer opens the tax table. Every type of charge is listed, each marked taxed or not; at the start nothing is taxed (PAY-65).
2. They name the taxes that apply to materials fees, with their rates and the day they start, and then mark that type of charge as taxed, noting on whose advice, and save the change with a reauthentication (W-108). A type of charge is marked taxed only once it has a rate (PAY-66).
3. From that day a checkout that includes a materials fee shows the tax as its own amount, and so does the receipt (PAY-67).
4. At the end of the period the tax report gives the figures for the return, with the register's sales beside them (PAY-69).

**Ends with:** tax collected where it is owed and nowhere else, and a report that matches the return.
**Goes wrong:** a rate changes during the year (the new rate gets a start day, and invoices already raised keep theirs); a rate was typed wrongly (a newer rate for the same day puts it right, while that day is today or later); a taxed line is refunded (the tax goes back with it, and the report shows it); one program's materials turn out not to be goods (that program's line is put in an untaxed tax class).
**Needs:** PAY-65 to PAY-72, PAY-15, MIG-40, SEC-59.
