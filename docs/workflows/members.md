# Workflows: joining, membership and the waiver

The workflows of people and memberships: joining, orientation, households, members under 18, changing and ending a membership, suspension, violations, and the liability waiver. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/members.md`. The workflows about money, renewals, payments and refunds among them, are `payments.md`.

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
1. They pick a plan from those that are joined online. Where the plan names a class its first term starts after, the pages say that the membership starts when it is completed, with the limit's days where one is set, and that they take classes and events as a member until then (MEM-24). They give a name, an email address and a date of birth, and may give a phone number, a postal address and an emergency contact. A person who is signed in gives nothing, and joins as themselves.
2. They sign the member agreement and the waiver, unless already current: each on a page of its own that shows the whole text, or for a PDF a link that opens it whole, by typing their name.
3. They pay at the checkout page, through the payment company's fields (W-122). Where the payment settings offer more than one payment company for membership dues, they choose among them under "Pay with", in the settings' order, with the first chosen (PAY-4). The method is saved as a token for renewals.
4. Nothing of them is on record until the payment succeeds. From that moment they are a member in good standing, and what membership gives is theirs at once (MEM-5). On a plan whose first term starts after a class they stand pending instead, a member for classes and events alone, until they complete it; the welcome and the Slack invitation go now, as for any new member (MEM-24). A link sent to the address they gave sets up their sign-in (W-107), and the receipt and a welcome follow it. While Wild Apricot is still used, they are added there as a member, unbilled (MIG-42).
5. The page says the one thing still ahead: they cannot let themselves in until they have had the orientation walk-through, and the access card comes at orientation (MEM-4). They are offered the next sessions and register for one.
6. They are invited to Slack. Their Slack account is matched by their email address, and the channels follow, with nothing for them to do (W-60).

No plan of the hackerspace needs approval: a person is a member as soon as they have paid, and the orientation is for access (MEM-5).

**Ends with:** a member in good standing who has no access yet, and a seat at orientation.
**Goes wrong:** the payment is declined (they try again at the same checkout; nothing is created twice, and nothing of them is on record); the form is filled in and left (nothing of them is on record, and what they typed is purged a day after the join expires); the form is abused by a script (SEC-12, SEC-15); the email address is already on file (the form stops before payment, says that an account exists and offers to sign them in, and they join as themselves, MEM-4); they are under 18 (the form says to come with a parent or guardian, and they join at the desk); they already hold a membership that is pending, good or in grace (the form says so; one whose membership has lapsed or ended joins again, W-12).
**Needs:** MEM-3, MEM-4, MEM-5, MEM-24, AGR-1 to AGR-5, PAY-1 to PAY-5, PAY-16, SLK-3, MIG-42. **Open:** question 8, answered in part by MEM-24.

### W-3 Orientation, the access card and first entry
**Who:** a new member and the person who brings them on, who holds the Membership role (PRM-3) or is an instructor of the orientation class whose instructor certification carries the steps (MEM-22, W-132). **Starts when:** the tour of the space is over, or during it. The tour is a session of an Onboarding class, registered for as any session, and its roster has no mark of completion (MEM-5). Orientation is done in the onboarding tool (MEM-22).
1. At the tour's session, its instructor checks the member in on the session's page, where Onboard, or Open once onboarded, opens the member's steps, with a link back to the session, for a holder of any step's permission (POR-12, MEM-22). Otherwise the person who brings the member on opens Onboarding by Orientation in the Utilities card of their home (POR-22). They find the member by their name, by a scan of the member's own code, or in the list of the people still waiting, newest first: for an instructor, the class's members who have not completed it, and for a holder of the Membership role, the members in good standing who do not hold what entering requires (EVT-1).
2. Opening the member shows the steps in order, each marked as done or not: first what the certification to be granted asks, as one list, each requirement once and the area's first. For the orientation that is what the building requires of a person, the liability waiver, which the hackerspace ticks as required for entering the building and using tools (AGR-4), and the ID check, which it lists on its area at the top (ACC-30), and then the orientation's own requirement, an access card (CERT-15). A required step is always drawn, and its act is drawn disabled for a person who lacks its permission. An instructor is told whether a requirement is met only where they may act on its step, and sees any other step with no mark (CERT-15). First each agreement, in a step titled by the agreement: the member signs on their own phone, from a code on the screen or a link sent to their email, or a paper one is recorded. Where the member's age is not on record, the step first asks for their date of birth, read off their ID, and saves it (AGE-1). A member under 18 signs their own part on the phone, and a parent or guardian standing there signs theirs in any name they type (AGR-8).
3. The ID check is a step of its own. The member shows their ID, and proof of a local address if the ID does not show it. The person checks the document itself against the member, and records the check with the type of document; the system records who checked it and when, and no image of the document is taken. The check is also where the member's legal name is accepted: where the name on record does not match the ID, the person who checks corrects it, or an admin who may correct names does, and the member does not. From then on it is locked, and only an admin who may correct names changes it, with a reason (MEM-13).
4. Then the credential, where the certification requires one, in a step titled by what it accepts. The orientation asks an access card: a holder of the permission to assign a card scans a blank one to assign it to the member, here or on the member's admin page (ACC-6, ACC-18). An instructor who does not hold it sees Assign card drawn disabled. The member is told on every channel they have that a card was assigned. Where the certification accepts the badge, the member shows the badge on their phone and the person scans it, which says whether it is theirs, and a member who has used their badge at a reader before needs no scan.
5. Then the fields the class lists for its instructors to set, each marked Not required (EVT-1). They tell the member that the private photo is not their public one, seen only by admins and instructors, and confirm it from the one the member gave or take a new one; it is asked for and not required. They confirm or change the date of birth and the emergency contact with the member.
6. The last step grants what the class grants and the member does not hold, the "Orientation" certification, after the person confirms it is them. Started by a holder of the Membership role outside a class, it grants the certifications that entering requires and the member does not hold. Grant is drawn disabled, naming what is missing, until every requirement is met, and the tool offers no way round (MEM-22).
7. Access is now granted. Where the member's plan names the orientation class as the one its first term starts after, the grant starts the first term that day: the member stands good from then, and the payer is told (MEM-24). The building marks the orientation certification as required, so its doors, and the tools and areas inside it, now accept them, each for what else it asks (CERT-2).
8. The member installs the portal and puts the badge on their phone (W-25).
9. The member lets themselves in with the card or the badge (W-26).

**Ends with:** a member with access: a card, a badge and a first entry on the record.
**Goes wrong:** the member's ID was checked before, as for a person who rejoins (the step shows it as done, and nothing is asked again); a requirement is not met (Grant stays disabled and names it; an admin who holds the grant through a role may grant on the member's admin page after a warning, and the grant records what was unmet, W-35); no certification is required to enter (nobody is marked onboarded, and the list of people waiting says why it is empty); the card is already assigned to someone (refused, ACC-18); the member is a child on a plan who has not set up their own way to sign in (no card is assigned: they come in with their parent, by the parent's card, until they have, ACC-18); the member already has a card (the new one is assigned beside it, since a person can hold more than one, ACC-6); the member misses orientation (W-47 applies; the "Members without access yet" list shows them); the member tries a door before orientation (refused with "Orientation needed", and they are still a member); the member does not come within the limit on the first term's start (the daily job starts the term on the limit's day, the payer is told, and the member is on the Membership role's list Members without access yet until they complete the class, MEM-24, QUE-3). The orientation given as a video is W-128.
**Needs:** MEM-5, MEM-6, MEM-13, MEM-18, MEM-22, MEM-24, EVT-1, POR-12, POR-22, AGR-5, AGR-7, AGR-8, POR-4, CERT-3, CERT-4, CERT-11, CERT-15, ACC-6, ACC-18, ACC-30, PRM-3, PRM-5, PRM-15, NTF-9, QUE-3.

### W-4 Adding a person to a Family plan
**Who:** the payer and the person being added. **Starts when:** the payer adds them in the portal.
1. The payer's own membership has started already, when it was paid. The payer enters the person's legal name, as one field, that person's own email address and their age group (MEM-2, MEM-13). Two people cannot sign in with one address. The plan's limit on people is checked.
2. A child is on the plan as soon as the payer adds them. Another adult is sent an invitation, and is on the plan once they accept. A person is held to what they were added or invited as.
3. Either way the person gets a link. It leads to the sign-in pages, where they set up their own sign-in (W-107), so that a child too can have the badge on their own phone.
4. Signed in, they sign their own agreements.
5. An adult who pays for a membership of their own has it ended as they take their place. Before they accept, they are shown which membership ends, what is left of it, worked out by the day, and how much goes back to the method that paid. As far as that method can take it, it goes back, and only the rest is kept as their credit. Nobody is asked to choose (MEM-2).
6. They take the tour and orientation like anyone else (W-1, W-3) and get their own card. A child who has not set up their own sign-in is given no card: they come in with their parent, by the parent's card. Once they have set it up they are a member like any other, with orientation, then their card and their badge, and each door's and each tool's line for their age says where a guardian must be present (W-87).
7. From then on every adult on the account can view the entire account, the payer or not. Only the payer pays, and never from another member's saved method. When the payer changes, a paid invoice stays with whoever paid it and an unpaid one passes to the new payer (MEM-2). Only the payer changes the payment method, or adds and takes off a person. The payer may give an email address for a child they added, and never for an adult on the plan (MEM-2).

**Ends with:** a second member on the same household, with their own sign-in, credentials, certifications and vote.
**Goes wrong:** the address is already someone's sign-in address (the page answers the payer the same way whether it is on file or not, and never says whose it is); the person has no address of their own, as a young child has none (they are on record with no sign-in, and their guardian acts for them from the guardian's own, W-87); the person's date of birth is not on record (until they add it on their profile, they see of the account what a person under 18 sees, PRM-15).
**Needs:** MEM-2, MEM-3, MEM-20, AGR-5, ACC-18, PAY-38, SEC-16, SEC-32, API-13, PRM-15.

### W-87 A member under 18, and turning 16 or 18
**Who:** a child and their guardian. **Starts when:** a person under 18 has an account.
1. The date of birth is on the record, and the age band follows from it. Where it is not, an admin who may correct records saves whether the person is 18 or older or under 18, and else a plan's band says it (AGR-8). A guardian's tie holds by any of the three (AGE-8). The account itself is like anyone else's: with an email address of their own they sign in and carry a badge.
2. A guardian is named on the record. Each agreement takes two signatures, the child's own and a guardian's, and with one of the two the child is not current. Both are told, each while their own part is missing, when a new version must be signed (AGR-8, AGR-3). The child sees who their guardians are, with each one's name and contact details. On a family account the child sees who is on it, who pays and which plan it is, and nothing more of it.
3. The guardian acts from their own sign-in, never the child's. From it they see the child's profile, agreements and registrations, register them for a session or cancel it, and keep their contact details and emergency contact up to date. A guardian who is an adult on the same family account also views the entire account, as any adult on it does (W-4).
4. At a reader, the answer comes from the line for the member's age in force at that tool or area, the strictest of its own and each area's above it: let in alone, let in only when a guardian on record has badged in at the same area shortly before, 15 minutes as the setting starts, or refused. At a tool the area is the nearest one up from it that has a reader. The reader says which. Where a line is not alone and no date of birth is on record, the member is refused until one is saved, though the site takes them as an adult (AGE-1, AGE-5). A certification they have earned does not change the line (AGE-10).
5. Ahead of a sixteenth or eighteenth birthday, the member and their guardian are told what will change, and ahead of the eighteenth that the member signs each agreement again then, as an adult.
6. On the birthday the new band's rules apply by themselves. At 18 neither signature given under 18 counts: the member signs each agreement as an adult, and the guardian's reach into their record ends.

**Ends with:** limits that follow the member's age without anyone editing a record.
**Goes wrong:** no guardian on record (the member sits on the membership role's "Guardian missing" list and in the age report, and is refused where a guardian is required); the date of birth was entered wrong (corrected by an admin, with the change audited); a young child has no email address of their own (they are on record with no sign-in, and the guardian acts for them; on a plan they are given no access card, and come in with their parent, by the parent's card, ACC-18).
**Needs:** AGE-1 to AGE-10, PRM-13, PRM-15, AGR-8, ACC-2, ACC-18, SEC-6, MEM-2, MEM-20.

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

An admin ending a membership is W-124.

**Ends with:** a clean departure and a person record that keeps its history.
**Needs:** MEM-9, MEM-24, SVC-8, SLK-4.

### W-12 A lapsed member comes back
**Who:** a former member. **Starts when:** they tap the link in a come-back message or sign in.
1. They see the plans and what a new term costs. They are not asked for the term they were shut out of: what is left of that bill is dropped, voided on the ledger by an entry of its own (PAY-29).
2. They pay. The new term starts that day, and that day becomes their billing day. From the link, the payment card they enter pays what is owed and becomes their saved card in the same step, as in W-6. Status is **good**.
3. Certifications that have not expired count again, orientation included. Their access card works again if it was not replaced. While Wild Apricot is still used, their membership there is made active again, at no charge, so the card system accepts their card (MIG-42).

A term of a membership that has lapsed is not payable any more: coming back is a new term that starts that day (PAY-29). A member whose membership has lapsed or ended signs in and joins again on the join pages, as anyone joins (W-2), and the lapsed membership is left as it was. A member in grace is told that they hold a membership already, and pays what is overdue (W-6).

**Needs:** PAY-24, PAY-29, MEM-4, MEM-6, CERT-6, SEC-32, MIG-42.

### W-13 Admins assign a membership
**Who:** admins with the permission. **Starts when:** the board grants a sponsored membership, or a person is to be made a member and pay for it themselves.
1. The admin picks the person and the plan, which can be one that the public cannot buy, and chooses how it is paid: sponsored, or paid by the member.
2. Sponsored: they give the reason, and an end date if there is one. The membership starts that day without an invoice, and does not renew.
3. Paid by the member: an invoice for the first term is raised that day, for a term that begins that day, to whoever pays for the person. Nothing is charged, and the payer is told.
4. The payer signs in and pays it on their Billing page, by card, which they can save for renewals (W-122), or an admin records cash or a check (W-15). Until then the membership is **pending**, with no access and no member prices. Once it is paid, status is **good**, and the membership renews like any other (W-5).
5. A person who has never signed in is sent the link that sets up their sign-in.
6. To end one before its end date, or one assigned by mistake, an admin who may assign ends it and gives the reason (W-124). A wrong one is ended and assigned again (MEM-11).

**Goes wrong:** a membership that is pending, good or in grace already covers the person (refused); the household is larger than the family plan covers (refused); an agreement is still unsigned (the membership is pending until it is signed); the first term is still unpaid when the plan's grace period has run from its first day (it cannot be paid any more, and what is left of its bill is voided; the membership stays pending until an admin ends it, W-124, or the person cancels it, W-11).
**Needs:** MEM-11, MEM-3, MEM-4, MEM-5, MEM-6, PAY-7, PAY-12, PAY-13, PAY-25, PAY-33, API-13.

### W-14 Suspending and reinstating a person
**Who:** a board member. **Starts when:** the board decides to suspend, which may follow a person's violations reaching a threshold (W-152).
1. The board member opens the person's page, chooses Suspend and gives the reason, which may be a violation's words.
2. They reauthenticate (W-108), and the suspension takes effect at once.
3. Every reader refuses the person from that moment. Every sign-in session of theirs ends, and their personal tokens stop working. Their badge enrollments are not revoked. While Wild Apricot is still used, their membership there is ended the same day, so the card system stops their card (MIG-42).
4. To reinstate, the same in reverse, with a reauthentication again. Status returns to whatever the dates give, and the badge works again. While Wild Apricot is still used, their membership there is made to match that status again (MIG-42).

**Goes wrong:** the person is already suspended (refused; their page shows the suspension that holds, with its reason and who gave it).
**Needs:** MEM-10, ACC-2, ACC-28, API-18, SEC-2, SEC-3, SEC-21, SEC-59, MIG-42.

### W-152 Recording a violation, and what follows
**Who:** a steward or a board member, then the board. **Starts when:** someone breaks a rule of the hackerspace.
1. A steward or a board member opens the person's page, Violations, Record violation, picks the type, says when and what happened, writes the words for the person, attaches a picture, and saves.
2. The person is told where the type says so (VIO-6).
3. Where the points reach a threshold the person is on Violations to review; the board opens the task, reads the violations, and suspends (W-14), ends the membership (W-124), revokes a certification (W-38), or records a review with its words.
4. The violation stops counting when its days run, and stays on the page.

**Goes wrong:** the type is retired (refused); the person is the caller (refused); a wrong type (withdraw and record again).
**Needs:** VIO-1 to VIO-9, MEM-10, MEM-11, QUE-2, QUE-3, NTF-3, AUD-1, SEC-10.

## Waiver

### W-18 Publishing a new waiver version
**Who:** a board member. **Starts when:** the waiver text changes.
1. On the waiver's page among the documents, its Text card's Publish version, they choose Text or PDF and enter the new text, or choose a PDF file of up to 5 MB, as its next version (AGR-1). Whether signatures expire with time is in the document's Signing card, saved by the page's Save, and it starts from what the agreement says now, so "no" is already chosen for an agreement that never expires.
2. They confirm. From then on, anyone signing signs the new version.
3. Everyone who signed an earlier version stays current. Nobody is asked to sign again because the wording changed, and no reader refuses anyone over it.
4. The record still shows which version each person signed.

Where an agreement is ticked as required for membership, it holds a membership's status until it is signed, and a tick made today reaches only what begins tomorrow or later. So ticking one sends nobody who has already joined back to pending (AGR-3, AGR-4).

Where the board member ticks "Require everyone to sign again" and gives the day, each person who signed only an earlier version is told, with a link to sign, and reminded from seven days before the day. Their profile shows the day. A person who has not signed the new version by then is not current any more (AGR-3). A member among them stays in good standing, and is refused by each thing that asks for the agreement, at a session's check-in, a door or a tool, until they sign (AGR-4). A person under 18 is told as well, and each guardian on record, each while their own part is missing (AGR-3, AGR-8).

Where signatures expire with time, a person whose signature is about to expire is told ahead, on the channels they chose, with a link to sign it again, within the days ahead an admin sets, once an admin turns the notices on. A person under 18 and each guardian on record are told for their own part (AGR-10).

A save sent again after a lost answer makes no second version: the first answer comes back (AGR-1).

**Needs:** AGR-1, AGR-2, AGR-3, AGR-8, AGR-10, CNT-7.

### W-19 Recording a waiver signed on paper
**Who:** admins.
1. Open the person, choose the agreement and version, enter when it was signed.
2. For a person under 18, enter both names as signed: the person's own, and the guardian on record or the guardian's name. An old form with one name is recorded with that one, and the person is not current until the other part is given. A guardian on record is chosen and their name as signed entered too. A part already on record is refused, and where one part is refused neither is kept. The form takes two parts where the person's agreements take a guardian's and one otherwise, and either part may be left empty.

**Needs:** AGR-7, AGR-8.

### W-130 Signing at the door
**Who:** the instructor of a session, or an admin who takes its attendance, and a person who has something left to sign. **Starts when:** the person is checked in, by a scan or by name, and is not current in a document the session asks of them (AGR-4). A session asks each agreement required for classes and events, which at the hackerspace is the waiver, then each its place lists, and then each document its program asks, in the program's order (AGR-4, AGR-5, ACC-30).
1. The card marks them as arrived and puts them under Waiting for a signature, at the top of the roster, with what to tell them (W-95). Each row says what is left, by title.
2. The instructor shows a code for that one person on their screen. The person scans it with their own phone. Or, from the person's More, the instructor sends a link to the person's email address, shown in part, or to an address they type for that one message.
3. On their phone the person reads the whole document, ticks that they agree and types their name. For a person under 18 the page then asks a parent or guardian at the door to sign the same way, in their own name, and any name typed is taken. Only the part still missing is drawn (AGR-8).
4. The person is checked in the moment they are current in the last document the session asks: for a person under 18, once both have signed. Each code or link asks one document: the person's sheet offers a code and a Send for each document still to sign, and after one is signed the code's panel, drawn again, says what is left. The instructor goes on to the next person meanwhile, and a reload of the card shows them under Here.

**Ends with:** the person checked in, with a signature that names the signature request it was given through, who made it and, for a link, where it was sent.
**Goes wrong:** the code expires after its ten minutes, or a newer one is shown (the phone says it has stopped working and to ask for a new code); the link is sent three times to one person or to one of their guardians, or too many links go out for the session in an hour (refused: show the code instead); the registration is canceled, or the day of the session ends at midnight (the request ends, and a link opened afterwards says it has stopped working); no address is on record (the instructor types one); the person signs some other way meanwhile (the request ends, and they are checked in all the same); the session's attendance is submitted or the session is canceled (the request ends); the document is retired after the request was made (the request ends, and asks nothing).

The practice session shows each of these and sends nothing (EVT-48).

**Needs:** AGR-5, AGR-6, AGR-2, AGR-8, ACC-30, SEC-32, SEC-14, EVT-9, POR-12, EVT-11, MEM-21, CNT-7.
