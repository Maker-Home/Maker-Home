# MakerHome, the Tampa Hackerspace member system: read this first

**Status: draft, for review.** MakerHome replaces Wild Apricot. This page starts with the table of every feature and when it is planned. After it come what is left out, the order of work, the move off Wild Apricot, and what is still undecided. The appendices hold the other lists, and the last one says why it is built the way it is.

## 1. Every feature, and when it is planned

### How to read the tables

**When:**
- **First** means before the work that leans on it.
- **Launch** means it must exist before Wild Apricot can be turned off, or it was asked for by name.
- **Next** means soon after, once launch is stable.
- **Later** means a good idea with no commitment.
- **Future** means not planned at all. It is written up in `design.md`, in section 22 or, for sign-in to other services, section 5.6, only so the architecture leaves room for it.
- **Out** means deliberately not done.

**Why:**
- **Asked**: the project lead asked for it or decided it. The Requirement column names where it is said as it now stands; where a choice between alternatives was made, a decision in `design.md` section 19 stands behind it.
- **WA**: Wild Apricot does it today and the hackerspace would miss it.
- **Hand**: done by hand or in a separate tool today.
- **Useful**: not asked for by name, but it makes the rest work well.
- **Safe**: needed to run a public site that takes money.

**Built:** the last column says whether the feature is built. **✓** means built: the server's part exists and has tests, and where the feature has a screen on the website, the screen exists. **Part** means partly built, and the words after it say what is there and what is missing. A blank means not started. A row whose When is Future or Out has no mark and is not counted. A mark says what is in the code. It does not say that the feature has been reviewed, or tried against a real account at an outside company. A row's mark is changed in the same change that lands the feature. The line above each table counts its rows marked ✓.

The Requirement column gives the requirement, decision, section or question in `design.md`. The tables use the words its section 4 defines: the portal is the member page, a tool is a machine, hardware is what the hackerspace attaches to a tool or places in the building, a certification is a sign-off, and a slice is a part of a phase that can be built and used before the rest of the phase.

In the whole section, built: 215 of 339. Partly built: 80. Not started: 44.

### Members and plans
Built: 20 of 33.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| One record per person, member or nonmember, with full history | Launch | WA | MEM-1 | ✓ |
| Plans with price, term, people covered and what they include | Launch | WA | MEM-3 | Part: price, term, people covered and grace period; what a plan includes is not built |
| Family plans: several people, one payer, each with their own sign-in, card and vote. The payer's own membership starts at once, and the payer adds each other person: a child is on the plan at once, and another adult once they accept an invitation | Launch | WA | MEM-2 | ✓ |
| When a household's payer changes, a paid invoice stays with whoever paid it and an unpaid one passes to the new payer | Launch | Asked | MEM-2, PAY-5 | ✓ |
| A person who pays for a membership of their own and takes a place on another payer's plan has their own membership ended. What is left of what they paid goes back to the method that paid as far as it can, and only the rest is kept as their credit | Launch | Asked | MEM-2 | Part: built on the server; the invitation's page does not say it yet |
| A child on a plan who has not set up their own way to sign in is given no access card, and comes in with their parent, by the parent's card | Launch | Asked | MEM-2, ACC-18 | ✓ |
| Joining online with payment and agreements. A visitor types their email address twice. Each agreement is signed on a page of its own, and nothing of the person is made until the payment succeeds | Launch | WA | MEM-4, PAY-24 | ✓ |
| A person who starts to join with an email address that is already on file is told that an account exists, and signs in before paying, so no second record is made | Launch | Asked | MEM-4 | ✓ |
| A person under 18 joins at the desk with their guardian, and not online | Launch | Useful | MEM-4 | Part: the refusal online, and each step at the desk on the admin's screens: the record, the guardian, and a membership to be paid, which the person pays in the portal |
| A member from the moment of joining; access granted at onboarding, after the tour, which is a class of an Onboarding course whose instructors see the members who have not completed it, and whose page has no Mark completed, so a class never grants the orientation alone | Launch | Asked | MEM-5 | Part: a member at once on joining; the access decision asks the orientation where the building requires it, and a tool's or an area's page sets what each requires; a reader says "Not certified" in place of "Orientation needed"; not the tour's course setting whom its instructors see |
| Identity checked in person. A certification can require an ID check, and nobody is granted it, by a class or by hand, until their check is on record. The hackerspace sets that on its orientation, which is done in onboarding. The ID check and the private photo are recorded only in onboarding and on a person's admin page: a class has no ID check step, and teaching a class gives neither. No image of the ID is taken or kept. The access card is given in onboarding or on a person's admin page, only by a holder of the permission to assign one, through a role or a course's instructor certification that carries it, for the course's students | Launch | Asked | MEM-18, MEM-22, CERT-15, ACC-18 | Part: a certification that requires the check, the refusal to grant without it, the tick on its form, the ID check and the private photo in onboarding and on a person's admin page, and the access card assigned in onboarding and on a person's admin page; a course's instructor certification does not yet reach the course's students |
| A person has two names, a legal name and a display name, each one field of free text: a name is never split into a first and a last, and every form that asks a name asks one long field. The display name is what other people see, and it starts as a copy of the legal name. The legal name is on agreements, invoices and receipts and at the ID check. An invoice or a receipt keeps the name as it was when it was made. A legal name that does not match the ID is corrected at the check by the person checking, or by an admin, and not by the person. Once the hackerspace has checked a person's ID and accepted their legal name, the person no longer changes it: only an admin does | Launch | Asked | MEM-13, MEM-18 | Part: the two names, who changes each, the lock after the ID check, the legal name shown to admins and searched, the import, and the payer's legal name kept with each invoice and payment and given by the server; no screen shows the kept name yet |
| The organization's own profile fields, each with a type: a line of text, a number, a date, yes or no, one choice from a list, or several choices from it. The type is chosen when the field is made, and a value is checked against it wherever it is set. An admin makes, changes and retires the fields on a page of the admin's side: the name, the type, who sees a value and whether it may show in the directory | Launch | Asked | MEM-13 | Part: the fields exist as text, filled in by the person and an admin; no screen to define them and no types |
| Onboarding, a page in the member's menu beside Teaching, for the people who bring new members on: it finds the new member by name or by a scan of their own code, and lists the members still waiting for orientation, newest first. After the tour of the space they go through the steps in order: the agreements signed on the member's own phone or a paper one recorded, the ID check and the legal name, the fields the course lists for its instructors to set, as the private photo, an access card once hardware reads cards, and last the orientation certification granted. The tool records each step as it is done. Whoever holds the Membership role does every step for anyone, and there is no role of onboarding. An orientation instructor sees and onboards the members who have not completed the orientation course, in a class or on the spot, and reads nothing else of the member roll. Each step is a general permission the course's instructor certification carries within its course, once a system admin attaches it, and a step whose record they may not read, as signing, is left out. Such an instructor checks the ID, confirms the private photo from the one the person gave or takes a new one, and confirms or changes the date of birth and the emergency contact. Only a holder of the steps through a role adds such an instructor. A class of an Onboarding course opens this tool with its people, and the tool is also started by itself. Where no age is on record the tool first asks 18 or older or under 18, and a person under 18 signs with a parent or guardian standing there, in any name typed | Launch | Asked | MEM-22, EVT-1, PRM-3, PRM-5, PRM-7, CERT-11 | Part: the search, the scan, the list of people waiting, a class of an Onboarding course opening a person's steps, and the steps: the agreements with the age asked where none is on record and both parts of a person under 18, the ID check, the private photo, the card step and the grant; not an instructor's students, Waiting or the grant by the course, or the course's fields as steps |
| Each person signs in with an email address of their own; a payer or a guardian acts for another person from their own sign-in, as far as the relationship on record allows, and any adult on a family account can view the whole account | Launch | Asked | MEM-20, PRM-15 | ✓ |
| Changing a sign-in address: by the person, proving again who they are, or by an admin who first checks a photo ID; the old address is told | Launch | Asked | MEM-21 | ✓ |
| Standing worked out from dates, never set by hand | Launch | Useful | MEM-6 | ✓ |
| A member moves up to a dearer plan or from monthly to yearly, and cancels, from the portal. A move down is an admin's | Launch | WA | MEM-7, MEM-9 | ✓ |
| Suspend a person at once | Launch | Hand | MEM-10 | ✓ |
| An admin assigns a membership: sponsored, without charge, or to be paid, which the person pays by invoice | Launch | Asked | MEM-11 | ✓ |
| An admin ends a membership, paid or sponsored, at once or from a later last day, with a reason that only admins read. Ending moves no money: a refund is an act of its own | Launch | Useful | MEM-9, MEM-11 | ✓ |
| Duplicate warning and merge | Launch | WA | MEM-14 | ✓ |
| What a departing member still holds | Launch | Hand | MEM-19 | Part: the Leaving queue lists who has left and still holds a unit, a registration, a printed code or a phone, and the server counts each; the queue's page shows no count, and instructor duties and things handed over outside the system are not listed |
| Age bands (under 16, 16 to 17, 18 and over) worked out from date of birth; an account is the same at any age | Launch | Asked | AGE-1 to AGE-3 | ✓ |
| A guardian on record for a person under 18, who signs the waiver with them | Launch | Asked | AGE-8, AGR-8 | ✓ |
| A child sees who their guardians are, with each one's name and contact details. A person under 18 on a family account sees who is on it, who pays and which plan it is, and nothing more of the account | Launch | Asked | PRM-15 | ✓ |
| Age rules set on each tool, area and class: alone, with a guardian present, or not at all | Launch | Asked | AGE-4, PRM-13 | Part: a course, an event, a tool and an area on the server, and a tool's and an area's Age rules card; a band's default line is not built (AGE-3) |
| Age and guardian presence enforced at doors, tools and registration | Launch | Asked | AGE-5, AGE-6, AGE-10 | ✓ |
| Rules change by themselves on a sixteenth and eighteenth birthday | Launch | Asked | AGE-7 | ✓ |
| The voting roll for any date | Launch | Hand | MEM-17 | ✓ |
| Running board elections | Future | WA | `design.md` section 22.1 | |
| Nonmember sign-in at a visit, and nonmembers a member brings | Next | Useful | MEM-15 | |
| Member directory, by each member's choice: a list of members' names, and for each member an entry that shows their photo, name, pronouns and completed courses. It shows no email address. A member under 18, or one whose date of birth is not on record, is not shown in it. Its pages are out of the website for now, and it is to come back in a different form, which is not decided | Launch | Asked | DIR-1 to DIR-5, POR-14, question 101 | Part: built on the server: the list of names and the entry, with no email address; completed courses wait for completion to be recorded. No page of the website shows it |
| Finding a member by skill or certification | Launch | Useful | DIR-3 | Part: on the server, by name, skill or interest; not by certification |

### Liability waiver and agreements
Built: 5 of 9.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Versioned agreements, written as safe, limited formatted text or given as a PDF, each version kept exactly as it was signed. A web address is never the agreement, only a link inside its text | Launch | Asked | AGR-1, AGR-2 | Part: versions of formatted text, and of plain text drawn as typed, with the exact signed text kept; a PDF is not built |
| An admin writes agreements on the documents' screens: the list shows which must be signed, a document's Signing card requires signing, changes its terms or stops it, and its Text card publishes a new version and reads any version whole | Launch | Useful | AGR-1, AGR-3, CNT-7 | ✓ |
| Who has signed, and which version. An admin who publishes a new version can require everyone to sign again by a day, and people are told and reminded until then, a person under 18 and each guardian on record each while their own part is missing. A signature expires only where the agreement is set to | Launch | Asked | AGR-3 | Part: the server, the person's own profile and the admin's person page, and requiring everyone to sign again by a day, with the tick on the publish form and the notices to everyone it names; no list of who has signed |
| Required by default for classes, events, membership and access. A member who is not current is refused by each thing that asks for the agreement, a class's check-in, a door or a tool, and stays a member in good standing | Launch | Asked | AGR-4, AGR-3 | ✓ |
| Signing at registration, in the portal, on a check-in tablet or a station, from a link | Launch | Asked | AGR-5 | Part: while registering or joining, in the portal, and from a code or an emailed link at a class's check-in and at onboarding; no tablet or station, and no reminder before a class |
| Checked at check-in, signed on the spot: a person who has not signed waits, and the instructor shows a code that the person scans with their own phone, or sends a link to their email. The person signs on their phone with a typed name and is checked in when they sign | Launch | Asked | AGR-6 | ✓ |
| Paper waivers recorded with a scan | Launch | Hand | AGR-7 | ✓ |
| Two signatures on the waiver of every person under 18: their own and a parent's or guardian's, with no age below which the guardian's stands alone, and with one of the two they are not current. At the door and at onboarding one phone takes both, and any name typed counts as the parent's or guardian's | Launch | Asked | AGR-8, AGR-6 | ✓ |
| Waiver reports and reminders | Launch | Asked | AGR-9, AGR-10 | Part: the event's registrations page, its attendance page and the roster say who has not signed; no waiver report, and no notice before a signature runs out |

### The Store: storage and other items
Built: 9 of 10.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Items with their own prices: any number, each paid once, by the month or by the year, with several amounts on one term where wanted, and numbered units where an item is limited. Each storage option is offered by the month and by the year | Launch | Asked | SVC-1, SVC-3 | ✓ |
| Take or end a service in the portal | Launch | Hand | SVC-2, SVC-8 | ✓ |
| A second take of the same item, or a second assignment of it by an admin, to the same person while the first charge is still being made is refused; once it settles a second is taken as any is | Launch | Asked | SVC-2, PAY-16 | ✓ |
| Billed through the same ledger as dues | Launch | Hand | SVC-3 | ✓ |
| Expiry, with member and admins told | Launch | Asked | SVC-4, SVC-6 | ✓ |
| Reports: expired with unit still held, expiring, free units, included units | Launch | Asked | SVC-7 | ✓ |
| Waiting list for a unit | Launch | Hand | SVC-10 | ✓ |
| Units of an item included without charge by a plan, a role or a certification. A plan's are shared by everyone on the membership | Launch | Asked | SVC-11 | ✓ |
| Look up who holds a unit | Launch | Hand | SVC-12 | ✓ |
| A service that opens a door | Next | Useful | SVC-9 | |

### Payments
Built: 19 of 26.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| No card data held: entry hosted by the payment company, tokens only. Nothing of a card is kept from a payment company's own notices either | Launch | Asked | PAY-1 to PAY-3, INT-9 | ✓ |
| Payment plugins: Square and PayPal. AffiniPay is kept to refund past payments | Launch | Asked | PAY-4, PAY-50, D276, section 8.2 | ✓ |
| One checkout page for every payment with a card that is not saved: the payment company's own card fields, and its own button where it has one, as PayPal has, then the wait for the charge and what came of it | Launch | Useful | PAY-2, PAY-16 | ✓ |
| A purchase: what a person buys before an invoice or a record of them exists, a seat at a class or a membership. Nothing of the person is made until it is paid, and a form that is filled in and left leaves nothing of a person behind | Launch | Safe | PAY-24, PAY-16 | ✓ |
| A legacy PayPal subscription is recorded and never run. PayPal runs it as the member set it up, and the member system never charges it, retries it or changes its amount: it records each payment PayPal reports against the right member, in place of the legacy program. The PayPal plugin keeps the membership paid by itself, and no screen is planned for it | Launch | Asked | PAY-52 to PAY-58 | ✓ |
| A legacy PayPal subscriber moves to a saved card by saving one as any member does and canceling at PayPal. PayPal's own notice ends the subscription, then dues renew on the card. Never charged twice, and no screen tracks the move | Launch | Asked | PAY-59 | ✓ |
| Sales at the Square register read into the one ledger; the store stays in Square | Launch | Asked | PAY-61 to PAY-64 | Part: Square's plugin reads the register's payments; nothing writes them to the ledger |
| Sales tax worked out by the member system from a table the treasurer keeps: untaxed until switched on, shown as its own amount, with a report for the return | Launch | Asked | PAY-65 to PAY-72 | Part: the server, the treasurer's screen for the table, a Store item's own tax class, and the tax report on the Reports screen; an event's line cannot be put in a class of its own |
| Append-only ledger of invoices, payments, refunds, credits. The database itself refuses a change to a row, but for the move that a merge of two records makes | Launch | WA | PAY-5 | ✓ |
| A payer's billing in one place, a part of the person's page: membership, every service, method, history. It is the member's Billing, and the Billing tab of the admin's person page | Launch | Asked | PAY-32 | Part: the server, and the member's Billing page with the membership, recurring items, what is owed, the invoices, the payments and the card; the admin's Billing tab shows the renewals alone |
| One billing day for a payer, each item on its own term, and one charge and one receipt for whatever falls due together | Launch | Asked | PAY-33 | ✓ |
| The payments board: everyone behind on anything, in one list | Launch | Asked | PAY-35 | ✓ |
| Updating payment and details in the portal, or with a new card from the link in a failed-payment message | Launch | Asked | PAY-36, PAY-9 | ✓ |
| For every new payer the member system owns the schedule: it decides when a renewal is due and tells the payment company to charge the saved method. No schedule is ever made at a payment company | Launch | Asked | PAY-6, PAY-7 | ✓ |
| A member moved from one payment company to another with the membership untouched | Launch | Asked | PAY-45 to PAY-47 | ✓ |
| The whole hackerspace moved to a new payment company, with a list of who has moved. Each member saves a method at the new company themselves, asked in person | Launch | Asked | PAY-49, INT-15 | ✓ |
| Refunds, outside payments, one-off charges. Money given back outside the system is recorded by hand | Launch | WA | PAY-10, PAY-12, PAY-19 | ✓ |
| A payment received for something that cannot be given is refunded at once to the method that paid. Only where no refund can be made does it wait in the treasurer's queue until it is refunded, whole or in part, or released as credit that the payer can spend | Launch | Asked | PAY-24 | ✓ |
| A term of dues that was given back is not charged again: its renewal is held until an admin lets it go on | Launch | Safe | PAY-10, PAY-7 | ✓ |
| Plan changes prorated to the day, with the figures shown before confirming. A move up is charged at once. For a move down the admin chooses: the member finishes the paid term, or it changes now with a prorated refund | Launch | Asked | PAY-38 to PAY-44 | ✓ |
| Disputes recorded and queued. A lost dispute goes on the ledger as a refund that names it, and a disputed payment is not refunded here | Launch | Safe | PAY-11 | ✓ |
| Reconciliation against the payment companies' payouts | Launch | Hand | PAY-14 | Part: payouts are read daily and set beside the ledger in two reports on the Reports screen; PayPal's payouts are not read |
| Plain file export for accounting | Launch | WA | PAY-15 | ✓ |
| Direct export to the accounting package, QuickBooks Online first | Next | Hand | PAY-15 | |
| Discount codes | Launch | WA | PAY-17 | Part: the server and the admin's screens, and a purchase takes a code on the join page and on an event's held seats; a member's registration takes a code on the server, with no screen yet |
| Donations taken by the member system: a donate page, buttons there for small set amounts toward a named purpose, such as snacks for the space, and a line at checkout, with receipts; register donations read in | Launch | Asked | PAY-18 | Part: donation items given once or recurring, by a member or a visitor, the Donate page, the receipt and the link that stops one; the line at a checkout, and at a member's registration paid with the saved card, is on the server with no screen, and register donations are not read in |

### Failed payments
Built: 10 of 12.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Warning before a card expires; notice before a yearly renewal | Launch | Asked | PAY-20 | ✓ |
| Retries chosen by the reason for the failure | Launch | Asked | PAY-21 | ✓ |
| A recovery case that stays open until resolved. A renewal by invoice that is not paid gets one too, the day after its invoice was due, and follows the same recovery path with nothing charged | Launch | Asked | PAY-22 | ✓ |
| A separate follow-up for each thing on a failed charge: dues and each service have their own case, messages and link | Launch | Asked | PAY-34 | ✓ |
| A failed payment is told in steps through the grace period, each on every channel the member has: email, portal, Slack, text, and the door's display | Launch | Asked | PAY-23 | Part: email, direct message, text and the reader, added step by step and not yet all at each; no banner in the portal |
| One-tap link to fix it: the card entered is charged at once and becomes the saved card | Launch | Asked | PAY-24 | ✓ |
| Handed to a person after a set time, with a queue and notes | Launch | Asked | PAY-26 | ✓ |
| Daily summary in the admin channel | Launch | Asked | PAY-27 | ✓ |
| Come-back messages after lapse | Launch | Asked | PAY-29 | ✓ |
| A member whose membership lapsed unpaid comes back by joining again, with a new term that starts that day. What is left of the old bill is dropped, and they are not asked for the term they were shut out of | Launch | Asked | PAY-29, MEM-4 | ✓ |
| Recovery measured: rate, days, amount, which step worked | Launch | Asked | PAY-31 | ✓ |
| A second payment method tried when the first fails | Next | Useful | PAY-20 | |

### Certifications
Built: 7 of 13.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Certifications that tools and areas require. One certification can be attached to many tools and areas, and a certification can stand for a whole shop. A person certified on anything inside a shop may come into that shop, with no list kept for the door. The building alone marks one certification as required, the orientation, so that nothing else lets in a person who has not done it | Launch | Asked | CERT-1, CERT-2 | Part: the admin's screens: the list, a certification's page with its holders and what requires it, granting and revoking, and what a tool or an area requires; a certification that carries permissions is not built |
| Granted by completing a class | Launch | Asked | CERT-3 | ✓ |
| Granted by hand after a one-to-one check | Launch | Hand | CERT-4 | ✓ |
| Order: this class before that one | Launch | Asked | CERT-5 | ✓ |
| A person signed up for the class that grants a certification signs up for a later class that requires it, as though they held it. Canceling the first cancels both, after a warning. Where the certification is not earned in time, the later registration goes to Needs Attention for an admin to cancel or let stand | Launch | Asked | CERT-5, EVT-7, QUE-3 | ✓ |
| Certifications that expire: current, due for renewal, expired, lapsed | Launch | Asked | CERT-6 | ✓ |
| Renewal by a refresher, a retake or a new grant, with the new period running from the end of the old | Launch | Asked | CERT-7 | Part: renewal by a new grant, a retake and the refresher course, each from the end of the old period; only holders registering for a refresher is not built |
| Warning before expiry, feeding class demand | Launch | Asked | CERT-8 | Part: a holder is told when renewal opens, 14 days before the end and once expired, with the refresher and its next class, and expiring holders count in a course's demand; the warnings do not yet say which permissions and roles stop |
| Revocation | Launch | Useful | CERT-9 | ✓ |
| Who may teach a course | Launch | Hand | CERT-11 | ✓ |
| Existing sign-offs brought in, from the member groups that record them in Wild Apricot today | Launch | Hand | CERT-12, MIG-21 | Part: the import brings the member groups and grants the certifications a map says each stands for; the grant to members in good standing at the move is not built |
| Granted by completing an online course: one that MakerHome plays itself, or one kept at an outside course site, which reports the pass | Next | Asked | CERT-14, ONL-5 | |
| Regular use counts as a refresher | Later | Useful | question 24 | |

### Access to tools and areas
Built: 17 of 34.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| One decision used by every reader, screen and integration | Launch | Asked | ACC-1, ACC-2 | Part: the one decider checks the credential, suspension, out of service, standing, a class's registration or pass, the waiver, age and a guardian, and certifications; not hours, a tool in use, an admin role or a plugin's rule |
| A refusal always gives a reason and a way forward | Launch | Useful | ACC-3 | Part: for the reasons built so far |
| A simple access check that a small reader can call: one request with a scanned credential, true or false back | Launch | Asked | ACC-7, ACC-8, API-11 | ✓ |
| The reference reader: a program for a small computer, a Raspberry Pi, that scans a code, asks the access check and switches a latch. A screen, lights and a buzzer are each optional | Launch | Asked | ACC-23, ACC-8 | ✓ |
| A first slice of access, built ahead of the rest so that the reference reader on a bench asks the real server: a printed code that an admin makes for a person and revokes, the answer worked out from that person's standing, a record of each check, and a read by which a key learns its own state. The rest of access is built in phase 4, and nothing changes at the hackerspace's doors until then | Launch | Asked | ACC-1, ACC-4, ACC-8, ACC-13, INT-14, section 18 | Part: the server, asked by the reference reader, and the Access record page; no screen makes or revokes a printed code |
| A second slice of access, built now and landed part by part: hardware, then tools and areas as records, then who is in the building, then the wall display | Launch | Asked | section 18, section 10.8 | ✓ |
| One reader guarding several tools | Launch | Useful | ACC-20 | |
| Rotating badge on the phone, made offline. The code that a member shows is always this rotating one | Launch | Asked | ACC-5 | ✓ |
| Let in by either the QR badge, where the reader has a camera, or the assigned access card | Launch | Asked | ACC-4 | Part: the badge and the class pass let a person in at a reader that reads codes, and an access card at a reader whose record says it reads cards; the readers in place today do not ask the server yet (ACC-21) |
| A person can hold more than one access card at once, and each is replaced or unassigned by itself | Launch | Asked | ACC-6 | ✓ |
| A card's number is matched ignoring leading zeros and letter case, when it is assigned and at every scan, so 0000510001 and 510001 are one card | Launch | Asked | ACC-6 | ✓ |
| Today's access card system asks the member system's API: card number in, approval or not out, and nothing else | Launch | Asked | ACC-21 | |
| Card access retired over time, reader by reader, with a report of who still uses it. The server has no setting for which credential a place accepts | Launch | Asked | ACC-22 | ✓ |
| Tool sessions, set for each tool: on only for a set time, or on and off | Launch | Asked | ACC-9 | Part: the reference reader's side; the server keeps no session |
| Out of service: a tool or an area is marked in one step, with a reason. The reader there shows it and refuses every scan | Launch | Useful | ACC-12 | ✓ |
| Reporting a problem with a tool, from the portal or from Slack | Launch | Hand | ACC-19, SLK-8 | |
| Hardware is one thing with types: a reader, a check-in tablet, a station, a wall display. Each piece is a record, and nothing is built for readers alone | Launch | Asked | HW-1, HW-2, D38 | Part: the record and its types, with the reader, the check-in tablet and the wall display; no station |
| A piece of hardware's key has the fixed shape of its type: for a reader, a reader's own work for what it is located at, and nothing else | Launch | Safe | ACC-24, HW-2 | ✓ |
| A shop steward sets up the tools and the areas inside their own area, and adds and revokes the hardware there; a system admin does the same for an area at the top and for what is in no area | Launch | Asked | ACC-7, ACC-29, HW-3, HW-6 | ✓ |
| Tools and areas are records, each with its page. An area is the one record for a place that access is controlled to. Areas nest: an area sits inside another or inside none, and one inside none is a building or a site. A tool belongs to an area. Hardware is located at a tool or an area, and moving it never changes its key. Retiring an area asks where what is inside it moves | Launch | Asked | ACC-29, HW-5 | Part: the records and their pages; retiring an area does not yet ask where what is inside it moves |
| A piece of hardware's key is made for it by the system, as it is added and set up with a code that works once. Nobody registers an app or makes a key by hand for hardware | Launch | Asked | HW-3, HW-4 | ✓ |
| One Hardware page for all of it, with the status of each piece seen: online or offline, and when it was last seen. A tool's page and an area's page show the hardware located there | Launch | Asked | ADM-16, HW-2 | ✓ |
| Hardware talks with the server by plain requests alone. Its heartbeat is a call made every so often, and each answer carries what the server wants of it | Launch | Asked | HW-7, D260 | ✓ |
| A connection that hardware holds open, as a second and optional way to hear the server at once | Future | Asked | HW-8, D260, `design.md` section 22.6 | |
| What a piece of hardware shows while it waits, typed by an admin; and a demonstration, in which a reader plays by itself and lets nobody in | Launch | Asked | HW-9 | ✓ |
| Who is in the building: a safety roster of everyone inside, each by name with no exception, so that in an emergency it is known who is inside. Only a wall display showing it and whoever holds the permission read it: an admin given it, their personal token, or a key given it | Launch | Asked | HW-10, SEC-67 | ✓ |
| A wall display: hardware of its own, a program on its own device with a full-screen kiosk browser, showing on a TV the screen chosen for it on the Hardware page: who's here, or the events to come. Its key reads only what its screen needs, and the browser never holds it | Launch | Asked | HW-14, HW-9, HW-10 | ✓ |
| Room kept for a tool's power lock-out, a usage sensor and hardware that only reports | Later | Asked | HW-2 | |
| Every rate limit class also limits failures, by a much lower number | Launch | Asked | SEC-7 | ✓ |
| Chosen behavior when the network is down | Launch | Safe | ACC-11 | |
| The access record | Launch | Useful | ACC-13 | Part: each check is recorded, an admin reads the Access record page, and scans are on a person's activity list; the offline, new-address and doubtful marks are not recorded |
| Asking "may this person use this?", for other systems | Launch | Asked | ACC-14 | |
| Pushing access into an outside door system | Later | Useful | ACC-15 | |
| Readers that verify the badge with no server | Later | Useful | section 10.5 | |
| Holding a tool while its class runs | Next | Hand | section 11.5 | |
| Booking time on a tool | Future | Asked | `design.md` section 22.2 | |
| Billing by use: laser time, printer filament | Future | Asked | `design.md` section 22.3 | |

### Events and classes
Built: 18 of 33.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Classes and general events on one public calendar. Its first slice is built ahead of the rest, beside membership and billing, so that the calendar on the landing page shows real events: categories, courses and events for admins, the public list of events and the page of one event. A class takes its prices, materials fee, length and seats from its course and states none of its own | Launch | Asked | EVT-1, EVT-2, `design.md` section 18 | ✓ |
| A course has a roster type, which chooses the page its classes' instructors use for their people: Standard roster, or Onboarding, whose roster says who is already onboarded and opens a person's onboarding steps. Everything else is as for any class, and a plugin may declare another type | Launch | Asked | EVT-1, POR-12, MEM-22 | ✓ |
| A course says whom its instructors see: the people registered for their classes, or members who have not completed the course. Every instructor sees and searches their students, by name and photo, and nothing else of the member roll. A course lists the personal fields its instructors may set for their students: the private photo, date of birth, emergency contact and the organization's own fields; an instructor reads and sets only those, for their students | Launch | Asked | EVT-1, POR-12, PRM-5, PRM-15, MEM-13 | |
| An event has one picture, uploaded on the event form, shown on its page and on the calendar, and handed to each place it is posted | Launch | Asked | EVT-1, EVT-38 | ✓ |
| Member registration at member prices | Launch | WA | EVT-3 | ✓ |
| One or several instructors recorded on each class, with the right to edit its text, see its roster and run its check-in | Launch | Asked | EVT-11 | Part: who teaches a class is recorded, set by an admin on the event's page and named on the class's page; the roster, check-in, the marks and an event walk-in are built on the teacher card, and an instructor's reach ends three days after the class's last meeting where attendance is never submitted; editing the text, the message to the class and opening the room are not built |
| The instructor opens the room and machines for a class with their badge | Launch | Asked | EVT-32 | |
| A fixed QR code in the confirmation of a registered person who is not a member, which grants limited access on the day: named doors and tools, inside set times. An outside door waits for an instructor of the class unless the class is set otherwise, and a door opens only once the registration's email address is proven. A registered member is given no such code: their own badge is let through the same doors and tools, in the same times | Launch | Asked | EVT-33 to EVT-37 | Part: the pass is issued with the confirmation, sent again on request and checked at a reader, an event's page sets what it opens and shows who came in, and a whole refund stops it; a place that waits for an instructor refuses every pass |
| A door can be set to unlock by itself for a class. The admin who sets the class up chooses which door | Launch | Asked | EVT-39 | |
| A person who is not a member registers and pays with a name and an email address, typed twice, with no account to make first. Registering puts them on record, with the waiver they signed, and afterwards they sign in with a link sent to their email address, with no password | Launch | Asked | EVT-4, EVT-5 | ✓ |
| A parent with no account registers a child, with themselves or alone, and is put on record as the child's guardian | Launch | Useful | EVT-4, AGE-8 | ✓ |
| A member pays for a class with a card that is not saved, at the member's price | Launch | Useful | EVT-3 | ✓ |
| An event can let each registration bring a number of guests, who take a seat each and are not named. A guest is never checked in alone: the roster shows a guest count beside a person who is checked in, which the instructor lowers where fewer came | Launch | Asked | EVT-4 | ✓ |
| Members-only events; free-to-members classes. A visitor sees a members-only event on the calendar by its title, day and time, marked as for members, and nothing more | Launch | WA | EVT-2, EVT-5, EVT-12 | ✓ |
| Seat holds, and waitlists that offer a freed seat by themselves | Launch | WA | EVT-6 | ✓ |
| A waitlist offer must be confirmed in time, or it passes to the next person | Launch | Asked | EVT-31 | Part: built for a member; a person not signed in joins from the event's page and cannot yet take an offered seat, since the page their message's link opens is not built |
| First come, first served on a waiting list: when a person leaves a class that has one, everyone waiting is told at once and asked to sign up, and whoever signs up first has the seat, which is for those waiting alone for a set time, 30 minutes to start with, before anyone may take it. Each event says which way its list works, this one or the offer in turn, and the organization's default, a setting, is this one | Launch | Asked | EVT-31 | Part: built, with the event's choice, the two settings and the event page's words; the notice goes by email and chat and not by text, and an admin's registration is still held by the time for those waiting |
| Cancellation deadline and refund policy per event. A person cancels their own registration until the event starts, and an admin at any time. Where the money cannot go back to the method that paid (cash, a check, a payment recorded by hand, or a company that refunds only whole charges), or its refund fails later, the person's own cancel still goes through and the money becomes credit on their Billing that they can spend at once | Launch | WA | EVT-7, PAY-32 | ✓ |
| A canceled event cancels and refunds every registration in full. Every registration is canceled whatever becomes of its refund: money that cannot go back stays on the registration and waits in the treasurer's queue until it is refunded. A moved event tells everyone registered and keeps their seats, and whoever cannot make the new time cancels for a full refund until it starts | Launch | Asked | EVT-8, EVT-7 | ✓ |
| Requirements checked at registration, with the way forward | Launch | Asked | EVT-12 | ✓ |
| Series and repeating events, and an event started from an earlier one, which is how every event is made today | Launch | WA | EVT-15 | ✓ |
| Drop-in events with no registration, and events the hackerspace lists and does not run, where a person signs up elsewhere | Launch | WA | EVT-28 | ✓ |
| Categories, online events, and events held in an area of the hackerspace: the same record that its doors and tools belong to, so a place is entered once | Launch | WA | EVT-29, EVT-25 | ✓ |
| Two events in one area at the same time are warned of as a double booking, and the person scheduling may go on; an area booked for a private use | Launch | Asked | EVT-25, EVT-26 | Part: the warning and going on, and a private use of an area on the server and the admin's forms; a private use shown without its detail on the public calendar is not built |
| Posted to a Slack channel, Google Calendar and social media: by program where the place allows it, as prepared text for an admin where it does not | Launch | Asked | EVT-13, EVT-38 | Part: on the server, to the places chosen for each event, each place with its default by type of event, the queue Listings to post, and the screens that choose the places, set the defaults and show where an event is posted; Slack is the one place with a plugin, and no plugin posts to Google Calendar or social media |
| Calendar feeds anyone can subscribe to | Launch | Asked | EVT-14 | ✓ |
| Calendar embedded in the hackerspace's website | Launch | WA | EVT-16 | Part: the public operations; no embed |
| Closure: cancel, tell and refund in one action | Launch | Hand | EVT-27 | ✓ |
| A course can be taken online, in a person's own time, with no class and no instructor. MakerHome plays its lessons and records what came of each, and the course is completed when every lesson is done | Next | Asked | ONL-1, ONL-5, ONL-6 | |
| A video lesson: a YouTube video that the system knows the person watched, by the parts of it that played, so skipping to the end does not count | Next | Asked | ONL-2 | |
| A package lesson: a SCORM package, uploaded as its file, which reports that the person completed it and, where it has a quiz, whether they passed and the score. A person who leaves comes back to where they were | Next | Asked | ONL-3 | |
| Lessons are played on a web address of their own, such as `class.` beside the website's, so that a package's code runs apart from the member page and the sign-in | Next | Asked | ONL-4 | |
| A quiz lesson: a basic quiz written in MakerHome, with questions, choices and a pass mark. The server checks the answers, so the result cannot be made up in the browser | Later | Asked | ONL-7 | |

### Check-in, completion and no-shows
Built: 14 of 16.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Teacher card on the instructor's phone, in the installed portal, reached from the Teaching entry in the member's menu: the instructor takes the roster by scanning each attendee's code, which is their ticket to the class. A member shows their badge, and a nonmember the pass from their confirmation, on their phone or printed on paper | Launch | Asked | POR-12, EVT-9, EVT-33 | Part: the Teaching entry, the list of classes, scheduling a class, the card laid out in the order an instructor works, with the roster in groups and the rarer marks under More, check-in by hand and by a scanned code, the confirming of an early check-in or Start class, the guest count, completion, Submit attendance, Start class for a class paid by the hour, an event walk-in, the two ways to sign the waiver, controls drawn disabled where the class says the person may not take its attendance, and the instructor's own move or cancel are built; the message to the class is not |
| The teacher card answers every scan: checked in, already checked in, for another class or day, canceled, not registered, or not known | Launch | Useful | POR-12 | ✓ |
| A check-in tablet at the room: hardware that an instructor points at their own class and leaves at the door. It shows no roster. Its screens are pages of the reference frontend | Launch | Asked | ADM-7, HW-11, EVT-9 | ✓ |
| Web page roster check-in | Launch | Asked | EVT-9 | ✓ |
| The instructor marks who completed the class | Launch | Asked | EVT-10 | ✓ |
| The instructor marks a person on the roster as a no-show, as late or as having left early | Launch | Asked | EVT-9, POR-12 | ✓ |
| An event walk-in: the instructor lets a person in at the door, at any time, whatever would stop them registering themselves. The card shows a code for one seat. The person scans it, registers and pays on their own phone, and is on the roster once the seat is paid, so nobody is checked in unpaid and nothing is owed | Launch | Asked | EVT-40, EVT-11, POR-12 | ✓ |
| A guided tour of a page that has many controls: the page dims, each control is lit in turn and a short text says what it does. First on the teacher card, on a practice class that is always in an instructor's list and shows every case: it stands out until they have done it, and is then dimmed at the foot of the list to do again. The first time a person opens an admin list that has the bar, a tour of the bar starts, once for all such lists | Launch | Asked | POR-21, POR-12, ADM-1 | ✓ |
| Attendance chased until handed in | Launch | Hand | EVT-24 | ✓ |
| The no-show policy carried out: a first no-show brings a warning that the person must acknowledge, and each repeat a block from registering for a set time, longer with each repeat. An admin ends a block, with a reason, before registering the person. A blocked person who registers without signing in is refused on the page, in words that give no reason, and an email to their address says that they cannot register for classes and until when. No fee is raised, so nothing is owed | Launch | Asked | EVT-21, EVT-4 | ✓ |
| Appeals: a person, or their guardian, asks once, while the no-show counts and until the last day a setting gives, from the portal or the notice's link, that a no-show or the block that followed it be lifted. A waiting appeal lifts nothing. No money moves | Launch | Hand | EVT-22 | Part: the server, the queue's item, the link, the notices and the pages of the portal, the link and the admin's side; no page from which a guardian reaches a child's past registrations |
| Start and stop times recorded for each instructor of a class. Nothing bounds the recorded times: the treasurer's review of each earning is the check | Launch | Asked | INS-2, INS-5 | ✓ |
| A pay arrangement on each class: none, a set amount, by the hour, by the head, or a share of the fees | Launch | Asked | INS-3 | ✓ |
| Earnings worked out when attendance is handed in, each showing the facts behind it | Launch | Asked | INS-4 | ✓ |
| The treasurer approves, records payments, and reports what is owed, what was paid and each year's totals | Launch | Asked | INS-5, INS-6, INS-8 | ✓ |
| Instructors see what they taught, earned and were paid | Launch | Asked | INS-7 | ✓ |
| A survey sent after a class to each person who attended, with a line to tip the instructor, and the tip passed on to the instructor | Future | Asked | D274, `design.md` section 22.7 | |

### Class requests and teachers
Built: 4 of 8.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Ask for a class; suggest a new one | Launch | Asked | EVT-17 | ✓ |
| Requesters told first if a class is scheduled | Launch | Asked | EVT-17 | ✓ |
| Needs-a-teacher board; the course's active instructors told, and nobody else | Launch | Asked | EVT-18, CERT-11 | Part: built on the server, on the admin's side and in the portal: what needs a teacher, the active instructors told once, the events role warned, the queue and its items, and the instructor's card Classes that need a teacher on the Teaching page; the post in Slack is not built |
| Offer to teach from the portal or from Slack | Launch | Asked | EVT-18, SLK-8 | Part: built on the server, on the admin's side and in the portal: offering from the Teaching page, with up to five dates for a course, and withdrawing, the queue of open offers, accepting and declining on the Class demand page; not from Slack |
| The Teaching page is for every member: it says what teaching is, and lists the courses that need teachers, those with one active instructor or none, a setting. A member presses "I can teach that!", which makes an instructor application; the admins who manage events evaluate them and certify them to teach the course, or decline. Who can teach a course is whoever is certified to teach it, its active instructors are chosen from them, and a person newly certified is active at once. An instructor sees the same list at the foot of their Teaching page | Launch | Asked | EVT-41, POR-12, CERT-11 | ✓ |
| Demand board: requests, expiring certifications, waitlists | Launch | Useful | EVT-20 | ✓ |
| Courses that regularly start with people still waiting are flagged as not meeting demand | Launch | Asked | REP-10 | Part: the flag on Class demand with its filter, the queue's item, and the demand by course report; the events report and the board summary are not built |
| Propose a brand-new course to teach | Next | Hand | EVT-19 | |

### Member portal
Built: 17 of 23.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Fully responsive | Launch | Asked | POR-1 | ✓ |
| Installs on a phone like an app | Launch | Asked | POR-2 | ✓ |
| Opens with no network; badge works offline | Launch | Asked | POR-3, POR-4 | ✓ |
| The badge's screen shows the code to scan, on a white panel, and says nothing of membership or standing. It asks the phone to keep its screen awake. The badge is opened from a button in the header at a phone's width, and from a tile on the home | Launch | Asked | POR-4 | ✓ |
| The membership card on the home is not shown at a phone's width, except while it offers becoming a member, joining again or keeping a membership | Launch | Asked | POR-19 | ✓ |
| Managing enrolled phones | Launch | Safe | POR-5 | ✓ |
| Sign-in and security, on the portal's own pages: seeing where they are signed in and ending any one or all, changing a password or the sign-in address, turning a second factor on or off | Launch | Safe | POR-16, SEC-21 | ✓ |
| Membership, services, payments, receipts | Launch | WA | POR-6 | ✓ |
| Events, registrations, class requests. The Classes page lists the courses with a class scheduled first, the soonest first, and then those with nothing scheduled | Launch | WA | POR-8, EVT-17 | ✓ |
| Profile, agreements, notification choices. A profile photo is chosen from a file or taken with the device's camera, a phone's or a webcam. A person opens and reads each agreement they signed, from their profile: the text of the version they signed, and when. The profile shows the certifications the member holds and when each ends | Launch | Asked | POR-9, MEM-13 | ✓ |
| Two photos of a person: the private photo, which the organization takes in person, as at orientation, which the person cannot delete and which admins and the person's instructors see, and one the person gives and may remove, which members see | Launch | Asked | MEM-13 | ✓ |
| The roster shows each person's photo to the instructor, and a class's page shows its instructors' photos to a person signing up | Launch | Asked | POR-12, EVT-11 | ✓ |
| An instructor schedules a class of a course they teach, from the member's side of the site | Launch | Asked | EVT-11, POR-12 | ✓ |
| An instructor moves or cancels a class they teach themselves while nobody is signed up for it. Once somebody is, they ask, and an events admin approves or declines the request | Launch | Asked | EVT-11, QUE-3 | ✓ |
| A person who is not signed in and opens something that is for members sees the two sides of the registration panel: the reasons to join on the left, and the sign-in on the right | Launch | Asked | POR-18, question 99 | Part: an event for members shows both sides, with the reasons to join an admin writes in a setting; nothing else for members shows the panel |
| Members-only documents and files | Launch | WA | POR-15, CNT-1 to CNT-6 | Part: the documents for members, with an audience of certification holders, and the admin's screens; no migration of the old pages (CNT-6) |
| Documents: a page, an agreement, a procedure and a handout are one thing, kept in versions, each saying who may read it, where it is shown and whether it must be accepted. A course and a certification carry documents: some a person keeps and finds again with their certifications, and some they must agree to before taking the course | Launch | Asked | CNT-7 | Part: a page is a document, on the server and on the screens. Who may read a document and whether it must be signed are kept on the document, and publishing a version is its own operation. An agreement is a document that must be signed, written on the documents' screens. Documents on courses and certifications are not built |
| Accessible, to the WCAG 2.1 AA standard | Launch | Safe | POR-11 | Part: an automated check in the browser tests; no review by a person |
| A dark theme by default on every page of the website, and on the sign-in pages | Launch | Asked | `design.md` section 5.4 | ✓ |
| A link to the source code on every page of the website, the public pages and the admin screens included. The address it leads to is a setting | Launch | Asked | POR-17, D181 | ✓ |
| Tool board: free, in use, out of service | Next | Useful | POR-10 | |
| Notification list and push notifications | Next | Useful | POR-13 | |
| A Store in the portal laid out as a shop, each item with its picture, its name and its price and a page of its own, paid once or recurring, and a list named Recurring with the membership that shows every recurring item a person has: a storage tote, a monthly donation | Launch | Asked | POR-20, D307 | ✓ |

### Notifications, mailing lists and blasts
Built: 13 of 16.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A messaging interface with a plugin for each service that carries messages: Amazon SES first, for email, and Twilio first, for texts | Launch | Asked | MSG-1, MSG-9 | ✓ |
| One catalogue of notifications, with editable wording in a long version and a short version | Launch | Asked | NTF-1, MSG-2 | ✓ |
| Per-person channel choices | Launch | Asked | NTF-3 | ✓ |
| Multi-step sequences that stop when the reason goes away | Launch | Asked | NTF-4 | ✓ |
| Fallback to another channel; unreachable people flagged | Launch | Asked | NTF-6 | ✓ |
| Security notices sent on every channel a person has: a phone enrolled, a card changed, a sign-in address changed, a second factor reset | Launch | Safe | NTF-9 | ✓ |
| Payment notices sent on every channel a person has, whatever they chose: a payment that failed, a saved card expired or about to expire, a dispute | Launch | Asked | NTF-9, PAY-20, PAY-23 | ✓ |
| Mailing lists that follow the roll by themselves | Launch | WA | MSG-3 | Part: the server and the admin's screens, for members in good standing, members on a plan, a role's and a certification's holders, an event's registrants, instructors and the people who completed a course; a canceled event's registrants are not an audience |
| Subscribed lists with confirmed opt-in | Launch | WA | MSG-3 | ✓ |
| Blasts: preview, test, schedule, results | Launch | Asked | MSG-4 | Part: the server and the admin's screens write, preview, test, send now or at a set time, cancel and count a blast's results; Send does not yet take the version its window showed |
| Announcements: an announcement shows on the homepage, and whoever posts it ticks where else it goes, the website and each messaging plugin's own places one by one, with no level or type | Launch | Asked | MSG-12 | |
| One-click unsubscribe and consent records | Launch | Safe | MSG-5 | ✓ |
| Bounce and complaint handling | Launch | Safe | MSG-6 | ✓ |
| Text messages for the urgent few: a payment problem, a waitlist place to confirm, a closure. A text goes only to a confirmed number of a person who agreed to texts | Launch | Asked | MSG-9 | ✓ |
| A blast sent by text to the people who agreed to texts | Launch | Asked | MSG-4, MSG-9 | ✓ |
| A phone number is confirmed by a code sent to it by text and typed back, before any other text goes to it | Launch | Asked | MSG-9 | ✓ |

### Slack
Slack is one of the message channels, beside email and text, not a separate type of integration (`design.md` section 14.4). It has a table of its own here only so its features are easy to find.

Built: 6 of 9.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A member's Slack account found automatically, from the id brought across from Wild Apricot or by their email address, with nothing for the member to do | Launch | Asked | SLK-2, MIG-2 | ✓ |
| Invited to Slack at joining | Launch | Hand | SLK-3 | ✓ |
| The members' Slack channel follows the roll, adding and removing people automatically; a settings screen adds and removes automatic channels | Launch | Asked | SLK-4 | ✓ |
| A Slack channel for everyone who completed a course, named in the course's settings | Launch | Asked | SLK-12 | Part: the Slack plugin finds, makes and fills a channel, an automatic channel follows the people who completed a course, and a course's page shows its channel and adds or deletes one; the option on the certification is not built |
| Notifications addressed to a channel | Launch | Asked | SLK-5 | ✓ |
| Admin alerts and queue summaries | Launch | Asked | SLK-6 | ✓ |
| Personal notifications by direct message | Launch | Asked | SLK-7 | ✓ |
| Links on posts that open the right page, where the person signs in and acts: offer to teach, mark contacted | Launch | Asked | SLK-8 | Part: links on a queue's summary and a report's notice; the posts to act from are not built |
| Commands typed in Slack: my standing, what can I use, coming classes | Later | Useful | SLK-8 | |

### Admin screens, queues and reports
Built: 14 of 23.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Lists with search, filters, saved views, export | Launch | WA | ADM-1 | Part: search and filters, with a preset of days on every range of days, on every list but those of certifications and of courses; saved views and export on the lists of people, invoices, payments and the audit trail |
| A list has one bar. It shows its most used filters from the start, not set, and nothing set in it, a filter, the search or the order, is sent until its one Apply. The Views menu holds the built-in views, then a person's own and the shared views, with Share or Unshare and Delete on a row of the person's own, and Save view and Save as new view at its foot. Whoever may open a list keeps views of it: their own to change, and other people's shared ones to read. Export stays in the page's header. Stepping from one record to the next keeps the view and the filters, and Back, Previous and Next stand together as the one way back | Launch | Asked | ADM-1, REP-3 | ✓ |
| One search box across the system: it finds people, events, certifications, courses, invoices, pages and the rest, with the results under a heading for each type. A name finds the person, and an invoice or a payment is found by an identifier alone | Launch | Asked | ADM-13, ADM-14 | Part: every type but certifications |
| A Search page for admins: whether search is working, how many records of each type there are and how many its copy holds, and a rebuild of the copy | Launch | Useful | ADM-15 | ✓ |
| A System status page for admins: which database changes are applied, and when, and which wait, each slow step that runs afterwards with its state, its error and when it last ran, and whether the database is up to date with the code. A step that failed is scheduled again from the page. Applying a change stays a command on the server | Launch | Asked | ADM-17 | ✓ |
| The person page: one head, and tabs for Overview, Billing, Access, Registrations, Messages and Activity. Every card is read-only and is changed by a form opened from its head | Launch | WA | ADM-2 | ✓ |
| Admin roles with a level in each area: view, edit, manage | Launch | Asked | PRM-2, PRM-3 | ✓ |
| Roles limited to one area, course or list, or given for a time | Launch | Asked | PRM-5, PRM-6 | Part: a role is given limited to an area, a list or a course, and for a time, on the server; the screen that gives a role offers an area alone |
| Only a system admin gives, changes or ends a role | Launch | Asked | PRM-7 | ✓ |
| Of the roles that are given levels, only the treasurer's creates or changes a membership plan, its price included | Launch | Asked | PRM-3 | ✓ |
| The System admin always has all. A person who holds the global admin permission passes every permission check, money included, and a change of the levels of a role that carries that permission is refused | Launch | Asked | PRM-3 | ✓ |
| Who may do what, and which role or certification gives it | Launch | Useful | PRM-8 | Part: for a role and a certification in the answers; the report of every admin does not name a certification yet |
| A permission held through a certification: a certification carries levels and permissions apart as a role does, everywhere, within its area or within its course, and never the global admin permission. What it carries ends when it stops counting, and asks for the second factor as a role's permissions do. Only a system admin sets what it carries. It is granted only by a person who holds what it carries through a role, never to themselves, and its holders cannot pass it on. Within its course, what it carries about a person reaches the course's students, and the hackerspace's orientation course's carries the steps of onboarding this way | Launch | Asked | PRM-1, PRM-3, PRM-5, PRM-7, CERT-2, CERT-4 | Part: on the server, with the guards on granting it; no screen sets what a certification carries, and what it carries does not reach a course's students yet |
| A role that needs a certification counts only while the certification does. A role that carries the global admin permission keeps working past a lapse, and the board and the other system admins are told | Launch | Asked | PRM-7, CERT-8 | |
| Age bands set on the same permission screen, as limits no role lifts | Launch | Asked | PRM-9, PRM-10 | ✓ |
| Queues per role that empty by fact | Launch | Asked | QUE-1 to QUE-3 | ✓ |
| A role's home in three bands: shortcuts, cards under "Needs Attention" only while something waits, then the numbers | Launch | Asked | QUE-1 | ✓ |
| Reports with written definitions | Launch | Asked | REP-1 | Part: the Reports screens and the server, with few reports yet |
| Any report for any past date | Launch | Asked | REP-2 | ✓ |
| The report catalogue, board summary first | Launch | Asked | REP-4 | Part: the money reports, the list reports, the voting roll, four reports of the Store's items, course demand and shadow billing; no board summary, and none yet for failed payments, waivers, certifications, events, access, messages or the system |
| Reports sent on a schedule, by email or to a Slack channel | Launch | Asked | REP-5, SLK-10 | ✓ |
| Reports through the API | Launch | Asked | REP-6 | ✓ |
| A station at the entrance, for signing the waiver and for being recorded as a visitor | Next | Asked | ADM-8, HW-12, HW-2 | |

### Sign-in for other services

Not built now. At launch people sign in to the member system only, and the wiki and other services keep their own sign-ins. The three ways this could be built are listed in `design.md` section 5.6. The base for the first is in place, because MakerHome's own sign-in already uses the standard protocol and the library that way would build on (API-15). Nothing is connected, and the rest is not chosen.

Built: 1 of 1.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| The member system is the sign-in for the hackerspace's other services, such as the wiki and its Google accounts | Future | Asked | SSO-1, question 48 | |
| OpenID Connect, so a connected service is set up by configuration | Future | Asked | SSO-1, SSO-2 | |
| A connected service can learn standing, roles and certifications, where granted | Future | Asked | SSO-3 | |
| A lapsed membership closes members-only parts of other services | Future | WA | SSO-4 | |
| A person sees and ends their sign-ins to connected services | Future | Safe | SSO-5 | |
| Accounts that already exist in a connected service tied to the right person at first sign-in | Future | Safe | SSO-11 | |
| Built on an established library and run against the public conformance tests | Future | Safe | SSO-10 | |
| Signing in to the member system with a Google or other outside account | Out | | D37 | |
| Other sign-on standards | Future | Useful | SSO-8 | |
| Prepared at launch: one stable id for each person, one part that signs people in, one place that checks a token, and a sign-in that already follows the standard protocol | Launch | Asked | SSO-12 to SSO-20, API-15 | ✓ |

### Security
Built: 19 of 34.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A permission and a rate limit on every operation | Launch | Asked | SEC-1, SEC-7 | ✓ |
| The server inside the building, with the website and the API open to the internet from the first day | Launch | Asked | OPS-1, SEC-37 | Part: the install is written; no real host runs it yet |
| The public comes in through Cloudflare, which filters bad traffic and bots, by a tunnel that the server opens outward and by no other route; the system's own protections are complete with no front at all | Launch | Asked | SEC-52 to SEC-58 | Part: the tunnel is in the install; no real host stands behind it yet |
| Two domain names: one for the whole frontend (the public pages, the portal and the admin screens), and one for the back end (the API and the server's own sign-in pages) | Launch | Asked | SEC-19 | ✓ |
| Where a request comes from grants nothing: the same sign-in, permission and second factor inside the building and outside. The one limit by place: a hardware's key and the card system's key work only from the building's own network | Launch | Asked | SEC-44, SEC-60 | Part: built for a hardware's key; the card system has no key yet |
| Signing in with an email address and a password or an emailed link, on the website's own pages, which pass what is typed to the server to check; any other website or app sends the person to the server's own sign-in page and never sees the password | Launch | Asked | API-13, API-14, SEC-20, D199 | ✓ |
| A password is at least 8 characters, and a page that asks for a new one suggests 15 or more | Launch | Asked | SEC-20 | ✓ |
| A website or an app receives a person's sign-in by OAuth 2, the standard protocol for it, from an established library and not home-made | Launch | Asked | API-14, API-15 | ✓ |
| The API safe on the internet: it protects itself, with limits on size and cost | Launch | Asked | APP-1 to APP-3, SEC-47, SEC-48 | ✓ |
| A personal token a member makes for their own scripts: it does everything the member may do, the permissions of their roles and certifications and money included, and stands for proving again who they are and, while they have one set up, for the second factor. It is closed only to changing how they sign in and to making a token or a key, and can be revoked at any time. Making one asks the member to prove again who they are | Launch | Asked | APP-6, API-18, PRM-14 | ✓ |
| A member names each personal token and may narrow it as they make it: everything they can do, the first choice, or for each area no access, read, or read and change, with or without their admin work. A token never does more than its member can do at that call, and the choice is never changed afterwards, so a simple script holds only what it needs and a leaked token gives away no more | Launch | Asked | API-18, API-24, APP-6 | ✓ |
| The admin's page of apps and keys also lists every personal token: whose it is, its name, what it may do, when it was made, when it ends and when it last called, with Revoke | Launch | Asked | API-18, API-22 | |
| An admin who holds the permission lists any person's personal tokens and sign-in sessions, never a secret, and revokes or ends each, each act in the audit trail. The system revokes no token by itself, and nothing about what a token can do changes | Launch | Asked | API-18, SEC-61, MEM-21 | ✓ |
| Members' apps for other people: consent, scopes, registering an app, a sandbox, limits for each app | Later | Asked | APP-4, APP-5, APP-7 to APP-10 | |
| Limits by source and by target | Launch | Asked | SEC-7 | ✓ |
| Members reach only their own records, and another person's only through a relationship on record, tested per operation | Launch | Safe | SEC-10 | ✓ |
| Card-testing defenses: a challenge on checkout first, and an automatic pause of public checkout past a higher threshold | Launch | Safe | SEC-12 | Part: the automatic pause, and a screen that pauses and resumes public checkout; no challenge plugin |
| Challenge on public forms when needed | Launch | Safe | SEC-15 | Part: the interface; no challenge plugin is built |
| A second factor for everyone who holds a permission through a role or a certification, and for a member who turns one on: a code from an authenticator app, or a passkey or security key. A system admin resets a lost one | Launch | Safe | SEC-2, SEC-61 | Part: for a role, and a reset of a lost one; not yet for a certification's permissions |
| Sensitive actions ask a person to prove again who they are, which is a reauthentication, in one dialog: changing a saved card, a refund, a change of role, an export and the like. A reauthentication given lasts a little while, so a person who does several such things in a row is asked once. An action that changes how the person signs in, such as a new password or sign-in address, asks each time. Each action is then done at once and recorded, and the board is told afterwards of the six with the most at stake. The asking is switched off for now, by one setting of the install | Launch | Asked | SEC-59 | ✓ |
| Single-purpose links in messages | Launch | Safe | SEC-32 | ✓ |
| Full audit of every change and of sensitive reading, which nobody can alter | Launch | Asked | AUD-1 to AUD-9 | ✓ |
| Detailed logs, tied together by one id for each request | Launch | Asked | LOG-1 to LOG-6 | ✓ |
| All secrets from environment variables; none in code or the repository | Launch | Asked | SEC-4 | ✓ |
| Data export and deletion on request. Deleting a person's data never deletes a liability waiver they signed | Launch | Safe | SEC-5, AGR-2 | |
| One-step emergency actions, written down in one place for the admin who has to act | Launch | Safe | SEC-29 | ✓ |
| A written threat review, signed off before real people's data is imported and brought up to date before each later phase | Launch | Safe | MIG-30, SEC-30 | Part: written; not signed off |
| Independent security test before taking money | Launch | Safe | SEC-30 | |
| The server protected where it stands: a locked enclosure, an encrypted disk, and copies of its keys held off the premises by roles, never by one person | Launch | Safe | OPS-29, OPS-30 | Part: backups have a key of their own; the rest is for the host, and none exists yet |
| MakerHome makes its own backups: every night, encrypted, and sent to a folder set in settings. Getting a copy off the premises is left to how that folder is set up. A command tests that a backup can be restored, and a screen shows the last good backup and the last tested restore. The files kept in MakerHome go with each backup | Launch | Asked | OPS-3, OPS-34 to OPS-36 | ✓ |
| A backup destination off the site, to which MakerHome sends each backup itself | Later | Asked | OPS-34 | |
| The first system admin is made from the command line on the server, and the first client, the website, is registered there. The command line is also the way back in when no system admin can sign in | Launch | Safe | OPS-31, API-14 | ✓ |
| Each outside account the system stands on is owned by a role, has a second factor, and can be entered by at least two people | Launch | Safe | OPS-32 | |
| Signing in with a passkey in place of a password | Next | Safe | question 32 | |

### The integration platform
Built: 10 of 13.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A PHP interface per capability | Launch | Asked | INT-1 | ✓ |
| Plugins as drop-in directories with a manifest | Launch | Asked | INT-2 | ✓ |
| Dependency injection | Launch | Asked | INT-3 | ✓ |
| Conformance suite and fake for each interface | Launch | Useful | INT-5 | ✓ |
| Hooks through an outbox | Launch | Asked | INT-7 | ✓ |
| Signed outgoing webhooks with a delivery log | Launch | Asked | INT-8 | ✓ |
| Rules: extra say in access, price and tax decisions | Launch | Asked | INT-10 | Part: price and tax; the access rule is not built |
| Published API documentation: the server serves the contract and a plain page of it, and the admin's screens show it in a viewer. A page with the viewer open without a sign-in comes later | Launch | Asked | API-9 | ✓ |
| Many different clients can connect, and the website is only the first-party example. The description of the API that they build against is written from what the code declares, with nothing guessed | Launch | Asked | API-1, D169 | ✓ |
| A check stops any change that would break a client already built on that description | Launch | Asked | API-2 | ✓ |
| A save made from an older version of a record is refused by the API, so two people on one form never silently undo each other's change. Every record carries a version tag, and a change sends back the tag it was drawn from | Launch | Asked | API-26, D314 | |
| Every integration key, a hardware's included, shows when it last called, and going quiet is announced | Launch | Safe | INT-14, ACC-10 | ✓ |
| An integration key does whatever its permissions allow, money included, never more than its maker holds, and stands for proving again who it is; it is closed only to making a token or a key. Where an act records who did it, it records the key. A key given the permission registers people for an event, and the registration shows the key as who registered it | Launch | Asked | API-22, PRM-12, PRM-14, EVT-3 | Part: a key holds any permission its maker's roles give, the global admin permission included, stands for proving again who it is and is kept from nothing but the closure, and every act that records who did it records the key but approving and correcting an instructor's pay line, which answer a key alone that a key can't do it yet |

### Leaving Wild Apricot
Built: 12 of 26.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A repeatable import with a comparison against Wild Apricot | Launch | Asked | MIG-2, MIG-3 | ✓ |
| The import matches a person by their email address, and the name and the date of birth need not agree | Launch | Asked | MIG-3 | ✓ |
| The import brings the fields the hackerspace keeps on each Wild Apricot contact for its other systems: access card numbers, the Slack account id, and a legacy subscriber's PayPal address and subscription id | Launch | Asked | MIG-2 | Part: the Slack account id, and a legacy subscriber's PayPal subscription id and address; not the access card numbers |
| The copy of Wild Apricot's data grows with the phases: people, households, plans and memberships after the first, and each other type of record once its phase has built it | Launch | Asked | MIG-6 | Part: people, households, plans, memberships, invoices, payments, the certifications its groups stand for, chat accounts and legacy subscriptions; not events |
| A person comes across as a member only while Wild Apricot has their membership switched on. Wild Apricot keeps no record of past lapses, so the import claims no membership for the days before its first run. How far back a member's past standing must be right is not decided | Launch | Safe | MIG-2, MEM-17, question 82 | ✓ |
| A read-only inventory of what is in the Wild Apricot account. It has been run, and what it found is in `design.md` section 16.2 | First | Asked | MIG-21 | ✓ |
| The checklist of everything Wild Apricot does, each row decided | First | Useful | MIG-1 | ✓ |
| An import announces nothing to members | Launch | Safe | MIG-22 | ✓ |
| Imported history is kept and never acted on | Launch | Safe | MIG-23 | ✓ |
| Existing members are not treated as new on the first day | Launch | Safe | MIG-24 | Part: a membership brought over is not held for a waiver, a certification a Wild Apricot group stands for is granted by the import, and an imported member in good standing is not refused at a door or a tool for the waiver before the day a setting names; the tour and orientation are not granted to every member as such, and nothing asks for a missing waiver or ID check afterwards |
| One system in charge of each type of record while both run | Launch | Safe | MIG-25 | ✓ |
| Storage moved by a count of the racks, with one biller per unit | Launch | Hand | MIG-28 | Part: on the server, a command brings in the count, each holding billed by the store, and the Billing switch page switches one holding here from the day after the store's paid day; no screen brings in the count |
| Every door rehearsed before it changes over | Launch | Safe | MIG-32 | |
| Members told, and admins shown, before each stage | Launch | Safe | MIG-31 | |
| A written result accepted by two people at the end of each stage | Launch | Safe | MIG-20 | |
| Opt-outs and consent to texts brought across before the first blast | Launch | Safe | MSG-11 | |
| Each member gives a card again, once: they save it themselves, signed in, in the portal, and the hackerspace asks them in person. Nobody is sent a request to save a card | Launch | Asked | MIG-5, PAY-9 | ✓ |
| A payment that Wild Apricot took is refunded from MakerHome, through AffiniPay, once one such refund is proven | Launch | Asked | PAY-10, MIG-11, D276 | Part: built; no such refund has been proven at AffiniPay yet |
| One biller per membership, so nobody is charged twice | Launch | Safe | MIG-14 | ✓ |
| Shadow billing compared with Wild Apricot before any switch | Launch | Safe | MIG-15 | ✓ |
| Members asked in person for a card, then switched in groups, each watched | Launch | Safe | MIG-16, MIG-17 | |
| A person brought over from Wild Apricot signs in with the email address on their record there. They set a password by the ordinary "forgot password" link, which is sent to that address. A person whose address is dead or shared is given a sign-in at the door, after a photo ID check | Launch | Asked | MIG-4, MEM-21, D283 | ✓ |
| Legacy PayPal subscribers keep paying as they do: the field that ties each to their subscription is named and confirmed, and is checked against the live subscriptions at PayPal, and the small program that keeps them current in Wild Apricot today is replaced in one step | Launch | Asked | MIG-33 to MIG-39 | Part: the import brings each subscriber as a legacy subscription, and the server takes PayPal's notices for it, lists, makes, ends and relinks one and assigns a held payment; the count against PayPal's own list and the switch are not built |
| Wild Apricot's member roll kept in step while it is still used: active at no charge, ended the day a member lapses, new members added. In production MakerHome writes these three changes to Wild Apricot itself, every hour, with a key used for nothing else, once an admin turns writing on, and what it could not write is a queue for the membership role. A development site never writes there | Launch | Asked | MIG-26, MIG-42 | Part: the queue and the writes are built, with writing off until an admin turns it on; the queue's page does not show the last write |
| Whatever Wild Apricot taxes today stays taxed, unless the treasurer decides it should stop | Launch | Safe | MIG-40 | Part: a report of what Wild Apricot taxes, by line type, tax and rate; nothing carries it into the tax table |
| No other service is left depending on Wild Apricot to sign people in | Launch | Safe | MIG-41 | |

## 2. What is not planned

| Not planned | Instead |
|---|---|
| A website builder | The public website stays as it is and can show the calendar |
| Signing in with a Google account | Not wanted. People sign in to MakerHome itself |
| Selling goods | The store stays in Square |
| Running board elections | A future feature. Until then the system produces the voting roll and the vote is run another way |
| Signing in to the wiki and other services through MakerHome | A future feature. Those services keep their own sign-ins. The base for it is in place, and nothing is connected |
| Apps that members write for other members | Later, with no commitment. A member's personal token for their own scripts is there from the first day |
| Booking time on a machine | A future feature |
| Charging by use, such as laser time or printer filament | A future feature. Time on each machine is recorded from the start |
| A survey after a class, with a tip for the instructor | A future feature, for the end. Who attended each class and what each instructor is owed are kept from the start |

A future feature is not scheduled. The design leaves room for it.

## 3. The order of work

Phase 2, Membership and billing, is being built, with a first slice of events and two slices of access beside it (`design.md` section 18). The foundation, phase 1, is built. What is built of each feature is the Built column of section 1, which is the one place that says so.

Nothing has taken money. No real payment has been taken through any payment plugin, not at a real account and not in a sandbox. Two independent reviews have read the money side and buying before there is an account (`threatReview.md` sections 21 and 22). The second answered that no real payment is to be taken yet, and none is taken until what it found is closed and read again. The phases are built back to back, and nothing is released to the public between them (D183).

One small test came before the work that leans on its answer. **What is in Wild Apricot?** Run, reading only, and its result is in `design.md` section 16.2. It counted what is there and confirmed the fields the import brings, the one that ties a member to their PayPal subscription among them. It found no sales tax on the newest invoices. The treasurer still confirms on Wild Apricot's own tax screen whether any tax is set up.

No test of the saved cards is run. AffiniPay cannot charge the cards that members saved through Wild Apricot without Wild Apricot, so no card is taken over and each member gives a card again (D276, section 4).

The phases, in the order decided (D151):

| Phase | What is built | Wild Apricot meanwhile |
|---|---|---|
| 1. Foundation | Sign-in, roles, messages, the to-do lists, backups, and a copy of Wild Apricot's people, plans and memberships kept up to date. The copy grows as each later phase is built | In use |
| 2. Membership and billing | Joining, dues, storage, failed payments, the member page, mailing lists, money reports | Billing moves, in groups |
| 3. Events | The calendar, registration, check-in, waivers, sign-offs, no-shows. Its first slice is built beside phase 2 (section 18) | Events move |
| 4. Access | Doors, machines, the phone badge. A first slice is built ahead of the phase, for the reference reader (section 18), and so are the first two parts of a second: hardware, then tools and areas as records (section 18) | Until now the access cards work as they do today |
| 5. Shutdown | Old web addresses redirected, an archive kept | Gone |

Three slices are taken ahead of their phases:

- **The first slice of events,** beside phase 2, so that the calendar on the landing page shows real events (`design.md` section 18).
- **A first slice of access,** so that the reference reader on a bench scans a printed code, asks the real server and acts on a real answer (`design.md` section 18).
- **A second slice of access,** landed part by part and built: hardware, then tools and areas as records, then who is in the building, then the wall display (`design.md` section 18).

The rest of each phase keeps its place, and the order of the move off Wild Apricot does not change. Nothing changes at the hackerspace's doors until phase 4.

## 4. Moving off Wild Apricot

The full plan is `migrationPlan.md`. Whether the move goes in its stages or in one cutover is decided when the build is done, and the plan stands until then (D183). The rules that keep the move safe:

- Nothing in Wild Apricot is switched off until its replacement has run beside it on real data.
- Each membership is billed by one system at a time, so nobody can be charged twice.
- Before any member is switched, MakerHome spends at least a month working out what it would charge, charging nothing, and is compared with what Wild Apricot really charged.
- Billing moves first. Members are switched in groups, the admins first, and each group is watched.
- Each member who renews by card is asked in person to give a card again, saves it themselves in the portal, and stays billed by Wild Apricot until they do. Nothing is charged when they give it.
- AffiniPay, which Wild Apricot charges through today, is kept only to refund what Wild Apricot charged. Payments from here on are taken through PayPal, for now, and Square's plugin is kept for history (D277, D294).
- While classes and members-only pages are still in Wild Apricot, or the doors still follow it, a member already billed by MakerHome is kept active there at no charge. One who stops paying is ended there the same day, so their access card stops working, because the card system follows Wild Apricot. In production MakerHome writes these changes to Wild Apricot itself, and a development site never does (MIG-42).
- Existing members need to do nothing new to keep getting in. Their access cards go on working.
- Members who pay through a PayPal subscription go on paying exactly as they do.
- Each stage ends with a short written result that two people accept: the treasurer and a second board member where money moves.

What could go wrong, and the answer to each:

- **Members do not give a card again.** Each is asked in person, and the membership role asks again. Until a member gives one, Wild Apricot goes on charging the card that it holds. A member who has given none when the last group moves is switched with no card, and their next renewal is recovered as a failed payment is.
- **A member is charged twice, or not at all, during the switch.** One system bills each membership, the month of comparison comes first, and the first groups are small.
- **A stage goes badly.** Until the very end, a membership can be handed back to Wild Apricot.
- **Everything depends on one server in the building.** It has a battery, it is backed up every night, and restoring from a backup is tested. Whether a copy of the backup is kept away from the building depends on how the backup folder is set up.

## 5. What is still open, and where the detail is

The decisions made so far are listed in `design.md` section 19, and the open questions in section 20. The whole draft, decisions included, is for review. The open questions that shape the most:

- Who builds it, who looks after it, and on what budget.
- Whether members on a PayPal subscription are asked to move to a saved card, and when.
- Where the text of the reasons to join comes from, on the panel that a person who is not signed in sees when they open something for members (question 99).
- How far back a member's past standing must be right, since Wild Apricot keeps no record of past lapses (question 82).
- Which extra services are offered besides storage, and whether each is billed by the month or the year.
- Which admin roles exist, and what each may do.
- Whether MakerHome gets a registered name of its own for its web addresses.
- In what form the member directory comes back, since its pages are out of the website for now (question 101).

The files below are in the `docs/` folder, next to this one.

| To find | Read |
|---|---|
| Everything Wild Apricot does today, to be checked off | Appendix A |
| The other systems in use and what happens to each | Appendix B |
| Ideas held for later | Appendix C |
| Why it is built the way it is | Appendix D |
| Every requirement, the decisions, the open questions, and what each word means | `design.md` |
| Each task step by step, as a person would do it | `workflows.md` |
| The move off Wild Apricot, stage by stage | `migrationPlan.md` |
| How the code is to be written and tested | `codingStandards.md` |
| What is protected, from whom, how, and what is left | `threatReview.md` |
| The test that came first | The `proofOfConceptsToTestFirst/` folder |

---

Everything below is reference.

## Appendix A. Everything Wild Apricot does

The hackerspace uses nearly every feature of Wild Apricot, so every row below has to be replaced, moved somewhere else or deliberately dropped before Wild Apricot can be turned off. This is the checklist for that (MIG-1). Ids, sections and questions are those of `design.md`.

| Wild Apricot does | What happens to it |
|---|---|
| Contact and member database | Replaced: MEM-1 |
| Membership levels and automatic renewals | Replaced: MEM-3, PAY-6. Wild Apricot records on each member whether they renew automatically, and the import brings that, to name who gives a card (MIG-5) |
| Family bundles | Replaced: MEM-2. A bundle becomes a household on a family plan, and its coordinator the payer (MIG-2) |
| Online join form and onboarding paperwork | Replaced: MEM-4, MEM-22, section 7.1 |
| Card payments and saved cards | Replaced: section 8. Wild Apricot starts each renewal itself, from a card that it holds. That card is not taken over: each member who renews by card gives a card again, once (MIG-5, section 16.1) |
| Invoices, payment records, receipts | Replaced: PAY-5, PAY-13 |
| Discount codes | Replaced: PAY-17 |
| Donation page | Replaced: PAY-18 |
| Sales tax on invoices | Replaced: PAY-65 to PAY-72. The account inventory found no tax on the newest invoices. Whether any tax is set up is to confirm on Wild Apricot's own tax screen (MIG-40) |
| Event calendar and event pages | Replaced: EVT-1, EVT-2 |
| Event registration with member prices | Replaced: EVT-3 to EVT-5 |
| Members-only events, which a visitor is asked to log in to see | Replaced: EVT-12. A visitor sees one by its title, day and time, marked as for members (EVT-2) |
| Waitlists | Replaced: EVT-6, EVT-31 |
| An event made by copying an earlier one, which is how every event is made today | Replaced: EVT-15 |
| Free events answered by an RSVP, events nobody registers for, and outside events listed with registration off | Replaced: EVT-5, EVT-28 |
| A host's ticket on each class, opened by a code, which puts the instructor on the roster in a seat | Replaced: the instructors are recorded on the class (EVT-11). A host's ticket is brought across as an instructor of the event, never as a seat (MIG-6) |
| A room booked for a private use, posted as an event | Replaced: EVT-26 |
| Event calendar feed | Replaced: EVT-14 |
| Member phone app (register, cancel) | Replaced: the portal, POR-2 |
| Admin phone app (scan attendees) | Replaced: the teacher card, POR-12 |
| Email blasts and newsletters | Replaced: MSG-3, MSG-4 |
| Automatic emails (renewals, event reminders) | Replaced: NTF-1 |
| Text messages | Replaced: MSG-9, sent through a plugin, Twilio first. Consent to texts is a field on each contact today, and is brought across (MSG-11) |
| Web pages on the membership site | Replaced by the member system's public pages |
| Members-only pages and files | Replaced: section 12.1 |
| Member directory | Replaced: section 7.3 |
| Custom member fields | Replaced: MEM-13. The fields the hackerspace keeps there for its other systems are brought across by the import |
| Member groups, which record today each orientation, tool sign-off, door and role | Replaced: certifications (CERT-1) and the access decision (ACC-2). The groups are the record of sign-offs that the import brings (CERT-12, MIG-21). A group that is a role gives nobody a role: a system admin gives roles (PRM-7) |
| Saved searches and built-in reports | Replaced: ADM-1, section 13.2 |
| Exports to spreadsheets | Replaced: ADM-1 |
| Sign-in for other sites | Not replaced at launch: each other service is confirmed to sign people in by itself before shutdown (MIG-41). Signing in through the member system is a future feature (section 5.6) |
| Board election voting | Not replaced. The voting roll comes from the member system (MEM-17), and the vote is run by other means (section 22.1, question 50) |
| Forums or discussion | Dropped: Slack does this |
| Online store | Moved: the store is on Square |
| Anything outside Wild Apricot that reads from it through its API | Each one becomes a plugin or a webhook, or is dropped |

## Appendix B. The other systems in use

Ids, sections and questions are those of `design.md`.

| System | Used for today | What happens |
|---|---|---|
| Square | Storage fees, the store, donations | Becomes one of the payment companies. The store stays in Square, and what is taken there is read into the member system's ledger. Storage moves into the member system as a service (section 7.2), and the member system takes donations itself (PAY-18). |
| PayPal | Legacy members' dues, through subscriptions that PayPal runs itself | Stays for them. The member system records each payment PayPal reports, and they can move to a saved card when they choose. Also a payment company for one-time payments. |
| The legacy PayPal program | Receives PayPal's notifications and keeps each member current in Wild Apricot. It records no payment there: only the member's last paid day moves | Replaced by the member system, which records each payment (PAY-54). |
| AffiniPay | The payment company Wild Apricot charges members' cards through, in an account the hackerspace owns. Wild Apricot starts each renewal itself, from a card that it holds | Kept, to refund past payments. It cannot charge those cards without Wild Apricot, so it takes no new payment (D276, PAY-50). |
| QuickBooks Online | The treasurer's books | Stays. It gets a plain file export at launch and a direct export after (PAY-15). |
| Slack | The main channel for members and admins | Stays, and becomes a first-class place the system reaches people (section 14.4). |
| Online course site (Moodle) | At least one certification's video and quiz | Stays. Passes are reported in through `learningInterface` (CERT-14). Once MakerHome gives online courses itself, its courses can move there (`design.md` section 11.9). Question 24. |
| Wiki | Policies, tool pages, how-to | Stays. The member system links from a tool to its page on the wiki. |
| Shared drives | Release forms, manuals, the storage policy | Signed release forms come into the member system (AGR-7). The rest stays. |
| Text message service | Announcements and reminders to people who opted in | The member system sends its texts through a plugin, and Twilio is the first (MSG-9). Still to find: which service sends texts today, what it sends, where its record of who agreed is kept, and whether it is already a Twilio account that the hackerspace holds (question 34). |
| Access card system | Reads the access cards and looks them up in a database of its own | Stays. It will ask the member system's API about each card and learn only yes or no (ACC-21). Most likely retired over time (ACC-22). |
| The public website | Information, links to join and to classes | Stays, and can embed the calendar (EVT-16). |

## Appendix C. Ideas held for later

Not designed and not promised. Each is here so it is not forgotten, and so the design does nothing that would rule it out.

| Idea | Note |
|---|---|
| Booking time on a tool | Written up in `design.md` section 22.2, with what the architecture keeps open for it. |
| An orientation given as a video, with the ID checked in person afterwards | `design.md` ONL-2, CERT-14 and CERT-15, and `workflows.md` W-128. A certification's own setting says whether it requires an ID check, so nothing built now rules it out. |
| A starting set of certifications made when the system is installed, such as an orientation that requires an ID check | Ordinary records that an organization renames, changes or deletes. Nothing is built into the system for one organization's way of working. |
| Billing by use: laser time, printer filament | Written up in `design.md` section 22.3. Session length is recorded from launch. |
| Selling consumables and merchandise | Stays on Square for now. |
| Running board elections | Written up in `design.md` section 22.1, with what the architecture keeps open for it. |
| A survey after a class, with a tip for the instructor | Written up in `design.md` section 22.7, with what the architecture keeps open for it. |
| Hand-over: an admin passes their device to a person, who fills in their own details on forms that start empty, joins, signs and pays by their own hand, or does the same on their own phone from a scanned code | Written up in `design.md` section 22.8, as an idea to discuss. Until then an admin makes the record or assigns a membership, and the person signs and pays on their own device. A paper waiver covers a person with no device. |
| Signing in to the wiki and other services through the member system | Written up in `design.md` section 5.6, with three ways to build it and what the architecture keeps open for it. The base for the first way is in place, and nothing is connected. |
| Volunteer hours and workday attendance | A workday is already an event with check-in. |
| Incident and safety reports | Would join the access record and sessions. |
| Maintenance schedules per tool | Tool hours are recorded from launch. |
| A minimum of two people present for dangerous tools | Would be an `accessRule`. |
| A member card in the phone's wallet | A static credential only. |
| Gift memberships and gift certificates for classes | Needs the coupon work (PAY-17). |
| Youth programs with guardian accounts | Age bands and guardians are on record from launch (`design.md` section 7.4). |
| Outside groups renting the classroom, with invoicing | Private events hold the area at launch (EVT-26). |
| Label printing for totes and pallets | Units and holders are known from launch. |
| A printed or on-screen "today at the hackerspace" board | From the calendar and tool states. |
| Plugins on both sides: a plugin of the server that adds operations of its own, and a plugin of a frontend that adds pages and menu entries | Written up in `design.md` section 22.9, with what the architecture keeps open for it. Today a plugin connects one outside system through one of the core's interfaces, and adds no operation or menu entry of its own (INT-6). |

## Appendix D. Why it is built this way

For whoever builds it. The reasons behind the plan, and the ideas the design holds to.

**Why replace Wild Apricot.** Dues are in Wild Apricot and storage is in Square, so chasing what a member owes means looking in two places. Failed payments are followed up by hand. The access cards are checked against a list of their own, not against the member roll. And Wild Apricot cannot do the one thing the building needs: say who may come in and who may use which machine.

**One system, with everything else plugged in.** MakerHome holds the member roll, dues, storage, waivers, tool sign-offs, classes and messages. Everything else the hackerspace already uses plugs into it: the payment companies, email and Slack.

**Built for Tampa Hackerspace, and not tied to it.** One copy serves one organization. The hackerspace's name, plans, prices and wording are settings, not code, so another organization could run a copy of its own. The code is open source, under version 3 of the GNU Affero General Public License or any later version, and every page of the website links to the source. It is open source, not open contribution: the project takes no code from outside, and forks and plugins are welcome.

**How it is put together:**

- **A server with a published API, and a separate website that uses only that API.** An API is the list of operations a program can ask the server to carry out. Anything the website can do, another program can do too, once the hackerspace has registered it or given it a key. Many different programs are meant to connect, and the website is only the first example of one. So the description of the API that they all build against is written from what the code declares, with nothing guessed, and a check stops any change that would break a program already using it.
- **Built on Laravel.** The server and the website are each built on Laravel, a widely used framework for PHP. It supplies the everyday plumbing, so that is not written by hand: handling requests, the database and changes to it, background work, scheduled jobs and the command line. The project lead's own ways of working are kept on top of it: a database change can carry slow steps that run afterwards, every scheduled run leaves a record, and every notice that arrives from an outside system is kept in a log and can be played again. What MakerHome builds itself is what is its own: the audit trail, the one place that decides who may do what, the plug-in parts and the rules of signing in.
- **A plugin for everything outside.** Payments (Square and PayPal, with AffiniPay kept to refund past payments), messages (Amazon SES for email, then Slack, and Twilio for texts), event listings (Google Calendar, Slack, social media). Each outside system is connected by a separate part, called a plugin, that can be added or swapped without changing the rest.
- **The hackerspace owns its own business.** When a renewal is due, what is owed and who is in good standing are decided by MakerHome. A payment company only takes a payment when told, so a member, or the whole hackerspace, can move from one payment company to another and the memberships are untouched. The one exception is the PayPal subscriptions some members set up long ago, which PayPal runs and MakerHome only records.
- **The server is inside the building.** Doors, machines and check-in keep working when the internet is down. It is kept in a locked enclosure, has a battery for short power cuts, and is backed up every night to a folder. Getting a copy out of the building is left to how that folder is set up, and a destination off the site is added later. People outside reach it through Cloudflare, a service that filters out bad traffic and bots before they reach the building. The server opens that connection outward itself, as a tunnel, and there is no other way in from the internet. Where a person is makes no difference to what they can do: that depends on who they are and what their role allows. The server runs MakerHome in containers, which are packaged copies of each part that run the same on any machine, and a developer's machine runs the same ones. That is the one supported way to run it (D196).
- **One address for the website, and one place that checks a sign-in.** The public pages, the member page and the admin screens are one website, on one address. The server has an address of its own, for the API and for its own sign-in page. A person signs in on the website itself, which passes what they type to the server: the server checks it, and the website keeps none of it. Any other program sends the person to the server's sign-in page and never sees the password. Either way the program receives the person's sign-in by OAuth 2, the standard protocol for it, and it comes from a widely used library. Nothing about it is home-made, and another program can use ordinary tools for it.
- **A key for each scanner.** Each scanner at a door or machine, and the card system, has a key of its own that it presents with every question. The key works only from inside the building and only for what it guards.
- **No card numbers, ever.** Cards are typed into the payment company's own fields. The system keeps only a reference.
- **Secure from the first line.** Class registration and payment are open to the internet, so nothing can be added to the server without first stating who may use it and how often.

**Why this order of work.** Membership and billing come first because they matter most. Access comes last of the launch features: until then the access cards keep working as they do today, so nothing changes at the doors while the money moves.
