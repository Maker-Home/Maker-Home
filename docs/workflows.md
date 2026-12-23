# MakerHome, the Tampa Hackerspace member system: workflows

A workflow is one thing the member system has to support, written as what a person does and what the system does in answer. If something the hackerspace does every week is not in the index below, the design has a hole.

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
| W-117 | An admin types what a reader shows while it waits | Admin |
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

Moved: `workflows/members.md` and, for the workflows about money, `workflows/payments.md`. The index is `workflows/README.md`.

## Waiver

Moved: `workflows/members.md`. The index is `workflows/README.md`.

## Store items

Moved: `workflows/store.md`. The index is `workflows/README.md`.

## Access

Moved: `workflows/access.md`. The index is `workflows/README.md`.

## Certifications

Moved: `workflows/certifications.md`. The index is `workflows/README.md`.

## Events and classes

### W-39 Scheduling a session of a class or an event
1. On the New session page, pick the program first, or make one, then press Next. The Program field lists the programs, with New program… as its last row, which unfolds the program's fields on the same page, of type Event: its name, its description and its picture, its categories, who can come, how people register (Registration), its pricing levels with their prices and materials fees and its seats, its terms, whether it asks agreements (Override Agreements, ask for none), and its store items; Next makes it. A class is made on its own page (W-34). Next goes on to the page that schedules a session of the program, which Schedule a session on a program's page or on the demand board opens too, and Duplicate, which starts from a previous session and fills in what is left out. That page always names its program and shows what the program holds: its name, its description, its picture, its categories, who can come, how people register, its pricing levels with their prices and materials fees, its length and its seats are the program's, and are changed on the program. What a session asks a person to sign is what is required for classes and events, what its place lists and its program's documents, and a session of an event whose program asks no agreement asks none (AGR-4, ACC-30, EVT-1). Create makes the session alone.
2. Set its start and its end, and the areas it is held in, one or several, each with the part of the session it is held there, or none for the whole session: the classroom for the first hour, then the wood shop. Each area is held only for its own part (EVT-25). An offering over several dates is several sessions: a run of repeats (step 6), or classes chained by a certification (CERT-5).
3. Set the place: an area of the hackerspace, online, or elsewhere, which is one line of words for a place that is no area of the hackerspace. Any area that is not retired can be chosen. Whoever manages areas adds one (W-32). Write a note where this session has something of its own to say: it is shown beneath the program's description.
4. How people register is the program's, set on the program's page: they register here, or they need no registration. A session of a program with no registration is a drop-in, and it is free (EVT-28).
5. Where people register here, the session's terms, on the tab From the program, start as its program's: when registration closes, until when a person can switch pricing level, until when a cancel gives back everything, with the tick Refund materials fee, unticked where the fee is kept after that deadline, each in hours or days before the start, and the cancellation fee after that deadline, a percent, asked only where that deadline is not at the start. Switch Use the program's terms off to set this session's own in the table Registration and cancellation, where Switch pricing level left empty allows no switching; the session keeps its own once made, and its change of option and materials fee are its program's. A program's terms start following the organization's settings, set on the Session settings page (`design.md` ADM-21), until Use the organization's settings is switched off on it (EVT-7, EVT-44). Under them, set the guests each person may bring, always the session's own, and When a seat frees, which follows the organization's setting unless Use the organization's settings beside it is switched off (EVT-31). The pricing levels, each with a member's price, a nonmember's price and any materials fee, and the number of seats are the program's (EVT-43, step 1). Nothing is free by default: a zero is typed. A program for members has no nonmember's price. The seats count the people who attend, and an instructor never takes one.
6. To repeat the session, choose Repeat under its times, on the page that makes it or on its page: daily, weekly on chosen weekdays, monthly by date or by weekday, or yearly, every so many of them, ending on a date, after a count or never. One save makes the repeats, 366 at most, and each is a session of its own. A recurrence that never ends is kept made a number of days ahead, a setting, by a daily job, and what an admin reads of a session says its recurrence (`design.md` EVT-15).
7. Name the instructor, or instructors, on the first tab, Session. For a session of a class each must be certified to teach the class (CERT-11), and a session of an event may name hosts from the whole roll. From now on they can see its roster and check people in (W-95), and write the session's note and links (EVT-11). Those on the class's list of instructors edit the class's description and picture (W-94). How they are paid starts from the class's arrangement, behind Use the program's pay arrangement on the tab From the program, switched off to set this session's own (INS-3).
8. Set how people get in. The instructor opens the room and tools with their own badge (W-92). For a pass with the registration (W-93), choose which doors and tools it opens, how long before the start and after the end it works, and for each tool whether an instructor has to be there first. At an outside door a pass waits until an instructor of the session has been let in at the building inside the session's window, unless the session is set otherwise; a member registered for the session waits the same way. For a door, choose whether it stays unlocked by itself, and for how long, up to the organization's limit: nobody is asked anything there meanwhile (`design.md` EVT-39). A tool can be kept switched on the same way, and then runs for anyone with nobody signed in.
9. The system warns of a save that would clash with another session in the same area, a draft's as much as a published session's, and names that session and its time. The person scheduling may go on, and the session is then saved as it is. Two sessions clash only where they name the same area. Two sessions that only touch do not clash, and one clash among the repeats is warned of for them all. It warns if an instructor is already teaching then.
10. Choose where it is posted, in the card Where it is posted on the tab Session: the classes channel in Slack, the hackerspace's Google calendar and social media, each starting from the default for its program's type. Slack and Google Calendar are posted to by program; social media gets prepared text. A run of repeats may be prepared as one listing.
11. Publish. Publishing asks a complete session: an end that has not passed, a place and, where people register here, its program's prices. A session of a class also needs an instructor, and is refused without one (EVT-18). The session appears on the calendar, in the feeds and in each place chosen. Where a place cannot be posted to by program, the text is prepared and the listing waits on the "Listings to post" list for an admin to post by hand. People who requested this program are told first.

A private use of an area is W-54. A session is held in an area (`design.md` EVT-25). Who teaches a session is recorded, as step 7 says, and publishing a session of a class with no instructor is refused (`design.md` EVT-11, EVT-18). A session asks the agreements required for classes and events and those its place lists, and a session of an event does while its program's `agreementsAsked` is on (AGR-4, EVT-1, ACC-30). The choice of step 10 is made on the session's form, its page and the sessions list, with each place's default by type of program, and the outside listings of step 11 follow it (`design.md` EVT-38). Slack and Google Calendar are posted to by program. The program's picture is set on its form (`design.md` EVT-1). Step 6 is set on the session's forms, and a daily job keeps a recurrence that never ends made ahead (`design.md` EVT-15). A door kept unlocked by itself in step 8 is set on the session's and the program's forms, and the reference reader keeps it (`design.md` EVT-39).

**Goes wrong:** a published session should not have been published (it is never taken back to a draft: it is canceled, W-49); an area, a category or a program is no longer wanted (it is retired and never deleted, and offered to no new session: a category stays on the programs that name it, a program on its sessions, an area on its past sessions); the area to retire still has areas, tools or hardware inside it, coming sessions held in it, sessions or programs that open it, or certifications of the area (the admin presses Delete on the area, and the dialog lists what moves, names each session and program whose door kept unlocked is turned off, and says how many people registered for the published sessions that move are told and may cancel for a full refund; the admin chooses the area that takes it, and everything moves in the same act, past sessions keeping where they were held, the area that takes it getting the retired area's stricter age lines, and a double booking saved only by Delete it anyway: ACC-29, EVT-8).
**Needs:** EVT-1, EVT-2, EVT-3, EVT-5, EVT-43, EVT-44, EVT-45, EVT-6, EVT-7, EVT-8, EVT-11, EVT-12, EVT-13, EVT-14, EVT-15, EVT-17, EVT-18, EVT-25, EVT-28, EVT-29, EVT-33, EVT-34, EVT-38, EVT-39, ACC-29, ACC-30, INS-3, SLK-5, QUE-3.

### W-40 A member registers
1. The member opens the session in the portal. The page shows the session's prices and says which of them they pay: the member's. Where the session has several pricing levels, the page shows each with its description and its prices, and they choose one, for each person they register. A level that is sold out is drawn disabled (EVT-43).
2. Where the place the session is held in requires an agreement and they are not current in it, they are offered to sign it then, on its own page, which brings them back, or later (AGR-5, ACC-30). Where there is a fee they may apply a discount code and add a donation, and the panel shows the total with both before they pay. They confirm. A saved method is charged if there is a fee. A member on a family account ticks who is attending, themselves or not, and pays once for everyone ticked. Each adult signs their own agreements.
3. They get a confirmation with a calendar entry. It carries no code: on the day the member shows their own badge, at check-in and at the session's doors and tools (W-45).

On the reference frontend the session opens as a page of its own, with the registration panel beside its facts. Registering, the wait for a charge, a card that was not charged, signing and canceling are all drawn on that page (`design.md` section 5.4).

A member with no saved card, or who wants to use another, pays for the seat as a nonmember does, at the member's price (W-41). On the member's panel the saved card and another card are two rows, and another card leads to the checkout page and back to the session (W-122), with the code and the donation set on that purchase (EVT-3, PAY-17, PAY-18).

The session's page lists its program's documents and marks those the member still has to sign. Once they are registered, their panel and the registration in Registrations say what is still to sign, each with Sign it. The confirmation lists it with a link to sign each, and while the reminders are on a reminder goes a set time before the session (AGR-5, CNT-7). A guardian's page of a child's registrations says the same of each of the child's registrations, with Sign for the child, and signing there comes back to that page.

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

**Goes wrong:** checkout is abandoned (the seat is released when the hold ends); a script is hammering the form (the challenge, and the limits; W-69); they never press the button (the code still checks them in, and as a pass it opens no door; the other way in is W-92); a mail scanner opens the links before they do (nothing is used up: a link that works once is spent by the act and never by an opening, SEC-32); the session is for members (a visitor reads it whole and cannot register, EVT-2); their address is already on file (the registration goes through all the same, nothing of that record is shown, and it joins the record once they press the button, EVT-4); their address is that of a person on record who is blocked for no-shows (when the form is sent it refuses on the page, in words that give no reason, and an email to that address says that they cannot register for sessions and until when, EVT-21); two people want the last seat (one holds it, and the other is told that the session is full before anything is made); the session is canceled while the payment is going through (the registration is made and canceled, and everything is given back); one address asks for more free seats at a session than the setting allows in a day (refused past four, as the setting starts); they mistype their email address (the form refuses two entries that differ; where the same slip is typed twice, the confirmation goes to whoever reads that mailbox, and its link shows the name of the person registered and cancels the registration, EVT-4).

Steps 1 to 5 are one purchase, on the nonmember's side of the session's panel, with the two pages that the confirmation's links open (`design.md` EVT-4, EVT-6, R624). No real payment is taken until what the review of buying found is closed and read again (`threatReview.md` section 22). The form refuses a blocked person's address (EVT-21). The teacher card's scan checks the person in by the code of step 6, and a reader checks it as a pass (EVT-9, EVT-34).

**Needs:** EVT-2, EVT-4, EVT-5, EVT-6, EVT-21, EVT-33, EVT-34, AGR-4, AGR-5, ACC-30, PAY-1, PAY-2, SEC-12 to SEC-16, SEC-32, SEC-36.

### W-42 Refused for a missing requirement
1. The session's page says beforehand what the session asks, in the server's words: that it is for members, an age, the agreements to sign.
2. Registration is refused, and the page says exactly why: a certification not held or expired, members only, a block for no-shows, an age limit.
3. Each reason has its way forward: the session that grants the certification, the join page, the day the block ends.

A person who registers without signing in, and whose address is that of a person blocked for no-shows, is refused on the page in words that give no reason: the email to that address says that they cannot register for sessions, and until when (W-41, EVT-21).

The check covers who the session is for, age and the certifications a class requires. A certification on its way counts as held (W-125). A block for no-shows is checked too, and the refusal says until when (EVT-12).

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

A person cancels from the panel and from the list of their registrations, with the refund (`design.md` EVT-7). For a registration that a nonmember's purchase made, the link in the confirmation opens a page that shows the registration, and cancels it behind a box that first says what is given back, or says that it is too late (`design.md` EVT-4). The waitlist has its pages for a member, and the link in its message opens a page for a person who joined without signing in, where they take or decline an offered seat or leave the list (W-43). A refund that cannot go back to the method that paid is given as credit.

**Goes wrong:** someone has only the QR code, as from a photo of it (the code checks in and opens, and cannot cancel or refund anything); the payment for the registration is still going through (the page offers no Cancel meanwhile, and a cancel sent all the same is refused until the payment company has answered); the payment is disputed, or the payment company cannot be reached (the cancel is refused, and nothing is written).
**Needs:** EVT-7, EVT-6, EVT-21, CERT-5, PAY-10, PAY-32, SEC-32, SEC-36. **Open:** question 27.

### W-92 The instructor opens the room and the machine for a session
**Who:** an instructor of the session. **Starts when:** they arrive to teach.
1. They badge in at the door, as any member does, inside the session's window. From then on a pass for this session, and a member's registration for it, opens the outside door, where the session sets it to wait (W-93). A scan before the window opens does not count, so an instructor who arrived earlier badges in again.
2. They badge on to each tool the session uses, as any person with access to it does. The tool session is theirs and runs for the tool's own time (`design.md` ACC-9).
3. The people in the session use the tool in that tool session, under the instructor's supervision.
4. At the end the instructor badges off, or the tool session ends by itself as any tool session does.

The other way in, a pass with the registration, is W-93. A pass, or a member's registration, waits for the instructor (`design.md` EVT-34, EVT-36).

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

It is done from the teacher card (EVT-11, POR-12).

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

The check-in tablet is pages of the reference frontend, with Point here and Release among the teaching card's Class options and on the session's page (`design.md` HW-11). The line that offers to sign stays 15 seconds and is cleared by any new scan, search or press. A signing page left with no input for 60 seconds goes back to check-in. The 60 seconds are not counted while the page is hidden, and a page hidden ten minutes in one stretch goes back as well. The code the tablet keeps for the signing lives while the signing page is shown and read, and a hidden page keeps it at most ten minutes from when it was hidden. With script off it expires 60 seconds after it was made or after the last Sign. A tablet is set never to sleep while it is in use, since a screen that sleeps hides the page. A person who comes too early is told when check-in opens. A person who is not there for the session signs what the building requires at the session screen's own Sign an agreement, which goes back to the session after a minute untouched (W-120). A signature made at the tablet records the type of credential the person was checked in by, or none, and who pointed the tablet, and the admin's Agreements card of the person says both (`design.md` AGR-2).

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

Under Submit attendance, Links opens the session's links, each a title and a web address such as the instructor's slides, with Add link, Edit, Remove, Move up and Move down, and the program's documents above them read only. Save sends the whole list and draws the card again in place. The people registered see them on the session's page and on their registration, after the program's documents, and nobody else but the instructors and the admins (EVT-11). For a session of a run, Links leads with the choice of this session, this and following, or all. An admin lists and sets the same links on the session's page (EVT-11).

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

The appeal link in the notice opens its page (W-48). On the portal the person sees the warning to acknowledge and the block, and Register is drawn disabled while it holds. On the admin's side No-shows lists the blocks, and a block's page and a person's No-shows card show the person's whole history of no-shows, with Approve, Decline, End block, Excuse and Clear excuse (`design.md` EVT-21).

**Ends with:** a warning acknowledged, or a block that ends on its day or that an admin ended early. No fee is raised and nothing is owed.
**Needs:** EVT-21, EVT-12, EVT-4, QUE-3.

### W-48 Appealing a no-show
1. The person, or their guardian, appeals once while the no-show counts and until the last day a setting gives: from the portal, by Appeal on the home's To finish, in Registrations or on the missed session's panel, or from the link in the person's notice of the no-show. They give their reason in a modal that names the session and its day. The appeal spends the link.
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

A session of a run is moved or canceled as this session, this and following sessions, or all sessions of the run that have not started, and each session the choice reaches goes through steps 2 to 4 as one session does. A cancel of this and following sessions ends the run's recurrence there (`design.md` EVT-15). A week that is skipped is canceled, and the calendar says so. A session's facts, what a registration opens among them, its links and its instructors are changed with the same three choices, on its page and its Instructors card. Steps 1 to 3 are on the Cancel form and the session's page, with the three choices, the full refund on request after a move, and the task for money that could not go back, with its Refund and Record a refund made outside. The member's registration and the session's list say what is not refunded yet. Step 4 changes the outside listings and the calendar feeds (EVT-38, EVT-14): Slack and Google Calendar are changed by program, and a listing posted by hand waits on the list.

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

**Needs:** EVT-1, EVT-28, EVT-15, AGR-5, ADM-7.

### W-54 Booking an area for a private session
1. Admins create a private session in the area for the period with Book an area, which asks its program as the New session page does, with New program… for the first booking of its kind: a rental is a session of an event like any other. A private use of an area is a private session.
2. The area is held, as by any session. Scheduling anything else there for that time is warned of as a double booking, naming the private session and its time to whoever may read it, and the person scheduling may go on (W-39).
3. Admins see it on their own list. It is never published. The public calendar shows it, in its list, month and week, as a block that says "Private event", with its area and its times and nothing else, so members can see that the room is taken. No other public list and no page shows it to anyone, a member included, and nothing is announced for it.

**Goes wrong:** the booking was made as an ordinary session and published (a published session is never made private: it is canceled, W-49, and a private session is made in its place).
**Needs:** EVT-25, EVT-26.

### W-55 Declaring a closure
**Who:** a board member who holds both the permission to declare a closure and the permission an announcement asks (`design.md` EVT-27). **Starts when:** the board decides to close, as for a storm.
1. They enter the period and the reason, and the closure's announcement (MSG-12): its title and body, filled in from the period and the reason, the website choice and where else it is sent.
2. They see every session in the period and choose for each, or for all: cancel, or ask the instructor to decide.
3. They confirm. Registered people are told and refunded where owed, outside listings update, and the announcement is posted, running until the closure ends.
4. When the closure is lifted early, its announcement ends and a reopening announcement is posted the same way.

**Needs:** EVT-27, EVT-8, MSG-12, SLK-5.

## Messages

Moved: `workflows/messages.md`. The index is `workflows/README.md`.

## Sign-in, website directory and pages

Moved: `workflows/portal.md`

## Admins

Moved: `workflows/admin.md`. The index is `workflows/README.md`.

## Leaving Wild Apricot

Moved: `workflows/migration.md`. The index is `workflows/README.md`.
