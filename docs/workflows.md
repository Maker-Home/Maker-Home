# MakerHome, the Tampa Hackerspace member system: workflows

**Status: draft, for review.** A workflow is one thing the member system has to support, written as what a person does and what the system does in answer. If something the hackerspace does every week is not in the index below, the design has a hole.

How to read one: the numbered steps are who does what, in order. **Who**, **Starts when**, **Ends with** and **Goes wrong** appear where they add something. **Needs** lists the requirements in `design.md` that the workflow relies on, by id. The detail is in the requirement and is not repeated here. **Open** names a question in `design.md` section 20 that is not yet answered. Where two workflows share ground, one line says which of them covers it. Words from the vocabulary in `design.md` section 4 mean the same here.

Marks: *Next* is planned for after launch. *Later* is a good idea with no commitment. *Future* is not planned, and is written up only so the architecture leaves room for it. *Proposed* is not yet decided, and the workflow says what it waits on.

## Index

| # | Workflow | Who |
|---|---|---|
| **Joining and membership** | | |
| W-1 | A visitor takes the tour | Visitor, admin |
| W-2 | Joining online | Visitor |
| W-3 | Orientation, the access card and first entry | New member, the person who brings them on |
| W-4 | Adding a person to a Family plan | Payer, new person |
| W-87 | A member under 18, and turning 16 or 18 | Child, guardian |
| W-5 | A renewal succeeds | System |
| W-6 | A renewal fails and is recovered | Member, system, admins |
| W-7 | A renewal fails and is never fixed | System, admins |
| W-8 | A card is about to expire, or a member changes how they pay | Member |
| W-122 | Paying with a card that is not saved | Payer |
| W-9 | Changing plan | Member |
| W-11 | Canceling and leaving | Member, admins |
| W-137 | A student or an educator gets the lower price | Member, nonmember, admin |
| W-12 | A lapsed member comes back | Former member |
| W-13 | Admins assign a membership | Admins |
| W-124 | An admin ends a membership | Admins |
| W-14 | Suspending and reinstating a person | Board |
| W-15 | Recording an outside payment, and refunding | Treasurer |
| W-16 | A chargeback arrives | Treasurer |
| W-123 | The treasurer decides a payment that could not be applied | Treasurer |
| W-17 | Month end | Treasurer |
| W-90 | A member moves to another payment company | Member |
| W-91 | The hackerspace changes payment company | Treasurer, system admin, members |
| W-101 | A legacy PayPal payment arrives | System, treasurer |
| W-102 | A legacy PayPal subscriber moves to a saved card | Member |
| W-103 | A sale at the Square register is read in | System, treasurer |
| W-105 | Someone gives a donation | Member, nonmember, treasurer |
| **Waiver** | | |
| W-18 | Publishing a new waiver version | Board |
| W-19 | Recording a waiver signed on paper | Admins |
| W-130 | Signing at the door | Instructor, attendee |
| **Store items** | | |
| W-20 | Taking a storage tote or pallet | Member |
| W-21 | No unit is free | Member |
| W-135 | Items that go with a class | Admin, member, nonmember |
| W-138 | Looking over the units | Shop steward, admin |
| W-22 | A recurring item expires | System, shop steward |
| W-23 | A tote that comes with a plan, a role or a certification | Admins |
| W-24 | "Whose tote is this?" | Shop steward |
| **Access** | | |
| W-25 | Putting the badge on a phone | Member |
| W-26 | Entering the building | Member |
| W-27 | Using a tool | Member |
| W-28 | Refused at a reader | Member |
| W-29 | The network is down | Member, reader |
| W-30 | A lost phone or a lost card | Member, admins |
| W-31 | A broken tool: reported, out of service, back in service | Member, shop steward |
| W-32 | Putting a new reader into service | Shop steward, system admin |
| W-89 | An admin builds a reader for the laser cutter | Admin, shop steward, system admin |
| W-117 | An admin types what a reader shows while it waits (*Proposed*) | Admin |
| W-119 | A wall display shows who is in the building | Everyone who comes in, admin |
| W-120 | A person signs at the entrance tablet | Visitor, member |
| W-133 | An admin updates the readers | Admin, system admin |
| W-139 | An admin unlocks a door or a tool by hand | Admin, shop steward |
| W-140 | A camera at a door reads a badge | Member, nonmember, admin, system admin |
| W-33 | Another system asks whether a person may use something | Integration |
| **Certifications** | | |
| W-34 | Setting up a certification, its class and what it unlocks | Events, shop steward |
| W-35 | Signing a person off by hand | Instructor, shop steward |
| W-36 | Renewing a certification, before or after it expires | Member, events |
| W-37 | Earning a certification from an online class (*Next*) | Member |
| W-128 | Orientation by video, with the ID checked in person (*Next*) | New member, admin |
| W-129 | Setting up an online class (*Next*) | Events |
| W-38 | Revoking a certification | Board, shop steward |
| W-132 | Setting up a trained orientation instructor | System admin, membership, instructor |
| **Events and classes** | | |
| W-39 | Scheduling a session of a class or an event | Events, instructor |
| W-40 | A member registers | Member |
| W-41 | A nonmember registers and pays | Nonmember |
| W-42 | Refused for a missing requirement | Member, nonmember |
| W-125 | Signing up for two sessions in order | Member, nonmember |
| W-126 | An instructor asks for a session to be moved or canceled | Instructor, admins |
| W-127 | A walk-in: an instructor lets a person in at the door | Instructor, member, nonmember |
| W-43 | A full session and its waitlist | Member, nonmember |
| W-134 | Changing the pricing level | Member, nonmember, admin, instructor |
| W-136 | A person messages their instructor | Member, nonmember, instructor |
| W-44 | Canceling a registration | Member, nonmember |
| W-92 | The instructor opens the room and the machine for a session | Instructor |
| W-93 | A nonmember gets in with the code from their confirmation | Nonmember |
| W-94 | An instructor edits the description and picture of their class | Instructor |
| W-45 | Check-in on the day | Instructor, attendees |
| W-46 | After a session: completion and attendance | Instructor |
| W-143 | A person reviews a session they came to | Member, nonmember, instructor, admin |
| W-95 | An instructor runs a session from their phone | Instructor |
| W-96 | What an instructor earned is worked out | System, treasurer |
| W-97 | The treasurer reviews and pays instructors | Treasurer |
| W-98 | An instructor checks what they taught and were paid | Instructor |
| W-144 | A person asks for a reimbursement | Member, volunteer, instructor |
| W-146 | The treasurer answers a reimbursement request and pays it back | Treasurer |
| W-147 | An approved reimbursement is voided | Treasurer |
| W-47 | A no-show | System, board |
| W-48 | Appealing a no-show | Member, board |
| W-49 | The hackerspace moves or cancels a session | Events, instructor |
| W-50 | Asking for a session | Member, nonmember |
| W-51 | A class needs a teacher | Events, instructors |
| W-131 | A member applies to teach a class | Member, events |
| W-52 | Proposing a new class (*Next*) | Member |
| W-53 | Open Make Night | Visitors, admin |
| W-54 | Booking an area for a private session | Events |
| W-55 | Declaring a closure | Board |
| **Messages** | | |
| W-56 | Sending a broadcast | Communications |
| W-57 | Joining and leaving a mailing list | Anyone |
| W-58 | An email bounces | System, admins |
| W-59 | Choosing how to be notified | Member |
| W-118 | Confirming a phone number by a texted code | Member |
| W-60 | Slack accounts matched, and directory syncs | System, admins |
| W-61 | Addressing a notification to a Slack channel | System admin |
| W-141 | An admin messages a person | Admin |
| W-142 | An admin reads what was sent | Admin |
| **Sign-in, website directory and pages** | | |
| W-107 | Signing in | Member, admin |
| W-108 | An action that asks for a reauthentication | Member, admin |
| W-109 | Setting up, losing and resetting a second factor | Member, admin, system admin |
| W-110 | Changing a sign-in address | Member, admin |
| W-111 | A member makes a personal token for a script | Member |
| W-79 | Signing in to a connected service through the member system (*Future*) | Member |
| W-80 | Registering a connected service (*Future*) | System admin |
| W-81 | The website directory: being listed, and finding someone | Member |
| W-82 | Publishing a members-only document | Admins |
| **Admins** | | |
| W-62 | An admin sits down to work | Any admin role |
| W-63 | The monthly board summary | Board |
| W-64 | The voting roll | Board |
| W-113 | The first system admin, and restoring access | System admin |
| W-114 | The nightly backup, and testing a restore | System, system admin |
| W-65 | Giving a person a role | System admin |
| W-88 | Changing what a role or an age band may do | System admin |
| W-76 | Someone shows up on the night and fills in their own details (*Future*) | Admin, person |
| W-83 | Who is behind on what | Membership, treasurer |
| W-66 | Adding a plugin | Volunteer developer, system admin |
| W-67 | Telling an outside system when something happens | System admin |
| W-68 | A person asks to be forgotten | Person, system admin |
| W-69 | Someone is testing stolen cards on the checkout | System, system admin |
| W-70 | A reader is stolen or a key leaks | System admin |
| W-112 | Someone tries codes at a reader | System, admins |
| W-115 | Something has gone wrong: the one-step responses | System admin |
| W-121 | An admin checks how search stands and rebuilds its copy | System admin |
| W-99 | A request from outside the building | Member, admin |
| W-106 | The treasurer sets what is taxed | Treasurer |
| **Leaving Wild Apricot** | | |
| W-85 | Taking an inventory of what is in Wild Apricot | System admin |
| W-104 | Confirming the PayPal fields and replacing the legacy program | System admin, treasurer |
| W-71 | An import run and its comparison | System admin |
| W-72 | A member brought over sets a password | Member |
| W-78 | Asking for a card, shadow billing, then switching in groups | Treasurer, membership, system admin |
| W-73 | A member gives a card again | Member, membership |
| W-74 | The last group, and the end of billing in Wild Apricot | Board, system admin |
| W-86 | Handing a membership back to Wild Apricot | Treasurer |
| W-75 | Shutting Wild Apricot down | System admin |

---

## Joining and membership

### W-1 A visitor takes the tour
**Who:** a visitor and an admin. **Starts when:** a visitor arrives at Open Make Night or a booked tour.
1. An admin adds the visitor, who signs on their own phone from a code or a link made in Onboarding, or on paper that the admin records.
2. The admin shows them round.
3. The admin records the tour on their phone. The visitor now holds the "Tour" certification.
4. The visitor is sent a link to join, on the channels they chose.

**Ends with:** a nonmember on record, a signed waiver and the tour recorded.
**Goes wrong:** the visitor was already on record under another email (MEM-14).
**Needs:** MEM-5, MEM-22, AGR-5, AGR-6, AGR-7, CERT-4, EVT-28.

### W-2 Joining online
**Who:** a visitor. **Starts when:** they open the join page.
1. They pick a plan from those that are joined online. Where the plan names a class its first term starts after, the pages say that the membership starts when it is completed, with the limit's days where one is set, and that they take classes and events as a member until then (MEM-24). They give a name, an email address and a date of birth. They may give a phone number, a postal address and an emergency contact. A person who is signed in gives nothing, and joins as themselves.
2. They sign the member agreement and the waiver, unless already current: each on a page of its own that shows the whole text, or for a PDF a link that opens it whole, by typing their name.
3. They pay at the checkout page, through the payment company's fields (W-122). Where the payment settings offer more than one payment company for membership dues, they choose among them under "Pay with", in the settings' order, with the first chosen (PAY-4). The method is saved as a token for renewals.
4. Nothing of them is on record until the payment succeeds. From that moment they are a member in good standing, and what membership gives is theirs at once (MEM-5). On a plan whose first term starts after a class they stand pending instead, a member for classes and events alone, until they complete it; their home and Billing say so, and the welcome and the Slack invitation go now, as for any new member (MEM-24). A link sent to the address they gave sets up their sign-in (W-107), and the receipt and a welcome follow it. While Wild Apricot is still used, they are added there as a member, unbilled (MIG-42).
5. The page says the one thing still ahead: they cannot let themselves in until they have had the orientation walk-through. They are offered the next sessions and register for one.
6. They are invited to Slack. Their Slack account is matched by their email address, and the channels follow, with nothing for them to do (W-60).

Steps 1 to 4 are built, on the server and on the join pages, and the last page says that the access card comes at orientation (`design.md` MEM-4). Not built yet: the offer of orientation sessions in step 5. Approval of a plan is not built, since no plan of the hackerspace needs it: a person is a member as soon as they have paid, and the orientation is for access (MEM-5).

**Ends with:** a member in good standing who does not yet have access, and a seat at orientation.
**Goes wrong:** the payment is declined (they try again at the same checkout; nothing is created twice, and nothing of them is on record); the form is filled in and left (nothing of them is on record, and what they typed is purged a day after the join expires); the form is abused by a script (SEC-12, SEC-15); the email address is already on file (the form stops before payment, says that an account exists and offers to sign them in, and they join as themselves, MEM-4); they are under 18 (the form says to come with a parent or guardian, and they join at the desk); they already hold a membership that is pending, good or in grace (the form says so; one whose membership has lapsed or ended joins again, W-12).
**Needs:** MEM-3, MEM-4, MEM-5, MEM-24, AGR-1 to AGR-5, PAY-1 to PAY-5, PAY-16, SLK-3, MIG-42. **Open:** question 8, answered in part by MEM-24.

### W-3 Orientation, the access card and first entry
**Who:** a new member and the person who brings them on, who holds the Membership role (`design.md` PRM-3) or is an instructor of the orientation class whose instructor certification carries the steps (MEM-22, W-132). **Starts when:** the tour of the space is over, or during it. The tour is a session of an Onboarding class, registered for as any session, and its roster has no mark of completion (MEM-5). Orientation is done in the onboarding tool (MEM-22).
1. At the tour's session, its instructor checks the member in on the session's page, which shows the session's people as the card does, with "Onboarded" beside those who have completed the class, and Onboard, or Open once onboarded, opens the member's steps, with a link back to the session, for a holder of any step's permission, through the Membership role or the class's instructor certification (POR-12, MEM-22). Otherwise the person who brings the member on opens Onboarding by Orientation in the Utilities card of their home (POR-22). An instructor sees their students (POR-12). They find the member by their name, by a scan of the member's own code, or in the list of the people still waiting, newest first: for an instructor, the class's members who have not completed it, and for a holder of the Membership role, the members in good standing who do not hold what entering requires (EVT-1).
2. Opening the member shows the steps in order, each marked as done or not: first what the certification to be granted asks, as one list, each requirement once and the area's first. For the orientation that is what the building requires of a person, the liability waiver, which the hackerspace ticks as required for entering the building and using tools (AGR-4), and the ID check, which it lists on its area at the top (ACC-30), and then the orientation's own requirement, an access card (CERT-15). A required step is always drawn, and its act is drawn disabled for a person who lacks its permission. An instructor is told whether a requirement is met only where they may act on its step, and sees any other step with no mark (CERT-15). First each agreement, in a step titled by the agreement: the member signs on their own phone, from a code on the screen or a link sent to their email, or a paper one is recorded. Where the member's age is not on record, the step first asks for their date of birth, read off their ID, and saves it (AGE-1). A member under 18 signs their own part on the phone, and a parent or guardian standing there signs theirs in any name they type (AGR-8).
3. The ID check is a step of its own. The member shows their ID, and proof of a local address if the ID does not show it. The person checks the document itself against the member, and records the check with the type of document. The system records who checked it and when. No image of the document is taken. The check is also where the member's legal name is accepted. Where the name on record does not match the ID, the person who checks corrects it, or an admin who may correct names does, and the member does not. From then on it is locked, and only an admin who may correct names changes it, with a reason (MEM-13).
4. Then the credential, where the certification requires one, in a step titled by what it accepts. The orientation asks an access card: a holder of the permission to assign a card scans a blank one to assign it to the member, here or on the member's admin page. Its number is kept in one form, with leading zeros dropped and letters as capitals, and a card whose number in that form is already assigned is refused (ACC-6). An instructor who does not hold it sees Assign card drawn disabled (ACC-18). The member is told on every channel they have that a card was assigned. Where the certification accepts the QR badge, the member shows the badge on their phone and the person presses Scan badge and scans it, which says whether it is theirs, and a member who has used their badge at a reader before needs no scan.
5. Then the fields the class lists for its instructors to set, each marked Not required (EVT-1). They tell the member that the private photo is not their public one, seen only by admins and instructors, and confirm it from the one the member gave or take a new one. It is asked for and not required. They confirm or change the date of birth and the emergency contact with the member.
6. The last step grants what the class grants and the member does not hold, the "Orientation" certification, after the person confirms it is them. Started by a holder of the Membership role outside a class, it grants the certifications that entering requires and the member does not hold. Grant is drawn disabled, naming what is missing, until every requirement is met, and the tool offers no way round (MEM-22).
7. Access is now granted. Where the member's plan names the orientation class as the one its first term starts after, the grant starts the first term that day: the member stands good from then, and the payer is told (MEM-24). The building marks the orientation certification as required, so its doors, and the tools and areas inside it, now accept them, each for what else it asks (CERT-2).
8. The member installs the portal and puts the badge on their phone (W-25).
9. The member lets themselves in with the card or the badge (W-26).

**Ends with:** a member with access: a card, a badge and a first entry on the record.
**Goes wrong:** the member's ID was checked before, as for a person who rejoins (the step shows it as done, and nothing is asked again); a requirement is not met (Grant stays disabled and names it; an admin who holds the grant through a role may grant on the member's admin page after a warning, and the grant records what was unmet, W-35); no certification is required to enter (nobody is marked onboarded, and the list of people waiting says why it is empty); the card is already assigned to someone (refused, ACC-18); the member is a child on a plan who has not set up their own way to sign in (no card is assigned: they come in with their parent, by the parent's card, until they have, ACC-18); the member already has a card (the new one is assigned beside it, since a person can hold more than one, ACC-6); the member misses orientation (W-47 applies; the "Members without access yet" list shows them); the member tries a door before orientation (refused with "Orientation needed", and they are still a member). The member does not come within the limit on the first term's start: the daily job starts the term on the limit's day, the payer is told, and the member is on the Membership role's list Members without access yet until they complete the class (MEM-24, QUE-3).
The onboarding tool is built (MEM-22): the search, the scan, the list of people waiting, the steps drawn from what the area and the certification require, each agreement's step with its code, its emailed link and a paper signature, the ID check, the photo, the credential's step with Assign card and Scan badge, and the grant on the last step, drawn disabled until every requirement is met. The Membership role holds the grant (PRM-3), and the server's refusal of a grant while a requirement is not met is built and drawn in its words (CERT-15), as are accepting, correcting and locking the legal name at the check (MEM-13). The tour's session opens a member's steps from its roster, the step asks the date of birth where no age is on record, and a member under 18 signs both parts here. An instructor works by class: Waiting and the search list the students of each Onboarding class they teach, a scan opens the person by that class, the steps are one for each field the class lists, with Confirm, Edit and Use this photo, and Grant grants what the class grants (PRM-5, EVT-1, MEM-22). A caller who may not grant reads what the tool grants from the tool's own read of the person's requirements (CERT-15). The person's read with the class answers which of its fields the caller may set for that person, and each field's step is drawn by that answer alone (EVT-1, MEM-22). The orientation given as a video is W-128.

**Needs:** MEM-5, MEM-6, MEM-13, MEM-18, MEM-22, MEM-24, EVT-1, POR-12, POR-22, AGR-5, AGR-7, AGR-8, POR-4, CERT-3, CERT-4, CERT-11, CERT-15, ACC-6, ACC-18, ACC-30, PRM-3, PRM-5, PRM-15, NTF-9, QUE-3.

### W-4 Adding a person to a Family plan
**Who:** the payer and the person being added. **Starts when:** the payer adds them in the portal.
1. The payer's own membership has started already, when it was paid. The payer enters the person's legal name, as one field, that person's own email address and their age group (MEM-2, MEM-13). Two people cannot sign in with one address. The plan's limit on people is checked.
2. A child is on the plan as soon as the payer adds them. Another adult is sent an invitation, and is on the plan once they accept. A person is held to what they were added or invited as.
3. Either way the person gets a link. It leads to the sign-in pages, where they set up their own sign-in (W-107), so that a child too can have the badge on their own phone.
4. Signed in, they sign their own agreements.
5. An adult who pays for a membership of their own has it ended as they take their place. Before they accept, they are shown which membership ends, what is left of it, worked out by the day, and how much goes back to the method that paid. As far as that method can take it, it goes back, and only the rest is kept as their credit. Nobody is asked to choose.
6. They take the tour and orientation like anyone else (W-1, W-3) and get their own card. A child who has not set up their own sign-in is given no card: they come in with their parent, by the parent's card. Once they have set it up they are a member like any other, with orientation, then their card and their badge, and each door's and each tool's line for their age says where a guardian must be present (W-87).
7. From then on every adult on the account can view the entire account, the payer or not. Only the payer pays, and never from another member's saved method. When the payer changes, a paid invoice stays with whoever paid it and an unpaid one passes to the new payer (MEM-2). Only the payer changes the payment method, or adds and takes off a person. The payer may give an email address for a child they added, and never for an adult on the plan (MEM-2).

The end of a person's own membership as they take a place is built, on the server and on the invitation's page (`design.md` MEM-2).

**Ends with:** a second member on the same household, with their own sign-in, credentials, certifications and vote.
**Goes wrong:** the address is already someone's sign-in address (the page answers the payer the same way whether it is on file or not, and never says whose it is); the person has no address of their own, as a young child has none (they are on record with no sign-in, and their guardian acts for them from the guardian's own, W-87); the person's date of birth is not on record (until they add it on their profile, they see of the account what a person under 18 sees, PRM-15).
**Needs:** MEM-2, MEM-3, MEM-20, AGR-5, ACC-18, PAY-38, SEC-16, SEC-32, API-13, PRM-15.

### W-87 A member under 18, and turning 16 or 18
**Who:** a child and their guardian. **Starts when:** a person under 18 has an account.
1. The date of birth is on the record, and the age band follows from it. Where it is not, an admin who may correct records saves whether the person is 18 or older or under 18, and else a plan's band says it (AGR-8). A guardian's tie holds by any of the three (AGE-8). The account itself is like anyone else's: with an email address of their own they sign in and carry a badge.
2. A guardian is named on the record. Each agreement takes two signatures, the child's own and a guardian's, and with one of the two the child is not current. Both are told, each while their own part is missing, when a new version must be signed (AGR-8, AGR-3). The child sees who their guardians are, with each one's name and contact details. On a family account the child sees who is on it, who pays and which plan it is, and nothing more of it.
3. The guardian acts from their own sign-in, never the child's. From it they see the child's profile, agreements and registrations, register them for a session or cancel it, and keep their contact details and emergency contact up to date. A guardian who is an adult on the same family account also views the entire account, as any adult on it does (W-4).
4. At a reader, the answer comes from the line for the member's age in force at that tool or area, the strictest of its own and each area's above it: let in alone, let in only when a guardian on record has badged in at the same area shortly before, 15 minutes as the setting starts, or refused. At a tool the area is the nearest one up from it that has a reader. The reader says which. Where a line is not alone and no date of birth is on record, the member is refused until one is saved, though the site takes them as an adult (AGE-1). A certification they have earned does not change the line.
5. Ahead of a sixteenth or eighteenth birthday, the member and their guardian are told what will change, and ahead of the eighteenth that the member signs each agreement again then, as an adult.
6. On the birthday the new band's rules apply by themselves. At 18 neither signature given under 18 counts: the member signs each agreement as an adult, and the guardian's reach into their record ends.

**Ends with:** limits that follow the member's age without anyone editing a record.
**Goes wrong:** no guardian on record (the member sits on the membership role's "Guardian missing" list and in the age report, and is refused where a guardian is required); the date of birth was entered wrong (corrected by an admin, with the change audited); a young child has no email address of their own (they are on record with no sign-in, and the guardian acts for them; on a plan they are given no access card, and come in with their parent, by the parent's card, ACC-18).
**Needs:** AGE-1 to AGE-10, PRM-13, PRM-15, AGR-8, ACC-2, ACC-18, SEC-6, MEM-2, MEM-20.

### W-5 A renewal succeeds
**Who:** the system. **Starts when:** a membership's renewal falls due.
1. The system raises the invoice, including any recurring items that fall due on the same day.
2. It asks the payment company to charge the saved method.
3. The paid-through date moves forward. A receipt is sent.

On a plan whose first term starts after a class, the first renewal falls due a term after the day that term started, and nothing falls due before it (MEM-24). A legacy PayPal subscriber's payment is W-101. A membership that renews by invoice is invoiced on its due day and nothing is charged: the payer is told, and pays the invoice as any invoice is paid (PAY-13, MIG-27). Where it is not paid, W-6.

**Ends with:** nothing for anyone to do.
**Goes wrong:** the payment company never answers a charge that was sent (it is never charged again; past a set age since it was first sent it is reported as a fault on every run, and an admin settles it by hand, with a reauthentication, W-108: they state what the payment company's own records show, taken, with its reference and the day, or not taken, PAY-16).
A term that falls due is invoiced on its due day whatever the plan's grace, and only up to the day the membership ends. A term that was refunded whole with the paid-through day moved back, or voided whole, is not charged again: the renewal is held, and the run leaves the membership out, until an admin resumes it or the membership ends (PAY-7, PAY-10). The admin's membership page says that renewal is on hold and why, and resumes it (W-124).

**Needs:** PAY-5, PAY-6, PAY-7, PAY-10, PAY-13, PAY-16, MIG-27.

### W-6 A renewal fails and is recovered
**Who:** the member, the system, and admins if it comes to that. **Starts when:** the payment company declines a renewal charge, or a renewal by invoice is still not paid on the day after its invoice was due.
1. The system reads the reason. "Try again later" schedules retries on days 3 and 7; "this method will never work" skips them. "Payment company fault" is retried the same way, and "the payer must act" is not retried (proposed, PAY-21).
2. A recovery case opens for the dues, and a separate one for each recurring item that was on the same charge (PAY-34). The membership's status becomes **grace** for 14 days: the member still gets in.
3. The member is told on every channel they have, whatever they chose (NTF-9): an email, a banner in the portal, a Slack direct message where they have linked Slack, and a text where they agreed to texts, at a confirmed number. Each carries a one-tap link.
4. If nothing changes, the next steps tell them again, on every channel each time.
5. Each time the member badges in, the reader's display says a payment is due.
6. On day 7 the case appears on the "Payments to recover" list and in the admin channel's daily summary. An admin contacts the member and logs it (W-83).
7. The member taps the link. The page shows what is owed on that case, and opening it does nothing more. They enter a card in the payment company's fields and pay.
8. In that one step the card pays what is overdue and becomes their saved card for later renewals, with nothing more to prove. Anything else overdue in their billing is tried on it at once, each case closing as its part is paid.
9. Status is **good** again. The case closes. Every pending message is dropped.

A member who renews by invoice has no charge to decline, so step 1 does not apply. Their invoice is raised on its due day and told to them (W-5). Where it is still not paid on the day after, a recovery case opens for it, with a cause of its own. Status is **grace** by the dates, and the steps from 3 on follow as for any case. Nothing is charged, and the case closes when the invoice is paid, by the link or by cash or a check that an admin records (W-15).

While a payment is still due, every portal page shows a banner for it, with what it owes, what it is for, the day the membership stays active through, and Pay now, which leads to To pay on the Billing page. That is built (PAY-23). Replacing a saved card any other way asks for a reauthentication, and is W-8. The page that the link opens is built: it shows what is owed on the case and for what, and its press leads to the checkout page (W-122).

**Ends with:** dues collected and a record of what it took.
**Goes wrong:** the link is opened after the case was paid (it no longer works); the new card is also declined (the case stays open, the reason is shown); card after card is tried through one link (the declines are counted against that link, which is refused past its number until the window passes, and in the one count of every public payment form together, W-69); the member says they will pay on a certain day (admins record the promise and the sequence holds until then); the card was replaced, or a part was paid by hand, while the renewal's charge waited to be sent (nothing failed, so the charge is ordered once more on the present card with no failure message, and where it cannot be the cases open, PAY-22).
**Needs:** PAY-8, PAY-9, PAY-12, PAY-13, PAY-20 to PAY-27, PAY-31, PAY-34, MIG-27, NTF-3, NTF-4, NTF-6, MSG-9, SEC-12, SEC-32, QUE-3, SLK-6, SLK-9.

### W-7 A renewal fails and is never fixed
**Who:** the system and admins. **Starts when:** the grace period expires with the case still open (W-6).
1. Before the end, the member gets a final notice, by email and direct message, and by text where the setting for it is on and they agreed to texts; outside the decent hours the text waits for them and goes once. On a Family plan every person on it is told, by email and direct message, never by text, even while the payer's text waits (PAY-23, PAY-28).
2. The grace period ends. Status is **lapsed** by the date alone. Readers refuse with `membershipLapsed`. What is left of the unpaid term's bill is dropped: the invoice stays on the ledger and is voided by an entry of its own (PAY-29). While Wild Apricot is still used, their membership there is ended the same day, so the card system stops their card (MIG-42).
3. What the member holds beside the membership, a tote or a monthly donation, is not touched: each goes on by its own payments (SVC-5).
4. The member is removed from the members' channel automatically, and told (W-60).
5. The member gets a short series of messages with a one-tap way back (W-12).

**Ends with:** a lapsed membership, nothing left dangling, and a count in the failed-payment report.
**Needs:** MEM-6, SVC-5, PAY-23, PAY-28, PAY-29, MSG-9, NTF-7, SLK-4.

### W-8 A card is about to expire, or a member changes how they pay
**Who:** a member. **Starts when:** the saved card's expiry falls before the next renewal, or the member opens their Billing page.
1. For an expiring card, the member is told ahead of time.
2. Signed in (W-107), the member opens their Billing page in the portal.
3. Replacing or removing a saved method asks for a reauthentication (W-108). Saving a method where none is saved asks for none.
4. The member enters a new method in the payment company's fields. It becomes the saved one, and the old token is removed at the payment company.
5. Anything overdue in their billing is tried on it at once, each thing on its own case.

A renewal that has already failed is W-6: the card entered from its link is saved with no reauthentication asked. Moving to a different payment company is W-90. The Billing page is built: it shows what is owed, the next charge, the invoices and the receipts, and the saved card with the ways to save, replace or remove it. The card itself is entered at the checkout page (W-122).

**Ends with:** a working method before the renewal needs it.
**Goes wrong:** the member cannot reauthenticate (the saved method stays as it was).
**Needs:** PAY-3, PAY-9, PAY-20, PAY-36, SEC-59, API-18.

### W-122 Paying with a card that is not saved
**Who:** a payer. **Starts when:** they press Pay on their Billing page, on the page that a pay link opens, at the end of joining, or on a session's panel, for a seat.
1. The page they are on starts a checkout and sends them to the checkout page. That page is reached only from the browser that started it.
2. The checkout page shows the payment company's own fields, or leads to the payment company's page. The card is typed there, and never reaches the member system.
3. They press Pay. The page waits for the charge and checks again by itself, and never goes on as if a charge had succeeded while it is still pending.
4. The page says what came of it: paid, declined with the reason in plain words and a way to try again, or still waiting, with the words that nothing needs paying again.
5. From there they go back to where they came from. A join that is paid goes straight back to its own last page, which says what was bought and what comes next, and a seat that is paid goes back to the session, which says that they are registered.

A member's invoice paid with the saved card needs none of this: it is charged from the Billing page, which waits for the charge the same way. All of it is built, and its browser tests are written and not run (`design.md` PAY-2, POR-6). No real payment has been taken through any payment plugin, not even in a sandbox.

**Goes wrong:** the card is declined (the same checkout is tried again); card after card is tried (W-69); a check that the payer is a person is asked (a payer who is not signed in answers the check on the page they are on, and Pay waits for it; a person signed in is never asked, SEC-15); the invoice's term is of a membership that has lapsed or of a service that has ended (it is refused when the checkout is completed, PAY-25); the payment is received and what it was for can no longer be given (the money is refunded at once to the method that paid, and the payer is told; where no refund can be made it is kept as a credit awaiting a decision, and the treasurer refunds it or releases it, W-123).
**Needs:** PAY-2, PAY-9, PAY-16, PAY-24, PAY-25, SEC-12, SEC-18, SEC-32.

### W-9 Changing plan
**Who:** a member, for a move up; an admin, for a move up or down. **Starts when:** the member chooses a dearer plan, or yearly in place of monthly, in the portal, or an admin opens the member's membership and chooses any plan.
1. For a move up, the page shows the proration: the credit, the charge, the difference charged today and what the next renewal will be. For a move down, the admin's page shows both ways: the day the paid term ends, with nothing refunded, and the amount refunded if it changes today.
2. The member confirms a move up. The admin chooses one of the two ways for a move down and confirms, proving again who they are where a refund is made.
3. Moving up: the difference is charged at once and the plan changes. Moving down at the end of the paid term: the plan changes on the day after the paid-through day, and until then an admin can take the change back. Moving down at once: the plan changes and the prorated difference is refunded to the method that paid.
4. The ledger gains one invoice for the proration (PAY-42), and for a move down made at once the refund that names it. Included units are added or end.

**Goes wrong:** the charge for moving up is declined (the plan stays as it was and the member is told why); a member asks for a move down (refused: it is an admin's, MEM-7); an admin's refund for a move down made at once cannot go back to the method that paid (the difference stays as the payer's credit, PAY-41).
**Needs:** MEM-7, MEM-3, PAY-38 to PAY-44, SVC-11.

### W-11 Canceling and leaving
**Who:** a member, then admins. **Starts when:** the member cancels in the portal.
1. The page shows the last day of access and what they still hold.
2. The member confirms. No further charge is made.
3. On the last paid day, status becomes **ended**, and they are removed from the members' channel automatically (W-60). While Wild Apricot is still used, their membership there is ended the same day (MIG-42).

A member whose first term still waits for a class is told on the page that the membership ends now, that what they paid is refunded to the method they used, and that what cannot go back that way is added to their credit. Confirming ends it at once and gives the first term's payment back whole by the rule of an own cancel (EVT-7); the page then says each amount, and every adult on the plan is told. A disputed charge, or a payment company that can't be reached, refuses it (MEM-24).

The member's own cancel in the portal is built. An admin ending a membership is built, and is W-124.

**Ends with:** a clean departure and a person record that keeps its history.
**Needs:** MEM-9, MEM-24, SVC-8, SLK-4.

### W-137 A student or an educator gets the lower price
**Who:** a person with a student ID or an educator's ID, and whoever checks IDs. **Starts when:** the person shows the document, at the desk, at orientation or at a session.
1. The person who checks IDs opens the person's page and records the affiliation: which one, and the day it expires. Nothing of the document is kept.
2. From then on the person sees the lower price wherever a discount for that affiliation applies, with its name: on a session's page as they register, and on their membership's next charge. They type no code.
3. A set time before the affiliation expires the person is told, so that they show the document again. Where they do not, the next term is charged at the plan's price and a seat at its program's.

**Ends with:** a lower price given to the people it is meant for, by a record that says until when.
**Goes wrong:** an affiliation was recorded by mistake (whoever records one ends it, with a reason; what was already paid stands); a code is typed as well (the one that takes more off applies, and not both).
**Needs:** MEM-23, PAY-17, EVT-43, MEM-3, NTF-1.

### W-12 A lapsed member comes back
**Who:** a former member. **Starts when:** they tap the link in a come-back message or sign in.
1. They see the plans and what a new term costs. They are not asked for the term they were shut out of: what is left of that bill is dropped, voided on the ledger by an entry of its own (PAY-29).
2. They pay. The new term starts that day, and that day becomes their billing day. From the link, the payment card they enter pays what is owed and becomes their saved card in the same step, as in W-6. Status is **good**.
3. Certifications that have not expired count again, orientation included. Their access card works again if it was not replaced. While Wild Apricot is still used, their membership there is made active again, at no charge, so the card system accepts their card (MIG-42).

A term of a membership that has lapsed is no longer payable: coming back is a new term that starts that day (PAY-29). The way back online is built: a member whose membership has lapsed or ended signs in and joins again on the join pages, as anyone joins (W-2), and the lapsed membership is left as it was. A member in grace is told that they hold a membership already, and pays what is overdue (W-6). The void of what is left of the old bill is built as well.

**Needs:** PAY-24, PAY-29, MEM-4, MEM-6, CERT-6, SEC-32, MIG-42.

### W-13 Admins assign a membership
**Who:** admins with the permission. **Starts when:** the board grants a sponsored membership, or a person is to be made a member and pay for it themselves.
1. The admin picks the person and the plan, which can be one that the public cannot buy, and chooses how it is paid: sponsored, or paid by the member.
2. Sponsored: they give the reason, and an end date if there is one. The membership starts that day without an invoice, and does not renew.
3. Paid by the member: an invoice for the first term is raised that day, for a term that begins that day, to whoever pays for the person. Nothing is charged, and the payer is told.
4. The payer signs in and pays it on their Billing page, by card, which they can save for renewals (W-122), or an admin records cash or a check (W-15). Until then the membership is **pending**, with no access and no member prices. Once it is paid, status is **good**, and the membership renews like any other (W-5).
5. A person who has never signed in is sent the link that sets up their sign-in.
6. To end one before its end date, or one assigned by mistake, an admin who may assign ends it and gives the reason (W-124). A wrong one is ended and assigned again (MEM-11).

This is built, on the server and on the admin's screens (`design.md` MEM-11).

**Goes wrong:** a membership that is pending, good or in grace already covers the person (refused); the household is larger than the family plan covers (refused); an agreement is not yet signed (the membership is pending until it is); the first term is still unpaid when the plan's grace period has run from its first day (it can no longer be paid, and what is left of its bill is voided; the membership stays pending until an admin ends it, W-124, or the person cancels it, W-11).
**Needs:** MEM-11, MEM-3, MEM-4, MEM-5, MEM-6, PAY-7, PAY-12, PAY-13, PAY-25, PAY-33, API-13.

### W-124 An admin ends a membership
**Who:** an admin who may assign memberships. **Starts when:** a membership has to stop: a sponsored one before its end date, one assigned by mistake, or a paid one that the hackerspace ends.
1. The admin opens the membership's page and chooses End membership. It is offered for any membership that has not ended and that the import source is not in charge of.
2. They give the reason, which only admins read, and a last day where it is not to end at once. An end only moves earlier: a last day after the end that the membership already has is refused.
3. They reauthenticate (W-108). The membership ends after its last day, and its end is announced once.
4. Ending moves no money, and the box says that it refunds nothing. Where money is to go back, the refund is an act of its own (W-15).
5. Nothing renews after the end. Where renewal was on hold because the last term was refunded or voided, the page says so, and offers Resume renewal to an admin who may run billing, with End membership beside it. An end ends the hold with the membership.

This is built, on the server and on the admin's membership page, and its browser test is written and not run (`design.md` MEM-9). Not built yet: telling the people on the plan that it has ended.

**Ends with:** a membership with a last day and a reason, and nothing more charged for it.
**Goes wrong:** the import source is still in charge of the membership (refused: it is ended there, MIG-25); the membership has ended already (an end at once is answered with the membership as it stands, and a named day is refused); the person wants to come back later (they join again, W-12).
**Needs:** MEM-9, MEM-11, PAY-7, PAY-10, PAY-28, SEC-59, MIG-25.

### W-14 Suspending and reinstating a person
**Who:** a board member. **Starts when:** the board decides to suspend, which may follow a person's violations reaching a threshold (W-144).
1. The board member opens the person's page, chooses Suspend and gives the reason, which may be a violation's words.
2. They reauthenticate (W-108), and the suspension takes effect at once.
3. Every reader refuses the person from that moment. Every sign-in session of theirs ends, and their personal tokens stop working. Their badge enrollments are not revoked. While Wild Apricot is still used, their membership there is ended the same day, so the card system stops their card (MIG-42).
4. To reinstate, the same in reverse, with a reauthentication again. Status returns to whatever the dates give, and the badge works again. While Wild Apricot is still used, their membership there is made to match that status again (MIG-42).

**Goes wrong:** the person is already suspended (refused; their page shows the suspension that holds, with its reason and who gave it).
**Needs:** MEM-10, ACC-2, ACC-28, API-18, SEC-2, SEC-3, SEC-21, SEC-59, MIG-42.

### W-144 Recording a violation, and what follows
**Who:** a steward or a board member, then the board. **Starts when:** someone breaks a rule of the hackerspace.
1. A steward or a board member opens the person's page, Violations, Record violation, picks the type, says when and what happened, writes the words for the person, attaches a picture, and saves.
2. The person is told where the type says so (VIO-6).
3. Where the points reach a threshold the person is on Violations to review; the board opens the task, reads the violations, and suspends (W-14), ends the membership (W-124), revokes a certification (W-38), or records a review with its words.
4. The violation stops counting when its days run, and stays on the page.

**Goes wrong:** the type is retired (refused); the person is the caller (refused); a wrong type (withdraw and record again).
**Needs:** VIO-1 to VIO-9, MEM-10, MEM-11, QUE-2, QUE-3, NTF-3, AUD-1, SEC-10.

### W-15 Recording an outside payment, and refunding
**Who:** the treasurer.
1. For cash or a check: open the invoice, record the payment with a note. The paid-through date moves as for any payment.
2. For a refund: open the payment and choose the amount. A refund asks for a reauthentication (W-108): where one is asked, the dialog names the amount and the person. The payment company then returns the money and the ledger gains a refund row. For a refund of the whole of a term's dues, the form asks whether the member's paid-through day moves back, and left as it is offered the day does not move. With a yes the membership's renewal is held from then on: the schedule does not charge that term again until an admin resumes it or the membership ends. Where the membership should also stop, it is ended as a second act (PAY-10, W-124).
3. To correct an invoice: open it and adjust the line, with a reauthentication (W-108). Waiving an amount forgives what is owed of the line, and the payer keeps what the line was for. A void takes the line, or part of it, back, and what was paid of a line voided whole comes back as a credit to whoever paid it (PAY-5).
4. For money that went back outside the system and that no report brought, as cash handed back or a refund made in the payment company's own pages: open the payment and record the refund by hand, with the amount, the day it went back and the reason, with a reauthentication (W-108). What the payment left as credit is taken first, then what it paid of its lines. So a payment made outside that was recorded twice by mistake is undone, with no credit left to spend (PAY-10).
5. For a payment that Wild Apricot took: the import brings it with no id of the payment company's for its charge, since Wild Apricot gives none. The treasurer finds the charge on AffiniPay's own dashboard, by Wild Apricot's invoice number, and gives its id with the refund, with a reauthentication (W-108). The plugin reads that charge first, and gives nothing back unless it is a charge of the payment's amount and currency. The money then goes back through AffiniPay's plugin, which is kept for this and takes no payment (PAY-10, PAY-50).

**Goes wrong:** the invoice is one that the import brought (while its source is on it is never charged here, takes no payment recorded by hand and has no credit spent on it, MIG-23); a refund was sent and the payment company never answered (past a set age since it was first sent it is reported as a fault on every run, until an admin settles it by hand as a stuck charge is, W-5, stating whether the money was given back, PAY-10); a line is voided while a refund of it is under way (the void is refused until the refund is settled, PAY-10); the payment's dispute is open or lost (the refund is refused, W-16); the id given for a payment that Wild Apricot took is one that another payment carries (it is refused), or names a charge of another amount (nothing is given back).

The refund, its confirmation, settling it by hand and recording a refund made outside are built, on the server and on the admin's payment page. A held renewal is resumed on the membership's page (W-124). Step 5 is built as well, with the page that asks for the charge's id. No such refund is trusted until AffiniPay's answers on refunds are in and one refund is proven (MIG-11).
**Needs:** PAY-10, PAY-12, PAY-5, PAY-16, PAY-50, MIG-11, MIG-23, SEC-2, SEC-59.

### W-16 A chargeback arrives
**Who:** the treasurer. **Starts when:** the payment company reports a dispute.
1. The dispute is recorded against the payment and appears on the "Disputes" list and the admin channel.
2. The treasurer sees the member's history, the signed agreements and the access record for the period, and answers the payment company.
3. The outcome arrives by webhook, which is proven genuine before anything is done. Where the payment company allows it, the server reads the charge's state from the payment company and records what it reads.

**Ends with:** nothing done to the member automatically.
**Goes wrong:** the dispute is lost (the money has gone back, and the ledger says so: on the first report that it is lost, a refund that names the dispute is recorded, PAY-11); the bank took the money back and no report came (the treasurer records the refund by hand and names the dispute, W-15); someone orders a refund of a payment whose dispute is open or lost (refused, PAY-11).
**Needs:** PAY-10, PAY-11, QUE-3, INT-9, INT-16, SEC-26.

### W-123 The treasurer decides a payment that could not be applied
**Who:** the treasurer. **Starts when:** a payment was received and could be applied to nothing: what follows a paid line failed, a line owed less than its charge, or a purchase was paid and what it bought could not be given.

A payment received for something that cannot be given is refunded at once to the method that paid, with nobody asked, and the payer is told. Only where no refund can be made, because the payment came by no method that takes one or the payment company refuses it, does it wait for the treasurer as below. The refund at once is built (`design.md` PAY-24).
1. What could not be applied is kept in the payer's billing, as a credit awaiting a decision. It can be neither spent nor paid out. The payer is told in one message why, and that the rest is held as credit, and no receipt is sent where nothing was applied.
2. The payment appears on the "Payments with no member" list, about its payer, and stays there until it is decided.
3. The treasurer decides. To give back the money, they order a refund of it, whole or in part, and confirm it with a reauthentication (W-108): it goes back to where it came from, out of that credit first and only then from the lines it paid. To keep it, they release the credit, with a reason and a reauthentication, and the next invoice that the payer owes spends it.
4. The payment leaves the list once nothing of it awaits a decision.

Both ways are built, on the server and on the admin's payment page, and the list's page lists the payment (`design.md` PAY-24).

**Ends with:** the money back where it came from, or a credit that the payer can spend, and a row on the ledger for each.
**Goes wrong:** a refund of the credit is still under way (a release is refused until it is settled); a credit was released and is then to go back (an order no longer refunds it, and it is paid out as any credit is, PAY-41); the payment paid a line and left the credit beside it (an order that names no lines takes the credit first, so the line that was given keeps its money).
**Needs:** PAY-24, PAY-10, PAY-41, QUE-3, SEC-59.

### W-17 Month end
**Who:** the treasurer.
1. Open the reconciliation for the month: the payments on the ledger beside each payment company's, and, where its API reports them, each payout, the lump it sent to the bank for many payments less its fees.
2. Look into each difference.
3. Nothing stands on the list Accounting postings, and the plugin's page shows nothing of the month waits (W-150). Match each payout's bank line in QuickBooks and prove each clearing account.
4. Run the tax report for the period (W-106), and read the sales at the Square register and on its invoices in Sales made elsewhere (W-103).

The reconciliation of step 1 is built. Square's and PayPal's payouts are read daily and set beside the ledger in two reports, each difference named. AffiniPay's API reports no payouts, so its list of charges and refunds is read daily and the ledger is compared with it payment by payment, in the same report of differences (`design.md` PAY-14). The register's sales of step 4 are built, and are counted in the tax report, the export and the other money reports that count them (W-103).

**Needs:** PAY-14, PAY-15, PAY-69, REP-4, QBO-7, QBO-8, QUE-3.

### W-90 A member moves to another payment company
**Who:** a member. **Starts when:** they choose a different way to pay on their Billing page in the portal, signed in (W-107).
1. The move replaces a saved method, so they reauthenticate (W-108).
2. They pick the other payment company and enter a payment method in that company's own fields.
3. In one step the new method becomes the one their renewals are charged to. The old method is removed at the old payment company.
4. Nothing else about the membership changes (PAY-45). Their next charge goes through the new payment company.

A card entered from a failed-payment link is W-6.

This is built in part. A member replaces their saved method on their Billing page, in the fields of the payment company that the checkout offers, and from then on their renewals are charged through that company, whichever company held the method before (`design.md` PAY-45 to PAY-47). Square and PayPal are both payment companies of the system, and the payment settings offer PayPal at checkout, for now (`design.md` D277, D294, PAY-4). PayPal's own button and card fields are built on the checkout page. Where the payment settings offer more than one company for saving a card, the page shows "Pay with" and the member chooses.

**Ends with:** the same membership, paid a different way.
**Goes wrong:** the new method is refused (the old one stays in use and the member is told); a payment was overdue (it is charged to the new method at once).
**Needs:** PAY-45, PAY-46, PAY-47, PAY-6, PAY-9, SEC-59.

### W-91 The hackerspace changes payment company
**Who:** the treasurer, a system admin, and every member who pays by a saved method. **Starts when:** the board decides to use a different payment company.
1. The new payment company's plugin is installed, set up and tested, and a system admin enables it (W-66).
2. In the admin's Payment settings, a system admin gives the new company a yes where the old one had one, and the old one a no (`design.md` PAY-4, ADM-18). From then on every checkout and every new saved method goes to the new company. Members who have not moved are still charged at the old one, by their saved method. Nothing is staged in the plugin.
3. If the two companies will hand saved cards over between themselves, that is arranged, and each member's new reference is recorded. Those members do nothing.
4. The hackerspace asks everyone else, in person, to save a method at the new payment company (PAY-9). Each does it themselves on their Billing page in the portal, signed in (W-90), which replaces the old method and orders its removal there.
5. The People list's filter of people with a saved payment method at a company not offered at checkout shows who has not moved. Nobody is charged by both, and nobody loses access because the move is under way.
6. The old plugin stays on, so refunds and disputes on past payments still go through it. Disable refuses it while it keeps a saved method or has anything not settled (INT-15), and a system admin disables it once nothing can come back to it.

Giving the old company its yes again undoes the move. The payment settings are built, on the server and on the admin's Payment settings page, and so is the People list's filter of who has not moved, which that page links to.

**Ends with:** every member paying through the new payment company, with their memberships untouched.
**Needs:** PAY-4, PAY-9, PAY-45 to PAY-51, INT-15, ADM-18.

### W-101 A legacy PayPal payment arrives
**Who:** the system; the treasurer when something does not match. **Starts when:** PayPal takes a legacy subscriber's payment and sends its notification.
1. The listener stores the message on the webhook queue and answers PayPal at once, as any incoming webhook is handled.
2. A job that a worker runs proves the message by sending it back to PayPal, checks that it was meant for the hackerspace's account, and sets aside one already handled (PAY-54). A subscription's messages are applied in the order of PayPal's own times, and an older one never undoes a newer.
3. It finds the member by the subscription's id. Failing that, it finds them by the payer's email address when exactly one person has it: nothing else is asked and nobody confirms the match. The id is then kept so the next notification matches directly, and the audit trail says the match was made by email (PAY-55).
4. The payment is recorded against the member's dues and their paid-through date moves forward.

**Ends with:** the member paid up, with nobody having touched anything.
**Goes wrong:** nobody matches, or two people share the email (the payment waits, whole, on the treasurer's list until it is assigned); PayPal does not confirm a message (it is discarded and counted); PayPal cannot be asked, or the settings that confirm a message are missing (the message is not refused: it waits and is asked about again, and while the settings are missing PayPal is answered so that it sends the message again, INT-9, PAY-55); a message holds what reads as a card's number, in any field but the one that holds PayPal's own id for the payment (it is refused and listed, for the treasurer to record by hand, and nothing of it is kept, PAY-55); PayPal reports a failed or skipped payment (a recovery case opens as in W-6, asking the member to fix it at PayPal or to save a card); no notification comes when one was due (the same case opens once it is some days late); the listener is down (PayPal sends again for up to four days).
**Needs:** PAY-52 to PAY-58, INT-9, INT-16, QUE-3, OPS-13, SEC-26, SEC-28.

### W-102 A legacy PayPal subscriber moves to a saved card
**Who:** a member who pays through a PayPal subscription. **Starts when:** they choose to. Nothing moves them by itself, and no admin does. No screen tracks the move.
1. They save a method as any member does: signed in, on their Billing page, in the payment company's fields, or by entering a card for anything they buy, a seat, storage or a donation. No method was saved before, so no reauthentication is asked (PAY-9). Nothing is charged.
2. They cancel the subscription at PayPal themselves. Until PayPal reports the cancellation, the subscription goes on paying as before, and the member system does not bill the membership. PayPal's own report ends the subscription, with its day (W-101). Where no report says so, an admin who has seen the end at PayPal records it through the API, and that does what the report does.
3. From the end on, the membership is billed here: its next renewal is charged to the saved method on the day after its paid-through date. From then on they renew like everyone else.

Where the move stands is worked out from the saved method and the subscription's record, and the API answers it. Nothing is stored for it, and no operation moves a member.

**Ends with:** one way of paying, and it is the one the member system runs.
**Goes wrong:** they save a method and never cancel at PayPal (they stay as they are, paying through PayPal with a method on file, and are never charged twice); a PayPal payment still arrives after the subscription ended (it is recorded as a credit and goes to the treasurer to refund or apply, never kept silently); the saved card fails on its first charge (W-6).
**Needs:** PAY-9, PAY-56, PAY-59, PAY-46, PAY-47, MIG-14.

### W-103 A sale at the Square register is read in
**Who:** the system; the treasurer reads the result. **Starts when:** someone buys something at the store, or gives a donation there.
1. Square takes the payment at its own register, as it does today.
2. The member system reads the payment in as a sale made elsewhere, kept beside the ledger's rows and written once (PAY-61), with the person if Square knows the customer and exactly one member matches. It has no payer, pays no invoice and changes nobody's status (PAY-63).
3. It is listed in the report Sales made elsewhere, on the channel Register, and counted beside the ledger's rows in income by type, the tax report, the accounting export, refunds and disputes and the board summary, beside dues and class fees. It is no payment of the ledger, so payments collected leaves it out. Money given back of it later is written as its refund, on the day it went back. A payment made on a Square invoice, as storage is paid today, is read in the same way on the channel Invoice and counted on lines of its own, Invoices paid elsewhere and Tax collected on invoices elsewhere, and is tied to no storage unit (PAY-64).

**Ends with:** one place to see what came in, with the store still run in Square.
**Goes wrong:** the payment was one the member system itself started at Square (it is known by its id and is not counted again); Square cannot be reached (the payment is read in on the next run, and nothing is lost).
These steps are built: a job reads the register's sales daily and keeps each beside the ledger, with its donation, and the money reports count them (`design.md` PAY-61).

**Needs:** PAY-61 to PAY-64.

### W-105 Someone gives a donation
**Who:** a member or a nonmember; the treasurer reads the result. **Starts when:** they open the donate page, or tick the donation line while paying for something else.
1. They choose an amount, and whether it is once or repeating.
2. They pay through the payment company's fields, alone or in the same payment as a seat or their dues.
3. A receipt is sent to them on the channels they chose, or by email to the address typed where they have no account, with the wording the treasurer supplied.
4. A repeating donation is charged on its day by the member system, to the method they saved. They stop it from the portal, signed in. A giver with no sign-in is sent the link to set up their sign-in once, when the first payment is confirmed, and each receipt says that it is stopped by signing in, with the address of the page where it is stopped.

**Ends with:** the donation in the ledger as a donation, counted beside the ones taken at the register (W-103).
**Goes wrong:** a repeating donation's card fails (they are told once, and it is tried again as a renewal would be, but it never affects their membership or their access); a nonmember gives once with no account (the receipt goes to the email they typed, and nothing else is kept beyond what the receipt needs); a nonmember with no account gives a repeating donation (the email they typed becomes their sign-in address and they are sent the link to set up their sign-in; where that address is on file, they are asked to sign in first and give as themselves).
**Needs:** PAY-18, PAY-6, PAY-61, SVC-8, MEM-4.

## Waiver

### W-18 Publishing a new waiver version
**Who:** a board member. **Starts when:** the waiver text changes.
1. On the waiver's page among the documents, its Text card's Publish version, they choose Text or PDF and enter the new text, or choose a PDF file of up to 5 MB, as its next version (AGR-1). Whether signatures expire with time is in the document's Signing card, saved by the page's Save, and it starts from what the agreement says now, so "no" is already chosen for an agreement that never expires.
2. They confirm. From then on, anyone signing signs the new version.
3. Everyone who signed an earlier version stays current. Nobody is asked to sign again because the wording changed, and no reader refuses anyone over it.
4. The record still shows which version each person signed.

Where an agreement is ticked as required for membership, it holds a membership's status until it is signed, and a tick made today reaches only what begins tomorrow or later. So ticking one sends nobody who has already joined back to pending (AGR-3, AGR-4).

Where the board member ticks "Require everyone to sign again" and gives the day, each person who signed only an earlier version is told, with a link to sign, and reminded from seven days before the day. Their profile shows the day. A person who has not signed the new version by then is no longer current (AGR-3). A member among them stays in good standing, and is refused by each thing that asks for the agreement, at a session's check-in, a door or a tool, until they sign (AGR-4). A person under 18 is told as well, and each guardian on record, each while their own part is missing (AGR-3, AGR-8). This is built.

Where signatures expire with time, a person whose signature is about to expire is told ahead, on the channels they chose, with a link to sign it again, within the days ahead an admin sets, once an admin turns the notices on. A person under 18 and each guardian on record are told for their own part (AGR-10). This is built.

This is built on the documents' screens: the list shows and filters Signing, a document's Signing card holds whether it must be signed and its terms, and an agreement's Text card publishes its next version and shows any version whole (`design.md` AGR-1, CNT-7). A save sent again after a lost answer makes no second version: the first answer comes back.

**Needs:** AGR-1, AGR-2, AGR-3, AGR-8, AGR-10.

### W-19 Recording a waiver signed on paper
**Who:** admins.
1. Open the person, choose the agreement and version, enter when it was signed.
2. For a person under 18, enter both names as signed: the person's own, and the guardian on record or the guardian's name. An old form with one name is recorded with that one, and the person is not current until the other part is given. A guardian on record is chosen and their name as signed entered too. A part already on record is refused, and where one part is refused neither is kept. Recording both is built, on the server and on the admin's paper form, which takes two parts where the person's agreements take a guardian's and one otherwise, where either part may be left empty.

**Needs:** AGR-7, AGR-8.

### W-130 Signing at the door
**Who:** the instructor of a session, or an admin who takes its attendance, and a person who has something left to sign. **Starts when:** the person is checked in, by a scan or by name, and is not current in a document the session asks of them (`design.md` AGR-4). A session asks each agreement required for classes and events, which at the hackerspace is the waiver, then each its place lists, and then each document its program asks, in the program's order (AGR-4, AGR-5, ACC-30).
1. The card marks them as arrived and puts them under Waiting for a signature, at the top of the roster, with what to tell them (W-95). Each row says what is left, by title.
2. The instructor shows a code for that one person on their screen. The person scans it with their own phone. Or, from the person's More, the instructor sends a link to the person's email address, shown in part, or to an address they type for that one message.
3. On their phone the person reads the whole document, ticks that they agree and types their name. For a person under 18 the page then asks a parent or guardian at the door to sign the same way, in their own name, and any name typed is taken. Only the part still missing is drawn (AGR-8).
4. The person is checked in the moment they are current in the last document the session asks: for a person under 18, once both have signed. Each code or link asks one document: the person's sheet offers a code and a Send for each document still to sign, and after one is signed the code's panel, drawn again by a reload or the next press, says what is left. The instructor goes on to the next person meanwhile, and a reload of the card shows them under Here.

**Ends with:** the person checked in, with a signature that names the signature request it was given through, who made it and, for a link, where it was sent.
**Goes wrong:** the code expires after its ten minutes, or a newer one is shown (the phone says it no longer works and to ask for a new code); the link is sent three times to one person or to one of their guardians, or too many links go out for the session in an hour (refused: show the code instead); the registration is canceled, or the day of the session ends at midnight (the request ends, and a link opened afterwards says it no longer works); no address is on record (the instructor types one); the person signs some other way meanwhile (the request ends, and they are checked in all the same); the session's attendance is submitted or the session is canceled (the request ends); the document is retired after the request was made (the request ends, and asks nothing).

Built, on the server and on the reference frontend: the code and the link, the page on the person's phone, the controls on the instructor's card and on the admin's attendance page, and a guardian's signature for a person under 18 in any name typed (`design.md` AGR-6, AGR-8). The phone's page takes the child's own part and the guardian's, in either order, and says who signs next, and the card says which part is missing. The practice session shows each of them and sends nothing (`design.md` EVT-48). The card and the attendance page show the session's documents at the top (AGR-6).

**Needs:** AGR-5, AGR-6, AGR-2, AGR-8, ACC-30, SEC-32, SEC-14, EVT-9, POR-12, EVT-11, MEM-21, CNT-7.

## Store items

### W-20 Taking a storage tote or pallet
**Who:** a member in good standing. **Starts when:** they open Storage in the portal.
1. They see what is offered, the price and how many units are free.
2. They choose one and confirm. A free unit is assigned and shown: "Tote 14, rack B".
3. They are charged for the days up to their next billing day. From then on the item is billed on that day, on its own term, with whatever else is due then (PAY-33).

**Ends with:** a unit with a known holder and a paid-through date, in the payer's billing with the membership.
**Needs:** SVC-1 to SVC-4, SVC-12, PAY-5, PAY-32, PAY-33. **Open:** question 14.

### W-21 No unit is free
1. The member joins the waiting list on the sold-out item's page, and sees their place in line.
2. When a unit frees, the first person waiting is offered it for a set time, then the next.
3. The offer is first on the Store, under Offered to you, and on the item's page. They buy it there, or turn it down with No thanks.

Built, every step.

**Needs:** SVC-10.

### W-135 Items that go with a class
**Who:** an admin who manages the Store and one who manages programs, then a person who is registered. **Starts when:** a program has things to sell with it: a kit, spare blades, the tool used in the class.
1. The admin makes each item in the Store, with who may take it and its prices. For an item sold only with a program, they turn off Shown in the Store: it is then on no Store page and in no search of the Store.
2. On the program, a class or an event, the admin lists the items that go with it. Any item can be listed, one the Store shows as well.
3. A person opens a registration of theirs, for a session still to come or one that is over, and presses Store items. The Store opens kept to the items of that session's program.
4. They buy an item there as any item is bought. It is paid for apart from the seat, and canceling the registration gives back nothing of it.

Built.

**Ends with:** an item bought through the Store, found from the program it goes with.
**Goes wrong:** a person who is not registered has the address (they see the items, and whoever may take an item takes it: the filter is no protection and is not meant as one); an item is for members and the person is not one (the item's page says so, as on any Store page).
**Needs:** EVT-45, SVC-13, SVC-1, SVC-2, POR-20.

### W-138 Looking over the units
**Who:** a shop steward, or an admin who manages the Store. **Starts when:** they want to know which storage places are free, or what needs doing.
1. They open Units, beside Store in the Set up part of the admin's menu. Every numbered unit of every item is a tile under its item, by location and number, in the color of its state: paid, overdue, to clear, offered, free or out of use. Each item says how many it has of each and how many people wait.
2. They keep the board to one item, one state or one location: every unit to clear, or every free pallet space.
3. A tile opens the unit: who holds it and the day it is paid through, the day it is to be cleared by, the notices sent about it, and Confirm empty where it is to be cleared.

**Ends with:** the free places and the places that need clearing seen on one page.
**Needs:** SVC-14, SVC-12, SVC-15, SVC-10.

### W-22 A recurring item expires
**Who:** the system and a shop steward. **Starts when:** a recurring item's paid-through date passes without renewal.
1. The member was told ahead, and is told again now. In grace, or once expired, they or their payer may renew it (`design.md` SVC-4). A unit no longer included is renewed by Keep it on the card Recurring; there is no screen yet to renew any other.
2. After the grace period the recurring item is **expired**, and the admin channel is told, with its unit.
3. From the day the holding ended or expired the unit is to be cleared, and the units board shows it so, with the day it is to be cleared by: the item's number of days later. The holder is told at once, a week before that day and on it, each time only while the unit is still to be cleared. A holder who renews in time holds it again.
4. Past the day, a steward deals with what is left under the storage rules, confirms the unit empty and says in a line what became of it. The unit is free again, and the next person waiting is offered it.

**Needs:** SVC-4, SVC-6, SVC-7, SVC-8, SVC-10, SVC-14, SVC-15, NTF-4, QUE-3, SLK-6.

### W-23 A tote that comes with a plan, a role or a certification
1. A member moves to a plan that includes totes, or is given a role or a certification that does. A role held for one area counts. They can take that many units without charge. A plan's units are for the membership as a whole: any person on the plan takes one until all are taken, so a Family plan's household shares them.
2. A plan's included units stop when the membership's paid time on that plan expires, then have the item's usual grace. A role's end when the role is no longer held, and a certification's when it stops counting. The holder is told before the unit can expire. The member can keep one by renewing it, which charges it.

Built, on the server: a plan's, a role's and a certification's included units, the take that charges nothing, the term, the notice when one is no longer included, and keeping one by renewing it. On the screens: the rows of plans, roles and certifications on the item's page, what each holding is included with, and Keep it, which charges the total it showed (`design.md` SVC-4, SVC-11).

**Needs:** SVC-11.

### W-24 "Whose tote is this?"
1. A steward looks up the unit number on their phone and sees the holder and whether it is paid.

**Needs:** SVC-12.

## Access

### W-25 Putting the badge on a phone
**Who:** a member. **Starts when:** they open the portal signed in on a phone for the first time (W-107).
1. The portal suggests installing to the home screen.
2. The phone creates its key. The public half goes to the server, which records the enrollment. Being signed in is all that is asked.
3. When they open the badge, from the button in the header or the tile on the home, it appears with no network needed, even at the first tap, and changes every few seconds. From then on it works without signal, however long the phone stays offline.
4. The member is told on every channel they have that a new phone was enrolled, and the reader's display says so at their next badge-in.

**Ends with:** a phone that is a badge, and stays one when its sign-in session expires.
**Goes wrong:** the phone cannot make the key (the portal says so and asks them to update the browser, and they use the access card meanwhile); the phone's clock is wrong (the portal says so); the member already has the set number of phones enrolled (they revoke one first, W-30); it is tried from a link in a message (it cannot be done there, since the member is not signed in); the member did not enroll that phone (the notices tell them, and they revoke it, W-30); they sign out on the phone (its key is discarded and the enrollment revoked, and they enroll again after signing in).
**Needs:** ACC-5, ACC-26, ACC-28, NTF-9, POR-2 to POR-5, POR-23.

### W-26 Entering the building
1. The member taps their access card at the door's reader, or shows the badge on their phone if the reader has a camera.
2. The reader sends the one thing it knows, the credential it scanned, in one request. A card's number is brought to the same one form as at assignment before it is matched, so a reader that sends it without its leading zeros, or in small letters, still finds the card (ACC-6). The server decides and answers true or false. Among what it asks at this door is the orientation, which the building marks as required (CERT-2), each agreement the place requires, which here is the liability waiver, ticked as required for entering the building and using tools (AGR-4, ACC-30), and the person's age against the door's line, with their guardian's scan where the line asks one (`design.md` ACC-2, AGE-5). It asks nothing of an ID check.
3. The door opens. The display greets them, with a notice if something needs their attention.

That is built: the door reads what its place requires, and where no area lists an agreement it asks none (ACC-30).

**Goes wrong:** the person is not current in an agreement the place requires ("Not signed yet", "Sign on your phone"); a person the agreement is not for, as a visitor on a pass is not for a waiver for members, is not refused for it (`design.md` AGR-4); nor is a member who came from the import and the day the settings name for asking them has not come (MIG-24); the person is too young for the door, or their guardian has not scanned in first (W-87); the member's plan does not grant this area ("Not on your plan", "Ask about plans"), or it is outside the plan's or the area's hours ("Outside hours", with when it next opens) (ACC-2, ACC-16); a plugin's rule refuses ("Not allowed now", or "Can't check now" where it could not answer) (ACC-2, step 8).
**Needs:** ACC-1, ACC-2, ACC-4, ACC-6, ACC-8, ACC-13, ACC-16, ACC-21, ACC-30, AGR-4, AGE-5, CERT-2, MEM-3, MIG-24, API-11, OPS-2, INT-10, SEC-68.

### W-27 Using a tool
1. The member badges on at the tool's reader. The server checks the certifications that the tool lists, and those that each area it is inside asks, the agreements that its area and each area above it require (ACC-30), and the line for the member's age in force at the tool, the strictest of its own and each area's above it (ACC-2, CERT-2, AGE-5).
2. Power comes on and a tool session starts.
3. On a tool set to "on only", it switches off by itself after its set time. On a tool set to "on and off", the member badges off or presses Done, and a time limit ends it if they forget. Either way the tool session is recorded.

A tool is a record, and a reader is located at it (W-32). Tool sessions are built on the server and in the reference reader: an allowed scan opens one, the holder's scan again ends one that runs on and off, answered "Session ended" with its length, and extends one that runs on only, and the reader ends one at Done or its time (`design.md` ACC-9). A tool's form sets its way and time, and a tool's page lists its tool sessions. A tool session announces `toolSession.started` and `toolSession.ended`, and a tool session whose time ran out with nothing reported is announced ended by a job a minute after its limit. A tool session open at closing runs to its own limit, and a scan that would extend it outside the hours is refused (ACC-16).

**Goes wrong:** someone else has a tool session (`inUse`, "In use"); the tool is out of service (`outOfService`); the member is not certified, has an agreement of the place still to sign that is for them (`design.md` AGR-4), or is too young or without their guardian (W-28); the member's plan does not grant the tool's area, or it is outside the hours (ACC-2, ACC-16); a plugin's rule refuses (ACC-2, step 8).
**Needs:** ACC-2, ACC-8, ACC-9, ACC-16, ACC-30, CERT-2, ACC-12, AGE-5, AGR-4, INT-10.

### W-28 Refused at a reader
1. The reader shows the first reason in two short lines, which are the server's words: "Not certified / Take Laser Basics".

Every reason of `design.md` ACC-3 is answered: among them a person's status, a code that belongs to nobody, a session pass, out of service, a tool in use, hours, the certifications, an agreement the place requires ("Not signed yet" / "Sign on your phone", ACC-30), age ("Not old enough" / "Ages 16 and up", "Birth date needed" / "Ask an admin", "Guardian needed" / "Guardian scans first") and a plugin's rule ("Not allowed now" / "Ask an admin", or "Can't check now" / "Ask an admin" where the rule could not answer). A refusal never names the person (proposed, `design.md` ACC-8).

**Needs:** ACC-3, ACC-8, ACC-30, AGE-5, AGR-4, INT-10.

### W-29 The network is down
**Starts when:** the building's network, or the server, is down. Losing the internet alone changes nothing at a door or a tool, because the server is inside the building.
1. A reader cannot reach the server. It keeps its latch off, refuses every new scan, and its display says why.
2. A door or a tool it held unlocked locks at once (W-39, W-139).
3. A tool session opened before runs to its own time, or until Done.
4. When the network returns, the reader's next heartbeat finds the server, and scans are decided again.

A cached list for an outside door, and decisions taken offline, are later (`design.md` ACC-11).

**Needs:** ACC-11, ACC-23, EVT-39, INT-14, SEC-24, OPS-1.

### W-30 A lost phone or a lost card
1. From any signed-in browser the member revokes the lost phone's enrollment. An admin who holds the permission to revoke another person's enrollment can revoke it for them.
2. The lost phone was signed in as well, so the member ends that sign-in session, or signs out everywhere (W-107). As the setting starts, signing out everywhere also revokes every enrollment.
3. For a card, the membership role replaces the lost card with a new one, in person. Another card the member holds is not touched, since a person can hold more than one. With no new card to hand, the lost one is unassigned by itself, under the same permission.
4. The lost credential is refused from that moment. The member is told on every channel they have that their card changed.

**Needs:** POR-5, POR-16, ACC-6, ACC-18, ACC-28, SEC-21, NTF-9, PRM-3.

### W-31 A broken tool: reported, out of service, back in service
1. A member reports the problem from the portal, or from the link on a Slack post. That link carries no authority: it opens the report form in the member system, where they sign in. The report goes to the tool's shop steward and its channel.
2. A steward marks the tool out of service with a reason, on the Tools page or the tool's own page. Every reader located at the tool refuses everyone, and its display says "Out of service" with the reason. The people allowed to maintain the tool pass the mark, which is phase 4's.
3. When it is fixed, the steward returns it to service. The channel is told.

An area is marked and returned in the same way. The mark, the refusal and what the reader shows are built (`design.md` ACC-12). Reporting a problem, telling the channel and passing a mark are not built yet.

**Needs:** ACC-19, ACC-12, SLK-5, SLK-8, QUE-3.

### W-32 Putting a new reader into service
**Who:** the shop steward of the area the tool or area is inside, or a system admin. An area at the top, such as the building with its front door, and what is in no area are a system admin's. A system admin makes each area at the top on the Areas page, and gives a shop steward a role limited to their area, with Add steward on the area's page or from the person's roles (W-65).
1. Before the first hardware, a system admin sets the building's network: the list of network ranges the hackerspace counts as its own. The list starts empty, and while it is empty Set up is drawn disabled, with "Set the building network first".
2. The steward or the system admin sets up the tool or area on the Tools page or the Areas page, a door to the shop included: its name, the shop it belongs to, the certifications attached to it and, for an area, which of them it marks as required (CERT-2). An area also lists what a person must have to be there, agreements signed and the ID check, which every area and tool inside it then asks too, and which are saved with a reauthentication (ACC-30). A tool also names the area it stands in. Which credentials are read there is the reader's own matter, and no area is marked as an outside door (`design.md` ACC-4, EVT-34).
3. On the Hardware page they press New hardware, or New hardware here on the tool's or the area's own page, and give, with a reauthentication (W-108), the reader's type, its name, its location, its screen and its settings.
4. They press Set up, with a reauthentication. It makes the reader's key by the operation that makes any key, tied to the reader and filled in with the reader's preset: the permissions of a reader, its pace, which is how often it is expected to call, and the building's network as its allowed network. Making a key asks the permission to manage keys, beside the permission to manage the hardware. The page shows the key once, as text, with the server's address, and as a QR code that holds the key, one space and that address.
5. A reader that is not on the network yet is given Wi-Fi in the same step: beside the key they type the network's name and password and choose its security, and the QR code is drawn again with the network in it. Left blank, the reader keeps the network it has. Nothing typed there is sent to the server or kept. They hold the QR code up to the reader's own scanner. A reader with no network yet says it is joining the network, and checks the key by itself once it is on. The reader checks the key by reading its own state, and keeps the key and the address only when the server takes it.
6. The reader reads its own state: its key's name, what it holds now, how often it is expected to call, its location, and what it is told to show. So it learns before any scan whether it may check. It goes on reading it, at least twice in its expected time, and that is its heartbeat. With each one it tells the server the port at which it takes hooks. From then on the server tells it of a change by a hook, sent to the address the reader called from, and it reads its state at once (`design.md` HW-7).
7. The Hardware page shows the reader as online, with when it was last seen and the version of its software. System admins see the new key in their daily summary.
8. A test scan with an admin's badge confirms the relay acts.

A legacy reader is put into service in another order, since it has no scanner and is sent its key (`design.md` HW-4). It is added at an area. A system admin then sets `legacyHardwareServerAddress`, the address at which legacy hardware reaches this server over plain HTTP, and turns on the setting that lets legacy hardware call over plain HTTP, with a reauthentication, which is refused until a piece of it is added. The reader is switched on, and within its first hour they press Set up, type its address on the building's network and press Send: the server makes its key and sends it there with the reader's settings, and the page says whether the reader took it. Its pins and how long a card opens the door are set in its page's Settings (`design.md` HW-17). From the moment the setting is on the Hardware page carries a red banner, and it goes when the last legacy reader is revoked or retired, since the setting turns itself off (`design.md` SEC-68). This is built.

A check-in tablet is set up the same way, and its key is scanned or pasted on the frontend's set-up page. A wall display takes its key on its command line (W-119). Building a reader is W-89. A reader is moved to another tool or area on its page, by its Location, with a reauthentication: its key does not change, and each earlier scan keeps the place it was made at. This is built: tools and areas are records, a reader is located at one, and a shop steward sees and adds only in their own area (`design.md` section 10.8). The certifications attached to a tool or an area are phase 4's. What an area lists for a person to be there is set in the group Requirements of the area's page, which lists its own and those of each area above, and a tool's page lists what it takes from its area (`design.md` ACC-30). Not built yet: a steward whose role is limited to their area setting up a reader, since its key is given a permission they hold only there (ACC-7).

**Goes wrong:** the person setting up does not hold the permission to manage keys (Set up is drawn disabled, with words, and someone who holds it sets the reader up); a key is made for a reader that already holds a working key (refused as `takenByAnother`: Replace key sets it up again, W-70); a new key is shown to a reader whose own key works (it takes the key only in the first hour after it is turned off and on, and after that hour it changes nothing and says so, `design.md` HW-4); the page that shows a key after Replace key is loaded again (the key is replaced again, and the new one is shown); the QR code is photographed (the photograph is a working key until the key is revoked, and while the key names the building's network it works only from there: the key is revoked or replaced, W-70); the reader calls from an address outside its allowed networks (refused, and it alerts); the reader sends a type of credential it does not read, as a card's number from a reader that reads only badges (answered as a code that belongs to nobody); a steward tries to add hardware outside their own shop (refused, as for a place that does not exist); the tool or area already has eight pieces of hardware (refused: one is moved away first); the reader is not seen within its pace and ten seconds (the page shows it as offline, and it is announced and put on the Gone quiet list); the reader calls from an address the server may not send hooks to, one outside the building's network (the report is refused, the reader shows a fault, and changes reach it at its heartbeat); the reader is switched off (nothing is sent to it, it reads offline, and when it comes back it reads its state first); plain HTTP is off (the legacy reader is refused, opens for nobody, and the refusal alerts).
**Needs:** ACC-7, ACC-10, ACC-24, ACC-29, ACC-30, CERT-2, HW-1 to HW-7, HW-17, ADM-16, API-22, INT-14, PRM-5, SEC-22, SEC-28, SEC-59, SEC-60, SEC-65, SEC-68.

### W-89 An admin builds a reader for the laser cutter
**Who:** an admin, who builds the reader, and the laser's shop steward. **Starts when:** the laser is to be opened only to people signed off on it.
1. The builder gathers the parts listed in `design.md` section 10.7.
2. The shop steward sets up the laser as a tool in their area: the certification it requires and its line for each age band.
3. The shop steward adds the reader on the Hardware page, located at that laser, with a reauthentication, and it is set up: the page shows the builder the reader's key once, as text and as a QR code (W-32).
4. The builder sets the scanner to serial mode, wires the relay into the laser's enable circuit so that off means disabled, and loads the reader's program, which is the reference reader (`design.md` ACC-23, which answers question 19). The reader scans the QR code, checks the key with the server, and keeps the key and the server's address. The program checks the server's certificate, trusting the authority that issues it.
5. They run three tests: a person signed off (the laser is enabled, and Done disables it), a person not signed off (red light, "Not certified"), and the network cable out (the laser stays off).
6. The reader shows on the Hardware page as online, with when it was last seen and the version of its software, and the laser's tool sessions start to appear on its record.

This is a reader as phase 4 delivers it. Before then a reader on a bench is tried against the first slice of access (`design.md` section 18). The laser's tool sessions are kept from its first allowed scan, and Done ends one at the server. The page that shows them on its record is not built yet (`design.md` ACC-9).

**Ends with:** a laser that runs only for members signed off on it, and a record of who used it and for how long.
**Goes wrong:** the scanner changes characters (it is in keyboard mode; switch it to serial); the badge will not scan (the phone's clock is wrong, or its screen is dim); the reader is tried away from the building, as on a bench at home (refused: its key's allowed network is the building's); the reader is taken (the steward revokes it, W-70).
**Needs:** ACC-7, ACC-8, ACC-9, ACC-11, ACC-23, ACC-24, ACC-29, HW-3, HW-4, INT-14, SEC-22, SEC-24, SEC-57, SEC-59, SEC-60.

### W-117 An admin types what a reader shows while it waits (*Proposed*)
**Who:** an admin who may manage hardware. **Starts when:** a reader with a screen should say something while nobody is scanning, such as where the person is and what to do there.
1. The admin opens the reader's page and types, under Screen, what its screen shows while it waits: the name of a screen that the reader's program knows, and a few short lines of words for it.
2. The words are kept with the hardware, and the change is recorded as any change to hardware is.
3. The server tells the reader by a hook, and the reader learns them when it reads its own state (W-32), and shows them until a person scans. After an answer it goes back to them.

This is proposed, and is built (`design.md` HW-9). The words that the server works out itself, and a screen's name on the access check's answer, are not built yet.

**Ends with:** a reader that says what the hackerspace wants said, with the words kept on the server and not in each reader.
**Goes wrong:** no words are set (the reader shows the words in its own settings); the reader's program does not know the screen's name (it shows the lines it was given, plainly). Both are the reader's own rules (`referenceReader/README.md`).
**Needs:** HW-7, HW-9, ACC-8.

### W-119 A wall display shows who is in the building
**Who:** everyone who comes in; an admin, in an emergency. **Starts when:** a person is let in at an outside door.
1. A system admin adds a wall display as hardware and chooses Who's here as its Screen on its page. Set up shows the display's key once, and on the device the admin runs the program with `-setUp` and types the key with the server's address once. The program reads it from its input, never from its arguments, and keeps it only when the server takes it (W-32).
2. A person scans at an outside door and is let in. From that moment they are on the roster of who is in the building.
3. The wall display shows the roster: each person by their display name, shortened to fit. Everyone is named, with no exception: a person under 18, a nonmember who came in on a session pass, and every member. It is a safety roster, so that in an emergency it is known who is inside.
4. Any later allowed scan in the building, at a door or a tool, keeps the person on the roster. Nobody badges out: a person leaves the roster a set time after their last allowed scan.
5. An admin who holds the permission reads the same roster on the admin screens.

This is built: the wall display on the server, its screen chosen on the Hardware page, and the reference wall display on its device (`design.md` HW-14).

**Ends with:** a roster at the entrance of who is in the building, read from the access record, with nothing stored.
**Goes wrong:** a person came in behind someone else and never scanned (they are not on the roster); a person left hours ago (they stay on it until the set time has passed); a member's script or a key asks who is in the building without the permission (refused: only a wall display showing who's here and whoever holds the permission read it, a token or a key included); a wall display whose screen is another asks for the roster (refused); the display's key is used from outside the building (refused); the display cannot read the roster for five minutes (the names are cleared, and it says when they were last read); a visitor at the entrance reads the names (accepted by the project lead, `design.md` HW-10).
**Needs:** HW-10, HW-9, HW-14, ACC-13, ACC-29, SEC-60, SEC-67, PRM-14.

### W-120 A person signs at the entrance tablet
**Who:** a member, or a nonmember with a session pass, with no admin. **Starts when:** a person arrives who has not signed what the building requires, or whose signature has expired.
1. They scan a badge or a session pass at a check-in tablet that is not pointed at a session.
2. The tablet opens the first agreement its place requires of them that they have not signed, whole, on its own page (`design.md` AGR-4).
3. They sign. A parent or guardian signs with a person under 18.
4. The tablet says what is left, and they scan again for it.
5. It shows nothing of them once they finish, cancel or leave it a minute.

The station may be a wall display whose screen is Sign an agreement, which shows the same pages (`design.md` HW-14). This is built, on the server and as pages of the reference frontend (`design.md` HW-12).

**Ends with:** a signature on the person's record, which says it was signed at a check-in tablet and which type of credential was shown.
**Goes wrong:** nothing is left to sign (the tablet says so, and nothing is kept); the code is unknown, an access card, or a pass that no longer works (the tablet says it is not known and names nobody); someone signs with another person's badge or pass (the signature is in that person's name, `design.md` HW-12); a person has no badge and no pass (the tablet says to ask an admin, W-1); the person walks away mid-form (the tablet clears itself after a minute untouched).
**Needs:** HW-11, HW-14, HW-12, HW-13, ADM-8, AGR-2, AGR-5, AGR-8, ACC-30.

### W-133 An admin updates the readers
**Who:** a system admin, or an admin who may manage all hardware, who uploads a release; an admin who may manage a reader, who orders it. **Starts when:** a new version of the reader's program is ready.
1. Once, before the first reader is set up, a system admin makes the reader type's signing key with `mh hardware make-release-key --type=reader`, and the public half it prints is installed on each reader when it is set up (`design.md` HW-15, W-32).
2. On the Hardware page, under Releases, the admin chooses the Type, the File and its Version, and presses Upload, with a standing reauthentication. The release joins the table, with its size, when it was uploaded and who uploaded it (HW-15, SEC-59).
3. On one reader's row they press Update. The form "Update" and the reader's name opens with the newest Version chosen, and they press Update, with a standing reauthentication. The reader's Version column shows Update pending, with the version and when it was ordered (HW-15).
4. The server tells the reader by a hook, and the reader reads its state, or it does so at its next heartbeat. From that read the reader learns the order, waits a random time of up to a minute, fetches the program and its signed statement with its own key, checks the signature against the public half it holds, and installs the program once it is idle (HW-7, HW-15, ACC-23).
5. The reader restarts into the new program and states the new version on its calls. That ends the order, the Version column shows the new version, with no badge, and the release is marked Installed under Releases (INT-14, HW-15).
6. Once the release has run well on that reader, the admin presses Update all beside New hardware. The form "Update all readers" offers only a release some reader already runs, the newest chosen, and they press Update. It orders the release onto every reader that the admin manages, that holds a working key, that was seen in the last 24 hours and that runs neither a higher version nor that one, one order for each, and the page says how many: "Update ordered for 4 readers." (HW-15).
7. Where the release proves bad, the admin goes back one reader at a time: on each reader's Update they choose the earlier version, which says that it goes back from the version the reader runs. The order records the version it goes back from, the statement says so, and the reader goes back (HW-15).

All of it is built, on the server, on the Hardware page and in the reference reader. It is not yet tried on a bench reader against the server, forward and back. A reader built before it took its order from the state read is updated by hand once (`design.md` HW-15, ACC-23).

**Ends with:** every reader running the release the admin chose, with no visit to any of them.
**Goes wrong:** no reader runs the release yet (Update all is drawn disabled, with "Update one reader first"); no release of the reader's type is uploaded (Update is drawn disabled, with "Upload a release first"); the reader's version moved since the form was drawn (refused, and it is ordered again; Update all says how many of how many were ordered, with the first refusal, and its form stays open); the reader states a version that was never uploaded, and an earlier release is ordered (the order goes back from none, the reader refuses the lower version, and the order ends not taken); the reader does not take the update within 24 hours, or takes it and its new program never reaches the server (the order ends, and the Version column says the update was not taken, with the last fault of the update the reader reported, until the next order; a program that reaches no server is put back after five minutes or three starts); the program's own version differs from the one typed (the reader puts it back and refuses that version from then on, so the corrected program is uploaded as a new version); the signature does not match, because the type's key was replaced and the reader holds the old public half (the reader refuses every update until the new public half is installed by hand); the admin deletes a release a reader runs (refused); the release is deleted (every order that names it ends, and nothing already signed is withdrawn, `threatReview.md` section 18).
**Needs:** HW-2, HW-7, HW-15, ACC-23, INT-14, SEC-4, SEC-59, SEC-64, ADM-16.

### W-139 An admin unlocks a door or a tool by hand
**Who:** an admin who may unlock hardware, or the shop steward of the area the hardware is in. **Starts when:** a door should stand open for a while, or a machine should run with nobody signed in: a delivery, an open house, a repair.
1. The admin presses Unlock on the admin home, or Unlock in the More of the hardware's own page.
2. The form opens in place. From the admin home it lists the doors and tools by name, one choice for each piece of hardware the admin may see. One that cannot be unlocked is drawn disabled, with a few words that say why: it has no location, is out of service, offline, not set up or revoked, or it has no lock.
3. The admin picks the door or tool and gives the time, in hours and minutes, up to the organization's limit. The form says that anyone can use it until then and that nobody is recorded. The admin may be asked to confirm it is them (W-108).
4. The server keeps the unlock on the hardware's record, with who made it, and tells the piece by a hook. The piece reads its state and holds its latch: the door is open, or the machine is on. Its screen says Unlocked.
5. The Hardware page, the piece's page and the page of its tool or area say that it is unlocked, until when and by whom. At a tool they say that anyone can use it with nobody signed in.
6. At the end the piece locks by its own clock. To end it sooner the admin presses Lock on the piece's page.

**Ends with:** a door or a tool unlocked for a set time and locked again, with one entry in the audit trail and one in the access record that say who unlocked it and until when. Nobody who came in, or used the machine, is on any record.
**Goes wrong:** the time is over the limit (refused); the place goes out of service meanwhile (it locks, and stays locked while that lasts); the piece is moved, or its key revoked (the unlock ends with that change); the piece loses the server (it locks at once, W-29); a session holds the same door or tool unlocked (Lock ends the admin's unlock alone, and the page says that the session still holds it, and until when); the hook is lost (the piece learns of the unlock at its next heartbeat, within a minute).
**Needs:** HW-16, HW-7, HW-5, HW-6, EVT-39, ACC-1, ACC-9, ACC-12, ACC-13, ADM-16, QUE-1, PRM-5, SEC-59.

### W-140 A camera at a door reads a badge
**Who:** a member, or a nonmember with a session pass, at a door with a camera; an admin and a system admin, to set it up. **Starts when:** a person holds their badge or session pass up to the camera at the door.
1. Once, a system admin installs the camera barcode reader program on the server host (`design.md` HW-18). For each camera an admin adds a camera barcode reader on the Hardware page, located at the door's area, and on its page sets its settings: the camera's type, address, user and password, the door it opens and for how long, and what the camera says. The password is drawn empty with Set beside it once it is set (HW-17).
2. The admin presses Set up. The key is shown once, and on the host the system admin runs the program with `-setUp` and types the key and the server's address. The program checks the key with the server and keeps it (HW-4).
3. The program reads the camera's settings with that key and watches the camera. A person holds up their badge or session pass, on a phone's screen or on paper.
4. The program decodes the code and asks the access check, as a reader does (ACC-8). On a yes it unlocks the door set on the camera for its seconds, as an admin's unlock does, and the camera says its words or plays its message. On a no nothing opens and the camera says the refusal's words.
5. The access record has the check, with the person and the door's area, and the unlock with the camera's key as who made it (ACC-13, HW-16).

The server's part and the Hardware page are built, and the reference program is built. It is not yet tried on a real doorbell.

**Ends with:** the person through the door, recorded, and the door locked again a few seconds later by its own reader.
**Goes wrong:** the code is not current or not the person's (refused, and the camera says so); the camera cannot be reached (nothing is read, and the camera barcode reader's health says so); the door is offline or not set up (the unlock is refused, and the health says so); the server cannot be reached (nothing opens); the camera's password changes (the admin types the new one on the page, and the program reads it at once by its hook); a code shown twice in a row (asked once).
**Needs:** HW-18, HW-17, HW-16, HW-2, HW-4, HW-7, ACC-8, ACC-13, ACC-24, SEC-59, SEC-60.

### W-33 Another system asks whether a person may use something
1. Another system asks "may this person use this tool now?" with its integration key, which may make the access check.
2. It makes the same access check a reader makes, saying it is only asking, with a scanned credential or with the person and the tool or area. It gets the same answer and reasons.
3. Nothing opens, and no tool session starts, is extended or ends. The check is recorded in the access record, marked as an ask, and left out of what counts visits.

This is built, on the server and on the Access record page, which marks an ask and filters by it (`design.md` ACC-14).

**Goes wrong:** the code belongs to nobody (answered and recorded as at any check).
**Needs:** ACC-13, ACC-14, ACC-24, API-7.

## Certifications

### W-34 Setting up a certification, its class and what it unlocks
1. Create the certification: name, how long it stays valid, the area it belongs to or none (CERT-1), what permissions it carries, which only a system admin sets (PRM-3, PRM-7, W-132), its requirements, which are what a person must have to be granted it: agreements signed, the ID check, a credential (CERT-15). It starts with no requirements.
2. Create the class that grants it, a program of type Class: its description, where what to bring and wear and the materials are written, its picture, the certifications required first, the pricing levels with their prices and materials fees (EVT-43), the length and the seats that every session of it takes, the terms each new session of it starts with, when registration closes, the full refund's deadline and the cancellation fee after it (EVT-7), and the certification its teacher must hold. A class may grant more than one certification. Name a Slack channel for it, if it should have one, following the people who complete it or the holders of a certification it grants (SLK-12). Choose its roster type, the page its sessions' instructors use: Standard roster, where it starts, or Onboarding for the tour (EVT-1).
3. If it expires, add it to Refreshes certifications on its refresher class's page; the certification's page shows the class that grants it and the one that refreshes it, read only (CERT-1).
4. Attach it to each tool and each area it is for (CERT-2). Who may come into an area follows from that, and nothing more is set for a door. On an area it can also be marked as required, as the building marks the orientation, and it is then granted only to a person who also meets what that area requires (ACC-30).
5. On the class, and on each tool and area, set the line for each age band: alone, with a guardian present, or not at all. The screen shows who each choice lets in before it is saved. A tool's and an area's lines are set in the group Age rules of its page (`design.md` AGE-4).

A class's name, description, prices, materials fee, length and seats, as one pricing level, are built with the first slice of the Events area (W-39), and its roster type is built. What it requires, what it grants and its pay arrangement come with the rest of phase 3 (EVT-1). Its directory sync is on the class's page, in the card Synced program directory: Sync to {service} leads to the page that adds a directory sync, with its directory fixed to the class, where the class's completers or the holders of a certification it grants are chosen (SLK-12).

**Needs:** CERT-1, CERT-2, CERT-3, CERT-5, CERT-7, CERT-11, CERT-15, ACC-30, EVT-1, EVT-7, AGE-4, AGE-10, PRM-3, PRM-7, PRM-13, SLK-12.

### W-35 Signing a person off by hand
1. A person allowed to grant the certification opens the member, chooses it, adds a note and confirms.
2. Where the member does not meet every requirement of the certification, what an area that marks it as required requires among them, the grant is refused and the form comes back with a warning that names each requirement missing and what requires it. A person who holds the permission to grant through a role presses Grant anyway. It is granted, the grant records what was unmet, and the member's certifications and the certification's holders show it as "Granted without:" and each (CERT-15, ACC-30).
3. The member is told and can use what it unlocks at once, each door and tool still asking what it asks, the agreements its place requires among it.

**Goes wrong:** the certification carries permissions that the person granting does not hold through a role, or they try to grant it to themselves (refused, PRM-7); the person granting holds the permission only through a certification, and the member does not meet a requirement (refused, naming what is missing, and Grant anyway is drawn disabled with the server's words, CERT-4); another certification is chosen after the warning (the warning hides, and a plain grant is sent).
Built: the refusal, naming what is missing, with what an area that marks the certification as required lists, and the warning, the grant anyway and its record, on the server and on the admin's screens (CERT-4, CERT-15).
**Needs:** CERT-4, CERT-13, CERT-15, ACC-30, PRM-7. **Open:** question 24.

### W-36 Renewing a certification, before or after it expires
1. When the renewal window opens, the member is told that the certification is due for renewal, with the ways to renew it and the next refresher session, and what stops with it: each permission it carries, in that permission's own words for a member, and each role that needs it (CERT-8). It still counts.
2. If no refresher is scheduled, their need counts on the demand board, and the events role sees it.
3. The member renews: by the refresher, by retaking the class, or by a new grant from someone permitted to give it. Renewing early costs nothing, and a renewal asks none of the certification's requirements (CERT-7, CERT-15).
4. If they do not, it expires by the date. The reader refuses with `certificationExpired`. Where the class's channel follows the certification's holders, they are also taken out of it (SLK-12). What it carried stops at the next call, and so does a role that needs it (CERT-6, PRM-7). For a set time it can still be renewed in the same way.
5. After that it has lapsed, and has to be earned again from the start.

**Needs:** CERT-6, CERT-7, CERT-8, CERT-13, CERT-15, EVT-20, SLK-12, PRM-7. **Open:** question 24.

### W-37 Earning a certification from an online class (*Next*)
**Who:** a member. **Starts when:** a certification they want is granted by an online class.
1. The member opens the class in the portal. Where they may not take it, the page says what is missing and how to get it, as at a session's registration.
2. They take each lesson in turn. A video lesson is done once the parts they played cover the share that the lesson sets, and a part they skipped is not counted. A package lesson is done when the package reports that they completed it, or passed its quiz.
3. They may stop at any time. When they come back, a video keeps what has played and a package opens where they left it.
4. When every lesson is done, the class is completed. Each certification that it grants is granted, with the online class as its source, to a person who meets that certification's requirements (CERT-15).

**Goes wrong:** the package reports a fail (they take it again from the start); the video's owner removed it or stopped it being embedded (the lesson's page says so, and whoever manages programs replaces the lesson); a lesson was replaced while they were part of the way through it (they start the new one from its beginning); the class is kept at an outside online learning site (the site reports the pass through its plugin, and the certification is granted the same way).

**Needs:** CERT-14, CERT-15, ONL-1 to ONL-6, EVT-12. **Open:** question 24.

### W-128 Orientation by video, with the ID checked in person (*Next*)
**Who:** a new member, and a person who may record ID checks. **Starts when:** the hackerspace gives its orientation as an online class, and a new member has joined.
1. The member takes the orientation's online class in their own time: they watch its video, and pass its quiz where it has one (W-37).
2. The class is completed. The orientation certification asks what the building requires, the ID check among it, and its own requirement (ACC-30, CERT-15). Where the member meets them all, the certification is granted at once. Where they do not, the completion is kept, and the member's portal says what is still ahead: their ID is checked in person, with when and where.
3. The member comes in. A person who may record ID checks checks the document, records its type, takes the private photo, and a holder of the permission to assign a card assigns the access card (W-3, steps 3, 4 and 5).
4. The certification is granted the moment the last of its requirements is met. The building requires it, so its doors now accept the member.

**Ends with:** a member with access who never came to an orientation in person.
**Goes wrong:** the ID was checked first, at a tour or at the desk (completing the class grants the certification at once); the member never comes in (they have no access; on a plan whose first term starts after the class, the "Members without access yet" list shows them once that term starts at the limit, MEM-24); the certification has no requirements (completing the class grants it at once, W-37).

Not built: earning a certification from an online class is Next (CERT-14). What a certification asks is its own requirements and those of an area that marks it as required, and every way of granting one asks it, which keeps this open (CERT-15, ACC-30).

**Needs:** CERT-14, CERT-15, ACC-30, ONL-2, ONL-5, MEM-18, MEM-5, ACC-18.

### W-129 Setting up an online class (*Next*)
**Who:** whoever manages programs. **Starts when:** a class is to be taken online, in place of a session or beside its sessions.
1. They open the class and add a lesson: a video, by its address on YouTube, or a package, by uploading its SCORM file.
2. For a video, the form plays it once in their browser before it saves. A video that cannot be embedded is refused there, and the video's length is kept with the lesson. They set the share of it that must be played, or leave it as it starts.
3. For a package, the server reads the file and says what it found: its version of SCORM and the item that it launches. A file that is no SCORM package, is too large, or launches several items in an order of its own is refused, with the reason.
4. They put the lessons in order. The class's who can come and what completing it grants are its own, set as for any class (W-34).
5. The class's page now shows who has completed it online, with each person's attempts.

**Goes wrong:** a lesson is replaced while people are part of the way through it (each starts the new one from its beginning, and nobody who had completed the class loses that); a video is later removed from YouTube (its lesson's page says so to whoever opens it, until the lesson is replaced).

**Needs:** ONL-1 to ONL-6, EVT-1, CERT-14.

### W-38 Revoking a certification
1. Admins open the member, choose the certification, give the reason and confirm.
2. What it unlocked, and any permissions it carried, are refused from that moment. The member is told. Where the class's channel follows the certification's holders, they are also taken out of it (SLK-12).

**Needs:** CERT-9, CERT-13, SLK-12, PRM-3.

### W-132 Setting up a trained orientation instructor
**Who:** a system admin, a holder of the Membership role, and the person who is to bring new members on. **Starts when:** the hackerspace wants people outside the membership team to onboard new members.
1. A system admin sets the orientation class's roster scope to Members who have not completed the class (EVT-1), lists the private photo, the date of birth and the emergency contact among its editable fields, and attaches to its instructor certification, within its class, the ID check, reading checks, `members.programField.edit` and the grant. The screen shows before saving who holds it now and what they would gain. They reauthenticate (W-108), and every system admin is told (PRM-3, PRM-5, PRM-7).
2. A holder of the Membership role opens the orientation class and adds the person to its instructors, which grants the certification (CERT-11). Anyone who does not hold the steps through a role is refused, and so is the person adding themselves (PRM-7).
3. The person sets up a second factor before those permissions start (SEC-2).
4. The person onboards the class's students, the members who have not completed it, at a session of the orientation class or with the tool started by itself (W-3).
5. Before the certification expires, the person is told what stops with it (CERT-8), and renews it as any certification is renewed (W-36).
6. If it expires, the steps are refused to them at the next call, in words that say so, and come back when it is renewed (CERT-6). Taking them off the class's instructors ends it at once (CERT-11).

**Ends with:** an instructor who onboards the class's students for as long as the certification counts.
**Goes wrong:** the instructor tries to add another instructor to the class (refused: they hold the steps only through the certification, PRM-7); the global admin permission is to be attached (refused: a certification can expire, PRM-7); a scheduled session's instructor's certification expires (the session keeps them, and its page says they are not certified to teach the class now, CERT-11).

A certification that carries permissions, and the guards on it, are built on the server (PRM-3, PRM-7). A class's roster scope and a certification's permissions reaching the class's students are built on the server (EVT-1, PRM-5, MEM-22). The editable fields are built on the server, with `members.programField.edit`, and the roster scope and the editable fields are set on the class's page (EVT-1). The certification's page shows what it carries and a system admin sets it there, in a modal, as step 1 does (CERT-2), and a session's instructors mark one who is no longer certified to teach its class. Not built yet: the class's page saying that an instructor is no longer certified (CERT-11).

**Needs:** EVT-1, PRM-3, PRM-5, PRM-7, PRM-15, CERT-6, CERT-8, CERT-11, MEM-22, SEC-2, SEC-59.

## Events and classes

### W-39 Scheduling a session of a class or an event
1. On the New session page, pick the program first, or make one, then press Next. The Program field lists the programs, with New program… as its last row, which unfolds the program's fields on the same page, of type Event: its name, its description and its picture, its categories, who can come, how people register (Registration), its pricing levels with their prices and materials fees and its seats, its terms, whether it asks agreements (Override Agreements, ask for none), and its store items; Next makes it. A class is made on its own page (W-34). Next goes on to the page that schedules a session of the program, which Schedule a session on a program's page or on the demand board opens too, and Duplicate, which starts from a previous session and fills in what is left out. That page always names its program and shows what the program holds: its name, its description, its picture, its categories, who can come, how people register, its pricing levels with their prices and materials fees, its length and its seats are the program's, and are changed on the program. What a session asks a person to sign is what is required for classes and events, what its place lists and its program's documents, and a session of an event whose program asks no agreement asks none (AGR-4, ACC-30, EVT-1). Create makes the session alone.
2. Set its start and its end, and the areas it is held in, one or several, each with the part of the session it is held there, or none for the whole session: the classroom for the first hour, then the wood shop. Each area is held only for its own part (EVT-25). An offering over several dates is several sessions: a run of repeats (step 6), or classes chained by a certification (CERT-5).
3. Set the place: an area of the hackerspace, online, or elsewhere, which is one line of words for a place that is no area of the hackerspace. Any area that is not retired can be chosen. Whoever manages areas adds one (W-32). Write a note where this session has something of its own to say: it is shown beneath the program's description.
4. How people register is the program's, set on the program's page: they register here, or they need no registration. A session of a program with no registration is a drop-in, and it is free (EVT-28).
5. Where people register here, the session's terms, on the tab From the program, start as its program's: when registration closes, until when a person can switch pricing level, until when a cancel gives back everything, with the tick Refund materials fee, unticked where the fee is kept after that deadline, each in hours or days before the start, and the cancellation fee after that deadline, a percent, asked only where that deadline is not at the start. Switch Use the program's terms off to set this session's own in the table Registration and cancellation, where Switch pricing level left empty allows no switching; the session keeps its own once made, and its change of option and materials fee are its program's. A program's terms start following the organization's settings, set on the Session settings page (`design.md` ADM-21), until Use the organization's settings is switched off on it (EVT-7, EVT-44). Under them, set the guests each person may bring, always the session's own, and When a seat frees, which follows the organization's setting unless Use the organization's settings beside it is switched off (EVT-31). The pricing levels, each with a member's price, a nonmember's price and any materials fee, and the number of seats are the program's (EVT-43, step 1). Nothing is free by default: a zero is typed. A program for members has no nonmember's price. The seats count the people who attend, and an instructor never takes one.
6. To repeat the session, choose Repeat under its times, on the page that makes it or on its page: daily, weekly on chosen weekdays, monthly by date or by weekday, or yearly, every so many of them, ending on a date, after a count or never. One save makes the repeats, 366 at most, and each is a session of its own. A recurrence that never ends is kept made a number of days ahead, a setting, by a daily job, and what an admin reads of a session says its recurrence (`design.md` EVT-15).
7. Name the instructor, or instructors, on the first tab, Session. For a session of a class each must be certified to teach the class (CERT-11), and a session of an event may name hosts from the whole roll. From now on they can see its roster and check people in (W-95), and write the session's note and links (EVT-11). Those on the class's list of instructors edit the class's description and picture (W-94). How they are paid starts from the class's arrangement, behind Use the program's pay arrangement on the tab From the program, switched off to set this session's own (INS-3).
8. Set how people get in. The instructor opens the room and tools with their own badge (W-92). For a pass with the registration (W-93), choose which doors and tools it opens, how long before the start and after the end it works, and for each tool whether an instructor has to be there first. At an outside door a pass waits until an instructor of the session has been let in at the building inside the session's window, unless the session is set otherwise; a member registered for the session waits the same way. For a door, choose whether it stays unlocked by itself, and for how long, up to the organization's limit: nobody is asked anything there meanwhile (`design.md` EVT-39). A tool can be kept switched on the same way, and then runs for anyone with nobody signed in, which is not built yet.
9. The system warns of a save that would clash with another session in the same area, a draft's as much as a published session's, and names that session and its time. The person scheduling may go on, and the session is then saved as it is. Two sessions clash only where they name the same area. Two sessions that only touch do not clash, and one clash among the repeats is warned of for them all. It warns if an instructor is already teaching then.
10. Choose where it is posted, in the card Where it is posted on the tab Session: the classes channel in Slack, the hackerspace's Google calendar and social media, each starting from the default for its program's type. Slack and Google Calendar are posted to by program; social media gets prepared text. A run of repeats may be prepared as one listing.
11. Publish. Publishing asks a complete session: an end that has not passed, a place and, where people register here, its program's prices. A session of a class also needs an instructor, and is refused without one (EVT-18). The session appears on the calendar, in the feeds and in each place chosen. Where a place cannot be posted to by program, the text is prepared and the listing waits on the "Listings to post" list for an admin to post by hand. People who requested this program are told first.

A private use of an area is W-54. The first slice of the Events area builds steps 1 to 6, 9 and 11 on the server, with the public calendar (`design.md` section 18). A session is held in an area (`design.md` EVT-25). Who teaches a session is recorded, as step 7 says, and publishing a session of a class with no instructor is refused (`design.md` EVT-11, EVT-18). What steps 1 and 5 say of a program's prices, materials fee, length and seats is not built yet (`design.md` EVT-1). A session asks the agreements required for classes and events and those its place lists, and a session of an event does while its program's `agreementsAsked` is on (AGR-4, EVT-1, ACC-30). The cancellation deadline, the close of registration, registration itself and its money come with the slices that follow. Instructors and the ways in come with the rest of phase 3. The outside listings of step 11 are built, and so is the choice of step 10, with each place's default by type of program, on the server and on the session's form, its page and the sessions list (`design.md` EVT-38). Slack and Google Calendar are posted to by program. The program's picture is set on its form (`design.md` EVT-1). Step 6 is built, on the server and on the session's forms, with the daily job that keeps a recurrence that never ends made ahead (`design.md` EVT-15). A door kept unlocked by itself in step 8 is built, on the server, in the reference reader and on the session's and the program's forms (`design.md` EVT-39).

**Goes wrong:** a published session should not have been published (it is never taken back to a draft: it is canceled, W-49); an area, a category or a program is no longer wanted (it is retired and never deleted, and offered to no new session: a category stays on the programs that name it, a program on its sessions, an area on its past sessions); the area to retire still has areas, tools or hardware inside it, coming sessions held in it, sessions or programs that open it, or certifications of the area (the admin presses Delete on the area, and the dialog lists what moves, names each session and program whose door kept unlocked is turned off, and says how many people registered for the published sessions that move are told and may cancel for a full refund; the admin chooses the area that takes it, and everything moves in the same act, past sessions keeping where they were held, the area that takes it getting the retired area's stricter age lines, and a double booking saved only by Delete it anyway: ACC-29, EVT-8).
**Needs:** EVT-1, EVT-2, EVT-3, EVT-5, EVT-43, EVT-44, EVT-45, EVT-6, EVT-7, EVT-8, EVT-11, EVT-12, EVT-13, EVT-14, EVT-15, EVT-17, EVT-18, EVT-25, EVT-28, EVT-29, EVT-33, EVT-34, EVT-38, EVT-39, ACC-29, ACC-30, INS-3, SLK-5, QUE-3.

### W-40 A member registers
1. The member opens the session in the portal. The page shows the session's prices and says which of them they pay: the member's. Where the session has several pricing levels, the page shows each with its description and its prices, and they choose one, for each person they register. A level that is sold out is drawn disabled (EVT-43).
2. Where the place the session is held in requires an agreement and they are not current in it, they are offered to sign it then, on its own page, which brings them back, or later (AGR-5, ACC-30). Where there is a fee they may apply a discount code and add a donation, and the panel shows the total with both before they pay. They confirm. A saved method is charged if there is a fee. A member on a family account ticks who is attending, themselves or not, and pays once for everyone ticked. Each adult signs their own agreements.
3. They get a confirmation with a calendar entry. It carries no code: on the day the member shows their own badge, at check-in and at the session's doors and tools (W-45).

On the reference frontend the session opens as a page of its own, with the registration panel beside its facts. Registering, the wait for a charge, a card that was not charged, signing and canceling are all drawn on that page (`design.md` section 5.4).

A member with no saved card, or who wants to use another, pays for the seat as a nonmember does, at the member's price (W-41). On the member's panel the saved card and another card are two rows, and another card leads to the checkout page and back to the session (W-122), with the code and the donation set on that purchase. That is built (EVT-3, PAY-17, PAY-18).

The session's page lists its program's documents and marks those the member still has to sign. Once they are registered, their panel and the registration in My registrations say what is still to sign, each with Sign it. The confirmation lists it with a link to sign each, and while the reminders are on a reminder goes a set time before the session. That is built (AGR-5, CNT-7). A guardian's page of a child's registrations says the same of each of the child's registrations, with Sign for the child, and signing there comes back to that page.

A session asks the agreements required for classes and events and those of the place it is held in, and a session of an event whose program's `agreementsAsked` is off asks neither (AGR-4, ACC-30).

**Goes wrong:** registration has closed (a session may state when it closes, and without that it closes when the session starts); the code is refused (the panel says why under the field and the total stands); the price changed before the press (the panel is quoted again, with the code and the donation kept); a certification, their age or a members-only setting stops them (Register is drawn disabled, with the server's words under it, EVT-12); they have no date of birth on record (they register as an adult, AGE-6).
**Needs:** EVT-2, EVT-3, EVT-5, EVT-43, EVT-12, PAY-17, PAY-18, AGR-5, ACC-30, CNT-7, AGE-1, AGE-6, PRM-15.

### W-41 A nonmember registers and pays
1. The nonmember opens the session on the public calendar. Its page shows both prices, the member's and the nonmember's, and says which they would pay today. They choose Register.
2. They give a name and their email address, which they type twice: the two must match, and nothing more is asked about the address before paying (EVT-4). Where the place the session is held in requires an agreement, where the document is for them, and they are not current in it, they are offered to sign it then, on its own page, or later, as a member is (W-40, ACC-30). No emergency contact is asked. A registration is one named person. A parent registers a child with themselves or alone: each child is named, takes a seat, and is signed for by the parent, who is put on record as the child's guardian. Where the session allows guests, they also say how many they bring, and each guest takes a seat.
3. A seat is held while they pay in the payment company's fields: for ten minutes, as the setting starts, and for as long as a payment is still going through. Nothing of them is on record until the payment succeeds. Where nothing is owed, the registration is completed with no payment. The panel says that the seat is held and until when, lists each agreement asked with whom it is for, and offers to let the seat go. They pay at the checkout page and come back to the session, registered (W-122).
4. They get a confirmation that carries three separate things: a link that manages the registration, a button that proves their email address, and a QR code. No account was needed to register, and registering has put them on record as a nonmember.
5. They press the button, and then the one on the page it opens, since opening a link never acts by itself. Their address is now proven, and only then can the registration join a record they already have. Where no record signs in with that address, it becomes their sign-in address. Where one does, their new record is joined to it, and that record takes what they typed: a date of birth and an emergency contact where it had none, the children, and the signatures on what they signed. The page names nobody, and says the same sentence either way. From now on they sign in with a link sent to that address, with no password, and see their registrations and the agreements they signed.
6. The code checks them in on the day and, where the session is set to, is their pass through the door (W-93). They show it on their phone or printed on paper, and the confirmation is laid out so that it prints clearly. It can do nothing else: it is a different value from the link that manages the registration.

**Goes wrong:** checkout is abandoned (the seat is released when the hold ends); a script is hammering the form (the challenge, and the limits; W-69); they never press the button (the code still checks them in, and as a pass it opens no door; the other way in is W-92); a mail scanner opens the links before they do (nothing is used up: a link that works once is spent by the act and never by an opening, SEC-32); the session is for members (a visitor sees it on the calendar by its title, day and time, marked as for members, and cannot register, EVT-2); their address is already on file (the registration goes through all the same, nothing of that record is shown, and it joins the record once they press the button, EVT-4); their address is that of a person on record who is blocked for no-shows (when the form is sent it refuses on the page, in words that give no reason, and an email to that address says that they cannot register for sessions and until when, EVT-21); two people want the last seat (one holds it, and the other is told that the session is full before anything is made); the session is canceled while the payment is going through (the registration is made and canceled, and everything is given back); one address asks for more free seats at a session than the setting allows in a day (refused past four, as the setting starts); they mistype their email address (the form refuses two entries that differ; where the same slip is typed twice, the confirmation goes to whoever reads that mailbox, and its link shows the name of the person registered and cancels the registration, EVT-4).

Steps 1 to 5 are built, as a purchase, on the server and on the reference frontend: the nonmember's side of the session's panel, and the two pages that the confirmation's links open (`design.md` EVT-4, EVT-6, R624). Their browser tests are written and not run. An independent review has read them, and no real payment is taken until what it found is closed and read again (`threatReview.md` section 22). Guests are built. The form's refusal of a blocked person's address is built on the server (EVT-21). The code of step 6 is built: the teacher card's scan checks the person in by it, and a reader checks it as a pass (EVT-9, EVT-34).

**Needs:** EVT-2, EVT-4, EVT-5, EVT-6, EVT-21, EVT-33, EVT-34, AGR-4, AGR-5, ACC-30, PAY-1, PAY-2, SEC-12 to SEC-16, SEC-32, SEC-36.

### W-42 Refused for a missing requirement
1. The session's page says beforehand what the session asks, in the server's words: that it is for members, an age, the agreements to sign.
2. Registration is refused, and the page says exactly why: a certification not held or expired, members only, a block for no-shows, an age limit.
3. Each reason has its way forward: the session that grants the certification, the join page, the day the block ends.

A person who registers without signing in, and whose address is that of a person blocked for no-shows, is refused on the page in words that give no reason: the email to that address says that they cannot register for sessions, and until when (W-41, EVT-21).

The check is built for who the session is for, for age and for the certifications a class requires. A certification on its way counts as held (W-125). A block for no-shows is checked too, and the refusal says until when (EVT-12).

**Needs:** EVT-12, CERT-5, EVT-21.

### W-126 An instructor asks for a session to be moved or canceled
**Who:** an instructor of the session, and an admin who manages events. **Starts when:** the instructor cannot teach the session as it is scheduled, and somebody is signed up for it. While nobody is signed up, the instructor moves or cancels the session themselves from the same page, at once, and the events role is told: nothing waits for an admin.
1. On the session's roster the instructor chooses to ask for a move or for a cancel. For a move they give the session's start, its end and the areas it is held in, one or several, whole. They say why.
2. The request waits on the events role's list, Requests from instructors. One request of a session waits at a time, and the instructor can withdraw it.
3. An admin who manages events opens it and sees what stands beside what is asked.
4. They approve. The move or the cancel is made at once, as an admin's own is: everyone registered is told, and a cancel gives back what its terms give (W-49). A move into an area that is taken is shown as a double booking, and the admin goes on or not (EVT-25).
5. Or they decline, and say why.
6. The instructor is told either way.

**Goes wrong:** the session is moved or canceled by an admin while a request waits (the request is withdrawn, and nothing is sent for it); the move would change the time of a session that already has attendance (refused, and nothing is changed); two admins decide at once (one change is made, and the second is told the request is decided); the instructor's right over the session has ended (they can no longer ask).

Built.

**Needs:** EVT-11, EVT-8, EVT-25, EVT-9, QUE-2, QUE-3.

### W-127 A walk-in: an instructor lets a person in at the door
**Who:** an instructor or a host of the session, and a person who is not on its roster, member or not. **Starts when:** a person arrives whom the session would not take by itself: it is full, registration has closed, it has started, or they lack something it asks for. The instructor decides to let them in.
1. On the teacher card the instructor presses Walk-in. A scan of the badge of a member who is not registered offers the same, as Add a walk-in in the scan's modal.
2. A modal over the card shows a walk-in code, with a few short lines beside it that say what to do. It is good for one person and the people they register with them, and for ten minutes.
3. The person scans the code with their own phone. A member signs in. A person who is not a member gives their name and email address. A member ticks the people on their family account and their children. A visitor types each child.
4. They sign what the session asks, where they are not current in it, and they pay: a member with their saved payment method or another, anyone else as a visitor pays. Where the session costs them nothing, there is nothing to pay.
5. Their name comes onto the roster. Once the modal closes, or at a reload of the card, it is there, and the card no longer says that a person is paying.
6. The instructor checks them in as anyone is: a tap on the name, or a scan of their badge or their pass (W-95).

**Ends with:** a registration like any other, paid, and a person checked in. The instructor typed nothing and looked nobody up.
**Goes wrong:** the person does not pay (the code expires, they are not on the roster and cannot be checked in, and nothing is owed); the payment is refused (they try another method, as at any checkout); another person scans the code first (that person has the code, the instructor sees whose names came onto the roster, and presses again for a second code); a guardian already on the roster brings a child (a code does not add to a registration: an admin registers the child); the person has no phone, or no way to pay online (they are not let in this way: an instructor takes no money); the person is under 18 and what a guardian must do is not done, or the person is suspended (refused, as any registration is); the person is blocked for no-shows (a code does not lift a block: signed in they are refused as at any registration, and not signed in the form refuses their address on the page as it does without a code, EVT-21); attendance is already handed in (no code is given).

Built, on the server, on the teacher card and on the pages the code opens, the check of a block included (EVT-40, EVT-21).

**Needs:** EVT-40, EVT-11, EVT-9, POR-12, EVT-3, EVT-4, EVT-12, AGR-6, AGE-6, AGE-8.

### W-125 Signing up for two sessions in order
**Who:** a person who wants a session of a class that requires a certification they do not hold yet. **Starts when:** they hold a seat in a session that grants it.
1. They open the later session. Its page says what it requires and that their seat in the earlier session counts toward it, paid or not. They register and pay as for any session.
2. Their registration for the later session says that it rests on the earlier one.
3. They take the earlier session. The instructor marks who completed and submits attendance, at once or in the days after, and the certification is granted (W-46).
4. The later session starts. They hold the certification, and nothing more is asked.

**Goes wrong:** they cancel either session (the page warns that the other is canceled with it, and on their confirming both are, W-44); attendance is submitted without their completion (where another session of the class is open that ends in time, they are told they have until the window ends, a day to start, to register for one, with the sessions; a seat in one keeps the later registration, which rests on it from then; otherwise the system cancels the later registration when the window ends, or at once where no such session is open or the later session starts within the window, gives back by its cancellation policy as their own cancel would, and tells them why; where the payment company refuses that cancel, as for a dispute, the registration is an item under Needs Attention for the events role, where an admin cancels it, choosing what is given back, or lets it stand); the later session starts and they still do not hold the certification (the same item, where it is not there already); the earlier session does not end by the time the later one starts (the seat does not count, and the refusal says the seat is too late, W-42).

Built, with the person's pages.

**Needs:** CERT-5, CERT-3, EVT-7, EVT-10, EVT-12, QUE-2, QUE-3.

### W-43 A full session and its waitlist
The session says which way its waiting list works (EVT-31). Where everyone is told, steps 2 to 5 are one: a seat frees, each person waiting is told at once and asked to sign up, and whoever of them signs up first has it. For a set time the seat is for those waiting alone, and after it anyone may take it. The steps below are the offer in turn.
1. The person joins the waitlist and sees their place. No payment is taken. Where a pricing level of the session has a number of its own, they name the level they wait for, and their place is among the people waiting for that level: a level that is sold out has a waitlist of its own, also while the session still has seats at another level (EVT-31, EVT-43).
2. A seat frees. The first person waiting is told at once, on the channels they chose, how long they have to confirm. The seat is held for them.
3. They confirm, paying if there is a fee, and the seat is theirs. Or they decline, and it passes on at once. Each is a press on the page the message opens: opening the link does neither. A link that works once is used up by the act and never by an opening, so a mail scanner that opens it first spends nothing (SEC-32).
4. If they do neither, they are reminded before the time expires. When it does, the seat is offered to the next person. The first person is told it has passed and keeps their place for the next opening.
5. Close to the start, everyone still waiting is offered the seat together and the first to confirm has it.

**Ends with:** every freed seat filled by someone who said yes, never by someone assumed to have seen a message.
**Goes wrong:** the message cannot be delivered (the next channel is tried, and the clock still runs so the seat is not stuck); two people confirm in the same moment (one gets the seat, the other is told at once and stays first in line); where everyone is told, two people sign up in the same moment (one gets the seat, and the other is told it is taken and keeps their place).
**Needs:** EVT-6, EVT-31, EVT-43, NTF-1, NTF-6, REP-10, SEC-32. **Open:** question 47.

### W-134 Changing the pricing level
**Who:** a person who is registered, or whoever registered and paid for them. **Starts when:** they open their registration for a session that has several pricing levels.
1. The registration shows its level and, while the session allows a change, Change level. The page shows the other levels, the sold-out ones disabled, and says for each what the change costs or gives back.
2. They choose a level. Where it costs the same, it changes at once.
3. Where it costs more, they pay the difference, with their saved method or another. The change is made when the payment succeeds, and until then the registration keeps its level.
4. Where it costs less, the difference goes back to the method that paid, and what cannot go back that way becomes credit they can spend at once, as at a cancel (W-44).
5. After the time the program set, or where the program allows no change, the page says so and offers no change.
6. An admin who manages events changes the level of any registration, and an instructor changes it for a person on their roster from the teacher card, until attendance is handed in. For a dearer level the admin charges the payer's saved method, or the card shows a code that the person scans and pays on their own phone. The person is told of the change and who made it.

Built. The code's pages ask no sign-in, so a person registered without one pays the difference there, with the checkout's check where it is asked.

**Ends with:** a registration of another level, its seat and its materials fee paid at that level's prices, and nothing owed.
**Goes wrong:** the level wanted sold out before the press (the page is drawn again and says so); a payment for the registration is still going through (the change is refused until it has settled); the payment for a dearer level fails (the registration keeps its level and nothing is charged); a level cannot be given after all, as when its supplies did not arrive (an admin or the instructor moves each person who holds it to another level).
**Needs:** EVT-44, EVT-43, EVT-7, EVT-40, PAY-10, PAY-17, PAY-19, PAY-24, POR-12.

### W-136 A person messages their instructor
**Who:** a person registered for a session, their guardian, or whoever registered them; an instructor of the session. **Starts when:** they have a question for whoever teaches it.
1. They open their registration, the child's page or the session's page, and press Message the instructor. The thread opens, with what was said before.
2. They type the message and send it. It goes to every instructor named on the session, each on the channels that instructor chose: email or a Slack direct message.
3. The message names the sender, the session and its day, and carries a Reply link to the thread under Teaching. On the teacher card the person's row carries a badge with the count, filled while one is unread to the instructor, and the summary says "3 messages, 1 unread", which opens the session's threads, unread first. The badge, a thread of that list or Messages on the person's sheet opens the thread, and opening it or replying marks it read to that instructor. The instructor answers there, or replies in Slack in the thread under the message. The answer reaches the person, a guardian of a child, and anyone else who wrote for them, on the channels they chose, with a link to the thread.
4. Either side answers again the same way until the set time after the session ends.

**Ends with:** a question answered, with neither side given the other's address, and every message on the registration's record.
**Goes wrong:** the registration was canceled, or the session ended longer ago than the set time (the page says so and offers no message); the person has sent too many in the hour (the page says when they can send again); a reply comes from an address the message did not go to, or outside the thread in Slack (it is not placed, and in Slack the person is told to reply in the thread); an instructor's chosen channel fails (the next one they allow is tried, NTF-6).
An admin who manages events reads the thread whole from any of its messages in the one list of messages (W-142).

**Needs:** EVT-46, EVT-11, NTF-1, NTF-2, NTF-3, NTF-6, MSG-1, MSG-8.

### W-44 Canceling a registration
1. The person cancels from the session's panel or from the list of their registrations, or from the link in their confirmation that manages the registration. The page shows what will be given back under the session's policy.
2. They confirm. The seat is let go at once, what is still owed for it is voided, and the refund is made to the method the payment came from. Where it cannot go back, because they paid in cash, by check, by a payment recorded by hand or with credit, or the payment company refunds only whole charges, the cancel still goes through: what could not go back shows on their Billing as credit they can spend at once, and the treasurer pays it out by hand if they ask for the money instead. A refund that fails later becomes credit the same way. The page says what is being refunded and what was added to their credit (`design.md` EVT-7). The seat goes to the waitlist, and the instructor's roster updates. Where another registration of theirs is linked to this one, the page says before they confirm that it is canceled too, and both are (W-125). The system cancels a later registration whose earlier session they did not pass in the same way, giving back as their own cancel does, once the window to register for another session has passed (W-125).
3. After the deadline, canceling is still possible until the session starts. It gives back what was paid less the session's cancellation fee, which may be all of it, and the page says so. It will count as a no-show (W-47). Where the program keeps the materials fee, a cancel after the deadline gives back nothing of the materials fee, and the page says so (EVT-7).
4. Once the session has started, the page says that it is too late to cancel and offers no Cancel. An admin who manages events cancels a registration at any time, and is warned of a linked one the same way.

Canceling from the panel and from the list of a person's registrations is built, with the refund (`design.md` EVT-7). The link in a confirmation is built, for a registration that a nonmember's purchase made, with the page it opens: that page shows the registration, and cancels it behind a box that first says what is given back, or says that it is too late (`design.md` EVT-4). The waitlist is built, with its pages for a member, and the page that the link in its message opens for a person who joined without signing in, where they take or decline an offered seat or leave the list (W-43). The credit for a refund that cannot go back is built. The roster and the count as a no-show are not built yet.

**Goes wrong:** someone has only the QR code, as from a photo of it (the code checks in and opens, and cannot cancel or refund anything); the payment for the registration is still going through (the page offers no Cancel meanwhile, and a cancel sent all the same is refused until the payment company has answered); the payment is disputed, or the payment company cannot be reached (the cancel is refused, and nothing is written).
**Needs:** EVT-7, EVT-6, EVT-21, CERT-5, PAY-10, PAY-32, SEC-32, SEC-36. **Open:** question 27.

### W-92 The instructor opens the room and the machine for a session
**Who:** an instructor of the session. **Starts when:** they arrive to teach.
1. They badge in at the door, as any member does, inside the session's window. From then on a pass for this session, and a member's registration for it, opens the outside door, where the session sets it to wait (W-93). A scan before the window opens does not count, so an instructor who arrived earlier badges in again.
2. They badge on to each tool the session uses, as any person with access to it does. The tool session is theirs and runs for the tool's own time (`design.md` ACC-9).
3. The people in the session use the tool in that tool session, under the instructor's supervision.
4. At the end the instructor badges off, or the tool session ends by itself as any tool session does.

The other way in, a pass with the registration, is W-93. A tool session is built, and so is a pass or a member's registration waiting for the instructor (`design.md` EVT-34, EVT-36).

**Ends with:** the tool used for the session, recorded under the instructor.
**Goes wrong:** the tool is out of service (the reader says so, and the session's page shows it beforehand); a second instructor needs to take over (they badge on as anyone with access does).
**Needs:** EVT-11, EVT-34, EVT-36, ACC-9, ACC-12.

### W-93 A nonmember gets in with the code from their confirmation
**Who:** a nonmember registered for a session that is set to give a pass. **Starts when:** they arrive on the day, with their email address proven, which for most is a press of the button in their confirmation (W-41). The other ways are `design.md` EVT-33.
1. They hold the QR code from their confirmation to the reader at the front door, on their phone or printed on paper.
2. The server checks the pass against the session's limits (EVT-34). At an outside door that includes an instructor of the session having been let in at the building inside the session's window, unless the session is set otherwise.
3. The door opens.
4. In the room, the same code checks them in, by the instructor's phone or the tablet (W-45).
5. At a tool on the session's list, the code enables it, or does so only once, inside the window, an instructor of the session has started a tool session on it or checked them in, as that tool is set for the session. A check-in at the tablet does not count for this.
6. When the window closes after the session, the code opens nothing.

The other way in, the instructor opening the room and the tools, is W-92.

**Ends with:** a person who got to their session, and a record of each door and tool the pass was used at.
**Goes wrong:** they arrive before any instructor of the session has been let in inside the window (refused at the outside door until one has: "Not open yet", "Wait for instructor"); their email address was never proven (refused at the door); they arrive too early or on the wrong day (refused: "Not valid yet", with the time it starts to work); they try another door (refused: "Not valid here"); the registration was canceled, or everything paid for it was refunded (refused); the session was moved (the window moved with it); their age needs a guardian at that door (refused until the guardian has badged in); the reader cannot reach the server (a pass is refused, W-29).
**Needs:** EVT-4, EVT-33 to EVT-37, ACC-2, ACC-8, AGR-4, AGE-4, SEC-36.

### W-94 An instructor edits the description and picture of their class
**Who:** a person on the class's list of instructors. **Starts when:** they want to change what people are told about the class.
1. They open Edit the class from their teacher card or from Classes you teach.
2. They change the description, where what to bring and wear and the materials are written, or the picture, and save.
3. The change shows on every session of the class and goes out to the outside listings of its published sessions.
4. For anything else (the price, the seats, the place, the time), they ask the events role. A note or a link of their own, such as their slides, goes on a session they teach (W-95), never among the class's documents, which only the admins who manage programs set.

This is built, on the server and on the teacher card (EVT-11, POR-12).

**Ends with:** the class described by the people teaching it, the change recorded under their name.
**Goes wrong:** they are not on the class's list (Edit the class is disabled, with why).
**Needs:** EVT-1, EVT-11, EVT-13, CNT-7, PRM-5, AUD-1.

### W-45 Check-in on the day
**Who:** the instructor and the attendees.
1. Attendees are checked in one of three ways: the instructor taps Check in on a name on the teacher card, or presses Scan in the bar at the foot of the card and scans the code the attendee shows; attendees check themselves in at a check-in tablet by the door; or someone uses the roster page on a computer. The code an attendee shows is their ticket to the session: a member shows their badge, and a nonmember shows the pass from their confirmation, on their phone or printed on paper. The teacher card and the roster page show the roster, who has arrived and what each person still has to sign.
2. A check-in tablet is hardware that the hackerspace keeps for this (W-32). An instructor of the session points a tablet that is pointed at no session at their own session, from the session's page or Class options on the teacher card. From then until the session's window ends the tablet serves that one session, and it holds no person's sign-in. So it can be left at the door.
3. At the tablet an attendee scans their badge or confirmation code, or types their name. The tablet finds a name only as it is typed. It never shows the roster, and shows nothing else about a person.
4. A person who has something left to sign, where the document is for them (`design.md` AGR-4), is asked to sign on the tablet or their own phone (W-130), and is then checked in. Where the session asks a second document, the tablet says so after the first is signed and offers it (`design.md` AGR-6). A signature given on the tablet names the tablet and the instructor who pointed it, and is accepted like one signed anywhere else.
5. A person not on the roster is added by the instructor as a walk-in, by Walk-in in the card's bar, which opens the walk-in's code in a modal (W-127). When the teacher card scans the badge of a member who is not registered, the scan's modal says so and offers this, opening the code in the same modal.
6. The tablet goes back to signing alone (W-120) when the session's window ends, or sooner when the instructor releases it.

An instructor who opens the roster page on a tablet of their own is signed in as themselves. That is the roster page of step 1, and the tablet is not hardware.

The check-in tablet is built, on the server and as pages of the reference frontend, with Point here and Release among the teaching card's Class options and on the session's page (`design.md` HW-11). The line that offers to sign stays 15 seconds and is cleared by any new scan, search or press. A signing page left with no input for 60 seconds goes back to check-in. The 60 seconds are not counted while the page is hidden, and a page hidden ten minutes in one stretch goes back as well. The code the tablet keeps for the signing lives while the signing page is shown and read, and a hidden page keeps it at most ten minutes from when it was hidden. With script off it expires 60 seconds after it was made or after the last Sign. A tablet is set never to sleep while it is in use, since a screen that sleeps hides the page. A person who comes too early is told when check-in opens. A person who is not there for the session signs what the building requires at the session screen's own Sign an agreement, which goes back to the session after a minute untouched (W-120). A signature made at the tablet records the type of credential the person was checked in by, or none, and who pointed the tablet, and the admin's Agreements card of the person says both (`design.md` AGR-2).

The teacher card, with its roster and marks, is W-95.

**Needs:** EVT-9, EVT-33, AGR-2, AGR-6, POR-12, ADM-7, HW-11.

### W-46 After a session: completion and attendance
1. An instructor of the session marks who completed it and hands in attendance from the teacher card: once the session has ended, the card puts Here first with Mark completed as each row's button, and Submit attendance is the primary act of the bar at its foot. A person who came and did not finish is marked Did not complete, with a note that says why and what is left to do. They are granted no certification, and the note is there for whoever teaches them next (EVT-10).
2. If attendance is not handed in by the deadline, the instructor is reminded, and then it appears on the "Attendance due" list.
3. Where it is still not handed in three days after the session ends, a setting, the roster closes to its instructors and their reminders stop. The Teaching page still lists the session and says that it closed, and an admin who manages events takes and hands in the attendance (EVT-11).

The marks, the Submit attendance button and what submitting grants are W-95. The review that follows, where the class asks for one, is W-143.

**Needs:** EVT-10, EVT-11, EVT-24, CERT-3, QUE-3.

### W-143 A person reviews a session they came to
**Who:** a person who came to a session of a class that asks for reviews, as the class states or, where it states nothing, as the Session settings page sets for every class (`design.md` ADM-21); its instructors; an admin who reads reviews. **Starts when:** the session's attendance is handed in (W-46).
1. Each person checked in at the session, one marked Did not complete among them, is sent the ask on the channels they chose, with a link to their one review. A no-show is sent nothing.
2. They open the link, with no sign-in, or open their registration in the portal. The page names the session and its day, says under its title that the review is confidential, and asks the organization's questions, then whether their comments may be quoted. Every question may be left blank.
3. They send it once. It cannot be changed afterwards, and the link opens nothing more.
   Under the review, the card Pictures from the session takes up to five pictures they took at the session, each chosen or taken with the camera in a form that Add picture opens, through the link until they send the review and from their registration's page while the review is open. The card says that adding one grants the organization the right to use it for marketing and promotional purposes in any form. They remove any of theirs at any time from their registration's page.
4. Someone who has not answered is reminded once, a few days later. A review not answered closes after the set days, and the link stops working.
5. An admin who reads reviews runs the report Reviews for the figures of each session, and Review comments for each review with its words, its writer and whether it may be quoted, filtered to those that may be. The list of reviews shows each one whole. The view Pictures to approve lists the reviews with a picture waiting; on a review's page the admin approves a picture, after which the class's page shows it, or deletes it.
6. An instructor of the class opens the class's page under Teaching and reads its summary: the figures and the words of each session, with no names, for each session with enough answers. Each session shows its pictures, each marked waiting for approval or on the website, whatever its count of answers.
7. A person who said their comments may be quoted withdraws that from their registration's page at any time.

**Ends with:** the session's reviews on file, each keeping the questions as they were asked, and the approved pictures on the class's page for everyone.
**Goes wrong:** the review was answered already, or it closed (the page says so and offers nothing to send); the person cannot be reached on any channel (nothing is sent, and the review counts as asked); a session has fewer answers than the minimum (the instructor reads nothing of its answers, and sees its pictures); a sixth picture, or one added after the review closed (refused, and the card says why).

**Needs:** EVT-47, EVT-24, EVT-10, NTF-1, NTF-3, NTF-4, SEC-32, API-19, POR-8, REP-4, REP-7, REP-9, ADM-1, PRM-15, SEC-17, OPS-9.

### W-95 An instructor runs a session from their phone
**Who:** an instructor of the session. **Starts when:** they arrive to teach and open the teacher card on their phone, by Roster in the Utilities card of their home, or from the Teaching page.
1. The card shows, from the top, the session's day, times and place on one line, then who is here: how many of the people registered have come, their guests, and how many wait for a signature. Under that stand Start session where it is offered, Scan and Walk-in, and then the roster in three groups: Waiting for a signature, Not here yet and Here.
2. Where the session's instructors are paid by the hour, they press **Start session** when they begin, and the time they really started is recorded against them. A session paid a flat fee, the default, has no such button.
3. As people arrive the instructor presses **Scan**, which opens the camera in a modal over the card, and scans the code each person shows, which is their ticket to the session: a member's badge, or a nonmember's pass, on their phone or printed on paper. The modal stays open and answers each scan, so they scan the next person without leaving it; closing it closes the camera and draws the card again. Or they press **Check in** on the person's name. For a person registered for this session the answer says they are checked in, and the person moves under Here with the time they came.
   A person who has something left to sign is marked as arrived and moves under Waiting for a signature, at the top, which says what to tell them. Their **Show code** opens in a modal a code that the person scans to sign on their own phone, or the instructor sends the link to their email address from their sheet, which the instructor can replace for that message (W-130). The instructor goes on to the next person, and the person moves under Here the moment they sign, which the card shows once the code's modal closes.
   A person who brings guests is checked in with them, in one press or one scan: a guest has no name and no code, and is never checked in alone. The card counts the guests among those here, all of them to start with.
4. During the session the rarer marks are under **More** on a person's row: **late**, **left early**, **no-show**, how many of their guests came, which the instructor lowers where fewer came, and each undo.
5. Once the session has started, in a session of a class that grants a certification, they press **Mark completed** on each person who completed it. Where the class gives more than one certification, they mark who earned which.
6. They press **Submit attendance** at the foot of the card, which also ends the session: where it is offered there is one button, and no End session beside it. Attendance is closed, and everyone marked as completed holds the certification from that moment. If the class names a Slack channel, they are added to it. For a session paid by the hour, the time each instructor stopped is recorded at this press. The card then shows the roster in words.

Under Submit attendance, Links opens the session's links, each a title and a web address such as the instructor's slides, with Add link, Edit, Remove, Move up and Move down, and the program's documents above them read only. Save sends the whole list and draws the card again in place. The people registered see them on the session's page and on their registration, after the program's documents, and nobody else but the instructors and the admins (EVT-11). For a session of a run, Links leads with the choice of this session, this and following, or all. An admin lists and sets the same links on the session's page (EVT-11). That is built.

The card shows nothing of an ID check: orientation is done in onboarding (W-3). Where the session says that the person may not take its attendance, each control is drawn disabled, and once attendance is submitted the roster is words. Before teaching, the instructor can practice on the practice session, always in their list: the same card on made-up people, where every press is answered as on a real session and nothing is saved, charged or sent, and Start over begins it again (`design.md` EVT-48). Built: the card as above, with the code and the link to sign (W-130) and a guided tour of the card on the practice session (`design.md` POR-21), which the server serves (EVT-48).

The other ways to check in, and people not on the roster, are W-45. Attendance that is not handed in is W-46.

**Ends with:** a session on record with who came, who completed it, and when its instructor started and stopped. Everything the pay and the no-show rules need follows from it (W-96, W-47).
**Goes wrong:** the instructor opens the card long before the session, or on the wrong day (a check-in or Start session earlier than the setting allows shows the session's time and asks them to confirm, once for that session, or is refused where the hackerspace set that, EVT-9); the instructor of a session paid by the hour forgets Start, or hands in long after the session (the scheduled time stands, marked as not recorded, and the treasurer's report lists it); a second instructor is teaching too (each has their own Start on their own phone, and either can mark the roster); the internet is down (the card works on the building's network); a code is scanned for a person who is already checked in (the card says so, with the time, and changes nothing, which is how a copy of a pass shown by a second person is seen); the pass is for another session or another day (the card says which, and checks nobody in); the registration was canceled or refunded (the card says so); a member who is not registered shows their badge (the card says so, and offers to add them as a walk-in, W-127); the code cannot be read or is not known, or the badge has run out (the card says which).
**Needs:** POR-12, POR-22, POR-21, EVT-48, EVT-11, INS-1, INS-2, EVT-9, EVT-10, EVT-24, EVT-33, EVT-35, CERT-3, AGR-6, SLK-12, MEM-22.

### W-96 What an instructor earned is worked out
**Who:** the system, then the treasurer. **Starts when:** attendance for a session is handed in.
1. The system reads the session's pay arrangement (INS-3).
2. It works out a line for each instructor of the session, and each line shows the facts it was worked from.
3. Where a session has several instructors, the amount is shared as the session says.
4. A refund made later adds a line that takes back the share it affects.
5. The lines wait on the treasurer's list (W-97).

**Ends with:** earnings on record that anyone can check against the session. A session with no pay arrangement produces no money line, and its hours are still counted.
**Needs:** INS-3, INS-4, QUE-3.

### W-97 The treasurer reviews and pays instructors
**Who:** the treasurer. **Starts when:** they open the instructor pay list, or their usual day for paying comes round.
1. They open Instructor pay, under Financials, on its Waiting tab, or a task of the list, which leads to its row. They see the earnings waiting for approval, session by session, each with the facts behind it.
2. They approve them. Where an amount is wrong they change it, stating the instructor's figure for the session with a reason, which approves that instructor's waiting lines for it, and the change is a new line. Reimbursement requests are answered on their own page (W-146).
3. They open the Approved tab, or run the report Instructor pay owed: approved and unpaid earnings by instructor.
4. They pay each instructor outside the system, by cash, check or transfer.
5. They record each payment on the Approved tab, against the lines it covers: how it was paid and its reference. Its amount is the lines' total. Those lines now show as paid, to the treasurer and to the instructor.

**Ends with:** every earning either waiting, approved or paid, and a report that matches what left the bank.
**Goes wrong:** a session has no start and stop recorded for an hourly arrangement (it is on the report Instructor pay to check, and the treasurer can correct the times with a reason); the recorded times run far outside the session's schedule (nothing bounds them: this review is the check, INS-2); a payment was recorded against the wrong lines or by mistake (it is voided with a reason and kept, its lines are owed again, and the right payment is recorded; nothing is edited).

Built, every step (`design.md` INS-5 to INS-8). A payment is voided on the Paid tab.

**Needs:** INS-2, INS-5, INS-6, INS-8, PAY-76, QUE-3, AUD-1.

### W-98 An instructor checks what they taught and were paid
1. The instructor opens Your pay, from the head of the Teaching page in the portal: each session they taught in a year, its times, what it earned, and whether that is waiting, approved or paid, the payments made to them, and their reimbursement requests with where each stands. Each session leads to its card.
2. If a line looks wrong they tell the treasurer, who changes the amount (W-97).

Built, every step.

**Needs:** INS-7, INS-5, PAY-78.

### W-144 A person asks for a reimbursement
**Who:** a person signed in: a member, a volunteer, an instructor. **Starts when:** they paid for something for the organization.
1. They open Billing in the portal and press Ask for a reimbursement. An instructor who bought supplies for a session they teach may open the session's card instead, from Sessions you teach on the Teaching page, or from Your pay for a session already taught, and press it there: the session is then named.
2. They type the amount and what it was for, and choose how it is paid back: Paid out, money handed to them by check, cash or transfer, or Credit, spent on their next invoice.
3. They take a picture of the receipt or choose a screenshot of it, up to three pages, and send it.
4. The request waits, listed on Billing, and on the session's card where it names the session, with Withdraw.
5. The treasurer's role is told (W-146).

**Ends with:** a request waiting on the treasurer's list, with its receipt.
**Goes wrong:** the receipt is not a picture (it is refused at the form, nothing is kept); the person sends the wrong amount or the wrong way (they withdraw it while it waits and ask again); they are taken off the session (they name it no more, and a request they made stands).

Built.

**Needs:** PAY-74, PAY-75, PAY-78, PRM-15, SEC-17, NTF-1.

### W-146 The treasurer answers a reimbursement request and pays it back
**Who:** the treasurer. **Starts when:** they are told of a new request, or open the list Reimbursements.
1. They open Reimbursements, under Money, on its Waiting tab, or a task of the list, which leads to the request's row. They read the request with its receipt.
2. They approve it, for the amount asked or for another amount with a reason, and keep the person's way or change it. Or they decline it with a reason. The person is told either way, a decline with its reason.
3. Approved as credit, the amount is credit on the person's account at once. It comes off their next invoice by itself, and nothing more is done.
4. Approved as paid out, the amount is a line owed to the person. The treasurer hands the money over outside the system, by check, cash or transfer.
5. They record the payment on the To pay tab, against the person's lines it covers: how it was paid and its reference. An instructor's line on a session may instead be paid with their pay, on Instructor pay's Approved tab (W-97). The lines then show as paid, to the treasurer and to the person.

**Ends with:** each request declined, credited, or paid out and recorded as paid, kept apart from pay in every report and in the accounting export.
**Goes wrong:** the receipt does not show the amount asked (the treasurer approves the amount it shows, with a reason, or declines); a payment was recorded against the wrong lines (it is voided with a reason and kept, its lines are owed again, and the right payment is recorded; W-97).

Built. A request on a session is answered from Instructor pay's Waiting tab as well, and the form goes back there.

**Needs:** PAY-75, PAY-76, PAY-78, INS-6, PAY-5, PAY-32, QUE-3, AUD-1.

### W-147 An approved reimbursement is voided
**Who:** the treasurer. **Starts when:** an approval was made by mistake.
1. They open the request on the All tab of Reimbursements and press Void, with a reason.
2. Paid out: while its line is not paid, a second line takes the amount off, and nothing is owed. Where the line is on a payment, they void the payment first (W-97), and then the request.
3. Credit: while none of the credit is spent or paid out, the credit is taken back whole. Where any of it is spent, the request is not voided.
4. The person is told, with the reason.

**Ends with:** the approval undone on the record, nothing edited or removed.
**Goes wrong:** the credit was spent or paid out before the mistake was seen (the void is refused, and the approval stands).

Built. A request on a session is voided from Instructor pay's Approved tab as well.

**Needs:** PAY-77, PAY-5, INS-6, AUD-1.

### W-148 Connecting the books
1. A system admin enters the Intuit app's id and secret, presses Connect, confirms it is them and grants access.
2. The treasurer maps (W-149) and names the plugin and the first day in the money settings.
3. For each payment company, the treasurer turns Post its sales and refunds on once its own connection is off, or leaves it off.

**Needs:** INT-17, QBO-1, PAY-15, QBO-8, QBO-9.

### W-149 Mapping the accounts
1. The treasurer picks each mapping from QuickBooks' lists on the plugin's page.
2. In QuickBooks they map the pay account alone to the 1099 box.

**Needs:** QBO-2, QBO-7.

### W-150 A posting fails, and is retried
1. The job retries a failure; one a person must mend waits.
2. The treasurer opens the task on Accounting postings, reads QuickBooks' words, and maps again, picks the vendor on the posting with Set vendor, or connects again, then presses Retry.

**Needs:** PAY-15, QBO-4, QBO-5, QBO-6, QUE-3.

### W-151 Year end
1. Nothing of the year waits or failed, and each person paid answered the W-9 invite.
2. The treasurer files the 1099-NECs from QuickBooks, checked against Instructor pay by year.

**Needs:** QBO-4, QBO-7, INS-8.

### W-47 A no-show
1. Attendance is in (W-95). A person who neither canceled in time nor was checked in is a no-show.
2. The system works out which repeat this is for that person and prepares the consequence from the policy: a warning to acknowledge for the first, or a block from registering for a set time for a repeat.
3. The no-show counts at once, and a warning follows it. A block waits on the "No-shows to confirm" list for an admin with the permission, who sees the person's history of no-shows and approves the block or lets it go.
4. The person is told, with the appeal link (W-48). A warning is theirs to acknowledge. While a block holds they cannot register. Signed in, the refusal says the day it ends (W-42). Not signed in, the form refuses their address on the page in words that give no reason, and an email to that address says the day (W-41).
5. An admin does not register a person while their block holds: they end the block early, with a reason, and then register them.

An admin can also excuse a no-show, which then counts for nothing, and clear the excuse again.

A block is proposed only for a no-show whose session ended inside the policy's window before now. Where a no-show stops counting, its block is withdrawn, and an admin who then presses Approve is told it was already settled.

Built, on the server and on the screens: every step above. The appeal link in the notice is built, with its page (W-48). On the portal the person sees the warning to acknowledge and the block, and Register is drawn disabled while it holds. On the admin's side No-shows lists the blocks, and a block's page and a person's No-shows card show the person's whole history of no-shows, with Approve, Decline, End block, Excuse and Clear excuse (`design.md` EVT-21).

**Ends with:** a warning acknowledged, or a block that ends on its day or that an admin ended early. No fee is raised and nothing is owed.
**Needs:** EVT-21, EVT-12, EVT-4, QUE-3.

### W-48 Appealing a no-show
1. The person, or their guardian, appeals once while the no-show counts and until the last day a setting gives: from the portal, by Appeal on the home's To finish, in My registrations or on the missed session's panel, or from the link in the person's notice of the no-show. They give their reason in a modal that names the session and its day. The appeal spends the link.
2. The appeal waits on the board's list "No-shows to confirm", and lifts nothing meanwhile. An admin who reads blocks reads it. One who holds the permission that decides blocks grants it, by excusing the no-show or ending its block early, or declines it with a reason. A holder of that permission may rule on their own appeal.
3. The person is told when it is granted or declined. An excused no-show no longer counts toward a repeat. No money moves.

**Goes wrong:** the no-show no longer counts, or is past its last day (refused, and the link no longer works); the person appeals a second time (refused: one appeal for each no-show); the answer to the link's send is lost and it is sent again (answered as not signed in, and the portal shows the appeal).

Built: the appeal, the link, the task and the notices, and the pages of the portal, the link and the admin's side, with a guardian's page of a child's registrations (`design.md` EVT-22).

**Needs:** EVT-22, EVT-21, QUE-3, SEC-32.

### W-49 The hackerspace moves or cancels a session
1. Admins change the time or the place, or cancel, and give a reason each time. An instructor asks the events role for any of these (W-94).
2. A canceled session stays on the calendar, marked canceled with its reason, until it is over: nobody is registered for a drop-in, and the calendar is how they learn. A session that is moved after it was published keeps when it was moved and why, and the calendar shows both.
3. Everyone registered is told. For a cancellation, every registration is canceled and refunded in full, with nobody asked, whatever becomes of its refund. Money that cannot go back, a refund refused or failed or a payment made outside the site, stays on the registration, and the payment waits on the treasurer's "Payments with no member" list with what is owed, why and the lines it is owed on, until the treasurer refunds it, records it as refunded outside, or voids it; the notice says the treasurer will refund it. For a move, each person keeps their seat, and whoever cannot make the new time cancels for a full refund until the session, as moved, starts.
4. Outside listings and calendar feeds update. A listing that was posted by hand waits on the "Listings to post" list to be changed by hand.

A session of a run is moved or canceled as this session, this and following sessions, or all sessions of the run that have not started, and each session the choice reaches goes through steps 2 to 4 as one session does. A cancel of this and following sessions ends the run's recurrence there (`design.md` EVT-15). A week that is skipped is canceled, and the calendar says so. A session's facts, what a registration opens among them, its links and its instructors are changed with the same three choices, on its page and its Instructors card. Steps 1 to 3 are built, the three choices among them, on the server and on the Cancel form and the session's page, the full refund on request after a move among them, and the task for money that could not go back, with its Refund and Record a refund made outside, and the line that says what is not refunded yet on the member's registration and on the session's list. The outside listings of step 4 and the calendar feeds are built (EVT-38, EVT-14): Slack and Google Calendar are changed by program, and a listing posted by hand waits on the list.

**Goes wrong:** a person was told their money is being refunded and the refund is declined later (they are not told again, and the list holds the payment); the move would clash with another session in the same area (warned of, naming that session and its time, and saved only when the person says to go on); a published session should come off the calendar, or should have been private (it is never taken back and never made private: it is canceled).
**Needs:** EVT-1, EVT-7, EVT-8, EVT-11, EVT-13, EVT-14, EVT-15, EVT-25, EVT-26, EVT-38, PAY-10, QUE-3.

### W-50 Asking for a session
1. On the portal's Classes page, which groups the classes by category with a view of those coming up (POR-8), a person opens a class that has nothing scheduled and chooses "I'm interested!", with the days and times that suit them. Or they suggest a class that does not exist.
2. The request counts on the demand board. Past a threshold the events role and the instructors channel are told.
3. An admin who manages events opens the class's row on the demand board, sees how many people are interested and the days and times that suit most of them, and schedules a session from the row, or accepts an instructor's offer (W-51).
4. When the session is published, everyone who asked is told first.
5. A suggestion goes to the events role, who are told of it. An admin puts it under a class, after which it counts for that class, or closes it with a reason, which the person is told.
6. A suggestion may name its area. The area's stewards are told of it with the events role, find it on the Suggestions tab of Demand, and put it under a class or close it as the events role does. The admin who puts it under a class may change or clear its area.
7. The area's stewards write to the person who suggested it with Message the steward on the suggestion's row, and the person is told of each message on their channels. A suggestion with no area has no thread, and a closed one keeps its thread to read.

Steps 1, 4, 5, 6 and 7 are built, on the server and on the screens (EVT-17).

**Goes wrong:** the area has no steward (the events role is told as always, and the suggestion has nobody to write on its thread until a steward is given the area); a steward names an area that is not theirs (refused as one that does not exist).

**Needs:** EVT-17, EVT-20, EVT-46, POR-8, PRM-5, SLK-5. **Open:** question 25.

### W-51 A class needs a teacher
**Starts when:** a class has demand and no instructor, or a scheduled session loses its instructor.
1. It is marked as needing a teacher and appears on the board with the demand behind it.
2. The class's active instructors are told by their usual channel. The need is posted to each chat channel an admin chose for it on the notifications page, naming no person, and nothing is posted where none is chosen (EVT-18, SLK-8).
3. An instructor presses "Interested in teaching a class" on their Teaching page and chooses the class or the session under Needs a teacher. For a class they give the dates they can teach in the same form, and for a session none. That makes an offer to teach. Their open offers stand under their classes in Classes you teach, where they can withdraw one. The link on the post opens the same page and carries no authority: they sign in there and offer as themselves.
4. The events role confirms. The session is created, or the instructor is assigned to the existing one.
5. If a scheduled session still has no teacher close to its start, the events role is prompted to cancel it (W-49).

**Needs:** EVT-18, CERT-11, SLK-5, SLK-8, QUE-3.

### W-131 A member applies to teach a class
**Who:** a member, or an instructor of another class, and an admin who manages events. **Starts when:** the person opens Teaching in the member's menu, or presses Interested in teaching on the Classes page, which opens it.
1. For a person who teaches nothing the page says what teaching at the hackerspace is, in the site text About teaching: that it always wants instructors, how it works, what instructors are paid and how to volunteer.
2. The person presses "Interested in teaching a class", chooses a class from the dropdown, under Needs a teacher the classes whose active instructors number a setting or fewer and the coming sessions with no instructor, and under All classes every other class, and writes a few words on what they know. That is an instructor application, and the class then reads "(applied)" in the dropdown. The person sees their open applications on the page and can withdraw one.
3. The application stands on the list Instructor applications, and on the Applications tab of Demand.
4. The admin evaluates the person as the hackerspace does, and accepts or declines with a reason. Accepting certifies them to teach the class and makes them active for it at once.
5. The person is told either way.

**Ends with:** a new instructor of the class, active for it, or an application declined with its reason.
**Goes wrong:** the person is on the class's list and has paused (Classes you teach offers Resume my teaching, and they mark themselves teaching again with no evaluation, CERT-11); the person is certified to teach the class or the session chosen (that makes an offer to teach, W-51); the class's instructor certification has a requirement the person does not meet (accepting is refused, naming what is missing, and the application stays open, CERT-15); the admin who decides applied themselves (they may accept their own, since they could add themselves to the class directly, except where the class's instructor certification carries permissions, PRM-7); the class's instructor certification carries permissions the admin does not hold through a role (accepting is refused, PRM-7).
Built, on the server and on the screens (`design.md` EVT-41), the guard on a class whose instructor certification carries permissions among it, on the server (PRM-7).

**Needs:** EVT-41, CERT-11, CERT-15, POR-8, POR-12, PRM-7, QUE-3, SEC-59.

### W-52 Proposing a new class (*Next*)
1. A person describes the class they want to teach.
2. Admins review. Approving creates the class and grants the proposer its instructor certification.

**Needs:** EVT-19.

### W-53 Open Make Night
1. The night is an event, a program of type Event, on the calendar every week as a drop-in: nobody registers, a person just comes, and it is free. Each week is a session of it, made by repeating the night with a recurrence that never ends, which a daily job keeps made ahead (W-39). A week that is skipped is canceled, and the calendar says so (W-49).
2. Visitors sign what the session asks and are checked in on a tablet, so the hackerspace knows how many came and who. A check-in tablet is pointed at the session as in W-45: it shows no roster, and can be left at the door.
3. A visitor who takes the tour has it recorded (W-1).
4. New member orientation is held during the night, at its own time, and no session is inside another. It is done in the onboarding tool, and never from a session's roster (W-3).

The first slice of the Events area builds step 1. Check-ins come with the rest of phase 3 (EVT-28).

**Needs:** EVT-1, EVT-28, EVT-15, AGR-5, ADM-7.

### W-54 Booking an area for a private session
1. Admins create a private session in the area for the period with Book an area, which asks its program as the New session page does, with New program… for the first booking of its kind: a rental is a session of an event like any other. A private use of an area is a private session.
2. The area is held, as by any session. Scheduling anything else there for that time is warned of as a double booking, naming the private session and its time to whoever may read it, and the person scheduling may go on (W-39).
3. Admins see it on their own list. It is never published. The public calendar shows it, in its list, month and week, as a block that says "Private event", with its area and its times and nothing else, so members can see that the room is taken. No other public list and no page shows it to anyone, a member included, and nothing is announced for it.

This is built, on the server, the admin's page that makes it, Book an area, and the public calendar's month and week (`design.md` EVT-26).

**Goes wrong:** the booking was made as an ordinary session and published (a published session is never made private: it is canceled, W-49, and a private session is made in its place).
**Needs:** EVT-25, EVT-26.

### W-55 Declaring a closure
**Who:** a board member who holds both the permission to declare a closure and the permission an announcement asks (`design.md` EVT-27). **Starts when:** the board decides to close, as for a storm.
1. They enter the period and the reason, and the closure's announcement (MSG-12): its title and body, filled in from the period and the reason, the website choice and where else it is sent.
2. They see every session in the period and choose for each, or for all: cancel, or ask the instructor to decide.
3. They confirm. Registered people are told and refunded where owed, outside listings update, and the announcement is posted, running until the closure ends.
4. When the closure is lifted early, its announcement ends and a reopening announcement is posted the same way.

That is built, on the server and on the closure's form and page (EVT-27).

**Needs:** EVT-27, EVT-8, MSG-12, SLK-5.

## Messages

### W-56 Sending a broadcast
1. Communications opens Broadcasts, under Communications in the admin's menu, presses New broadcast, writes the message, a long version and a short one, and picks the lists: computed ones (all members in good standing, holders of a certification, the people registered for a session) or subscribed ones (the newsletter).
2. On the broadcast's page they preview it and send themselves a test.
3. They choose how it goes: by email, to a Slack channel, or by text. A text goes only to the people on the list who agreed to texts, at a number that is confirmed (W-118). A channel reaches whoever is in it, so a sender whose permission is limited to lists sends no broadcast there (MSG-7).
4. They press Send. Before anything is sent, the window says how many each channel reaches, after duplicates and opt-outs are removed, and they send now or schedule it. A scheduled send is moved or canceled until it starts. While it sends and afterwards they see sent, delivered, bounced, complained, failed and unsubscribed.

Texts leave through a plugin, as email does, and only to a confirmed number of a person who agreed (MSG-9). An edit that another admin makes while the Send window is open is sent as edited: Send does not yet take the version the window showed (`design.md` MSG-4).

**Goes wrong:** a channel has no working transport (refused); a list is still kept by the import (no broadcast goes to it until an admin takes it over, MIG-25); the sender's permission is limited to other lists (refused, MSG-7).

**Needs:** MSG-3, MSG-4, MSG-5, MSG-7, MSG-9. **Open:** question 35.

### W-57 Joining and leaving a mailing list
1. Anyone enters their email on the card under "Members pay less" on the visitor's home, or on the page Mailing lists, `/lists/join`, choosing a list where several are open to the public. The answer is the same for any address. They are added only after confirming from an email: its link opens a page, and a press there adds the address. The link is used up by that press and never by an opening (SEC-32).
2. Every broadcast has a one-click unsubscribe that needs no sign-in.

**Needs:** MSG-3, MSG-5, SEC-14, SEC-32.

### W-58 An email bounces
1. The email service reports the failure. The address goes on the suppression list.
2. Notifications for that person fall back to their next channel.
3. If they have none, they appear on the "Unreachable" list, and the portal asks them to fix their email at next sign-in.

Where the address that bounced is the one they sign in with, changing it is W-110.

An address whose owner marked a message as spam goes on the list too. It still gets the security notices that go everywhere. An address leaves the list when its owner uses a link they asked for on the sign-in pages, and in no other way.

**Needs:** MSG-6, NTF-6, NTF-9, QUE-3.

### W-59 Choosing how to be notified
1. The member opens their notifications, which stand in the groups the server names, and picks channels for a group at once, by its one switch and its boxes, or for one type of notification by itself.
2. For the types that cannot be switched off, the member picks the channel and at least one stays on.
3. Their choice is read at each step of a notice that comes as a series, as a failed payment's does (W-6). A step goes on the channels they chose that the step names. A notice that cannot be switched off is never silent: where a step names none of their channels, it still goes on one they chose. A text is the exception, and goes only in a step that names text. Only where no channel they chose works at all does such a notice fall back to other channels. A notice that can be switched off goes only on the channels they chose that the step names, and never falls back.
4. Agreeing to texts records their consent, with the wording they were shown. A text goes only to a number that is confirmed (W-118). Replying STOP withdraws the consent. When the wording changes, they are not texted until they agree again.
5. An email address they type for their own messages is confirmed before it is trusted. A link goes to it. The page it opens names the address, and a press there confirms it, in any browser. Until then the address is sent only a few messages a day. The address they sign in with needs no such link, and neither does one the import brought.

Preferences, sequences and consent to texts are built, on the server and on the portal's notifications page. That a change of the wording asks for the consent again is built (MSG-9). How a step follows the member's choice, in step 3, is ruled and not yet built (NTF-3).

**Goes wrong:** the text service refuses a text because the number opted out there (it is taken as a reply of STOP: the consent is withdrawn, and the notice goes by its next channel); the member replies with anything but STOP or HELP (the reply is not kept, and nobody reads it; both of these are proposed and not yet built).
**Needs:** NTF-3, NTF-4, NTF-6, NTF-7, MSG-9, POR-9, SEC-14, SEC-32.

### W-118 Confirming a phone number by a texted code
**Who:** a member. **Starts when:** they want texts, and nothing has yet confirmed that the phone number on their record is theirs.
1. The member enters their phone number and asks for a code.
2. A text with a six-digit code goes to the number. It goes at any hour, since its owner has just asked for it, and it is the only text that goes to a number before it is confirmed.
3. The member types the code back within ten minutes. The number is confirmed, and it comes off the suppression list if it was on it.
4. They can now agree to texts (W-59). Only then does any other text go to the number.

The code is a fourth text beside the three that the system sends by itself (`design.md` MSG-9). It is built on the server, and no screen asks for the code yet. Until one does, no number is confirmed from the website, so nobody agrees to texts there and no text leaves the system.

**Ends with:** a number known to be its owner's, before a single notice is texted to it.
**Goes wrong:** the code is typed wrong five times (it ends, and they ask for another); the code has run out (they ask for another); codes are asked for over and over (asking is limited for the person, for the number and for the address the ask comes from); the number has no country code (it is read with the organization's own, a setting, and while that setting is empty it is no number for texts); the number came with the import together with a consent to texts (it counts as confirmed and needs no code; proposed, MSG-11).
**Needs:** MSG-6, MSG-9, MSG-11, NTF-7, SEC-14.

### W-60 Slack accounts matched, and directory syncs
1. The system finds the member's Slack account by itself: from the account id the import brought from Wild Apricot, or else by matching the email address they sign in with, or one the import brought. The match is made when they gain or change a sign-in address, and by a job that runs every ten minutes for people who have no account yet. The member does nothing.
2. They are added to the channel of each directory sync whose part of the directory they are in. At the start that is the members' channel; an admin adds and stops directory syncs on a settings screen.
3. When they leave that part they are removed from those channels automatically, and told. For the members' channel that is once a membership has lapsed past its grace period, never during it. Coming back adds them again.

A class's own channel is named in W-34 and filled in W-95.

**Goes wrong:** no Slack account has that email address (the member shows on the admins' list of people with no account, and an admin can link the two by hand); the account is already linked to another person (refused; where the import brings the account's id and the other person holds it only by a match, the match is ended and the import's link is made); the only address on file is one the member typed for their own messages (it is not matched, and an admin links the account by hand); the workspace's Slack plan does not let the system add or remove people (admins get a one-step prompt for each instead).
**Needs:** SLK-2, SLK-3, SLK-4, MIG-2.

### W-61 Addressing a notification to a Slack channel
1. A system admin opens a notification in the catalogue, adds a Slack channel to who it is sent to, and sends a test. A post to a channel carries the notification's short version, as a direct message and a text do, and email carries the long one (`design.md` NTF-1). The same screen edits both versions.
2. From then on each occurrence posts there. Nothing personal can be addressed to a public channel.

**Goes wrong:** the test cannot be sent (the admin is told so, and it is never shown as sent).

**Needs:** NTF-1, SLK-5, SLK-9.

### W-141 An admin messages a person
**Who:** an admin who may message people, as the Membership and Board member roles may. **Starts when:** they need to tell one person something.
1. They open the person's page and, in the Messages section, press Message on the Messages card.
2. They type the message, as plain text, choose whether it is sent under their own name or as the organization's general sender, where the form starts on the choice the organization set, and press Send.
3. The person is told on the channels they chose, by email or a Slack direct message, each time an admin sends. The message names the sender chosen, the admin by display name or the organization's general sender, and carries no address of either side.
4. The message stands in the Messages card of the person's page as a row of the one list of messages, one row for each channel, naming who it is from, and opens with its text as it was sent.

**Ends with:** the person told, and the message kept on their record with who wrote it and the sender shown.
**Goes wrong:** the person has no email address or chat account that works (the form says so, and nothing is kept); the admin does not hold the permission (Message is drawn disabled).
**Needs:** ADM-2, MSG-8, NTF-1, NTF-3, NTF-6, NTF-7, PRM-3.

### W-142 An admin reads what was sent
**Who:** an admin who may read every person's messages, as the Board member, Membership, Events and Communications roles may. **Starts when:** they need to see what a person was told, or what went out.
1. They open Messages under Communications. Every message sent to a person is listed, newest first, with whom it went to, who it is from, its subject, its channel, when it was sent and how its delivery stands.
2. They narrow the list by source (system, instructor, student, admin or broadcast), channel, status, days, a person or the recipient's name, or open a built-in view: Not delivered, From admins or Session messages.
3. They open a row. The message opens as it was sent, its subject and its text, with every secret it carried replaced by its name, or "Not kept." for a message sent before content was kept or never handed to a transport.
4. A message of a registration's thread with its instructors opens with its whole conversation under it, each message with its writer, what they were to the registration, its text and when.

**Ends with:** the admin has read what was sent, as it was sent.
**Goes wrong:** the admin may not read the thread (the message opens without it, and says so); the admin does not hold the permission (Messages is drawn disabled in the menu).
**Needs:** MSG-8, ADM-2, EVT-46, ADM-1, SEC-10.

## Sign-in, website directory and pages

### W-107 Signing in
**Who:** a member or an admin. **Starts when:** they choose Sign in on the public pages, or open the portal or an admin screen while signed out.
1. The frontend shows its own sign-in form (`design.md` D199). Their browser stays at the frontend's address throughout: the frontend passes what they type to the server, which checks it, and keeps none of it.
2. They press Sign in with a passkey, or choose their passkey in the address field's autofill. The browser verifies them, and the passkey signs them in, with no second factor after it (`design.md` SEC-70). Otherwise they give their email address, and either type their password or press Email me a sign-in link and ask for a one-time link by email.
3. For a link, they open it within minutes. It lands on the frontend, on a page that says whose sign-in it is and what is about to happen, and they press the button there. The browser that opened the link is the one signed in.
4. After a password or a link, an admin then gives their second factor, and so does a member who has turned one on (W-109).
5. The server gives the frontend a one-time code for the signed-in browser, which the frontend exchanges for the person's token. They land signed in, where they were going. Any other registered client makes the standard round trip of OAuth 2 instead: it sends the browser to the server's own sign-in pages, where steps 2 to 4 happen, and the browser comes back with the code. A link asked there lands on the first-party frontend that sent the browser, or else on the frontend on file (`design.md` API-13).
6. The person is told when the sign-in is from a device not seen before.
7. The browser stays signed in while it is used: a member's phone for weeks. An admin's powers, held through a role or a certification, lapse sooner, and return with the second factor (W-62).
8. In the portal the person sees where they are signed in, and can end any one of them or all of them. Signing out on a phone also discards that phone's badge key (W-25).

A person with no sign-in yet sets one up from a link sent to them: on joining (W-2), on being added to a Family plan (W-4), after the move from Wild Apricot (W-72), or from the command line tool (W-113). A person an admin gave a temporary password signs in with it once and sets a new one (W-145). Each link opens a page of the website, or a page of the server where no website is registered yet (API-13). A page that asks for a new password says the least length and suggests a longer one (SEC-20).

**Ends with:** a sign-in session in that browser, with what the person's own roles allow.
**Goes wrong:** the address is not on file, or the password is wrong (the answer is the same, takes the same time, and never says which part was wrong); wrong guesses are repeated (after the first few for one address from one place, the next answer from that place is refused unchecked and says how long to wait, a few seconds at first and half a minute at most; someone who guesses from elsewhere does not make the person wait; a browser that has signed in before as that person is not held to it, a sign-in by an emailed link never is, and nobody is locked out); an address is guessed at from many places (past a day's ceiling for the address, a password is checked only in a browser that has signed in before as that person, and an emailed link still signs them in); the password is right but shorter than the least length that applies to the person now (the page says so, and they come in by an emailed link and choose a longer one); wrong second-factor codes are repeated (after the first few, the next answer waits, a minute at first and an hour at most, and a browser where the second factor was already given is not held to it); the link has run out or was already used (they ask for another); they ask for a second link while the first still works (a second one is sent and is never dropped as a repeat, and the first goes on working); the button on the link's page is pressed twice (it counts as one press); the button is pressed on a page whose link is no longer the one open in that browser, because another link was opened since (nothing changes, and the page is drawn again and names the link now open; ruled and not yet built, SEC-20); someone else keeps asking for links to the person's address (a link that has not expired still works, and a browser that has signed in before as that person is not held to the limit); the password is forgotten (a reset link, which works once and for minutes, leads to the page that sets a new one; the new password ends every other sign-in session, and the person is told); the browser is already signed in (it is not asked again); the person's only passkeys were made at another address (the step says so, and offers a recovery code); a passkey that signs nobody in, one registered before passkeys signed people in, one without user verification or one of another address (the answer is the one a wrong password gets, and is counted the same way; they sign in another way, and a passkey they add then signs them in); wrong passkey answers are repeated (they are counted by the place they come from alone, so everyone behind one address shares the wait, a few seconds at first and the longest wait at most; passwords and emailed links are not slowed by it); the frontend's own key may not sign people in (a plain page says so, and names the admin's step that mends it, W-113).
**Needs:** API-13 to API-17, SEC-2, SEC-16, SEC-20, SEC-21, SEC-63, SEC-69, SEC-70, NTF-7, POR-16, ACC-28, MSG-2.

### W-108 An action that asks for a reauthentication
**Who:** a member or an admin, signed in. **Starts when:** they start one of the actions that ask for a reauthentication, which is a person proving again who they are. The two tables in SEC-59 are the list, and they say which of the actions ask each time.
1. The person starts the action: a member replaces their saved card, or an admin makes a refund.
2. Where a reauthentication that they gave a little while ago still stands, the action is done at once and nothing is asked. A reauthentication stands for a set time, which starts at one hour, in the browser and the sign-in session it was given in.
3. Otherwise a dialog opens over the page they are on (`design.md` SEC-59). It says in the server's own words what is about to be done: "Refund this amount to this person".
4. They prove again who they are, once, in the dialog. An admin gives their second factor. A member gives theirs where they have one, and otherwise their password, or asks for a new emailed link and opens it in the same browser.
5. On a right answer the action is done at once, with no further press. The reauthentication then stands, and covers every other action that asks for one, so a person who does several such things in a row is asked once.
6. The actions that change how the person signs in are the exception, and ask each time: changing a password, changing the sign-in address, setting up or removing a second factor, and making new recovery codes. A reauthentication given for one of them counts for that one action and never stands, and no standing reauthentication covers one.
7. The reauthentication, and what it was for, are recorded. For the few actions of highest impact, the board's role is also told afterwards.

A change of password or of sign-in address asks for its reauthentication in the page's own form, with the password in use beside it. A client that is not the reference frontend sends the person to the server's reauthentication page and brings them back.

For now the install asks none (`design.md` SEC-59): the action is done at once, as in step 2, and nothing is recorded for it. The steps above hold once the install turns the asking on. That a reauthentication stands for a while is built (`design.md` SEC-59). The actions that change how a person signs in ask each time, where the reauthentication counts for one action and no other.

**Ends with:** the action done by a person who was there to prove it, and a record that says so.
**Goes wrong:** the person cannot reauthenticate (nothing is done; a wrong answer brings the dialog back, and what they filled in is kept meanwhile); the reauthentication was given in another browser, or in another sign-in session (it does not stand here, and they are asked); the browser is no longer signed in to the sign-in session that asked (it gives no reauthentication; the frontend shows the sign-in form, and offers the form again after the sign-in); the action is tried from a link in a message (refused: a link cannot reauthenticate; a personal token or a key stands for one, W-111); an admin has lost their second factor (W-109).
**Needs:** SEC-59, SEC-2, API-10, API-13, API-15, API-24, AUD-3, NTF-5.

### W-109 Setting up, losing and resetting a second factor
**Who:** an admin or a member; a system admin for a reset. **Starts when:** a person is given a role (W-65), a member chooses to turn a second factor on, or a person has lost theirs.
1. A person given a role is told so. The next time they sign in they are led to the page that sets a second factor up, before they are sent on to where they were going. The permissions they hold through a role or a certification do not start until they have set one up. A member who wants one turns it on from the sign-in and security page of the portal.
2. On the portal's page How you sign in (`design.md` D199) they press the button for the type, a code from an authenticator app or a passkey or security key, and reauthenticate. Setting a second factor up changes how the person signs in, so the reauthentication is asked each time, in the page's own form (W-108). A passkey belongs to the address it was made at, so one made there works on the frontend. A code sent by email or by text does not count as one.
3. They are shown recovery codes, once.
4. From then on they sign in with it (W-107). They are told that it was set up.
5. A person who has lost theirs asks a system admin.
6. The system admin opens the person and resets it, with a reauthentication of their own. The reset takes effect at once.
7. The person is told on every channel they have, and every system admin is told. Every other sign-in session of the person ends. Their personal tokens do not: each keeps what the person may do without an admin's powers, and has those again once a new factor is set up, and the reset's confirm says so. Where the factor was lost to someone else, the person revokes their tokens, or an admin who holds the permission revokes them and ends the person's sign-in sessions on the Sign-ins and tokens card of the person's page, which the reset's confirm points to (W-115).
8. The person signs in and sets up a new one.

A member who no longer wants theirs turns it off from the same page, with a reauthentication, asked each time as setting one up is. Making new recovery codes asks the same way.

**Ends with:** a second factor that only its holder has, and a record of each time one was set up, removed or reset.
**Goes wrong:** the person who lost theirs is a system admin (another system admin resets it; where no system admin can sign in, it is the command line tool on the server, W-113); the person has no second factor set up (the reset is refused, and nobody is signed out or told); the person did not ask for the reset (the notices on every channel are how they hear of it, and every system admin hears too).
**Needs:** SEC-2, SEC-61, SEC-59, SEC-21, API-13, POR-16, NTF-9, MSG-2, AUD-3, OPS-31.

### W-145 An admin gives a person a temporary password
**Who:** an admin who holds the permission, and the person. **Starts when:** a person cannot sign in and cannot use an emailed link: their email does not reach them, or email is not set up yet.
1. The admin opens the person's page and chooses Set temporary password under More, and confirms it is them.
2. The server makes the password and the page shows it once, with when it ends. The admin gives it to the person, in person or by phone. Nothing shows it again.
3. Every sign-in session of the person ends, and the password they had no longer works. They are told on every channel they have.
4. The person signs in with their address and the temporary password. They are led straight to the page that sets a new password, after their second factor where they have one.
5. They choose a new password and are signed in. The temporary one has ended.

**Ends with:** the person signed in with a password only they know, and a record of who set the temporary one.
**Goes wrong:** the person does not sign in within the time it lasts, a week by default (it is refused as a wrong password, and the admin sets another); the person leaves the page that sets a new password (they sign in with the temporary one again while it lasts); the person has no sign-in address (it is refused, and the admin gives them one first, W-110); the person holds a role and the admin is not a system admin (it is refused, and a system admin sets it); the person is a system admin (it is refused: their way back in is the command line tool, W-113); the person did not ask for it (the notice is how they hear of it).
**Needs:** SEC-69, SEC-20, SEC-21, SEC-59, ADM-2, PRM-3, PRM-14, AUD-3, AUD-9, NTF-9.

### W-110 Changing a sign-in address
**Who:** a member; or an admin who holds the permission, for a person standing in front of them. **Starts when:** a person's email address changes, or the address on file is dead or is shared with someone else.
1. By the member: signed in, they press Edit beside the Email line in the section Email of their profile (POR-9), or Change your email on the Email row of Sign-in and security, which opens a page of its own, Change your email. It says "You sign in with" their address, and that a link goes to the new address and their email changes once they open it. They enter the New email address, with the password in use where they have one, reauthenticate in the same form, and press Change email. This reauthentication is asked each time, whatever was given before (W-108, SEC-59).
2. At the door, for a person who cannot do that: the admin presses Change email on the Sign-in card of the person's page (ADM-2), checks a photo ID against the person in front of them, records the type of ID seen, and enters the new address with a reauthentication of their own (MEM-21, PRM-3).
3. Either way a message goes to the new address, and nothing changes until the change is confirmed from there. The page that the member's form leads to says so: "We sent a link to the new address. Your email changes once you open that link." The link in the message opens a page of the website, in any browser: "Press the button to sign in with" the new address "from now on", and Confirm this address. Where the person's messages go to the address they sign in with, that page adds "We will send your messages there too." (MEM-21). It reads the same whether or not someone else has the new address (SEC-16).
4. The new address then replaces the old, and the person's messages move with it where they went to the old address. A separate address for messages stays where it is (MEM-21). A notice goes to the old address, and the person is told on every channel they have, at both addresses where they have a separate one (NTF-9). Every other sign-in session of the person ends, and every link sent to them before stops working (SEC-21).
5. Where the member made the change, a message to the old address carries a link that undoes it, for a set time. The page it opens, on the website, says what it does. A press there puts the old address back with the messages on it, removes any separate address for messages, and ends every sign-in session of the person (MEM-21). Meanwhile the profile shows the new address, and the page of step 1 draws no form: it says the change can still be undone from the link sent to the old address, and when the email can be changed again.

This is also how a person brought over whose address is dead or shared is given a sign-in (W-72).

**Ends with:** one email address for one person, which they sign in with and are written to unless they keep a separate address for messages, and a record of who changed it and, at the door, of the ID that was seen.
**Goes wrong:** the new address is already another record's sign-in address (refused, in a way that does not tell who else is on file); the person holds an admin permission, through a role or a certification (the change at the door belongs to a system admin); it is tried from a link, or with a token or key for the person's own address (it cannot be done there, PRM-14); the member did not make the change (the undo in the notice to the old address, which still works after whoever moved the address has changed the password); the address is to be changed again while the undo's time runs (the member's own change is refused, with words that say when it can be made, so the undo cannot be made void by a second move; an admin can still change it at the door); the undo was used (the password that stood at the undo no longer signs anyone in, and a second factor added since the change is removed, until a reset link to the restored address sets a new password).
**Needs:** MEM-20, MEM-21, MIG-4, SEC-16, SEC-21, SEC-59, API-13, POR-9, POR-16, NTF-9, AUD-3, PRM-3, ADM-2.

### W-111 A member makes a personal token for a script
**Who:** a member who writes their own scripts. **Starts when:** they want a script to act for them.
1. Signed in, they open the sign-in and security page of the portal and make a personal token. They give it a name and choose what it can do: everything they can do, chosen at first, or, for only what they choose, each area at no access, read, or read and change, and whether it includes their admin work. They are offered only what they can do themselves, and choose no more than the script needs. The form says that a token can do anything they can do here, paying and any admin work of theirs included, but cannot change their password, sign-in email address or second factor or make tokens or keys, and that anyone who has it can do the same until it ends or is revoked. They reauthenticate (W-108).
2. The token is shown once, with the date it ends. They keep it wherever their script runs.
3. The script calls the published API with it. It does what was chosen and nothing else, never more than the member can do at that call, which can be everything the member may do: reading their own records and the public calendar, acting for them (registering for a session, paying, changing their plan, updating their own details), and, for a person who holds permissions through a role or a certification, what those allow while they have a second factor set up. A script cannot answer a prompt, so the token stands for a reauthentication and for that second factor.
4. Everything it does is recorded as done with that token, and it is rate-limited as a source of its own.
5. The token is listed with the member's sign-in sessions, with its name, what it may do and when it was last used. A system admin sees it too, among every personal token, on the page that lists the apps and their keys. It lasts until its end date or until it is revoked, by the member at any time or by an admin who holds the permission (W-115). A change of password does not end it, and neither does signing out everywhere, nor an admin resetting their second factor, changing their sign-in address or ending their sign-in sessions. When it has ended they make a new one. What it can do is never changed: a script that needs more has a new token.

**Ends with:** a script that acts for its author and holds what its author chose for it.
**Goes wrong:** the member cannot reauthenticate (no token is made); the member chooses what they cannot do themselves (the option is disabled, and the server refuses it); the script tries to change the member's password, sign-in address or second factor, or to make a token or a key (refused: no token does that, PRM-14); it tries something the member may not do (refused, as the member would be), or that was not chosen (refused, with words that name what the token was not given and say to make a new token that includes it); it uses a role's power after the member's role ended or their second factor was reset (refused); the member is suspended (the token does not work meanwhile); the token leaks (the member revokes it, and an admin reads in the audit trail what it did, W-115); the token has reached its end date (the script is refused, and the member makes a new one); a system admin signed everyone out after a breach, or the server's signing keys were replaced (every personal token stops, and the member makes a new one).
**Needs:** API-9, API-15, API-18, API-24, APP-6, POR-16, PRM-14, SEC-7, SEC-21, SEC-29, SEC-59, AUD-1.

### W-79 Signing in to a connected service through the member system (*Future*)
**Who:** a member. **Starts when:** they open the wiki, the online learning site, a Google account the hackerspace gave them or another connected service, and choose to sign in.
1. The connected service sends them to the member system. If they are already signed in there, they are not asked again.
2. The first time, they see what it will learn about them and agree.
3. They land back in it, signed in. It knows they are a member in good standing, and their roles or certifications if it was granted those.
4. When their membership lapses, it learns so the next time it checks, and members-only parts close to them.

**Goes wrong:** the member system is down (nobody can newly sign in to any connected service; people already signed in stay so).
**Needs:** SSO-1, SSO-3, SSO-4, SSO-5, SSO-7.

### W-80 Registering a connected service (*Future*)
1. A system admin registers the connected service: its name, the exact addresses it may return people to, and what it may learn.
2. The secret is shown once and entered in the connected service's own settings, along with the member system's discovery address.
3. A test sign-in confirms it.

**Needs:** SSO-2, SSO-6, SEC-34. **Open:** question 44.

### W-81 The website directory: being listed, and finding someone
1. A member turns on their own setting, Include in website directory. Their name always shows: choosing to be listed is choosing to show the name. Their entry shows their photo, their pronouns and the classes they have completed, and no email address.
2. Another member, signed in and in good standing, searches by name, skill or certification and finds them. A search matches only what an entry shows.
3. The entry shows only while they are in good standing or in grace. When the membership ends, the listing disappears.

The website directory's pages are out of the reference frontend for now, and come back later in a form the project lead decides (`design.md` section 7.3, question 101). The steps above are the website directory as the server holds it. Its operations are switched off until its form is decided again, so nothing carries the steps out, and each person's stored choices stay (`design.md` section 7.3). Not built yet: pronouns as a part of every entry, and completed classes, which wait for completion to be recorded (DIR-1).

**Goes wrong:** the member is under 18, or has no date of birth on record (they are not in the website directory at all, and their own listing says why, DIR-1).
**Needs:** DIR-1 to DIR-4, POR-14. **Open:** questions 37 and 101.

### W-82 Publishing a members-only document
1. Admins write the document, attach any files, and choose its audience. They write the text on the document's editing page, as rich text or as its Markdown source, with a switch between the two: headings, lists, emphasis and bold, quotes, rules, links, and a file or a picture of the document. Everything else is shown as typed.
2. It appears in the portal, under Documents and links, for the people who may see it. A signed-out person who follows a link is asked to sign in. A person outside the audience is told why they cannot see it, in words that name the plan, the role or the certification the document is for.
3. Each later change of its text is kept as a version, with who made it. Putting, replacing or removing a file makes a version too, and each version lists the files the document then held.

The document's page holds the editor, with Preview, which draws the text as it will read. With script off it is the Markdown source in a plain text area. Every new version is kept as Markdown, and a member reads it drawn so (CNT-1, CNT-7). Documents and their files are built, with Markdown, the naming of the audience and what a version says of a document's files (CNT-1, CNT-2, CNT-4). A member reads them in the portal, and an admin writes them on the admin screens, where the one Edit holds the text, who may read it and whether it is in the menu. Who may read a document is kept on the document and not on a version, and a change of it, or of the menu alone, writes no version (CNT-7).

**Goes wrong:** a file was attached that should not have been (once it is replaced or removed its bytes are not kept, and the version says so: a file is served only for the document as it stands); a member's script asks for a document with a personal token (it reads what its person reads, and a document for everyone needs no token).
**Needs:** CNT-1 to CNT-4, CNT-7, API-18, POR-15. **Open:** question 45.

## Admins

### W-62 An admin sits down to work
1. They sign in with their second factor (W-107) and see their role's task lists with a count on each.
2. They open a task list, a table of its tasks, assign a task to themself so nobody else duplicates the work, and act on it. Anyone who works the list can reassign or unassign it.
3. The task leaves the list when the fact behind it changes. A system fault or a security event leaves when they resolve it, and comes back marked if it happens again.
4. The admin's powers, the permissions held through a role or a certification, stay live for a set time after the second factor was last given, and for a shorter time when they sit idle. After that the sign-in is a member's: the portal goes on working, and using those permissions again asks for the second factor. A dialog asks for it over the page they are on, and on a right answer the page is shown or the form is sent, with no further press. Where the action also asks for a reauthentication, the one answer does both (W-108). A browser that is no longer signed in is shown the sign-in form, and is offered the form again afterwards.
5. An action that asks for a reauthentication asks only where none stands: one that was given covers, for a set time, every other action that asks for one. The actions that change how a person signs in ask each time (W-108).

Which roles work a task list, and whether and where it posts, are set on the list's settings screen, by an admin who holds the permission for it. The screen that lists every task list leads there, also for an admin who works none.

A screen that is refused for a missing permission says which permission was missing, and that a system admin can give a role that holds it.

**Needs:** QUE-1 to QUE-4, API-13, SEC-2, SEC-21, SEC-59, PRM-8.

### W-63 The monthly board summary
1. An admin who holds the permissions for it makes the schedule once: the report or a saved view of it, monthly, to the board role and to the board's channel. A saved view's parameters are copied onto the schedule, so a later change to the view changes nothing that is sent. Where the report holds personal data, making the schedule asks for a reauthentication (W-108), and the board's role is told.
2. On its schedule the summary is built and sent to the board role and posted to the board's channel. Who is in the role is worked out when it is sent. A post to the channel for a report that holds personal data carries the report's name and its day, and no count.
3. At every send the schedule checks its maker again: that they are on file, are not suspended, and still hold the permissions the schedule needs.
4. Each number links to the report behind it, which can be run for any past date.

The board summary is built, a period beside the one before it, and so are the reports engine and its schedules, on the server and on the Reports screens (REP-4). What waits on a task list too long is a report of its own, Task lists waiting too long, read as it stands when it is run. Built with them: the copy of a view's parameters, the board's notice when such a schedule is made, the check of the maker at every send, and what a post to a channel leaves out (REP-5, REP-7).

**Goes wrong:** the schedule's maker has left, is suspended or no longer holds a permission it needs (nothing is sent, the list of schedules shows that the schedule has outlived its maker, and each send that was due is a fault on the system faults list, W-62).
**Needs:** REP-1, REP-2, REP-4, REP-5, REP-7, SEC-59. **Open:** question 36.

### W-64 The voting roll
1. A board member runs the roll for the day of the meeting: who may vote and who may stand, by the rules on continuous good standing.
2. They export it. The roll is personal data about many people, so the export needs the permission for that and a reauthentication (W-108), and it is recorded.
3. The vote itself is run outside the member system (`design.md` section 22).

**Goes wrong:** the rule reaches back to days before the mirror (the history here then holds the terms the import rebuilt from Wild Apricot's paid membership invoices, or from the payment company's record for a legacy subscriber, each marked so; a day that neither an invoice, the company's record nor a run saw is held by nobody, R494).
**Needs:** MEM-17, MIG-2, REP-2, REP-7, SEC-59, R494.

### W-113 The first system admin, and restoring access
**Who:** whoever installs the system; afterwards, a system admin who has a shell on the server. **Starts when:** the system is freshly installed, or no system admin can sign in.
1. A fresh install has no admin, and no set-up page is open to the web.
2. On the server, the command line tool adds the system admin, naming the person, and prints a one-time link for them. A first system admin is made in no other way, and a later one can be added the same way. The same tool registers the first client, the frontend, for that person, and prints the client's id and its secret once. Asked to, it makes the frontend's own key in the same step and prints that once too (proposed, API-17), and with a further option gives that key the mark that lets the frontend sign people in. Where a working frontend's key already has that name, as after a lost server, the tool says so and offers to revoke it in the same step.
3. The audit trail records it as done from the command line: the host, the operating-system account, and the person it was done for.
4. That person opens the link on the website, chooses their password and is signed in. The home then asks them to set up a second factor (W-107, W-109), and the admin's powers wait for it. Only a link printed before any website was registered, on a fresh install, opens the server's own pages: there they set their password and a second factor, and Done on their recovery codes leads to the website's home, where they sign in, or to the factors page while no website is registered. A passkey made on the server's pages is of no use on the website, so the page says to make one on the website after signing in. Run again for the same person once the website is registered, the tool prints a new link that opens on the website, and resets nothing while they have no second factor.
5. Signed in, they are asked for what makes the install the hackerspace's own: its name, its logo and the rest. They give the other roles (W-65). The plans are entered by the treasurer's role, which alone creates and changes them.
6. Later, when no system admin can sign in, as when the only one has lost their second factor, the same tool restores access. Run for that person, it asks to confirm, resets their second factor and prints a new one-time link. Only the named holders of a shell on the server can run it, and it is recorded the same way.

A frontend whose key has no mark cannot sign anyone in, and nobody can then sign in on it to make a new key on a screen. On the server, `mh client add-key` makes a marked key for the client on file, for a named system admin, and offers to revoke that client's other frontend keys in the same step. The new key is put in the frontend's environment. As built, the command gives the mark only where its option asks for it. Three things are ruled and not yet built: the command makes a marked key unless an option asks for an unmarked one, and never offers to revoke a marked key while it makes an unmarked one (OPS-31); every system admin is told the first time a marked key is used, and from where (SEC-28); and the board's role is told when a marked key is made (SEC-59).

A later client is registered, changed or removed by a signed-in system admin, with a reauthentication (W-108, API-14). On a development machine the sample data makes a sample system admin, who signs in at once with nothing to set up, and no one there is asked for a second factor (OPS-37). On a real host these steps are part of the install, which is written with the production arrangement, in the folder `production/` (OPS-19).

**Ends with:** a system admin who can sign in, and a record of how that came about.
**Goes wrong:** the last system admin is about to be removed (refused); a person who has left the role still has a shell (the list of who has one is reviewed with the report of roles and their last use).
**Needs:** OPS-9, OPS-14, OPS-19, OPS-31, OPS-37, API-13, API-14, API-17, SEC-2, SEC-28, SEC-59, SEC-61, AUD-1, PRM-3, PRM-7, PRM-8.

### W-114 The nightly backup, and testing a restore
**Who:** the system; a system admin who has a shell on the server. **Starts when:** each night, by itself; and when a restore is to be tested.
1. Every night a scheduled job backs up the database, encrypts the backup and sends it to the destination set in settings, which for now is a folder. The copy of the audit trail leaves the server the same way. Stored files go with the backup too (OPS-3).
2. An admin screen shows the last good backup and the last tested restore.
3. To test a restore, a system admin runs the command for it on the server. It restores a backup into a scratch database and checks it, and checks that each restored record of a file has its file.
4. When a backup is needed for real, as after a lost server, a system admin restores it with the command for that, into a new and empty database and never over the live one (proposed, OPS-35).

Getting a copy off the premises is left to how that folder is set up (OPS-34). Who watches the backups and who holds the keys is the hackerspace's own procedure (D139). No real restore of stored files has been run on a host yet (OPS-3).

**Ends with:** a backup in the folder every night, and a restore that is known to work.
**Goes wrong:** a backup fails, or the last good one is older than the set time (a fault on the system faults list, W-62); the drive the folder is on is not mounted (the backup is refused and reported, and nothing is written to the server's own disk in its place); one stored file cannot be read (the database still gets its backup; the backup of the stored files is recorded as failed and names the files, and the newest backup that holds every file whole is never rotated out); the backup to be tested was made by an earlier version of the code (the test stops before it reads a row and says so, and that backup is restored and tested with the version that made it; ruled and not yet built, OPS-35).
**Needs:** OPS-3, OPS-12, OPS-14, OPS-30, OPS-31, OPS-34 to OPS-36, AUD-6, QUE-3.

### W-65 Giving a person a role
1. A system admin opens the person and adds a role. The system admin role carries the global admin permission, and only its holder gives, changes or ends a role. They can give any role.
2. The screen shows what the role allows: a card for each area, with a row for each of the API's groups and its ticks (ADM-3).
3. They limit it to one shop, program or mailing list if that is all it is for, and give it an end if it is temporary. Later, the holding's Change changes the limit or the end in place (PRM-5, PRM-6). A steward is also given from the area's page: Add steward finds the person and gives the role chosen limited to that area, and Remove on a steward's row ends that holding (ACC-29).
4. They reauthenticate (W-108). The role is given at once and recorded. When the role is system admin, the board is told afterwards.
5. The person sets up a second factor before the admin's powers start: a code from an authenticator app, or a passkey or security key, whichever they choose (W-109).

When a role ends or its holder is suspended, an integration key they made keeps what it was given, and the report of who may do what lists it. A system admin who holds those permissions replaces the key to take it over (PRM-12). The person's own personal tokens hold only what the person may still do.

**Goes wrong:** someone without the global admin permission tries to give, change or end a role (refused); the admin tries to change their own roles (refused); the role is to be limited to a type of record that none of its permissions can be limited to (refused); a role held with a limit is taken for the role itself (it never counts as the role held: it gives only the permissions that can be limited to that type of record, on the records under its limit, and it makes nobody a system admin).
**Needs:** PRM-3 to PRM-7, PRM-12, ACC-29, ADM-3, SEC-2, SEC-3, SEC-11, SEC-59.

### W-88 Changing what a role or an age band may do
**Who:** a system admin. **Starts when:** the board changes who is permitted what.
1. They open the role's page, which is its form and holds its permissions: a card for each area, and in it a row for each of the API's groups, with View, Create, Edit and Delete and the row's extra ticks (ADM-3). The age bands are on a page of their own beside it (PRM-9).
2. For a role, they tick the cells and the extra ticks it holds, such as exporting personal data, or open a row and tick its single permissions. They may also say which certifications the role needs: it then counts only while they do, and the screen names the holders who would stop now (PRM-7).
3. For the age bands, they set where the lines between them fall and each band's default for a newly added tool, area or program. The lines for one particular tool, area or program are set on that thing (W-34).
4. Save first shows who is affected and what each gains or loses, listing only what changes, and nothing is saved until they save there; going back keeps what they ticked. They confirm with a reauthentication (W-108).
5. The change applies at once, everywhere: screens, the API and the readers.

The bands' default lines are built: the Age groups page shows each band's default and links to the setting, a new tool, area or program copies them into its own lines when it is made, and a default changed later changes nothing already made. A band with no line of its own reads alone (AGE-3).

**Ends with:** one place that says who may do what, and a record of who changed it.
**Goes wrong:** the system admin raises what a role they hold themselves gives (refused: another system admin makes that change); a change would leave no system admin (refused).
**Needs:** PRM-1 to PRM-3, PRM-7 to PRM-11, AGE-2, AGE-3, SEC-59. **Open:** question 52.

### W-76 Someone shows up on the night and fills in their own details (*Future*)
**Who:** an admin and a person at the door. **Starts when:** someone arrives for a class or Open Make Night and their details are missing or out of date: no waiver, an old phone number, a card that failed.

The hand-over, in which the admin passes their device to the person, is a future feature and is not designed (`design.md` section 22.8). Until it is built the person is served by what exists:
1. The admin finds the person or makes the record and, where the person is joining, assigns the membership (W-13).
2. The person is sent the link that sets up their sign-in (W-107). Signed in on their own device, they bring their details up to date, sign and pay (W-8).
3. A person with no device signs the waiver on paper, and an admin records it (W-19).
4. The person is checked in (W-45).

**Needs:** ADM-10, MEM-11, API-13, AGR-7.

### W-83 Who is behind on what
**Who:** the membership role or the treasurer. **Starts when:** they open the payments board.
1. One list shows everyone who owes anything, dues or a recurring item: the amount, how many days, what is affected, and where the recovery case stands (W-6).
2. They filter (storage only, more than a week, no contact yet) and open the Billing section of the person's page.
3. They log a contact, send a message from a template, or record a promise to pay. While a membership is in grace, they can extend its grace to a day with a reason, from the case's page (`design.md` PAY-26).

**Ends with:** nothing owed that nobody is looking at.
**Needs:** PAY-32, PAY-35, PAY-26, QUE-3.

### W-66 Adding a plugin
1. A volunteer developer writes the plugin against the interface, starting from the fake, until the conformance suite passes. Its manifest states the least authority its key needs at the outside system, and where the outside system gives no narrower key it says that in plain words (INT-6). A plugin that has been tried against no real account lists what is still to confirm (`design.md` section 8.2).
2. A system admin installs it and enters its settings and secrets, with a reauthentication (W-108). The set-up screen says what authority the key should have, such as a mail key that can only send.
3. They run its test and enable it. Nothing in the core changed.
4. A change to a plugin's keys is told to the board's role afterwards.

**Goes wrong:** an address in its settings points at a private address, such as one inside the building (the call is refused, in the test and at every call after it); a setting that its manifest says is needed is unset (the plugin cannot be switched on, and the refusal names each one, INT-6).
**Needs:** INT-1 to INT-6, INT-12, INT-15, SEC-25, SEC-59, SEC-65.

### W-67 Telling an outside system when something happens
1. A system admin adds a webhook, with a reauthentication (W-108): the address and the hooks it should receive.
2. A delivery carries ids and the names of the fields that changed, and never a value of the record, whatever the hook. The outside system reads the details through the API with a key of its own, which reads only what its permissions allow.
3. Each delivery is signed with a secret of that subscription, over the body and the time, and is retried on failure. It is listed in the delivery log, where an admin with the permission can replay it. Changing the subscription's address makes a new secret, which is shown once.

A piece of hardware has a subscription of its own, which nobody adds here: it is made with the hardware's key and shown on the hardware's page (W-32, `design.md` HW-7).

**Goes wrong:** the address resolves to a private address, such as the server itself or something inside the building (refused, at every delivery and not only when it is saved); the address answers with a redirect (not followed).
**Needs:** INT-7, INT-8, HW-7, PRM-12, SEC-59, SEC-65.

### W-68 A person asks to be forgotten
1. The person asks for the deletion of their details.
2. A system admin reviews what must be kept and confirms. Personal details are removed, and what the ledger and the law require remains, detached from the person. Every liability waiver the person signed is kept as it is, with the name as signed: deleting a person's data never deletes one (SEC-5). The audit trail keeps its entries, without the values that were kept apart from them.

**Needs:** SEC-5, SEC-3, AUD-8. **Open:** question 37.

### W-69 Someone is testing stolen cards on the checkout
1. Declines pile up. Every decline on a public payment form is counted: a session's checkout, the donation page, joining, a payment link and paying one invoice another way.
2. Each source has a count of its own: an address, a typed email address, a link, a signed-in payer. A source that reaches the number for one source is refused checkout until the window passes. Nobody else is touched. No alert is posted for it, and it shows on the list of alerts.
3. Every public checkout form draws the challenge from the first attempt, while the challenge plugin is on: most people pass it without being asked anything, and Pay waits for it (SEC-15).
4. One more count holds all the sources together, with a pause number of its own, above the number for one source. When it reaches it, public checkout pauses by itself and admins are alerted in Slack. Nobody can buy a seat or join until an admin resumes it.
5. A system admin reads the list of alerts, blocks the range, reviews what got through, refunds any successful test charges, and resumes checkout.

A signed-in member paying their own invoice is never asked a challenge and never paused. The guard is built on the server, with the count of all sources together, the pause and the step that resumes it (W-115). It guards the checkout of joining, of a seat at a session, of an invoice and of a pay link (SEC-12). The challenge is Cloudflare Turnstile's, a plugin that is off until an admin gives it its keys; it is asked only of a caller who is nobody, and every public form that starts a checkout draws it always while the plugin is on (SEC-15).

**Goes wrong:** no challenge plugin is on (no form draws a check, and the limits and the pause stand alone); the challenge service cannot be reached (that checkout is refused, and a security event of its own type alerts at once); the tester spreads the tries over many addresses (every decline still adds to the count of all together, and an address held at its own number posts no alert, so the alert of a pause is not buried); someone types another person's email address until it is held (that typed address is refused until the window passes, which anyone who knows an address can do to it); a signed-in payer's own card keeps being declined (past the number their own checkouts are refused, and theirs alone).
**Needs:** SEC-7, SEC-12, SEC-15, SEC-28, SEC-29, SEC-63.

### W-70 A reader is stolen or a key leaks
1. The key is revoked in one step, as any key is, by a person who may manage keys: for a reader, or any other hardware, with Revoke key on the hardware's page or "Revoke the key" on the key's page. Its next call is refused.
2. The audit trail shows what the key did.
3. The reader is set up again when it is back in place: Set up makes a new key tied to it and shows it once, as text and as a QR code (W-32).

A device's key made with its type's preset names the building's network as its allowed network, so one carried away opens nothing from outside (W-99). The same holds for a photograph of its QR code, which is a working key until the key is revoked.

A key that has not been taken, and whose secret is to change, is replaced and not revoked: in one step, with a reauthentication (W-108). Whoever replaces it becomes its maker, and system admins see the replacement in their daily summary (PRM-12, SEC-28).

**Needs:** SEC-22, SEC-28, SEC-29, SEC-3, SEC-59, SEC-60, ACC-13, ACC-18, HW-6, PRM-12.

### W-112 Someone tries codes at a reader
**Who:** the system; admins when the alert comes. **Starts when:** a reader keeps sending codes that belong to nobody: someone is holding made-up codes to its scanner, or is using its key from inside the building.
1. Each unknown code is refused, and is a failure of that reader's key. A refusal for a person's status is not a failure.
2. Past forty failures in a minute, or sixty checks, that reader is stopped for the rest of the minute: every check of its key is answered as over the limit, a member's included, and none of them is written in the access record (ACC-13). Admins are alerted once for the minute. No other door is touched.
3. Admins decide what to do. Revoking the key, if it may have been taken, is a person's step (W-70).
4. The reader is answered again when the minute ends.

That is built (`design.md` SEC-7).

**Ends with:** a guesser held to forty tries a minute at one door, and every other door answering as before.
**Goes wrong:** the code is of a type that the reader does not read, as a card's number sent by a reader that reads only badges (answered as a code that belongs to nobody, and a failure); the codes being guessed are session passes (a failure like any other unknown code).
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

   One person's sign-in in the wrong hands is not one of these. That person is suspended, which ends every sign-in session they have, or their second factor is reset (W-14, W-109).
2. They make the response, the narrowest one first. Each is one action, and none waits for a second person. What each is, as it is built:
   - **Revoke a key.** *Who:* a system admin, with a reauthentication (W-108). *Action:* on the admin screens, Integration keys, the key's page, "Revoke the key". *Ends:* that key, at once and for good. It stays on the list as revoked. *Does not end:* any other key, any token or any sign-in session. *Undone:* it is not. A new key is made and put where the program keeps it. A frontend whose own key is revoked stops working until that is done, and nobody can sign in on it meanwhile. So for a frontend's key the new one is made first, on the server, with `mh client add-key`, which offers to revoke the old one in the same step (W-113).
   - **Revoke a personal token.** *Who:* its member, or an admin who holds the permission for it, on the Sign-ins and tokens card of the person's page, which lists the person's tokens and sign-in sessions, a page at a time, never a secret. Each revoke is in the audit trail, which names the token, and the person is told. *Action:* the token's Revoke. *Ends:* that token, at once. *Does not end:* the member's sign-in sessions or other tokens. *Undone:* it is not, and what it did stays done.
   - After a key or a token is revoked, the admin reads in the audit trail what it did, since each entry names the credential (AUD-1), and undoes by hand whatever should not stand: a role given, a sign-in address changed, a factor reset, a client's return address. The trail is kept to one token's entries, or one key's, by its filter. Resetting a person's second factor, changing their sign-in address and ending their sign-in sessions leave that person's personal tokens working, and the screens say so. The person revokes them, or an admin who holds the permission revokes them and ends any of the person's sign-in sessions on the same card, whose words the confirms of those acts point to (API-18). The system revokes none by itself.
   - **Sign everyone out.** *Who:* a system admin with a shell on the server. No screen, no operation and no permission does it. *Action:* `mh admin sign-everyone-out --for=<person id>`, naming the system admin it is run for. On a terminal it asks to confirm. It ends the sign-in sessions first. Where it stops with a failure and names parts that still find rows, or where people were using the site while it ran, it is run again (SEC-29). *Ends:* every sign-in session and every personal token, with every token, renewal value and one-time code issued under them, and every phone enrolled for a badge (ACC-28). It also uses up every unused link of the sign-in pages (SEC-20). *Does not end:* any integration key, a frontend's included, any client's secret or any plugin's keys. *Undone:* it is not. Everyone signs in again, admins with their second factor, and a member makes their personal tokens again.
   - **Replace the key pair that signs tokens.** *Who:* a system admin with a shell on the server. *Action:* `mh signIn make-signing-key --replace`. *Ends:* every token and every personal token, at once, because the server checks a token against the one public key. *Does not end:* sign-in sessions, renewal values or keys. A client renews and carries on, and nobody signs in again. *Undone:* it is not. A member makes their personal tokens again.
   - **Replace the master key.** *Who:* a system admin with a shell on the server, and the roles that hold its sealed copies (OPS-30). *Action:* four steps and not yet one. `mh config generate-key` prints a new key of the next version, and a sealed copy of it is put where the old one's is kept before it is used. The new key is put in the server's environment as `MH_ENCRYPTION_KEY`, the old one is moved to `MH_ENCRYPTION_KEY_PREVIOUS`, and every server service is made again, with `--force-recreate`, because a service that is only restarted keeps the environment it was made with. `mh oneoff reencrypt-secrets <new version>` first says which master key its process holds, and refuses to go on where that is not the new version. It lists what is still kept under the old key, and `mh oneoff reencrypt-secrets <new version> --dry-run=no --for=<person id>` encrypts it again. The run encrypts again every store of encrypted values, the values the audit trail keeps apart (AUD-9) and the kept answers of idempotent calls among them. The run counts every process that can write a secret, each worker and the scheduler, and prints each one it heard from with the key it holds. The operator compares that list with the containers that are running. The run never says that a key can leave while no scheduler and no worker was heard from on the new version. When a dry run then lists nothing left under the old key and says that the retired key can leave, the old key is taken out of the environment, every server service is made again the same way, and the sealed copies are replaced. A value that names a version of the master key that the process does not hold is never removed as unreadable: `mh oneoff remove-unreadable-value` refuses it and names the version to put back, unless the operator says that key is lost and names its version. The sealed copy of the old key is kept until no kept backup was made before the run. The same steps are written with the server's configuration, where an operator finds them (SEC-64). *Ends:* every renewal value, so each client gets its tokens again through the sign-in pages (SEC-64). *Does not end:* anything the old key already opened in a copy that was taken with it. So each secret it protected is replaced where it came from as well: a plugin's keys at the outside system, a webhook's signing secret, and the key pair that signs tokens. *Undone:* it is not, and the old key is kept beside the new one until the run succeeds. The backups' key is a key of its own and is replaced the same way, through its own two variables (OPS-30).
   - **Disable a plugin.** *Who:* a system admin, with a reauthentication (W-108). *Action:* on the admin screens, Plugins, the plugin's page, Disable, which first asks whether to disable it. *Ends:* everything the plugin does, at once. The core is no longer handed it, and its address for incoming calls stops answering. Its settings and records are kept. *Refused:* while something still depends on it, and the refusal, shown in place on the page, names what and what to change first (INT-15). A plugin that does not fit is refused none of this, so a broken one can always be switched off (INT-15). A failed call that nothing will settle is given up by an admin on the call's own page, so that it no longer holds the plugin (INT-15). Giving up a call that was never proven clears what was kept of it, and it cannot be replayed afterwards, which the confirm says (INT-9). *Does not end:* the keys the plugin holds at the outside system. Those are replaced there, and the new ones entered in its settings (W-66). *Undone:* Enable, on the same page. That is built.
   - **Block an address range.** *Who:* a system admin, their token, or a key given the permission, whose block records the key (API-22). No reauthentication is asked. *Action:* on the admin screens, Rate limits, Blocked addresses, "Block an address": one address or a range, a reason, and an end if it is to lift by itself. *Ends:* every request from that range, from then on. A range that holds the admin's own address is refused unless the box that says to block it anyway is ticked. *Does not end:* a sign-in session or a key already in the attacker's hands, which work from any other address. *Undone:* "Lift the block" on the same screen, or the block's own end.
   - **Pause public checkout.** *Who:* an admin who holds the permission to manage checkout. No reauthentication is asked, so that the response is never held up (SEC-59). *Action:* the operation `pausePublicCheckout`. It is built on the server and no screen offers it yet. It pauses the checkout of joining, of a seat at a session and of a pay link, and it leaves free registration open (W-69, SEC-12). *Ends:* every start of a checkout on a public payment form, from then on. *Does not end:* a signed-in member paying their own invoice. *Undone:* the operation `resumePublicCheckout`, which ends the pause that holds, whether an admin or the guard made it.
   - **Take the system off the internet.** *Who:* a system admin with a shell on the server. *Action:* stopping the tunnel's connector (SEC-51). In the containers as they are built the connector is the service `mh-tunnel`, and it is stopped on the host with `docker compose --profile tunnel stop mh-tunnel`. On a real host the same service is stopped as the service account, with both compose files named, as every command there is (`production/README.md`, OPS-19). *Not tried on a real host:* the production arrangement is built and has not been run on one yet. *Ends:* every request from outside the building, calls from outside systems included. *Does not end:* anything inside the building: requests on the building's network go straight to the server, so the admin screens, doors, readers and check-in carry on. It ends no sign-in session and no key. *Undone:* the connector is started again, `docker compose --profile tunnel up -d mh-tunnel`.
3. They read what was done with the credential while it was in the wrong hands, in the audit trail and the logs, and tell the board. Where a frontend's host was read, a one-off command lists from the audit trail every person who signed in, set a password or was shown a new secret or recovery codes through that frontend's key since a moment (ruled and not yet built, `design.md` SEC-29).
4. They put back what the response took away: a new key in its program's settings, a frontend given its new key, people told to sign in again.

**Ends with:** the credential, the key or the route that was in the wrong hands no longer works, and the record says who closed it and when.
**Goes wrong:** the only system admin cannot sign in (the command line restores access and resets their second factor, W-113); the admin blocks a range that holds their own address (refused unless they say to, and a block made by mistake is lifted from another address); a plugin cannot be switched off yet (what the refusal names is settled first, and the plugin's keys are replaced at the outside system meanwhile); a response made on the server is needed and nobody who has a shell can be reached (the list of who has one is kept short on purpose, and is reviewed with the report of roles, OPS-31).
**Needs:** SEC-29, SEC-4, SEC-7, SEC-12, SEC-20, SEC-21, SEC-51, SEC-59, SEC-63, SEC-64, API-15, API-17, API-22, INT-9, INT-15, OPS-14, OPS-19, OPS-28, OPS-30, OPS-31, AUD-1, AUD-9, PRM-12, PRM-14.

### W-121 An admin checks how search stands and rebuilds its copy
**Who:** an admin who may see how search stands. Rebuilding asks the permission to manage search. **Starts when:** a record that should be found is not, or the search box says that search is not working.
1. The admin opens Search, in the system part of the menu. The page says Working, Not working or Not set up, and lists each type of record with how many records there are and how many the search copy holds.
2. Where the two numbers of a type differ and stay so, the admin presses Rebuild for that type, or Rebuild all, and confirms.
3. The rebuild runs in the background, and search keeps working meanwhile. While it runs, the page says that the search copy is being brought up to date.
4. The admin opens the page again, and the numbers agree.

This is built (`design.md` ADM-15).

**Goes wrong:** a rebuild or the hourly catch-up is already at work (the order is refused, and the page says to try again when that is done); the engine is down (the page says Not working and gives no number for the copy, and a rebuild that was ordered is tried again from the job queue); search is not set up on this server (the page says so and offers no rebuild).
**Needs:** ADM-13, ADM-14, ADM-15.

### W-99 A request from outside the building
**Who:** a member or an admin who is not at the hackerspace. **Starts when:** they do something from home or from their phone.
1. Their request goes through the filtering front, which turns away bad traffic and bots. The front is a Cloudflare tunnel that the server opens outward, and it is the only route in: the building accepts nothing from the internet.
2. The request reaches the server in the building and is handled exactly as it would be from inside: the same sign-in, the same permission and the same rate limit decide. Where it came from grants nothing.
3. An admin gives their second factor at sign-in (W-107), and a reauthentication for a sensitive action such as a refund (W-108).

**Ends with:** people doing from anywhere what they are allowed to do.
**Goes wrong:** the internet or the front is down (people outside wait; inside, requests go straight to the server, so doors, readers and check-in carry on); a key is used from outside its allowed networks, as a hardware's key from outside the building (refused, not slowed; the refusal alerts, and the key is revoked, W-70); the system has to come off the internet (a system admin stops the tunnel's connector, which is one step, and everything inside the building carries on).
**Needs:** SEC-2, SEC-37, SEC-44, SEC-47, SEC-51 to SEC-60.

### W-106 The treasurer sets what is taxed
**Who:** the treasurer. **Starts when:** the accountant has confirmed what is taxable, or a rate changes.
1. The treasurer opens the tax table. Every type of charge is listed, each marked taxed or not. At the start nothing is taxed.
2. They name the taxes that apply to materials fees, with their rates and the day they start, and then mark that type of charge as taxed. They note on whose advice, and save the change with a reauthentication (W-108). A type of charge is marked taxed only once it has a rate (PAY-66).
3. From that day a checkout that includes a materials fee shows the tax as its own amount, and so does the receipt.
4. At the end of the period the tax report gives the figures for the return (PAY-69), with the register's sales beside them.

**Ends with:** tax collected where it is owed and nowhere else, and a report that matches the return.
**Goes wrong:** a rate changes during the year (the new rate gets a start day, and invoices already raised keep theirs); a rate was typed wrongly (a newer rate for the same day puts it right, while that day is today or later); a taxed line is refunded (the tax goes back with it, and the report shows it); one program's materials turn out not to be goods (that program's line is put in an untaxed tax class).
**Needs:** PAY-65 to PAY-72, PAY-15, MIG-40, SEC-59.

## Leaving Wild Apricot

### W-71 An import run and its comparison
1. A system admin starts a dry run. Nothing is written. A person at the source is matched to a person here by their email address (MIG-3).
2. Every contact comes as a person. A membership comes only where the source has it in force, which in Wild Apricot is a membership that is switched on, whatever its level and status say. A record that is not in force opens no membership here. It is counted, and it is not listed as not placed.
3. The comparison shows the counts and totals on both sides, and every record that could not be placed (MIG-3). It counts as memberships the records that the source has in force. The records that the source keeps switched off are a line of their own, and none of them may still stand good or in grace here. What the source says it gave back of its payments is one more line, against none here, since no refund is brought yet.
4. Problems are fixed at the source or in the importer, and the run is repeated until the comparison is clean. Then a full run runs for real. The schedule runs for every import source that is on and for none that is off, with no switch of its own, so a system admin who wants no runs turns the source off: an incremental run every few minutes brings what changed at the source since the newest finished run, and a full run with its comparison every few days, and sooner while the last one left invoices or payments still to bring (MIG-6). The two intervals are settings. Until an admin has confirmed on the account that a membership switched off moves the contact's `Profile last updated`, which an incremental run reads by, the days between full runs are set to one, so that a member suspended there stands in force here a day at most; confirmed, the days go to their default. A mirror run a person scheduled is a full run, and the two schedules never run at once (MIG-6).
5. A real account is too large to read in full in one run. So each full run reads the contacts whole and the outlines of the invoices and payments whole, and reads in full only what is new here or changed at the source, the people whose membership is in force first. The first bring of an account takes several full runs, and the comparison says how many documents are still to bring; while it says any, the schedule starts the next full run as soon as the incremental interval allows, so the first bring finishes by itself (MIG-6). An incremental run reads only the contacts changed since its moment and the invoices and payments made since it, then those payers' documents and records whole, rebuilds past terms only for a payer whose documents are all here, changes no payer of a household it knows, and compares nothing (MIG-6).
6. Nothing is announced because a record was imported, and imported history is kept and never acted on (MIG-22, MIG-23). The import also keeps what the source says of each membership, whether it renews automatically among it. Nothing here acts on that: it is kept to name who gives a card and to hold the switch (W-78).
7. What is not in Wild Apricot comes in by its own one-off import, each checked by the people who know it (MIG-9). Each member's first and second access card comes with their contact and is assigned through the one place cards are assigned, and a card that cannot be assigned is listed with the reason and no number (MIG-2). On a fresh install the import makes what the account needs here and nothing is hand-drawn: a plan for each membership level the plan map does not name, from the level's own name, fee, period and bundle limit, not offered to the public until an admin says so and granting every area at every hour until an admin narrows it; a certification for each member group the certification map does not name, named as the group and in the area its name holds; and the Slack ids are linked at the one chat transport in use where no setting names one (MIG-2, CERT-12, SLK-2). The dry runs of step 1 list each plan and each certification a real run would make, so before the first real run the system admin marks in the certification map, with an empty entry, any group that stands for no certification, and maps by hand each group that stands for a certification already here, as the two door-access groups stand for the one orientation, and no stray certification is ever made or granted. The first real run makes the rest, lists each thing it made and tells the Membership role once, and the admin tidies them after it: the plans' grace, what they grant and who may buy them, and the certifications' areas. A group that is a role is never taken as a role, and a door is never read from a group. The signatures, and the consent and directory choices, still wait for the part that takes them. Events are mirrored once phase 3 has built the rest of them. Each source event comes in as a live session that also takes registrations and payment here, a session of the program its whole title names, and the import makes that program from the event where none exists. One whose title or a tag the source's settings list as marking an event, and one with no tag at all, is a session of an event: a program the import makes for it takes the source's title, description, prices, seats and tags as categories, and the event's hosts who are people here are the session's instructors. Every other is a session of a class: a class the import makes takes the event's hosts who are people here as its instructors and the certification whose name is the same words as the one it grants, or none, listed for the admin (MIG-2). A session of a class none of whose hosts is on its class's list of instructors here is brought as a draft with its registrations and published by the run that first finds a host on that list; the import adds to no class's list after the run that made the class, so an admin adds a host who became a person here later. The registrations Wild Apricot holds come in as real ones, given at no charge since they are paid or owed there, with no notice (MIG-6). Before the first real run the system admin lists the tags that mark an event in `importEventTags` and the titles of gatherings that carry a subject tag in `importEventTitles`, tags at the source any gathering that carries none, names in `importProgramCertificationMap` any class title whose certification the words do not find, and names in `importUntaggedEventCategory` the category an event with no tag gets; the dry runs' lines show each program a real run would make, of which type, who would teach it and what it would grant. The Wild Apricot plugin reads, and only reads (MIG-6).
8. Each person whom the source holds as having signed an agreement is recorded as having signed it here, by the import, on the day the source gives or the day they joined, of the version in force that day. Which field of the source stands for which agreement is a setting the system admin draws. A person who signed here already is left as they are, and a second run records nothing again (MIG-2, AGR-2).

Steps 2, 3 and 5 as they stand here, and what the import keeps of the source's word, are ruled from the check of the import against the real account, and are built (MIG-2, MIG-3). Past terms are rebuilt from paid membership invoices, and from the payment company's record for a legacy subscriber, and each invoice that gives no term is listed (R494). A refund at the source is brought as a refund of its payment, marked as the source's word, telling nobody and moving no day, and the comparison lists each refund found on one side alone (R498).

**Goes wrong:** the source switches a membership off (a membership here that the source bills is ended at once, on the day before the run or on its last paid day where that is earlier, and it reads ended and never in grace; one that this system bills is left and listed; switched on again, the record is placed afresh as a new membership); an invoice gives no term (unpaid, part paid, voided, of another amount or inside a term already placed: listed with the reason, R494); a refund the source changed since it was brought (listed and left, R498); the source cannot show one of its lists whole (the run fails and counts nothing as gone); the source has allocated a payment since it was brought (it is listed as refused, saying so, since the import never rewrites a row of the ledger); a source record's email address is held here only as an address a person typed for their own messages, or by two people (the record is listed as not placed, and a system admin links it to a person from the list of the newest whole run, with a reauthentication, W-108; the next run brings the person up to date from it, and the link is refused while a run is under way); a record was linked to the wrong person (a system admin undoes the link, with a reauthentication; the person's details stay as they stand, and the source is no longer in charge of them; where the record had put them in a household and they are not its payer, the undo takes them out of it and names the household, and it unlinks a chat account that the record's own id had linked); a run is cut short (it is failed, and the next run brings what it missed); a run the schedule started fails or is cut short (it is marked failed, the run then due starts again at the next due minute, and the moment an incremental run reads from stays at the newest run that finished, so nothing is missed); the schedule finds a run of the source waiting or running, a mirror's run among them (it starts none, and logs it); an incremental run is asked for before any full run has finished for real (it is refused, `fullRunNeeded`: a full run comes first); an invoice is voided, a payment adjusted or deleted, or a refund made at the source with no new document for its payer (an incremental run does not see it, since the source's lists narrow by the day made; the next full run brings it); a membership is switched off or its renewal day moved by hand at the source with no document (an incremental run sees it only where the contact's profile moment moves, which the account has not confirmed; the next full run brings it, and the days between full runs stay at one until it is confirmed); a payer's documents are not all here yet when an incremental run reads that payer (their past terms stand as they are until a full run has brought the rest); a person or a membership here is no longer given by the source (the run lists it by name and ends nothing, and an admin settles it; a household's membership is not listed because one member left it; a read that failed lists nothing); the source shortens a paid period it gave before (the period stays as written, and a correction says when it now ends); a member changes level at the source (a new membership is opened, and the old one ends on the day the source says); the person who pays for a household leaves it (they lose status through it from their last day, and the membership stays with the household and its new payer; a paid invoice stays with whoever paid it, and an unpaid one passes to the new payer, MEM-2); a membership level has no fee, renews quarterly, twice a year, never, every several years or on fixed dates, is a bundle with no limit, or is priced in another currency (no plan is made; its memberships are listed as not placed with the reason, and an admin makes the plan by hand and names it in the plan map); a made plan is not wanted (the admin names another plan for the level in the plan map, and the made plan, never offered to the public, takes no membership from then on; a plan cannot be retired); a group that stands for no certification was made a certification (the admin deletes it and marks the group in the certification map with an empty entry, and the next run makes nothing for it); two chat transports are in use and the setting names none for the source (nothing is linked, and the full run's comparison says so); the field map names no groups field (no group is read and no certification is brought; the run, its comparison and the plugin's page say so, and the next full run after the map is corrected reads every contact in full; a class's title names a certification by other words than its name (the class is made and grants nothing, listed; the admin names the certification in `importProgramCertificationMap` before the first real run, or on the class after it); a class title carries a date or a number, so each occurrence makes a class (the admin retires the extra classes and renames the events at the source, and the next full run brings them as sessions of the one class); a session of a class has no host on its class's list of instructors here (it is brought as a draft with its registrations and listed so, and published by the run that first finds a host on that list; the admin adds to the list a host who became a person here after the class was made); an event has no tag and the setting names no category (it is a session of an event listed as not placed); a real run was made before `importEventTags` was filled (every gathering's title made a class and its sessions are sessions of classes for good, since a program keeps its type: the admin retires the classes, and the redo is the way; the dry run's lines guard it, so it is run first); a person made a program named as one the import made (the person's program is the session's program from then on, and the made one is a difference line until it is retired)).
**Needs:** MIG-2, MIG-3, MIG-6, MIG-9, MIG-22, MIG-23, MIG-25, MIG-29, MIG-30, MEM-2, MEM-17, SEC-59, MSG-11, DIR-5, CNT-6, CERT-12, SLK-2, AGR-2, R494, R498.

### W-72 A member brought over sets a password
1. The import records the email address on a person's record in Wild Apricot as the address they sign in with here.
2. On the sign-in page they choose "Forgot your password?", as anyone does, and a link is sent to that address (W-107).
3. The link leads to the page where they set a password.
4. Signed in, they confirm their details, sign any agreement not on file, and install the portal.

This is built (`design.md` MIG-4, D283). Nothing is sent to a person until they ask for the link.

**Goes wrong:** two people share the address on file (only one of them signs in with it; for the other it is kept for messages alone, the import's run lists it, and that person gives an address of their own); the address is dead or shared (they keep their record, and an admin gives them a sign-in at the door after checking a photo ID, W-110).
**Needs:** MIG-4, MIG-24, MEM-20, MEM-21, API-13, AGR-5.

### W-85 Taking an inventory of what is in Wild Apricot
**Who:** a system admin with a read-only Wild Apricot API key. **Starts when:** before the importer is built; it shapes what the importer has to bring.
1. The read-only test is run against the account. It reads; it changes nothing.
2. It reports counts (people, members by plan and status, events, invoices, payments), every field the hackerspace has added with how well each is filled, and the rest of what MIG-21 lists. That includes the field that holds the PayPal subscription value (W-104) and whether sales tax is charged today.
3. The report contains no person's data and is shared as it is.
4. What it shows is written into the design: what the importer brings, what has to come from somewhere else, and what Wild Apricot will not give.
5. What the account could not answer is confirmed by a person, each named in MIG-21: whether any tax is set up, which the treasurer reads on Wild Apricot's own tax screen; which day a renewal falls on; what the legacy program writes in place of a payment; what a deleted or a merged contact leaves behind; and whether one type of tender is money received.

The inventory has been run, and its result is in the design (MIG-21). It changed the plan in four places. A contact is a member only while their membership is switched on, and a full read of the account does not fit in one run (W-71). Wild Apricot records on each member whether they renew automatically (W-78). And it holds no payment from the legacy program (W-104). It found no tax on the invoices it read, which is to confirm (MIG-40).

**Ends with:** the importer's scope set from what is really there.
**Needs:** MIG-21, MIG-2, MIG-20, MIG-40.

### W-104 Confirming the PayPal fields and replacing the legacy program
**Who:** a system admin and the treasurer. **Starts when:** the account inventory is run.
1. The fields in Wild Apricot that hold each legacy member's PayPal subscription id and PayPal address are named (`migrationPlan.md`, step 2.9). The inventory test (W-85) has confirmed them. Wild Apricot holds no payment from the legacy program, so the id cannot be checked against payments there: it is checked against the live subscriptions at PayPal, in step 3.
2. The legacy program's code, settings and logs are read, and what it does is written down, what it writes into Wild Apricot in place of a payment among it.
3. The live subscriptions in the PayPal account are counted and compared with the field.
4. The importer copies each value across with its member. A legacy subscriber is brought as any other member, with their terms from PayPal's record of the subscription's payments (R494): no payment is claimed for them, and nothing is made up from a paid day that moved.
5. For a monthly cycle the member system's listener (W-101) is given the same notifications, and what it would have recorded is checked against PayPal's own record of the payments: the legacy comparison sets each shadow row beside the payment it answers, and lists a payment with no row, a row with no payment and an amount that differs (MIG-37).
6. In one step the notifications are pointed at the member system and the legacy program is turned off. The old address goes on answering for as long as any subscription calls it.

**Ends with:** legacy members paying exactly as before, and one less program to keep alive.
**Goes wrong:** members with PayPal payments and no value in the field (they are matched by email today, and each is given their id from their next notification); a subscription at PayPal that belongs to nobody (explained before the switch); a difference during the comparison (the switch waits).
**Needs:** MIG-33 to MIG-39, MIG-21, PAY-53 to PAY-55, R494.

### W-78 Asking for a card, shadow billing, then switching in groups
**Who:** the treasurer, the membership role and a system admin. **Starts when:** billing is built, the payment company is chosen, its plugin is on and the payment settings offer it (`design.md` PAY-4).
1. The list of the move shows every membership that Wild Apricot bills: how it renews there, the day it is paid through, and where it stands in the move. Who renews automatically comes from the import, which brings what Wild Apricot records on each member (W-71).
2. For a full monthly cycle the member system works out each day what it would charge, charges nothing, and is compared with what Wild Apricot really charged. Every difference is explained. Meanwhile the hackerspace asks members for a card, in person.
3. The first group, admins, is told what is coming and is then asked for a card, in person. Who gives one: the payer of each membership that renews automatically, a household's payer for the household. None is needed from a payer who already holds a card here that can be charged, from a member who pays by invoice, cash or check, or from a legacy PayPal subscriber (W-104). Each saves a card on their Billing page, signed in (W-73).
4. The group is told again before it is switched: the day, the card that will be charged, and what their statement will show.
5. An admin switches each membership, one at a time, with a reauthentication (W-108). The member's record is refreshed from Wild Apricot first, within the last 15 minutes, and no import is running. The switch is refused while Wild Apricot still renews the membership automatically, so its renewal there is stopped first. It is refused as well while the payer has no card here that can be charged. The step writes the biller and the billing day, which is the day after the last day paid in Wild Apricot. Once the hackerspace turns the automatic switch on, a job does the same each hour, as the system, for every membership that is ready: it refreshes from Wild Apricot first one whose record is older than 15 minutes, and leaves for an admin one that is not ready, one that needs a reason and one handed back. Each switch it makes gives the reason Switched automatically. The Billing switch page says whether it is on (MIG-16).
6. The group's first charges are watched daily. Then a small group is asked and switched, then everyone else, each watched before the next. Members who pay by invoice, cash or check are switched as a group of their own, with no card. A renewal of theirs that is not paid is followed as a failed one is (W-6).
7. A member who has saved no card stays billed by Wild Apricot, which goes on charging the card that it holds, until the last group (W-74).
8. From its switch, a membership is kept in step in Wild Apricot for as long as Wild Apricot is still used: in force there at no charge while it stands good or in grace here, and not in force otherwise. In production the member system writes this there itself, every hour, and a development site never writes. What is out of step is a task of the "Out of step with the source" list, and the membership role works by hand whatever a write could not do (MIG-42).

Saving a card on the Billing page is built. The list of the move, the switch, the automatic switch and the hand-back are built, on the admin's Billing switch page (MIG-14, MIG-16). The automatic switch is off until an admin turns it on. The task list of step 8 and the writing are built, and the writing is off until an admin turns it on; while it is off each item says what would have been written (MIG-42).

**Ends with:** every membership billed by exactly one system at every moment.
**Goes wrong:** a member is charged twice or not at all (flagged the same day and put right; that membership can be handed back to Wild Apricot, W-86); Wild Apricot takes a payment for a membership that is already switched (it is listed the same day and given back through AffiniPay's plugin, W-15); the member system is asked to charge a membership Wild Apricot still bills (it refuses); a member gives no card (W-73); a schedule at a payment company stands behind a renewal (it is to be canceled in the switch, which as built calls no payment company; none was found behind the one renewal read so far, which is to confirm for every member, question 43).
**Needs:** MIG-2, MIG-5, MIG-14 to MIG-17, MIG-19, MIG-20, MIG-26, MIG-27, MIG-28, MIG-29, MIG-42, PAY-9, PAY-14, PAY-22, PAY-51, QUE-3, SEC-59. **Open:** questions 43 and 95.

### W-73 A member gives a card again
**Who:** a member who renews by card, and the membership role. **Starts when:** their group is asked (W-78).
1. The hackerspace tells the member, and asks them in person: their card cannot be moved from Wild Apricot, they save it once more, nothing is charged when they do, and their dues, their renewal day and their access card do not change (MIG-19, PAY-9).
2. The member signs in, opens their Billing page and saves a card there, in the payment company's fields or on the payment company's page. No method was saved before, so no reauthentication is asked (PAY-9). The page says that the card is saved and that nothing was charged.
3. Until they do, their membership stays billed by Wild Apricot, which goes on charging the card that it holds.
4. A member who has still saved no card when the last group is switched is told, and is switched with no card (W-74). Their next renewal raises an invoice and opens a case, and the card they enter from its link pays the term and becomes the saved one (W-6).

Saving a card on the Billing page is built.

**Goes wrong:** the member cannot sign in (they set a password first, W-72); the member saves no card (step 4).
**Needs:** MIG-4, MIG-5, MIG-7, MIG-19, PAY-8, PAY-9, PAY-20, PAY-24.

### W-74 The last group, and the end of billing in Wild Apricot
1. A last import of memberships runs and its comparison is clean (W-71). The import goes on for what is still in Wild Apricot, such as events.
2. The last memberships are switched (W-78). The last group is the members who saved no card: each is told, and is switched by name, with a reason. No membership has Wild Apricot as its biller.
3. A full cycle runs clean, watched daily. A member with no saved card, and a yearly member, are told ahead of their first renewal here.
4. Wild Apricot's authorization on the AffiniPay account is revoked later still: only after AffiniPay's written answer on whether a charge that Wild Apricot made can still be given back afterwards, and only once nothing in Wild Apricot takes a payment through it, which means after events have moved too (MIG-18).

**Needs:** MIG-7, MIG-11, MIG-14, MIG-17, MIG-18, MIG-20, PAY-6, PAY-20. **Open:** question 39.

### W-86 Handing a membership back to Wild Apricot
**Who:** the treasurer. **Starts when:** something is wrong with a switched membership that cannot be put right quickly.
1. The treasurer chooses to hand the membership back, with the reason.
2. In one step its biller becomes Wild Apricot again and the member system stops charging it. It is refused while anything is unpaid here, until the record was refreshed in the last 15 minutes, while an import is running, and while Wild Apricot's last paid day is before the last day paid here. Its renewal in Wild Apricot is switched back on there, by hand. The automatic switch leaves a membership handed back, so only an admin switches it again.
3. The member is told only if something they see changes.

Built, on the admin's Billing switch page (`design.md` MIG-16).

**Ends with:** the membership billed by exactly one system, as before the switch.
**Goes wrong:** Wild Apricot's authorization at AffiniPay has already been revoked (there is no way back, and what is wrong is put right here); Wild Apricot no longer holds the member's card, since its renewal there was stopped (whether it does is to confirm, MIG-16: if it does not, a membership handed back is not charged there by itself).
**Needs:** MIG-14, MIG-16, MIG-18.

### W-75 Shutting Wild Apricot down
1. Old addresses redirect to the new pages.
2. A final export is archived read-only.
3. Every item on the checklist in `overview.md` appendix A is marked replaced, moved or dropped.
4. Everything that read from Wild Apricot or linked to it is confirmed gone, one by one. That includes any other service that signed people in through it: each has its own sign-in first.
5. Members and instructors are told the old site and its phone apps are gone.
6. The subscription is canceled.

**Needs:** MIG-1, MIG-8, MIG-20, MIG-31, MIG-41. **Open:** questions 37 and 50.
