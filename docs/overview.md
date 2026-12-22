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

In the whole section, built: 338 of 390. Partly built: 17. Not started: 35.

### Members and plans
Built: 33 of 36.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| One record per person, member or nonmember, with full history | Launch | WA | MEM-1 | ✓ |
| Plans with price, term, people covered and what they include | Launch | WA | MEM-3 | ✓ |
| Family plans: several people, one payer, each with their own sign-in, card and vote. The payer's own membership starts at once, and the payer adds each other person: a child is on the plan at once, and another adult once they accept an invitation | Launch | WA | MEM-2 | ✓ |
| When a household's payer changes, a paid invoice stays with whoever paid it and an unpaid one passes to the new payer | Launch | Asked | MEM-2, PAY-5 | ✓ |
| A person who pays for a membership of their own and takes a place on another payer's plan has their own membership ended. What is left of what they paid goes back to the method that paid as far as it can, and only the rest is kept as their credit | Launch | Asked | MEM-2 | ✓ |
| A child on a plan who has not set up their own way to sign in is given no access card, and comes in with their parent, by the parent's card | Launch | Asked | MEM-2, ACC-18 | ✓ |
| Joining online with payment and agreements. A visitor types their email address twice. Each agreement is signed on a page of its own, and nothing of the person is made until the payment succeeds | Launch | WA | MEM-4, PAY-24 | ✓ |
| A person who starts to join with an email address that is already on file is told that an account exists, and signs in before paying, so no second record is made | Launch | Asked | MEM-4 | ✓ |
| A person under 18 joins at the desk with their guardian, and not online | Launch | Useful | MEM-4 | ✓ |
| A member from the moment of joining; access granted at onboarding, after the tour, which is a session of an Onboarding class whose instructors see the members who have not completed it, and whose page has no Mark completed, so a session never grants the orientation alone | Launch | Asked | MEM-5 | ✓ |
| A plan can say that a new member's first term starts when they complete a named class, 60 days at the latest or with no limit; until then the membership is pending, a member for sessions alone, billed nothing. The join pages, the member's home and Billing say when it starts, a change of plan waits for it, a cancel before it ends the membership and gives the payment back whole, and a member started at the limit is a task for the Membership role | Launch | Asked | MEM-24 |  |
| Identity checked in person. The ID check is one of the things an area can require of a person, and the hackerspace lists it on its area at the top. No reader asks it: what it holds back is the orientation, which the building marks as required and which is granted to nobody without it, and which is done in onboarding. The ID check and the private photo are recorded only in onboarding and on a person's admin page: a session has no ID check step, and teaching a session gives neither. No image of the ID is taken or kept. The access card is given in onboarding or on a person's admin page, only by a holder of the permission to assign one, through a role or a class's instructor certification that carries it, for the class's students | Launch | Asked | MEM-18, MEM-22, ACC-30, CERT-15, ACC-18 | ✓ |
| A person has two names, a legal name and a display name, each one field of free text: a name is never split into a first and a last, and every form that asks a name asks one long field. The display name is what other people see, and it starts as a copy of the legal name. The legal name is on agreements, invoices and receipts and at the ID check. An invoice or a receipt keeps the name as it was when it was made. A legal name that does not match the ID is corrected at the check by the person checking, or by an admin, and not by the person. Once the hackerspace has checked a person's ID and accepted their legal name, the person no longer changes it: only an admin does | Launch | Asked | MEM-13, MEM-18 | ✓ |
| The organization's own profile fields, each with a type: a line of text, a number, a date, yes or no, one choice from a list, or several choices from it. The type is chosen when the field is made, and a value is checked against it wherever it is set. An admin makes a field on New profile field, and changes or deletes it on its page, which the Profile fields page leads to: the name, the type, the choices, who sees a value and whether it may show in the website directory | Launch | Asked | MEM-13 | ✓ |
| Onboarding, opened by Orientation in the Utilities card of the member's home, not from the menu, for the people who bring new members on: it finds the new member by name or by a scan of their own code, and lists the members still waiting for orientation, newest first. After the tour of the space they go through the steps in order: first what the certification to be granted asks, as one list: each requirement once and the area's first. For the orientation that is what the building requires of a person, which is the waiver signed on the member's own phone or a paper one recorded and the ID check with the legal name, and then the orientation's own requirement, an access card. An agreement's step is titled by the agreement and signs it, the ID check is a step of its own, and a credential's step is titled by what it accepts, with Assign card, Scan badge or both; then the fields the class lists for its instructors to set, as the private photo, marked not required; and last the certification granted, which the tool blocks until every requirement is met, naming what is still needed, with no way round. Nothing in the tool is special to one agreement. The tool records each step as it is done. Whoever holds the Membership role does every step for anyone, and there is no role of onboarding. An orientation instructor sees and onboards the members who have not completed the orientation class, in a session or on the spot, and reads nothing else of the member roll. Each step is a general permission the class's instructor certification carries within its class, once a system admin attaches it, and a required step is always drawn, its act disabled with a few words for a person who lacks its permission. An instructor is told whether a requirement is met only where they may act on its step, and sees any other with no mark. Such an instructor checks the ID, confirms the private photo from the one the person gave or takes a new one, and confirms or changes the date of birth and the emergency contact. Only a holder of the steps through a role adds such an instructor. A session of an Onboarding class opens this tool with its people, and the tool is also started by itself. Where no age is on record the tool first asks for the date of birth, read off the ID, and a person under 18 signs with a parent or guardian standing there, in any name typed | Launch | Asked | MEM-22, EVT-1, PRM-3, PRM-5, PRM-7, CERT-11, CERT-15, ACC-30 | ✓ |
| Each person signs in with an email address of their own; a payer or a guardian acts for another person from their own sign-in, as far as the relationship on record allows, and any adult on a family account can view the whole account and register its people for a session | Launch | Asked | MEM-20, PRM-15 | ✓ |
| An email address: a person signs in with it and is written to it, and changes it from their profile, proving again who they are, and their messages move with it; an admin changes it after checking a photo ID; the old address is told and, for the person's own change, sent a link that undoes it. A separate address for messages is optional and takes the messages once its link is opened. A security notice goes to both, and so do the notices of a payment that failed, a saved card expired or about to expire, and a dispute | Launch | Asked | MEM-21, NTF-9 | ✓ |
| Status worked out from dates, never set by hand | Launch | Useful | MEM-6 | ✓ |
| A member moves up to a dearer plan or from monthly to yearly, and cancels, from the portal. A move down is an admin's | Launch | WA | MEM-7, MEM-9 | ✓ |
| Suspend a person at once | Launch | Hand | MEM-10 | ✓ |
| Violation types the hackerspace keeps: name, description, points, how long a violation counts, whether the person is told, and what usually follows | Launch | Asked | VIO-1 | ✓ |
| An admin records a violation on a person: type, when, what happened, words for the person, what follows, where, links and pictures or files; the person is told where the type says so; a violation is withdrawn with a reason and stays on the record | Launch | Asked | VIO-2, VIO-6, VIO-8 | ✓ |
| When a person's points reach a threshold, a task on the board's list recommends suspension or ending the membership; the board acts with the existing acts or records its decision; nothing is applied by itself | Launch | Asked | VIO-3 to VIO-5 | ✓ |
| An admin assigns a membership: sponsored, without charge, or to be paid, which the person pays by invoice | Launch | Asked | MEM-11 | ✓ |
| An admin ends a membership, paid or sponsored, at once or from a later last day, with a reason that only admins read. Ending moves no money: a refund is an act of its own | Launch | Useful | MEM-9, MEM-11 | ✓ |
| Duplicate warning and merge | Launch | WA | MEM-14 | ✓ |
| Age bands (under 16, 16 to 17, 18 and over) worked out from date of birth; on the site a person with no date of birth on record is an adult; an account is the same at any age | Launch | Asked | AGE-1 to AGE-3 | ✓ |
| A guardian on record for a person under 18, who signs each agreement with them | Launch | Asked | AGE-8, AGR-8 | ✓ |
| A child sees who their guardians are, with each one's name and contact details. A person under 18 on a family account sees who is on it, who pays and which plan it is, and nothing more of the account | Launch | Asked | PRM-15 | ✓ |
| Age rules set on each tool, area and program: alone, with a guardian present, or not at all | Launch | Asked | AGE-4, PRM-13 | ✓ |
| Age and guardian presence enforced at doors, tools and registration; a door or tool with an age line asks for a date of birth, and registration takes a person with none on record as an adult | Launch | Asked | AGE-5, AGE-6, AGE-10 | ✓ |
| Rules change by themselves on a sixteenth and eighteenth birthday | Launch | Asked | AGE-7 | ✓ |
| The voting roll for any date | Launch | Hand | MEM-17 | ✓ |
| Running board elections | Future | WA | `design.md` section 22.1 | |
| Nonmember sign-in at a visit, and nonmembers a member brings | Next | Useful | MEM-15 | |
| Website directory, by each member's choice: a list of members' names, and for each member an entry that shows their photo, name, pronouns and completed classes. It shows no email address. A member under 18, or one whose date of birth is not on record, is not shown in it. Its pages are out of the website for now, and come back later in a form the project lead decides | Later | Asked | DIR-1 to DIR-5, POR-14, question 101 | Part: built on the server and switched off: its operations are not offered until its form is decided again. As built: the list of names and the entry, with no email address and each field its person chose to show; the entry gives no completed classes yet, though completion is recorded; pronouns are not part of every entry; listing choices are not imported (DIR-5). No page of the website shows it |
| Finding a member by skill or certification | Launch | Useful | DIR-3 | Part: on the server, by name, skill or interest; not by certification. Switched off with the website directory |
| Referrals: a member who brings a new member earns credit or free months once the new member has stayed. The Referrals page carries the program: on or off, the reward and its amount | Launch | Asked | REF-1 to REF-4 | ✓ |

### Liability waiver and agreements
Built: 8 of 9.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Versioned agreements, written as safe, limited formatted text or given as a PDF, each version kept exactly as it was signed, its files included, and signed by whoever may read it and asked only of them. A web address is never the agreement, only a link inside its text. A PDF is never drawn inside a page: the page gives its title, that it is a PDF, its size and a link that opens it in the device's own viewer | Launch | Asked | AGR-1, AGR-2, CNT-4 | ✓ |
| An admin writes agreements on the documents' screens: the list shows which must be signed, a document's Signing card holds whether it must be signed, what it is required for and its terms, and its Text card publishes a new version and reads any version whole | Launch | Useful | AGR-1, AGR-3, CNT-7 | ✓ |
| Who has signed, and which version. An admin who publishes a new version can require everyone to sign again by a day, and people are told and reminded until then, a person under 18 and each guardian on record each while their own part is missing. A signature expires only where the agreement is set to | Launch | Asked | AGR-3 | ✓ |
| An agreement says what it is required for, as three ticks on its own page: membership, which joining asks; classes and events, which every session asks at registration and check-in; and entering the building and using tools, which every door and tool asks. A shop's own agreement is listed on the shop, and a class's own is carried by the class. A member who is not current is refused by each thing that asks for the agreement, a session's check-in, a door or a tool, and stays a member in good standing | Launch | Asked | AGR-4, AGR-3 | ✓ |
| Signing at registration, in the portal, on a check-in tablet, from a link | Launch | Asked | AGR-5 | ✓ |
| Checked at check-in, signed on the spot: a person who has not signed waits, and the instructor shows a code that the person scans with their own phone, or sends a link to their email. The person signs on their phone with a typed name and is checked in when they sign | Launch | Asked | AGR-6 | ✓ |
| Paper waivers recorded with a scan | Launch | Hand | AGR-7 | ✓ |
| Two signatures on each agreement of every person under 18: their own and a parent's or guardian's, with no age below which the guardian's stands alone, and with one of the two they are not current. At the door and at onboarding one phone takes both, and any name typed counts as the parent's or guardian's | Launch | Asked | AGR-8, AGR-6 | ✓ |
| Agreement reports and reminders | Launch | Asked | AGR-9, AGR-10 | ✓ |

### The Store: storage and other items
Built: 10 of 13.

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
| An item says whether the Store shows it. One that is not shown is sold only with a program that lists it, so some items are for the public, some for members and some only with a program | Launch | Asked | SVC-13 | ✓ |
| A units board: one page of every numbered unit of every item, a tote or a pallet space, as tiles in the color of its state: paid, overdue, to clear, offered, free or out of use, with how many of each and how many people wait | Launch | Asked | SVC-14 | ✓ |
| What is left in a unit: when a holding ends the holder has a set number of days to clear it and is told on a schedule, then the steward clears it, says what became of it and confirms it empty, and the next person waiting is offered it | Launch | Asked | SVC-15, SVC-8 | ✓ |

### Payments
Built: 32 of 35.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| No card data held: entry hosted by the payment company, tokens only. Nothing of a card is kept from a payment company's own notices either | Launch | Asked | PAY-1 to PAY-3, INT-9 | ✓ |
| Payment plugins: Square and PayPal. AffiniPay is kept on to refund past payments, offered nowhere | Launch | Asked | PAY-4, PAY-50, D276, section 8.2 | ✓ |
| Payment settings: a matrix of the payment plugins that are on, each a yes or a no for checkout of membership dues and other recurring charges, for checkout of single payments, and for an admin charging to it. Where several are offered, the customer chooses at the checkout | Launch | Asked | PAY-4, ADM-18 | ✓ |
| One checkout page for every payment with a card that is not saved: the payment company's own card fields, and its own button where it has one, as PayPal has, then the wait for the charge and what came of it | Launch | Useful | PAY-2, PAY-16 | ✓ |
| A purchase: what a person buys before an invoice or a record of them exists, a seat at a session or a membership. Nothing of the person is made until it is paid, and a form that is filled in and left leaves nothing of a person behind | Launch | Safe | PAY-24, PAY-16 | ✓ |
| A legacy PayPal subscription is recorded and never run. PayPal runs it as the member set it up, and the member system never charges it, retries it or changes its amount: it records each payment PayPal reports against the right member, in place of the legacy program. The PayPal plugin keeps the membership paid by itself, and no screen is planned for it | Launch | Asked | PAY-52 to PAY-58 | ✓ |
| A legacy PayPal subscriber moves to a saved card by saving one as any member does and canceling at PayPal. PayPal's own notice ends the subscription, then dues renew on the card. Never charged twice, and no screen tracks the move | Launch | Asked | PAY-59 | ✓ |
| Sales at the Square register, and payments on its storage invoices, read in as sales made elsewhere, kept beside the ledger and counted with it in the money reports, with no payer and no effect on anyone's status; the store stays in Square | Launch | Asked | PAY-61 to PAY-64 | ✓ |
| Sales tax worked out by the member system from a table the treasurer keeps: untaxed until switched on, shown as its own amount, with a report for the return | Launch | Asked | PAY-65 to PAY-72 | ✓ |
| Append-only ledger of invoices, payments, refunds, credits. The database itself refuses a change to a row, but for the move that a merge of two records makes | Launch | WA | PAY-5 | ✓ |
| A payer's billing in one place, a part of the person's page: membership, every service, method, history. It is the member's Billing, and the Billing section of the admin's person page | Launch | Asked | PAY-32 | ✓ |
| One billing day for a payer, each item on its own term, and one charge and one receipt for whatever falls due together | Launch | Asked | PAY-33 | ✓ |
| The payments board: everyone behind on anything, in one list | Launch | Asked | PAY-35 | ✓ |
| Updating payment and details in the portal, or with a new card from the link in a failed-payment message | Launch | Asked | PAY-36, PAY-9 | ✓ |
| For every new payer the member system owns the schedule: it decides when a renewal is due and tells the payment company to charge the saved method. No schedule is ever made at a payment company | Launch | Asked | PAY-6, PAY-7 | ✓ |
| A member moved from one payment company to another with the membership untouched | Launch | Asked | PAY-45 to PAY-47 | ✓ |
| The whole hackerspace moved to a new payment company in the payment settings, with nothing staged in a plugin and a list of who has not moved. Each member saves a method at the new company themselves, asked in person | Launch | Asked | PAY-49, INT-15 | ✓ |
| An invoice is a page of its own, in the portal and in the admin, laid out as a traditional invoice: who issued it, who it is billed to, the lines, the totals with each tax and the balance due, and the payments received. It prints as one, on Letter, without the page around it | Launch | Asked | PAY-13 | ✓ |
| Refunds, outside payments, one-off charges. Money given back outside the system is recorded by hand | Launch | WA | PAY-10, PAY-12, PAY-19 | ✓ |
| A payment received for something that cannot be given is refunded at once to the method that paid. Only where no refund can be made does it wait on the treasurer's list until it is refunded, whole or in part, or released as credit that the payer can spend | Launch | Asked | PAY-24 | ✓ |
| A term of dues that was given back is not charged again: its renewal is held until an admin lets it go on | Launch | Safe | PAY-10, PAY-7 | ✓ |
| Plan changes prorated to the day, with the figures shown before confirming. A move up is charged at once. For a move down the admin chooses: the member finishes the paid term, or it changes now with a prorated refund | Launch | Asked | PAY-38 to PAY-44 | ✓ |
| Disputes recorded and put on a task list. A lost dispute goes on the ledger as a refund that names it, and a disputed payment is not refunded here | Launch | Safe | PAY-11 | ✓ |
| Reconciliation: the ledger's payments compared with each payment company's, and with its payouts, the lump it sends to the bank less its fees, where its API reports them | Launch | Hand | PAY-14 | ✓ |
| Plain file export for accounting | Launch | WA | PAY-15 | ✓ |
| Direct export to the accounting package, each record posted once when recorded, with Retry. A reimbursement goes as an expense with its receipt, never as pay | Launch | Asked | PAY-15, PAY-79 | Part |
| The QuickBooks Online plugin: connected by OAuth, mapped from QuickBooks' lists, a 1099 vendor per person paid; per payment company, posts its sales and payouts for the bank feed to match, or checks the company's own entries | Launch | Asked | QBO-1 to QBO-10, INT-17, INT-18 | Part |
| Discount codes | Launch | WA | PAY-17 | ✓ |
| Anyone signed in asks for a reimbursement from Billing, with the amount, what it was for and the receipt; an instructor asks from the session's card, and the session is named | Launch | Asked | PAY-74, PAY-78 | ✓ |
| The treasurer approves a reimbursement for the amount asked or another with a reason, or declines it with a reason, and the person is told; an approval made by mistake is voided | Launch | Asked | PAY-76, PAY-77, PAY-78 | ✓ |
| A reimbursement is paid out, by check, cash or transfer recorded as handed over, or given as credit spent on the next invoice; the person chooses when asking and the treasurer may change it | Launch | Asked | PAY-75 | ✓ |
| A reimbursement is never income: every report keeps it apart from pay | Launch | Asked | PAY-79 | Part: the instructor reports, for reimbursements on a session, and Instructor pay by year for every one. Missing: a reimbursement with no session in the reports by session |
| A lower price for a student or an educator, on a membership and on a session: whoever checks IDs records an affiliation on the person with the day it expires, and a discount limited to it applies by itself, with no code typed | Launch | Asked | MEM-23, PAY-17 | ✓ |
| A free month of membership | Launch | Asked | PAY-73 | ✓ |
| Donations taken by the member system: a donate page, buttons there for small set amounts toward a named purpose, such as snacks for the space, and a line at checkout, with receipts; a recurring one is stopped signed in, and a giver with no sign-in is sent the link to set one up; register donations read in | Launch | Asked | PAY-18 | ✓ |

### Failed payments
Built: 11 of 11.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Warning before a card expires; notice before a yearly renewal | Launch | Asked | PAY-20 | ✓ |
| Retries chosen by the reason for the failure | Launch | Asked | PAY-21 | ✓ |
| A recovery case that stays open until resolved. A renewal by invoice that is not paid gets one too, the day after its invoice was due, and follows the same recovery path with nothing charged | Launch | Asked | PAY-22 | ✓ |
| A separate follow-up for each thing on a failed charge: dues and each service have their own case, messages and link | Launch | Asked | PAY-34 | ✓ |
| A failed payment is told in steps through the grace period, each on every channel the member has: email, portal, Slack, text, and the door's display | Launch | Asked | PAY-23 | ✓ |
| One-tap link to fix it: the card entered is charged at once and becomes the saved card | Launch | Asked | PAY-24 | ✓ |
| Handed to a person after a set time, with a task list and notes | Launch | Asked | PAY-26 | ✓ |
| Daily summary in the admin channel | Launch | Asked | PAY-27 | ✓ |
| Come-back messages after lapse | Launch | Asked | PAY-29 | ✓ |
| A member whose membership lapsed unpaid comes back by joining again, with a new term that starts that day. What is left of the old bill is dropped, and they are not asked for the term they were shut out of | Launch | Asked | PAY-29, MEM-4 | ✓ |
| Recovery measured: rate, days, amount, which step worked | Launch | Asked | PAY-31 | ✓ |


### Certifications
Built: 12 of 14.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Certifications that tools and areas require. One certification can be attached to many tools and areas, and a certification can stand for a whole shop. A person certified on anything inside a shop may come into that shop, with no list kept for the door. The building alone marks one certification as required, the orientation, so that nothing else lets in a person who has not done it | Launch | Asked | CERT-1, CERT-2 | ✓ |
| A certification belongs to an area, or to the whole hackerspace, and the admin's list of certifications is grouped by area. The classes that grant and refresh it are set on the class's page, and the certification's page shows them read only. Who may grant it is whoever holds the permission to grant, with nothing to switch on the certification itself. Its page calls what it carries App permissions granted | Launch | Asked | CERT-1 | ✓ |
| Granted by completing a session of a class | Launch | Asked | CERT-3 | ✓ |
| Granted by hand after a one-to-one check | Launch | Hand | CERT-4 | ✓ |
| What a person must have to be granted a certification is set on the certification, as its requirements: an agreement signed, such as a forklift's signed safety document, the ID checked, and a credential, which accepts an access card, a QR badge or either. A certification that an area marks as required also asks what that area requires. What an area requires is set on the area, and the certification's page does not offer it as the certification's own. They are judged when it is first granted and when it is granted again after a lapse or a revocation, never at a renewal, and adding one changes nothing for a person who holds it already. A grant to a person who does not meet them is refused and names what is missing, at a session, by attendance, for a class's instructor and in the onboarding tool. A holder of the permission to grant through a role may grant anyway after a warning that lists what is missing, on the admin's screens and never in the onboarding tool, and so may a key that holds it; the grant records it. A door reads no certification's requirement: it still asks what it asks, the agreements its place requires among it | Launch | Asked | CERT-15, CERT-4, CERT-1, ACC-30 | ✓ |
| Order: this class before that one, a session of each in turn | Launch | Asked | CERT-5 | ✓ |
| A person signed up for a session of the class that grants a certification signs up for a later session of a class that requires it, as though they held it, whether or not the earlier session has met or is paid yet. Canceling either cancels both, after a warning, on the portal and on the admin pages. Where the earlier session is not passed, the person has a window, a day to start, to register for another session of its class; otherwise the system cancels the later registration and refunds it by its cancellation policy. Only a cancel the system cannot make goes to Needs Attention | Launch | Asked | CERT-5, EVT-7, QUE-3 | ✓ |
| Certifications that expire: current, due for renewal, expired, lapsed | Launch | Asked | CERT-6 | ✓ |
| Renewal by a refresher, a retake or a new grant, with the new period running from the end of the old | Launch | Asked | CERT-7 | ✓ |
| Warning before expiry, feeding demand | Launch | Asked | CERT-8 | ✓ |
| Revocation | Launch | Useful | CERT-9 | ✓ |
| Who may teach a class | Launch | Hand | CERT-11 | ✓ |
| Existing sign-offs brought in, from the member groups that record them in Wild Apricot today. The import makes a certification for each group that has none here, named as the group and in the area its name holds, and an admin marks the groups that stand for no certification and maps by hand those that stand for one already here | Launch | Asked | CERT-12, MIG-21 | ✓ |
| Granted by completing an online class: one that MakerHome plays itself, or one kept at an outside online learning site, which reports the pass | Next | Asked | CERT-14, ONL-5 | |
| Regular use counts as a refresher | Later | Useful | question 24 | |

### Access to tools and areas
Built: 31 of 39.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| One decision used by every reader, screen and integration | Launch | Asked | ACC-1, ACC-2 | ✓ |
| What a person must have to be in a place is set on the area, as its requirements: agreements signed, and the ID checked. Every area inside it and every tool in it asks the same, so a shop asks everything the building asks and whatever it lists itself. A door and a tool ask the agreements, of a member, a session pass and a visitor alike, and never the ID check. A certification that an area marks as required, as the building marks the orientation, is granted only to a person who also meets what that area requires, the ID check among it, and onboarding walks that one list. A session asks what the place it is held in lists. An area's list is for what one place needs and the building does not: what every door, tool and session asks is a tick on the agreement itself. Where nothing is ticked and no area lists an agreement the doors ask none. Nothing is named for a waiver: the liability waiver is the hackerspace's own document, which it ticks as required for membership, for classes and events and for entering the building and using tools, and the ID check is listed on its area at the top | Launch | Asked | ACC-30, ACC-2, CERT-15, AGR-4 | ✓ |
| A refusal always gives a reason and a way forward | Launch | Useful | ACC-3 | ✓ |
| A simple access check that a small reader can call: one request with a scanned credential, true or false back | Launch | Asked | ACC-7, ACC-8, API-11 | ✓ |
| The reference reader: a program for a small computer, a Raspberry Pi, that scans a code, asks the access check and switches a latch. A screen, lights and a buzzer are each optional | Launch | Asked | ACC-23, ACC-8 | ✓ |
| A first slice of access, built ahead of the rest so that the reference reader on a bench asks the real server: the answer worked out from a person's status, a record of each check, and a read by which a key learns its own state. The rest of access is built in phase 4, and nothing changes at the hackerspace's doors until then | Launch | Asked | ACC-1, ACC-4, ACC-8, ACC-13, INT-14, section 18 | ✓ |
| A second slice of access, built now and landed part by part: hardware, then tools and areas as records, then who is in the building, then the wall display | Launch | Asked | section 18, section 10.8 | ✓ |
| One reader guarding several tools | Launch | Useful | ACC-20 | |
| Rotating badge on the phone, made offline. The code that a member shows is always this rotating one | Launch | Asked | ACC-5 | ✓ |
| Let in by either the QR badge, where the reader has a camera, or the assigned access card | Launch | Asked | ACC-4 | Part: the badge and the session pass let a person in at a reader that reads codes, and an access card at a reader whose record says it reads cards; the server takes the calls of the readers in place (ACC-21), which are not switched over to it yet |
| A person can hold more than one access card at once, and each is replaced or unassigned by itself | Launch | Asked | ACC-6 | ✓ |
| A card's number is matched ignoring leading zeros and letter case, when it is assigned and at every scan, so 0000510001 and 510001 are one card. A 26-bit card's facility code and card number, as Wild Apricot writes them, is kept as one number, the facility code then the card number in five digits, which is what a door's reader sends: 123-45678 is 12345678 | Launch | Asked | ACC-6 | ✓ |
| The door readers in place today ask the member system's access check themselves: card number in, yes or no out, and nothing else | Launch | Asked | ACC-21 | ✓ |
| Legacy hardware, which cannot speak HTTPS, may call over plain HTTP: a setting, off by default, three calls and no other, only from the building's network, with a red banner on the Hardware page while it is on. It turns itself off when no legacy hardware is left. It is not secure and is known to be a bad design, kept only until the legacy hardware is removed, and then removed with it | Launch | Asked | SEC-68, HW-2, D318 | ✓ |
| Card access retired over time, reader by reader, with a report of who still uses it. The server has no setting for which credential a place accepts | Launch | Asked | ACC-22 | ✓ |
| Tool sessions, set for each tool: on only for a set time, or on and off | Launch | Asked | ACC-9 | ✓ |
| Out of service: a tool or an area is marked in one step, with a reason. The reader there shows it and refuses every scan | Launch | Useful | ACC-12 | ✓ |
| Reporting a problem with a tool, from the portal or from Slack | Launch | Hand | ACC-19, SLK-8 | |
| Hardware is one thing with types: a reader, a check-in tablet, a wall display, a legacy reader. Each piece is a record, and nothing is built for readers alone | Launch | Asked | HW-1, HW-2, D38 | ✓ |
| A piece of hardware's key is a regular key made with its type's preset: for a reader, a reader's own work, held to what it is located at | Launch | Safe | ACC-24, HW-2, HW-3 | ✓ |
| A shop steward sets up the tools and the areas inside their own area, and adds the hardware there; a system admin does the same for an area at the top and for what is in no area. Setting a piece up and revoking it make and revoke its key, as for any key | Launch | Asked | ACC-7, ACC-29, HW-3, HW-6 | ✓ |
| Tools and areas are records, each with its page. An area is the one record for a place that access is controlled to. Areas nest: an area sits inside another or inside none, and one inside none is a building or a site. A tool belongs to an area. Hardware is located at a tool or an area, and moving it never changes its key. Retiring an area asks where what is inside it, and the coming sessions, access and certifications that use it, move; past sessions keep where they were held, and a moved session's door kept unlocked is turned off. An area's page lists its stewards, the people holding a role limited to it, with Add steward and Remove, and says what each role lets a steward do there | Launch | Asked | ACC-29, HW-5 | ✓ |
| A piece of hardware is set up by the operation that makes any key, with its type's preset and the building's network filled in. The key is shown once, as text and as a QR code the device scans, with the server's address and, where its certificate is self-signed, the certificate's fingerprint, which the device pins. For a device with no keyboard, the page can add a Wi-Fi network's name and password, typed there, to the same code, which is drawn again as they are typed, and the reader joins it from the same scan. Left blank, the device keeps its network. They are never sent to the server or kept (HW-4). Hardware with no scanner, as a legacy reader, is sent its key instead: the page asks its address on the building's network, and the server sends the key there in the piece's first hour after it is switched on and says whether it was taken. A camera barcode reader's key is shown as text alone, with the command that takes it on the server host. Which hardware a key belongs to is a link on the key | Launch | Asked | HW-3, HW-4 | ✓ |
| A piece of hardware's settings, stated by its type and set on its page: for a legacy reader, its pins and how long a card opens the door; for a camera barcode reader, its camera, its door and what it says. A setting may be a secret, kept encrypted and read back only by the piece's own key, or another piece of hardware that holds a lock. A setting used only with one choice of another is drawn disabled until that choice is made. The piece reads them with its key and hears of a change at once | Launch | Asked | HW-17, HW-2 | ✓ |
| One Hardware page for all of it, with the status of each piece seen: online or offline, and when it was last seen. A tool's page and an area's page show the hardware located there | Launch | Asked | ADM-16, HW-2 | ✓ |
| Hardware talks with the server by plain requests alone. Each answer to its own call carries what the server wants of it. The server tells it of a change at once by a hook, sent and signed as any outgoing webhook is, with a secret worked out from the hardware's own key, and the hardware then reads its state. It still calls about once a minute, to show that it is alive and in case a hook was lost | Launch | Asked | HW-7, D260 | ✓ |
| An admin unlocks a piece of hardware for a set time, and locks it again: a door, or a tool, which then runs for anyone with nobody signed in. From the hardware's own page, and from an Unlock button on the admin home that picks any door or tool by name. It is recorded with who did it | Launch | Asked | HW-16 | ✓ |
| A connection that hardware holds open, as a second and optional way to hear the server at once | Future | Asked | HW-8, D260, `design.md` section 22.6 | |
| What a piece of hardware shows while it waits, typed by an admin | Launch | Asked | HW-9 | ✓ |
| Who is in the building: a safety roster of everyone inside, each by name with no exception, and by the photo they gave where they are 18 or older, so that in an emergency it is known who is inside. Only a wall display showing it and whoever holds the permission read it: an admin given it, their personal token, or a key given it | Launch | Asked | HW-10, SEC-67 | ✓ |
| A wall display: hardware of its own, a program on its own device with a full-screen kiosk browser, showing on a 4K TV, landscape or portrait, drawn dark under the organization's logo, the screen chosen on its page in Hardware: who's here, each person by their photo (adults only) or initials, the sessions to come, the two split on one screen, Sign an agreement drawn by the reference frontend, or any web page by its address; its health, what it shows and whether the page answers, reported on the hardware's own heartbeat. Its key reads only what its screen needs, and the browser never holds it | Launch | Asked | HW-14, HW-9, HW-10, HW-12, HW-15 | ✓ |
| A camera barcode reader: a camera at a door reads a badge or a session pass shown to it, the door opens for a few seconds, and the camera says welcome or not allowed. One program on the server host serves several cameras, each set up as hardware with its own key and set on its page. Any RTSP camera works, and the Reolink wired video doorbell is the first one | Launch | Asked | HW-18, HW-17, HW-16 | ✓ |
| A reader updates itself from the server: an admin uploads a release on the Hardware page and orders one reader or all to run it. A reader checks the server's signature, puts its old program back where the new one fails, and reports a failure | Launch | Asked | HW-15 | ✓ |
| Room kept for a tool's power lock-out, a usage sensor and hardware that only reports | Later | Asked | HW-2 | |
| Every rate limit class also limits failures, by a much lower number | Launch | Asked | SEC-7 | ✓ |
| Chosen behavior when the network is down | Later | Safe | ACC-11 | |
| The access record | Launch | Useful | ACC-13 | ✓ |
| Asking "may this person use this?", for other systems | Launch | Asked | ACC-14 | ✓ |
| Pushing access into an outside door system | Later | Useful | ACC-15 | |
| Readers that verify the badge with no server | Later | Useful | section 10.5 | |
| Holding a tool while its session runs | Next | Hand | section 11.5 | |
| Booking time on a tool | Future | Asked | `design.md` section 22.2 | |
| Billing by use: laser time, printer filament | Future | Asked | `design.md` section 22.3 | |

### Events and classes
Built: 32 of 40.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Classes and events on one public calendar, each a program with a type, Class or Event, and each dated sitting of one a session of it. Its first slice is built ahead of the rest, beside membership and billing, so that the calendar on the landing page shows real sessions: categories, programs and sessions for admins, the public list of sessions and the page of one session. A session on the calendar opens as a page of its own, as a program does: its registration beside its program's picture, its facts and its program's description, with the session's note beneath. A program's description is written in the documents' editor and drawn as a document is. The calendar's filters keep to one line, the categories most used first and the rest behind More, and a day of the month shows its sessions when it is pointed at, reached by keyboard or tapped. A session takes its prices, materials fee, length and seats from its program and states none of its own, and a program may be made by the import from an import source's events (MIG-2) | Launch | Asked | EVT-1, EVT-2, `design.md` section 18 | ✓ |
| A class has a roster type, which chooses the page its sessions' instructors use for their people: Standard roster, or Onboarding, whose roster says who is already onboarded and opens a person's onboarding steps. Everything else is as for any session, and a plugin may declare another type | Launch | Asked | EVT-1, POR-12, MEM-22 | ✓ |
| A class says whom its instructors see: the people registered for their sessions, or members who have not completed the class. Every instructor sees and searches their students, by name and photo, and nothing else of the member roll. A class lists the personal fields its instructors may set for their students: the private photo, date of birth, emergency contact and the organization's own fields; an instructor reads and sets only those, for their students | Launch | Asked | EVT-1, POR-12, PRM-5, PRM-15, MEM-13 | ✓ |
| A program has one picture, shown for every session of it on its page and the calendar and handed to each place it is posted | Launch | Asked | EVT-1, EVT-38 | ✓ |
| The admin's list of programs shows each program's type, when each was last offered, and can be ordered by it, its next session, and, for a class, how many instructors it has, in the warning color at one or none | Launch | Asked | ADM-1, EVT-17, CERT-11 | ✓ |
| Member registration at member prices, for themselves and anyone on their family account, adults and children, paid once | Launch | WA | EVT-3 | | ✓ |
| One or several instructors recorded on each session, a class's from its instructors and an event's hosts from the whole roll, with the right to write the session's note and links, see its roster and run its check-in. A program lists links of its own, which every session of it shows before the session's | Launch | Asked | EVT-11 | ✓ |
| A fixed QR code in the confirmation of a registered person who is not a member, the session pass, which grants limited access on the day: named doors and tools, inside set times. An outside door waits for an instructor of the session unless the session is set otherwise, and a tool set to wait opens once an instructor of the session has started a tool session on it or checked the person in; a door opens only once the registration's email address is proven. A registered member is given no such code: their own badge is let through the same doors and tools, in the same times, under the same limits | Launch | Asked | EVT-33 to EVT-37 | ✓ |
| A door or a tool can be set to unlock by itself for a session, for a set time up to a limit that is a setting (8 hours to start). Whoever sets it up chooses which door or tool; a program can carry it as the default for its sessions, and a repeat takes it. The server tells the hardware when the unlock begins and ends | Launch | Asked | EVT-39 | ✓ |
| A door set to unlock for a session stays locked until its instructor first badges in at it | Future | Asked | EVT-42, `design.md` section 22.10 | |
| A person who is not a member registers and pays with a name and an email address, typed twice, with no account to make first. Registering puts them on record, with the agreements they signed, and afterwards they sign in with a link sent to their email address, with no password | Launch | Asked | EVT-4, EVT-5 | ✓ |
| A parent with no account registers a child, with themselves or alone, and is put on record as the child's guardian | Launch | Useful | EVT-4, AGE-8 | ✓ |
| A member pays for a session with a card that is not saved, at the member's price | Launch | Useful | EVT-3 | ✓ |
| A session can let each registration bring a number of guests, who take a seat each and are not named. A guest is never checked in alone: the roster shows a guest count beside a person who is checked in, which the instructor lowers where fewer came | Launch | Asked | EVT-4 | ✓ |
| Members-only programs; classes free to members. A visitor sees a members-only session on the calendar by its title, day and time, marked as for members, and nothing more | Launch | WA | EVT-2, EVT-5, EVT-12 | ✓ |
| Seat holds, and waitlists that offer a freed seat by themselves | Launch | WA | EVT-6 | ✓ |
| A waitlist offer must be confirmed in time, or it passes to the next person | Launch | Asked | EVT-31 | ✓ |
| First come, first served on a waiting list: when a person leaves a session that has one, everyone waiting is told at once and asked to sign up, and whoever signs up first has the seat, which is for those waiting alone for a set time, 30 minutes to start with, before anyone may take it. Each session says which way its list works, this one or the offer in turn, and the organization's default, a setting, is this one | Launch | Asked | EVT-31 | ✓ |
| Cancellation deadline and refund policy per session, and when registration closes, each set in hours or days before the start on the program's form, which each new session of it starts with, and on the session's behind the switch Use the program's terms. A person cancels their own registration until the session starts, and an admin at any time. Where the money cannot go back to the method that paid (cash, a check, a payment recorded by hand, or a company that refunds only whole charges), or its refund fails later, the person's own cancel still goes through and the money becomes credit on their Billing that they can spend at once | Launch | WA | EVT-7, PAY-32 | ✓ |
| A canceled session cancels and refunds every registration in full. Every registration is canceled whatever becomes of its refund: money that cannot go back stays on the registration and waits on the treasurer's list until it is refunded. A moved session tells everyone registered and keeps their seats, and whoever cannot make the new time cancels for a full refund until it starts | Launch | Asked | EVT-8, EVT-7 | ✓ |
| Requirements checked at registration, with the way forward; where a certification, age or members-only setting stops a person, Register is drawn disabled with the reason | Launch | Asked | EVT-12 | ✓ |
| Repeating sessions, and a session started from an earlier one, which is how every session is made today | Launch | WA | EVT-15 | ✓ |
| A session recurs as on a standard calendar: daily, weekly on chosen days, monthly or yearly, ending on a date, after a count or never. The day, the times and how it repeats are one form. An admin cancels, reschedules or changes this session, this and following sessions, or all sessions | Launch | Asked | EVT-15 | ✓ |
| Drop-in programs, whose sessions need no registration | Launch | WA | EVT-28 | ✓ |
| Categories, online sessions, and sessions held in an area of the hackerspace: the same record that its doors and tools belong to, so a place is entered once | Launch | WA | EVT-29, EVT-25 | ✓ |
| Two sessions in one area at the same time are warned of as a double booking, and the person scheduling may go on; an area booked for a private use, a private session of an Event program, which the public calendar shows as a block that says "Private event", with its area and times and nothing else | Launch | Asked | EVT-25, EVT-26 | ✓ |
| Posted to a Slack channel and Google Calendar by program, and to social media as prepared text for an admin to post | Launch | Asked | EVT-13, EVT-38 | ✓ |
| Calendar feeds anyone can subscribe to | Launch | Asked | EVT-14 | ✓ |
| Calendar embedded in the hackerspace's website | Launch | WA | EVT-16 | ✓ |
| Closure: cancel, refund and announce in one action, the announcement made by the announcements feature | Launch | Hand | EVT-27 | ✓ |
| A class can be taken online, in a person's own time, with no session and no instructor: an online class. MakerHome plays its lessons and records what came of each, and the class is completed when every lesson is done | Next | Asked | ONL-1, ONL-5, ONL-6 | |
| A video lesson: a YouTube video that the system knows the person watched, by the parts of it that played, so skipping to the end does not count | Next | Asked | ONL-2 | |
| A package lesson: a SCORM package, uploaded as its file, which reports that the person completed it and, where it has a quiz, whether they passed and the score. A person who leaves comes back to where they were | Next | Asked | ONL-3 | |
| Lessons are played on a web address of their own, such as `class.` beside the website's, so that a package's code runs apart from the member page and the sign-in | Next | Asked | ONL-4 | |
| A quiz lesson: a basic quiz written in MakerHome, with questions, choices and a pass mark. The server checks the answers, so the result cannot be made up in the browser | Later | Asked | ONL-7 | |
| Pricing levels: a program offers one or several, as Regular and VIP, or a class with one of three kits. Each has its own member's price, nonmember's price and materials fee, and may have a number of its own, and a level with a number has a waitlist of its own. A person registers for a session as one, and a program with one level reads as it does today | Launch | Asked | EVT-43, EVT-5 || Part: built, but for a visitor who is not signed in joining the waiting list of a sold-out level while another level still has seats, and a tax class for each level on the form that makes a program, which its page sets |
| Changing the pricing level: a person changes by themselves until a time the program sets, or the organization's setting, or not at all. A dearer level is paid before the change takes effect, and a cheaper one gives the difference back. An admin or the instructor changes it until attendance is handed in | Launch | Asked | EVT-44 | ✓ |
| A program may keep the materials fee when a person cancels after its full-refund deadline, since the supplies are bought by then. It follows the organization's setting, off to start, unless the program states its own | Launch | Asked | EVT-7 | ✓ |
| Session settings page: the defaults every program and session follows unless its own page sets otherwise (registration and cancellation deadlines, switching pricing level, the materials fee refund, reviews, the waiting list), and the settings that apply to every session (check-in, after a class, review windows, registering, the waiting list's timings, repeats) | Launch | Asked | ADM-21, EVT-7 | ✓ |
| A program lists Store items that go with it, and a person's registration, coming or past, has a Store items button that opens the Store kept to them | Launch | Asked | EVT-45, SVC-13 | ✓ |
| A session held in one area or several, named on the session with the part of the session it is held in each, and an area is held, and checked for a double booking, only for its own part | Launch | Asked | EVT-25 | ✓ |
| A registered person messages the session's instructors from their registration, and the system keeps the conversation. Each instructor gets it on the channels they chose, answers from the roster or by replying in Slack, and neither is given the other's address. The teacher card shows each person's messages as a badge, filled while one is unread to the instructor, and how many are unread in its summary, one tap from the thread | Launch | Asked | EVT-46, POR-12 | ✓ |

### Check-in, completion and no-shows
Built: 18 of 18.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Teacher card on the instructor's phone, in the installed portal, reached by Roster in the Utilities card of the member's home, which asks which of their sessions: the instructor takes the roster by scanning each attendee's code, which is their ticket to the session. A member shows their badge, and a nonmember the pass from their confirmation, on their phone or printed on paper. The card reads where the session stands, before the day, at the door, in progress, ended or submitted, and orders its roster and chooses each button by it; Scan, the stage's one main act and Walk-in stand in a bar at the foot of the phone, and everything else about the session is behind Class options | Launch | Asked | POR-12, EVT-9, EVT-33 | ✓ |
| The teacher card answers every scan: checked in, already checked in, for another session or day, canceled, not registered, or not known | Launch | Useful | POR-12 | ✓ |
| A check-in tablet at the room: hardware that an instructor points at their own session and leaves at the door. It shows no roster. Not pointed, it lets a person who scans a badge or a pass sign what its place requires. Its screens are pages of the reference frontend | Launch | Asked | ADM-7, HW-11, EVT-9 | ✓ |
| Web page roster check-in | Launch | Asked | EVT-9 | ✓ |
| The instructor marks who completed the session of a class | Launch | Asked | EVT-10 | ✓ |
| The instructor marks a person on the roster as a no-show, as late or as having left early | Launch | Asked | EVT-9, POR-12 | ✓ |
| A walk-in: the instructor lets a person in at the door, at any time, whatever would stop them registering themselves. The card shows a code for one person and the people they register with them. The person scans it, registers and pays on their own phone, and is on the roster once the seat is paid, so nobody is checked in unpaid and nothing is owed | Launch | Asked | EVT-40, EVT-11, POR-12 | ✓ |
| A guided tour of a page that has many controls: the page dims, each control is lit in turn and a short text says what it does. First on the teacher card, on the practice session: it stands out until they have done it, and is then dimmed at the foot of the list to do again. The first time a person opens an admin list that has the bar, a tour of the bar starts, once for all such lists | Launch | Asked | POR-21, POR-12, ADM-1, API-27, EVT-48 | ✓ |
| A practice session for every instructor, served by the server: made-up people covering every case of the teacher card, always in their list of sessions. It reads and answers as a real session of a class, so the card draws it as any session, and nothing pressed on it is saved, charged, sent or recorded. Start over begins it again | Launch | Asked | EVT-48, POR-12, POR-21 | ✓ |
| Attendance chased until handed in | Launch | Hand | EVT-24 | ✓ |
| The no-show policy carried out: a first no-show brings a warning that the person must acknowledge, and each repeat a block from registering for a set time, longer with each repeat. An admin ends a block, with a reason, before registering the person. A blocked person who registers without signing in is refused on the page, in words that give no reason, and an email to their address says that they cannot register for sessions and until when. No fee is raised, so nothing is owed | Launch | Asked | EVT-21, EVT-4 | ✓ |
| Appeals: a person, or their guardian, asks once, while the no-show counts and until the last day a setting gives, from the portal or the notice's link, that a no-show or the block that followed it be lifted. A waiting appeal lifts nothing. No money moves | Launch | Hand | EVT-22 | ✓ |
| Start and stop times recorded for each instructor of a session of a class. Nothing bounds the recorded times: the treasurer's review of each earning is the check | Launch | Asked | INS-2, INS-5 | ✓ |
| A pay arrangement on each session of a class: none, a set amount, by the hour, by the head, or a share of the fees | Launch | Asked | INS-3 | ✓ |
| Earnings worked out when attendance is handed in, each showing the facts behind it | Launch | Asked | INS-4 | ✓ |
| The treasurer approves, records payments, and reports what is owed, what was paid and each year's totals | Launch | Asked | INS-5, INS-6, INS-8 | ✓ |
| Instructors see what they taught, earned and were paid | Launch | Asked | INS-7 | ✓ |
| A class may ask its attendees for a review, following the organization's setting unless it states its own: when attendance is handed in, each person who came is sent the organization's questions by their chosen channels, and admins read the figures and the comments as reports. With the review the person adds up to five pictures they took at the session; admins and the class's instructors see them, and the class's page shows those an admin approved | Launch | Asked | EVT-47 | ✓ |
| A tip for the instructor on a person's review of a session, passed on to the instructor | Future | Asked | D274, `design.md` section 22.7 | |
| An instructor marks a person who came as Did not complete, with a note for whoever teaches them next. They are granted no certification | Launch | Asked | EVT-10 | ✓ |

### Session requests and teachers
Built: 8 of 9.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Ask for a session of a class; suggest a new class | Launch | Asked | EVT-17 | ✓ |
| Requesters told first when a session is scheduled | Launch | Asked | EVT-17 | ✓ |
| A suggestion names its area: the area's stewards are told of it with the events role and put it under a program or close it, and the stewards write to the member about it with Message the steward | Launch | Asked | EVT-17, PRM-5 | ✓ |
| Needs-a-teacher board; the class's active instructors told, and nobody else | Launch | Asked | EVT-18, CERT-11 | ✓ |
| Offer to teach from the portal or from Slack: the Teaching page's one button, "Interested in teaching a class", lists what needs a teacher first, and an instructor certified to teach it offers there, giving dates for a class; their open offers stand under Classes you teach with Withdraw | Launch | Asked | EVT-18, SLK-8, POR-12 | ✓ |
| The Teaching page tells everyone who teaches nothing what teaching is, in site text an admin writes in the documents' editor: that the hackerspace always wants instructors, how it works, what instructors are paid and how to volunteer. One button, "Interested in teaching a class", opens a dropdown of every class, first under Needs a teacher the classes with one active instructor or none, a setting, and the coming sessions with no instructor, then all the others, and a member applies for any of them, which makes an instructor application; the admins who manage events evaluate them and certify them to teach the class, or decline. Who can teach a class is whoever is certified to teach it, its active instructors are chosen from them, and a person newly certified is active at once. The member's side lists no classes that need teachers | Launch | Asked | EVT-41, POR-12, CERT-11 | ✓ |
| Demand board: one list by program, with the people interested and the days and times that suit them, expiring certifications, waitlists and offers to teach. The people interested open from the program's row, and a session is scheduled from it | Launch | Asked | EVT-20 | ✓ |
| Programs whose sessions regularly start with people still waiting are flagged as Unmet demand | Launch | Asked | REP-10 | ✓ |
| Propose a brand-new class to teach | Next | Hand | EVT-19 | |

### Member portal
Built: 24 of 28.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Fully responsive | Launch | Asked | POR-1 | ✓ |
| Installs on a phone like an app, named and iconed from the organization's settings; a page dragged down from its top refreshes, as in an app | Launch | Asked | POR-2 | ✓ |
| Opens with no network as the badge, saying the phone is offline; one long press from the home screen | Launch | Asked | POR-3, POR-4 | ✓ |
| The badge's screen shows the code to scan, on a white panel, and says nothing of membership or status. It asks the phone to keep its screen awake. The badge is opened from a button in the header at a phone's width, and from a tile on the home | Launch | Asked | POR-4 | ✓ |
| The home has no membership card, the membership being on Billing; a warning at its top stands only while the person may become a member, join again or keep a canceled membership, or is suspended | Launch | Asked | POR-19 | ✓ |
| A Utilities card on the member's home holds the tools a person works with: Orientation, which opens onboarding, and Roster, which opens the teacher card, asking which of their sessions where they teach more than one today; neither is in the menu | Launch | Asked | POR-22 | ✓ |
| On a phone, the portal offers once to be added to the home screen, Install or Not now; on an iPhone the two taps instead; never again once answered or installed | Launch | Asked | POR-23 | ✓ |
| Managing enrolled phones; a phone that sets itself up again replaces its own earlier enrollment, with no new-phone notice | Launch | Safe | POR-5, ACC-26 | ✓ |
| Sign-in and security, on the portal's own pages: seeing where they are signed in and ending any one or all, changing a password or the sign-in address, turning a second factor on or off | Launch | Safe | POR-16, SEC-21 | ✓ |
| Membership, services, invoices, each saying when and how it was paid. Each invoice opens a page of its own under Billing | Launch | WA | POR-6 | ✓ |
| Sessions, registrations, session requests. The Classes page is the catalog, drawn as the visitor's: the classes grouped by category A to Z, with a view of those coming up and a chip for each category, with Suggest a class and one link to the Teaching page | Launch | WA | POR-8, EVT-17 | ✓ |
| What a person teaches is the Teaching page, a menu entry after Classes: for an instructor the sessions they teach, then the classes they teach with their open offers, their applications and their pay; for everyone else what teaching here is, the one button to apply and their applications | Launch | Asked | POR-8, POR-12 | ✓ |
| A visitor reads Classes too, a public page beside the calendar: every class the hackerspace teaches, grouped by category A to Z, each with its picture, who can come, its next session or that none is scheduled, and both prices. A class for members shows the same, marked Members, with its member's price for members. A view keeps the classes with a session coming, a search finds one by name, and a chip keeps one group. A class opens a page of its own, with its coming sessions and a way to request a date; a class for members opens so too, offering Sign in where a member would register or ask. The classes looking for an instructor stand in a fold at the end, with Interested in teaching. Anyone signed in, a member or not, sees their own Classes page with everything on it | Launch | Asked | POR-8, EVT-17, EVT-41 | ✓ |
| Readable addresses on every page: lowercase words with hyphens, ids of eight characters, a program's and a session's address carrying the words of its title after the id, one address for a public page, a result drawn on its form's page, and for search engines a canonical link, a description, Event markup, a robots file and a sitemap | Launch | Asked | POR-24 | ✓ |
| Profile, agreements, notification choices, in groups with one switch and the ways to send for each. One email, with an optional separate address for messages. A profile photo is chosen from a file or taken with the device's camera, a phone's or a webcam. A person opens and reads each agreement they signed, from their profile: the text of the version they signed, and when. The profile shows the certifications the member holds and when each ends | Launch | Asked | POR-9, MEM-13 | ✓ |
| A person who gave no photo is shown by their Gravatar, which the server looks up by a hash of their email address and serves itself. On by default: a person switches it off for themselves, and the organization for everyone | Launch | Asked | MEM-13 | ✓ |
| Two photos of a person: the private photo, which the organization takes in person, which the person cannot delete and which only the person, admins and the instructors who see the person through a class see, and one the person gives and may remove, which members see. On the admin pages a person's photo stands beside their name wherever the name stands as the person, in a row, a fact or a card head | Launch | Asked | MEM-13 | ✓ |
| The roster shows each person's photo to the instructor, and a session's page shows its instructors' photos to a person signing up | Launch | Asked | POR-12, EVT-11 | ✓ |
| An instructor schedules a session of a class they teach, from the member's side of the site | Launch | Asked | EVT-11, POR-12 | ✓ |
| An instructor moves or cancels a session they teach themselves while nobody is signed up for it. Once somebody is, they ask, and an events admin approves or declines the request | Launch | Asked | EVT-11, QUE-3 | ✓ |
| A person who is not signed in and opens something that is for members sees the two sides of the registration panel: the reasons to join on the left, and the sign-in on the right | Launch | Asked | POR-18, question 99 | ✓ |
| Members-only documents and files | Launch | WA | POR-15, CNT-1 to CNT-6 | Part: the documents for members, with an audience of certification holders, and the admin's screens; and an audience of the people registered for a session of a class; no migration of the old pages (CNT-6) |
| Documents: a page, an agreement, a procedure and a handout are one thing, kept in versions, each saying who may read it, where it is shown, and whether it must be accepted and what for. A program and a certification carry documents: some a person keeps and finds again with their certifications, and some they must agree to before coming to a session of the program, which a program's page shows once, marked Must be signed. A document can be just a link. A document that is a PDF downloads straight from its link in every list. An instructor adds links to a session they teach, for the people registered; a program's documents are the admins' alone. A document's text is Markdown, written in an editor that shows it as it will read, with a switch to the source | Launch | Asked | CNT-7 | ✓ |
| Accessible, to the WCAG 2.1 AA standard | Launch | Safe | POR-11 | Part: an automated check in the browser tests; no review by a person |
| A signed-in person chooses the website's theme: Light, Dark, or Auto, which follows their device. Dark by default. The choice follows them wherever they sign in. Pages for nobody signed in, the server's own included, are light and offer no theme control | Launch | Asked | `design.md` section 5.4 | ✓ |
| The organization's logo, uploaded on the Settings page and shown beside the organization's name in every page's header, and on the sign-in pages | Launch | Asked | OPS-9 | ✓ |
| A link to the source code on every page of the website, the public pages and the admin screens included. The address it leads to is a setting | Launch | Asked | POR-17, D181 | ✓ |
| Tool board: free, in use, out of service | Next | Useful | POR-10 | |
| Notification list and push notifications | Next | Useful | POR-13 | |
| A Store in the portal laid out as a shop, each item with its picture, its name and its price and a page of its own, paid once or recurring, and a list named Recurring with the membership that shows every recurring item a person has: a storage tote, a monthly donation | Launch | Asked | POR-20, D307 | ✓ |

### Notifications, mailing lists and broadcasts
Built: 16 of 16.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A messaging interface with a plugin for each service that carries messages: Amazon SES first, for email, and Twilio first, for texts | Launch | Asked | MSG-1, MSG-9 | ✓ |
| One catalogue of notifications, with editable wording in a long version and a short version, each notification on or off for the organization, with the standard list bar | Launch | Asked | NTF-1, MSG-2 | ✓ |
| Per-person channel choices | Launch | Asked | NTF-3 | ✓ |
| Multi-step sequences that stop when the reason goes away | Launch | Asked | NTF-4 | ✓ |
| Fallback to another channel; unreachable people flagged | Launch | Asked | NTF-6 | ✓ |
| Security notices sent on every channel a person has: a phone enrolled, a card changed, a sign-in address changed, a second factor reset, a temporary password set by an admin | Launch | Safe | NTF-9 | ✓ |
| Payment notices sent on every channel a person has, whatever they chose: a payment that failed, a saved card expired or about to expire, a dispute | Launch | Asked | NTF-9, PAY-20, PAY-23 | ✓ |
| Mailing lists that follow the roll by themselves | Launch | WA | MSG-3 | ✓ |
| Subscribed lists with confirmed opt-in | Launch | WA | MSG-3 | ✓ |
| Broadcasts: preview, test, schedule, results | Launch | Asked | MSG-4 | ✓ |
| Announcements: an announcement runs from a required start to a required end and shows on the website to Everyone or to Signed in only; whoever posts it ticks where else it goes, email, text and each messaging plugin's destinations one by one, posted once at the start or pinned until the end, Slack keeping a pin in the channel's description, where several current announcements are appended after what the description held; no level or type | Launch | Asked | MSG-12 | ✓ |
| One-click unsubscribe and consent records | Launch | Safe | MSG-5 | ✓ |
| Bounce and complaint handling | Launch | Safe | MSG-6 | ✓ |
| Text messages for the urgent few: a payment problem, a waitlist place to confirm, a closure. A text goes only to a confirmed number of a person who agreed to texts | Launch | Asked | MSG-9 | ✓ |
| A broadcast sent by text to the people who agreed to texts | Launch | Asked | MSG-4, MSG-9 | ✓ |
| A phone number is confirmed by a code sent to it by text and typed back, before any other text goes to it | Launch | Asked | MSG-9 | ✓ |

### Slack
Slack is one of the message channels, beside email and text, not a separate type of integration (`design.md` section 14.4). It has a table of its own here only so its features are easy to find.

Built: 8 of 9.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A member's Slack account found automatically, from the id brought across from Wild Apricot or by their email address, with nothing for the member to do | Launch | Asked | SLK-2, MIG-2 | ✓ |
| Invited to Slack at joining | Launch | Hand | SLK-3 | ✓ |
| The members' Slack channel is a directory sync, adding and removing people automatically; a settings screen adds, changes and stops directory syncs | Launch | Asked | SLK-4 | ✓ |
| A Slack channel for everyone who completed a class, named in the class's settings | Launch | Asked | SLK-12 | ✓ |
| Notifications addressed to a channel | Launch | Asked | SLK-5 | ✓ |
| Admin alerts and task list summaries | Launch | Asked | SLK-6 | ✓ |
| Personal notifications by direct message | Launch | Asked | SLK-7 | ✓ |
| Links on posts that open the right page, where the person signs in and acts: offer to teach, mark contacted | Launch | Asked | SLK-8 | ✓ |
| Commands typed in Slack: my status, what can I use, coming sessions | Later | Useful | SLK-8 | |

### Admin screens, task lists and reports
Built: 31 of 31.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| Lists with search, filters, saved views | Launch | WA | ADM-1 | ✓ |
| A list has one bar. It shows its most used filters from the start, not set, and nothing set in it, a filter, the search or the order, is sent until its one Apply. The Views menu holds the built-in views, then a person's own and the shared views, with Share or Unshare and Delete on a row of the person's own, and Save view and Save as new view at its foot. Whoever may open a list keeps views of it: their own to change, and other people's shared ones to read. Stepping from one record to the next keeps the view and the filters, and Back, Previous and Next stand together as the one way back | Launch | Asked | ADM-1, REP-3 | ✓ |
| Every list pages forward and back, and says how many records it holds, beside its paging links, also when they fit on one page. A count stops at 10,000 and then says "10,000+" | Launch | Asked | ADM-1, API-5 | ✓ |
| One search box across the system: it finds people, programs, sessions, certifications, invoices, pages and the rest, with the results under a heading for each type. A name finds the person, and an invoice or a payment is found by an identifier alone | Launch | Asked | ADM-13, ADM-14 | ✓ |
| A Developer section, last and grey in the admin's menu: API documentation, Plugin interfaces, API keys, Apps, Webhooks, the person's own personal access tokens, and Frontend components, the reference frontend's component pages. The account menu holds the same section closed until pressed, with only API documentation, Plugin interfaces, the personal access tokens and Frontend components | Launch | Asked | ADM-20 | ✓ |
| The admin's menu in alphabetical order, groups and entries alike, with the entries a group marks first in a subtly different colour: Programs and Sessions in Programs | Launch | Asked | ADM-22 | ✓ |
| A Search page for admins: whether search is working, how many records of each type there are and how many its copy holds, and a rebuild of the copy | Launch | Useful | ADM-15 | ✓ |
| A System status page for admins: which database changes are applied, and when, and which wait, each slow step that runs afterwards with its state, its error and when it last ran, and whether the database is up to date with the code. A step that failed is scheduled again from the page. Applying a change stays a command on the server | Launch | Asked | ADM-17 | ✓ |
| The person page: one page under one head, which carries the person's photo, email and phone with Message among its buttons, over tabs Overview, Billing, Access, Events, Messages, Details, Account and Activity, everything on it when it opens. Billing leads with their balance, with Pay out credit and Create an invoice, and holds their recovery cases and credit paid out. The person's details are open on it and saved by its Save, with a Notes box that admins who hold its permission read and write and the person never sees. Every other card is changed by a form opened from its head. New person is one column of headed groups, each field as wide as what goes in it, and Create opens the person's page, whose Overview leads with a Getting started card while a membership, the agreements, a sign-in or the orientation is still to do | Launch | WA | ADM-2 | ✓ |
| An admin writes to one person from the Messages section of their page, on the channels the person chose, sent as the admin by name or as the organization's general sender, a setting; the message is kept on the page with who wrote it and the sender shown, and every message is delivered as written | Launch | Asked | ADM-2, MSG-8 | ✓ |
| Every message sent, emails included, in one list under Communications and on a person's page, each as it was sent, filtered by source (system, instructor, student, member, admin, broadcast), channel, status and days; a message opens with its text, and a registration's message with its whole conversation | Launch | Asked | MSG-8, ADM-2, EVT-46 | ✓ |
| A record's page is one page under a head that stays in view, with Back, Previous, Next and the place in the list. The record is edited there: its fields are open and ready to change, with Save and Discard and a question before changes are left unsaved, and there is no separate Edit. What the page shows stands in sections the head links to, everything on it when it opens, so a search of the page finds it. A form opens over a page only where it has five fields or fewer. Tabs stand only between separate lists | Launch | Asked | `design.md` section 5.4 | ✓ |
| Admin roles hold permissions one by one. A screen shows a row for each of the API's groups, with view, create, edit and delete following the API's paths and methods, and after them a tick for each named act of the row, as Publish, Cancel and Message on Events. Making a record is a create, money included, as correcting an invoice makes an invoice adjustment. The single permissions stand under a row for finer control. A short explanation shows only where a name alone would mislead, behind a small information mark. What the system decides by itself, for a person's own record or an instructor's own session, is on no row and is listed in one closed section, Advanced. Every screen that shows or sets permissions draws them the same way | Launch | Asked | PRM-1, PRM-3, ADM-3 | ✓ |
| Roles limited to one area, program or list, or given for a time | Launch | Asked | PRM-5, PRM-6 | ✓ |
| Only a system admin gives, changes or ends a role | Launch | Asked | PRM-7 | ✓ |
| Of the starting roles, only the treasurer's creates or changes a membership plan, its price included | Launch | Asked | PRM-3 | ✓ |
| Every starting admin role sees a person's private details. Only the System admin, the board and membership edit them: contact details, legal name, sign-in address and guardians. The date of birth and the private photo, which onboarding sets, are each a permission of its own, so whoever onboards sets them, the employee included, without editing anything else of the person | Launch | Asked | PRM-3 | ✓ |
| The System admin always has all. A person who holds the global admin permission passes every permission check, money included, and a role that carries that permission lists beside it only the two marks of a frontend's key | Launch | Asked | PRM-3 | ✓ |
| Who may do what, and which role or certification gives it | Launch | Useful | PRM-8 | ✓ |
| A permission held through a certification: a certification carries permissions as a role does, everywhere, within its area or within its class, and never the global admin permission. What it carries ends when it stops counting, and asks for the second factor as a role's permissions do. Only a system admin sets what it carries. It is granted only by a person who holds what it carries through a role, never to themselves, and its holders cannot pass it on. Within its class, what it carries about a person reaches the class's students, and the hackerspace's orientation class's carries the steps of onboarding this way | Launch | Asked | PRM-1, PRM-3, PRM-5, PRM-7, CERT-2, CERT-4 | ✓ |
| A role that needs a certification counts only while the certification does. A role that carries the global admin permission keeps working past a lapse, and the board and the other system admins are told | Launch | Asked | PRM-7, CERT-8 | ✓ |
| Age bands set on the same permission screen, as limits no role lifts. Who changes a date of birth, a legal name and a private photo is decided in code, and no permission reaches past it. One permission, viewing people, shows all of a person's private details, the date of birth and the private photo included. A person whose record holds no date of birth adds their own once, on their profile | Launch | Asked | PRM-9, PRM-10 | ✓ |
| Task lists per role that empty by fact, drawn as a table with an assignee; the two that cannot, system faults and security events, are resolved by a person or leave by age | Launch | Asked | QUE-1 to QUE-3 | ✓ |
| A role's home in four bands: shortcuts, cards under "Needs Attention" only while something waits, the numbers, and What's new, the last thirty days' changes read from the commits marked as news | Launch | Asked | QUE-1 | ✓ |
| Reports with written definitions | Launch | Asked | REP-1 | ✓ |
| Any report for any past date | Launch | Asked | REP-2 | ✓ |
| The report catalogue, board summary first | Launch | Asked | REP-4 | ✓ |
| Reports sent on a schedule, by email or to a Slack channel | Launch | Asked | REP-5, SLK-10 | ✓ |
| Reports through the API | Launch | Asked | REP-6 | ✓ |
| A very small blue Feedback button at the bottom right of every page for a signed-in person, which a setting turns off or on: a bug, a feature request or a message, with an optional screenshot or screen recording and the page's errors. Admins read, play and close the reports on a Feedback page, and new ones wait on a task list | Launch | Asked | ADM-19, QUE-3 | ✓ |
| The entrance station: a check-in tablet at the entrance where a person scans a badge or a session pass and signs what the building requires | Launch | Asked | ADM-8, HW-12 | ✓ |

### Sign-in for other services

Not built now. At launch people sign in to the member system only, and the wiki and other services keep their own sign-ins. The three ways this could be built are listed in `design.md` section 5.6. The base for the first is in place, because MakerHome's own sign-in already uses the standard protocol and the library that way would build on (API-15). Nothing is connected, and the rest is not chosen.

Built: 1 of 1.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| The member system is the sign-in for the hackerspace's other services, such as the wiki and its Google accounts | Future | Asked | SSO-1, question 48 | |
| OpenID Connect, so a connected service is set up by configuration | Future | Asked | SSO-1, SSO-2 | |
| A connected service can learn status, roles and certifications, where granted | Future | Asked | SSO-3 | |
| A lapsed membership closes members-only parts of other services | Future | WA | SSO-4 | |
| A person sees and ends their sign-ins to connected services | Future | Safe | SSO-5 | |
| Accounts that already exist in a connected service tied to the right person at first sign-in | Future | Safe | SSO-11 | |
| Built on an established library and run against the public conformance tests | Future | Safe | SSO-10 | |
| Signing in to the member system with a Google or other outside account | Out | | D37 | |
| Other sign-on standards | Future | Useful | SSO-8 | |
| Prepared at launch: one stable id for each person, one part that signs people in, one place that checks a token, and a sign-in that already follows the standard protocol | Launch | Asked | SSO-12 to SSO-20, API-15 | ✓ |

### Security
Built: 24 of 34.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A permission and a rate limit on every operation | Launch | Asked | SEC-1, SEC-7 | ✓ |
| The server inside the building, with the website and the API open to the internet from the first day | Launch | Asked | OPS-1, SEC-37 | Part: the install is written; no real host runs it yet |
| The public comes in through Cloudflare, which filters bad traffic and bots, by a tunnel that the server opens outward and by no other route; the system's own protections are complete with no front at all | Launch | Asked | SEC-52 to SEC-58 | Part: the tunnel is in the install; no real host stands behind it yet |
| Two domain names: one for the whole frontend (the public pages, the portal and the admin screens), and one for the back end (the API and the server's own sign-in pages) | Launch | Asked | SEC-19 | ✓ |
| Where a request comes from grants nothing: the same sign-in, permission and second factor inside the building and outside. The one limit by place: any API key can be set with the networks that may use it, the building's network, ranges of its own, or both; a key with none set is used from anywhere | Launch | Asked | SEC-44, SEC-60, API-22 | ✓ |
| Signing in with an email address and a password or an emailed link, on the website's own pages, which pass what is typed to the server to check; any other website or app sends the person to the server's own sign-in page and never sees the password | Launch | Asked | API-13, API-14, SEC-20, D199 | ✓ |
| A password is at least 8 characters, and a page that asks for a new one suggests 15 or more | Launch | Asked | SEC-20 | ✓ |
| An admin gives a person a temporary password, made by the server and shown once, and the person sets a new one the first time they sign in with it. It lasts a week by default, asks the person's second factor where they have one, signs them out everywhere, is never set for a system admin, and tells the person | Launch | Asked | SEC-69 | ✓ |
| A website or an app receives a person's sign-in by OAuth 2, the standard protocol for it, from an established library and not home-made | Launch | Asked | API-14, API-15 | ✓ |
| The API safe on the internet: it protects itself, with limits on size and cost | Launch | Asked | APP-1 to APP-3, SEC-47, SEC-48 | ✓ |
| A personal token a member makes for their own scripts: it does everything the member may do, the permissions of their roles and certifications and money included, and stands for proving again who they are and, while they have one set up, for the second factor. It is closed only to changing how they sign in and to making a token or a key, and can be revoked at any time. Making one asks the member to prove again who they are | Launch | Asked | APP-6, API-18, PRM-14 | ✓ |
| A member names each personal token and may narrow it as they make it: everything they can do, the first choice, or for each area no access, read, or read and change, with or without their admin work. A token never does more than its member can do at that call, and the choice is never changed afterwards, so a simple script holds only what it needs and a leaked token gives away no more | Launch | Asked | API-18, API-24, APP-6 | ✓ |
| The admin's page of apps and keys also lists every personal token: whose it is, its name, what it may do, when it was made, when it ends and when it last called, with Revoke | Launch | Asked | API-18, API-22 | ✓ |
| An admin who holds the permission lists any person's personal tokens and sign-in sessions, never a secret, and revokes or ends each, each act in the audit trail. The system revokes no token by itself, and nothing about what a token can do changes | Launch | Asked | API-18, SEC-61, MEM-21 | ✓ |
| Limits by source and by target | Launch | Asked | SEC-7 | ✓ |
| Members reach only their own records, and another person's only through a relationship on record, tested per operation. Every person signed in sees the name of anyone named on what they reach | Launch | Asked | SEC-10, MEM-13 | ✓ |
| Card-testing defenses: an automatic pause of public checkout past a threshold of declines | Launch | Safe | SEC-12 | ✓ |
| Challenge on every public sign-in and checkout form | Launch | Safe | SEC-15 | ✓ |
| A second factor for everyone who holds a permission through a role or a certification, and for a member who turns one on: a code from an authenticator app, or a passkey or security key. A system admin resets a lost one | Launch | Safe | SEC-2, SEC-61 | ✓ |
| Sensitive actions ask a person to prove again who they are, which is a reauthentication, in one dialog: changing a saved card, a refund, a change of role, an export and the like. A reauthentication given lasts a little while, so a person who does several such things in a row is asked once. An action that changes how the person signs in, such as a new password or sign-in address, asks each time. Each action is then done at once and recorded, and the board is told afterwards of the five with the most at stake. The asking is switched off for now, by one setting of the install | Launch | Asked | SEC-59 | ✓ |
| Single-purpose links in messages | Launch | Safe | SEC-32 | ✓ |
| Full audit of every change, which nobody can alter | Launch | Asked | AUD-1, AUD-3 to AUD-9 | ✓ |
| Detailed logs, tied together by one id for each request | Launch | Asked | LOG-1 to LOG-6 | ✓ |
| All secrets from environment variables; none in code or the repository | Launch | Asked | SEC-4 | ✓ |
| Deletion of a person's details on request. Deleting a person's data never deletes a liability waiver they signed | Launch | Safe | SEC-5, AGR-2 | |
| One-step emergency actions, written down in one place for the admin who has to act | Launch | Safe | SEC-29 | ✓ |
| A written threat review, signed off before real people's data is imported and brought up to date before each later phase | Launch | Safe | MIG-30, SEC-30 | Part: written; not signed off |
| Independent security test before taking money | Launch | Safe | SEC-30 | |
| The server protected where it stands: a locked enclosure, an encrypted disk, and copies of its keys held off the premises by roles, never by one person | Launch | Safe | OPS-29, OPS-30 | Part: backups have a key of their own; the rest is for the host, and none exists yet |
| MakerHome makes its own backups: every night, encrypted, and sent to a folder set in settings. Getting a copy off the premises is left to how that folder is set up. A command tests that a backup can be restored, and a screen shows the last good backup and the last tested restore. The files kept in MakerHome go with each backup | Launch | Asked | OPS-3, OPS-34 to OPS-36 | ✓ |
| The first system admin is made from the command line on the server, and the first client, the website, is registered there. The command line is also the way back in when no system admin can sign in | Launch | Safe | OPS-31, API-14 | ✓ |
| Each outside account the system stands on is owned by a role, has a second factor, and can be entered by at least two people | Launch | Safe | OPS-32 | |
| Signing in with a passkey: a Sign in with a passkey button first on the sign-in page, and the person types nothing | Launch | Asked | SEC-70 | ✓ |

### The integration platform
Built: 16 of 16.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A PHP interface per capability | Launch | Asked | INT-1 | ✓ |
| Plugins as drop-in directories with a manifest | Launch | Asked | INT-2 | ✓ |
| A plugin is on or off, and one that something still depends on is not switched off | Launch | Asked | INT-15 | ✓ |
| The specification of the server's plugin interfaces, what each supports, read from the code by one public operation and shown on the Developer group's page Plugin interfaces, so that someone can write a plugin from it | Launch | Asked | INT-19 | |
| Dependency injection | Launch | Asked | INT-3 | ✓ |
| Conformance suite and fake for each interface | Launch | Useful | INT-5 | ✓ |
| Hooks through an outbox | Launch | Asked | INT-7 | ✓ |
| Signed outgoing webhooks with a delivery log | Launch | Asked | INT-8 | ✓ |
| Rules: extra say in access, price and tax decisions | Launch | Asked | INT-10 | ✓ |
| Published API documentation: the server serves the contract and a plain page of it, and the admin's screens show it in a viewer. A page with the viewer open without a sign-in comes later | Launch | Asked | API-9 | ✓ |
| Many different clients can connect, and the website is only the first-party example. The description of the API that they build against is written from what the code declares, with nothing guessed. The API follows Google's API design guide. An act that no standard method says is a custom method, a POST whose path ends in its verb | Launch | Asked | API-1, D169 | ✓ |
| A check stops any change that would break a client already built on that description | Launch | Asked | API-2 | ✓ |
| A save made from an older version of a record is refused by the API, so two people on one form never silently undo each other's change. Every record carries a version tag, and a change sends back the tag it was drawn from | Launch | Asked | API-26, D314 | ✓ |
| Two writes made at the same moment never block each other for good: a write the database ends for it is run again by the server, so the person sees it done and not an error | Launch | Asked | API-28 | ✓ |
| App data: an app keeps what it needs to remember about a person, as one JSON object for that app and that person, which the server stores and never reads into. The first use is the website remembering that a person took a guided tour. It is shown on no profile and no admin screen | Launch | Asked | API-27, POR-21 | ✓ |
| Every integration key, a hardware's included, shows when it last called, and going quiet is announced | Launch | Safe | INT-14, ACC-10 | ✓ |
| An integration key does whatever its permissions allow, money included, never more than its maker holds when it is made, with an end date or none, keeps what it was given when its maker leaves, and stands for proving again who it is; it is closed only to making a token or a key. Where an act records who did it, it records the key. A key given the permission registers people for a session, and the registration shows the key as who registered it | Launch | Asked | API-22, PRM-12, PRM-14, EVT-3 | ✓ |

### Leaving Wild Apricot
Built: 21 of 30.

| Feature | When | Why | Requirement | Built |
|---|---|---|---|---|
| A repeatable import with a comparison against Wild Apricot, Wild Apricot's refunds brought marked as its word | Launch | Asked | MIG-2, MIG-3 | ✓ |
| The import matches a person by their email address, and the name and the date of birth need not agree | Launch | Asked | MIG-3 | ✓ |
| A member Wild Apricot holds as having signed the waiver or the member agreement comes across having signed it here, on the day they joined, of the version in force that day. Which agreement each Wild Apricot field stands for is a setting, and a person who signed here already is left as they are | Launch | Asked | MIG-2, AGR-2 | ✓ |
| The import brings the fields the hackerspace keeps on each Wild Apricot contact for its other systems: access card numbers, the Slack account id, and a legacy subscriber's PayPal address and subscription id. A new card number there replaces the card the import brought before, and a card an admin assigned or changed by hand is never touched | Launch | Asked | MIG-2 | ✓ |
| The copy of Wild Apricot's data grows with the phases: people, households, plans and memberships after the first, and each other type of record once its phase has built it | Launch | Asked | MIG-6 | ✓ |
| The mirror keeps itself current: every few minutes an incremental run brings what changed at Wild Apricot since the last run, and every few days a full run reads everything again and compares, each paced to Wild Apricot's limit on requests a minute. Both intervals are settings, and the schedule runs for every import source that is on | Launch | Asked | MIG-6, MIG-3, MIG-29 | ✓ |
| The import sets up what it needs from Wild Apricot on a fresh install: a plan for each membership level that has none here, not offered to the public until an admin says so; a certification for each member group that has none; and the one chat transport in use for the Slack ids, where no setting names one. A hand-drawn map still wins, and each thing made is a line of the run and a notice to the Membership role | Launch | Asked | MIG-2, CERT-12, SLK-2 | ✓ |
| Every event at Wild Apricot comes across as a session of a program here: the import makes the program from the event's title, description, prices, seats and tags where none exists, of type Class or Event, makes its hosts the session's instructors, ties a class to the certification whose name is the same words, and leaves what it cannot tie for an admin. Which tags and titles mark an event, which certification a title grants and which category an untagged event gets are settings of the source | Launch | Asked | MIG-2, MIG-6, CERT-11 | ✓ |
| A person comes across as a member only while Wild Apricot has their membership switched on. Past terms are rebuilt from paid membership invoices, and from PayPal's record for a legacy subscriber, each marked so; the first day joined is kept as Wild Apricot's word | Launch | Asked | MIG-2, MEM-17 | ✓ |
| A read-only inventory of what is in the Wild Apricot account. It has been run, and what it found is in `design.md` section 16.2 | First | Asked | MIG-21 | ✓ |
| The checklist of everything Wild Apricot does, each row decided | First | Useful | MIG-1 | ✓ |
| An import announces nothing, and the one thing a run tells anybody is the notice of a move to the people registered here for a session it moves | Launch | Safe | MIG-22 | ✓ |
| Imported history is kept and never acted on | Launch | Safe | MIG-23 | ✓ |
| Existing members are not treated as new on the first day | Launch | Safe | MIG-24 | ✓ |
| One system in charge of each type of record while both run | Launch | Safe | MIG-25 | ✓ |
| Storage moved by a count of the racks, with one biller per unit | Launch | Hand | MIG-28 | ✓ |
| Every door rehearsed before it changes over | Launch | Safe | MIG-32 | |
| Members told, and admins shown, before each stage | Launch | Safe | MIG-31 | |
| A written result accepted by two people at the end of each stage | Launch | Safe | MIG-20 | |
| Opt-outs and consent to texts brought across before the first broadcast | Launch | Safe | MSG-11 | |
| Each member gives a card again, once: they save it themselves, signed in, in the portal, and the hackerspace asks them in person. Nobody is sent a request to save a card | Launch | Asked | MIG-5, PAY-9 | ✓ |
| A payment that Wild Apricot took is refunded from MakerHome, through AffiniPay, once one such refund is proven | Launch | Asked | PAY-10, MIG-11, D276 | Part: built; no such refund has been proven at AffiniPay yet |
| One biller per membership, so nobody is charged twice | Launch | Safe | MIG-14 | ✓ |
| Shadow billing compared with Wild Apricot before any switch | Launch | Safe | MIG-15 | ✓ |
| Members asked in person for a card, then switched in groups, each watched. Once the hackerspace turns it on, every membership that is ready is also switched on its own, each hour | Launch | Safe | MIG-16, MIG-17 | Part: the list of the move, the switch, the automatic switch and the hand-back are built on the Billing switch page; left is giving back a payment Wild Apricot took after a switch (MIG-17) |
| A person brought over from Wild Apricot signs in with the email address on their record there. They set a password by the ordinary "forgot password" link, which is sent to that address. A person whose address is dead or shared is given a sign-in at the door, after a photo ID check | Launch | Asked | MIG-4, MEM-21, D283 | ✓ |
| Legacy PayPal subscribers keep paying as they do: the field that ties each to their subscription is named and confirmed, and is checked against the live subscriptions at PayPal, and the small program that keeps them current in Wild Apricot today is replaced in one step | Launch | Asked | MIG-33 to MIG-39 | Part: the import brings each subscriber as a legacy subscription, and the server takes PayPal's notices for it, lists, makes, ends and relinks one, assigns a held payment, and compares the subscriptions on record with the payments PayPal took, and the listener's shadow rows with them; left is a step of the move, not code: the comparison run against the live account and each difference explained, then the switch of the small program |
| Wild Apricot's member roll kept in step while it is still used: active at no charge, ended the day a member lapses, new members added. In production MakerHome writes these three changes to Wild Apricot itself, every hour, with a key used for nothing else, once an admin turns writing on, and what it could not write is a task list for the membership role. A development site never writes there | Launch | Asked | MIG-26, MIG-42 | ✓ |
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
| Apps that members write for other members | A member's own scripts use a personal token, and the organization's own systems an API key |
| Booking time on a machine | A future feature |
| Charging by use, such as laser time or printer filament | A future feature. Time on each machine is recorded from the start |
| A tip for the instructor on a review of a session | A future feature, for the end. What each instructor is owed is kept from the start |

A future feature is not scheduled. The design leaves room for it.

## 3. The order of work

Phase 2, Membership and billing, is being built, with a first slice of programs and sessions and two slices of access beside it (`design.md` section 18). The foundation, phase 1, is built. What is built of each feature is the Built column of section 1, which is the one place that says so.

Nothing has taken money. No real payment has been taken through any payment plugin, not at a real account and not in a sandbox. Two independent reviews have read the money side and buying before there is an account (`threatReview.md` sections 21 and 22). The second answered that no real payment is to be taken yet, and none is taken until what it found is closed and read again. The phases are built back to back, and nothing is released to the public between them (D183).

One small test came before the work that leans on its answer. **What is in Wild Apricot?** Run, reading only, and its result is in `design.md` section 16.2. It counted what is there and confirmed the fields the import brings, the one that ties a member to their PayPal subscription among them. It found no sales tax on the newest invoices. The treasurer still confirms on Wild Apricot's own tax screen whether any tax is set up.

No test of the saved cards is run. AffiniPay cannot charge the cards that members saved through Wild Apricot without Wild Apricot, so no card is taken over and each member gives a card again (D276, section 4).

The phases, in the order decided (D151):

| Phase | What is built | Wild Apricot meanwhile |
|---|---|---|
| 1. Foundation | Sign-in, roles, messages, the to-do lists, backups, and a copy of Wild Apricot's people, plans and memberships kept up to date. The copy grows as each later phase is built | In use |
| 2. Membership and billing | Joining, dues, storage, failed payments, the member page, mailing lists, money reports | Billing moves, in groups |
| 3. Events | The calendar, registration, check-in, agreements, sign-offs, no-shows. Its first slice is built beside phase 2 (section 18) | Events move |
| 4. Access | Doors, machines, the phone badge. A first slice is built ahead of the phase, for the reference reader (section 18), and so are the first two parts of a second: hardware, then tools and areas as records (section 18) | Until now the access cards work as they do today |
| 5. Shutdown | Old web addresses redirected, an archive kept | Gone |

Three slices are taken ahead of their phases:

- **The first slice of programs and sessions,** beside phase 2, so that the calendar on the landing page shows real sessions (`design.md` section 18).
- **A first slice of access,** so that the reference reader on a bench scans a code, asks the real server and acts on a real answer (`design.md` section 18).
- **A second slice of access,** landed part by part and built: hardware, then tools and areas as records, then who is in the building, then the wall display (`design.md` section 18).

The rest of each phase keeps its place, and the order of the move off Wild Apricot does not change. Nothing changes at the hackerspace's doors until phase 4.

## 4. Moving off Wild Apricot

The full plan is `migrationPlan.md`. Whether the move goes in its stages or in one cutover is decided when the build is done, and the plan stands until then (D183). The rules that keep the move safe:

- Nothing in Wild Apricot is switched off until its replacement has run beside it on real data.
- Each membership is billed by one system at a time, so nobody can be charged twice.
- Before any member is switched, MakerHome spends at least a month working out what it would charge, charging nothing, and is compared with what Wild Apricot really charged.
- Billing moves first. Members are switched in groups, the admins first, and each group is watched.
- Each member who renews by card is asked in person to give a card again, saves it themselves in the portal, and stays billed by Wild Apricot until they do. Nothing is charged when they give it.
- AffiniPay, which Wild Apricot charges through today, is kept only to refund what Wild Apricot charged: its plugin is on and offered nowhere. Payments from here on are taken through PayPal, for now, and Square's plugin is offered at no checkout (D277, D294, PAY-4).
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
- Which extra services are offered besides storage, and whether each is billed by the month or the year.
- Which admin roles exist, and what each may do.
- Whether MakerHome gets a registered name of its own for its web addresses.
- In what form the website directory comes back, since its pages are out of the website for now (question 101).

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
| Free events answered by an RSVP, events nobody registers for, and outside events listed with registration off | Replaced: EVT-5, EVT-28. An outside event is listed as a drop-in session, and its description says how to sign up |
| A host's ticket on each class, opened by a code, which puts the instructor on the roster in a seat | Replaced: the instructors are recorded on the session (EVT-11). A host's ticket is brought across as an instructor of the session, never as a seat (MIG-6) |
| A room booked for a private use, posted as an event | Replaced: EVT-26, a private session |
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
| Member groups, which record today each orientation, tool sign-off, door and role | Replaced: certifications (CERT-1) and the access decision (ACC-2). The groups are the record of sign-offs that the import brings, and the import makes a certification for each group an admin has not marked as standing for none or mapped by hand (CERT-12, MIG-21). A group that is a role gives nobody a role: a system admin gives roles (PRM-7). A door is never read from a group (ACC-2) |
| Saved searches and built-in reports | Replaced: ADM-1, section 13.2 |
| Exports to spreadsheets | Dropped: no list or report is exported; the voting roll and the accounting file are the only files, each read into another system (REP-3) |
| Sign-in for other sites | Not replaced at launch: each other service is confirmed to sign people in by itself before shutdown (MIG-41). Signing in through the member system is a future feature (section 5.6) |
| Board election voting | Not replaced. The voting roll comes from the member system (MEM-17), and the vote is run by other means (section 22.1, question 50) |
| Forums or discussion | Dropped: Slack does this |
| Online store | Moved: the store is on Square |
| Anything outside Wild Apricot that reads from it through its API | Each one becomes a plugin or a webhook, or is dropped |

## Appendix B. The other systems in use

Ids, sections and questions are those of `design.md`.

| System | Used for today | What happens |
|---|---|---|
| Square | Storage fees, the store, donations | Becomes one of the payment companies. The store stays in Square, and what is taken there is read into the member system and kept beside its ledger. Storage moves into the member system as a service (section 7.2), and the member system takes donations itself (PAY-18). |
| PayPal | Legacy members' dues, through subscriptions that PayPal runs itself | Stays for them. The member system records each payment PayPal reports, and they can move to a saved card when they choose. Also a payment company for one-time payments. |
| The legacy PayPal program | Receives PayPal's notifications and keeps each member current in Wild Apricot. It records no payment there: only the member's last paid day moves | Replaced by the member system, which records each payment (PAY-54). |
| AffiniPay | The payment company Wild Apricot charges members' cards through, in an account the hackerspace owns. Wild Apricot starts each renewal itself, from a card that it holds | Kept, to refund past payments. It cannot charge those cards without Wild Apricot, so it takes no new payment: its plugin is on, the payment settings offer it nowhere, and it is named for the refunds of Wild Apricot's payments (D276, PAY-50). |
| QuickBooks Online | The treasurer's books | Stays. It gets the plain file and a direct export (PAY-15). |
| Slack | The main channel for members and admins | Stays, and becomes a first-class place the system reaches people (section 14.4). |
| Online learning site (Moodle) | At least one certification's video and quiz | Stays. Passes are reported in through `learningInterface` (CERT-14). Once MakerHome gives online classes itself, its online classes can move there (`design.md` section 11.9). Question 24. |
| Wiki | Policies, tool pages, how-to | Stays. The member system links from a tool to its page on the wiki. |
| Shared drives | Release forms, manuals, the storage policy | Signed release forms come into the member system (AGR-7). The rest stays. |
| Text message service | Announcements and reminders to people who opted in | The member system sends its texts through a plugin, and Twilio is the first (MSG-9). Still to find: which service sends texts today, what it sends, where its record of who agreed is kept, and whether it is already a Twilio account that the hackerspace holds (question 34). |
| Access card system | Reads the access cards and looks them up in a database of its own | Its readers stay at the doors and ask the member system's access check themselves, over plain HTTP, until they are replaced (ACC-21, SEC-68). Most likely retired over time (ACC-22). |
| The public website | Information, links to join and to classes | Stays, and can embed the calendar (EVT-16). |

## Appendix C. Ideas held for later

Not designed and not promised. Each is here so it is not forgotten, and so the design does nothing that would rule it out.

| Idea | Note |
|---|---|
| Booking time on a tool | Written up in `design.md` section 22.2, with what the architecture keeps open for it. |
| An orientation given as a video, with the ID checked in person afterwards | `design.md` ONL-2, CERT-14 and CERT-15, and `workflows.md` W-128. What an area and a certification require says whether an ID check is asked before the grant, so nothing built now rules it out. |
| A starting set of certifications made when the system is installed, such as an orientation | Ordinary records that an organization renames, changes or deletes. Nothing is built into the system for one organization's way of working. |
| Billing by use: laser time, printer filament | Written up in `design.md` section 22.3. Tool session length is recorded from launch. |
| Selling consumables and merchandise | Stays on Square for now. |
| A daily summary to the books per payment company | `design.md` QBO-8. |
| Running board elections | Written up in `design.md` section 22.1, with what the architecture keeps open for it. |
| A tip for the instructor on a review of a session | Written up in `design.md` section 22.7, with what the architecture keeps open for it. |
| Hand-over: an admin passes their device to a person, who fills in their own details on forms that start empty, joins, signs and pays by their own hand, or does the same on their own phone from a scanned code | Written up in `design.md` section 22.8, as an idea to discuss. Until then an admin makes the record or assigns a membership, and the person signs and pays on their own device. A paper waiver covers a person with no device. |
| Signing in to the wiki and other services through the member system | Written up in `design.md` section 5.6, with three ways to build it and what the architecture keeps open for it. The base for the first way is in place, and nothing is connected. |
| Volunteer hours and workday attendance | A workday is already a session of an event, with check-in. |
| Incident and safety reports | Would join the access record and tool sessions. |
| Maintenance schedules per tool | Tool hours are recorded from launch. |
| A minimum of two people present for dangerous tools | Would be an `accessRule`. |
| A member card in the phone's wallet | A static credential only. |
| Gift memberships and gift certificates for classes | Needs the coupon work (PAY-17). |
| Youth programs with guardian accounts | Age bands and guardians are on record from launch (`design.md` section 7.4). |
| Outside groups renting the classroom, with invoicing | Private sessions hold the area at launch (EVT-26). |
| Label printing for totes and pallets | Units and holders are known from launch. |
| A printed or on-screen "today at the hackerspace" board | From the calendar and tool states. |
| Plugins on both sides: a plugin of the server that adds operations of its own, and a plugin of a frontend that adds pages and menu entries | Written up in `design.md` section 22.9, with what the architecture keeps open for it. Today a plugin connects one outside system through one of the core's interfaces, and adds no operation or menu entry of its own (INT-6). |


