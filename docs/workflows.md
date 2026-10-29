# Tampa Hackerspace member system: workflows

**Status: draft, for review.** A workflow is one thing the member system has to support, written as what a person does and what the system does in answer. If something the hackerspace does every week is not in the index below, the design has a hole.

How to read one: the numbered steps are who does what, in order. **Who**, **Starts when**, **Ends with** and **Goes wrong** appear where they add something. **Needs** lists the requirements in `design.md` that the workflow relies on, by id. The detail is in the requirement and is not repeated here. **Open** names a question in `design.md` section 20 that is not yet answered. Where two workflows share ground, one line says which of them covers it. Words from the vocabulary in `design.md` section 4 mean the same here.

Marks: *Next* is planned for after launch. *Later* is a good idea with no commitment. *Future* is not planned, and is written up only so the architecture leaves room for it.

## Index

| # | Workflow | Who |
|---|---|---|
| **Joining and membership** | | |
| W-1 | A visitor takes the tour | Visitor, volunteer |
| W-2 | Joining online | Visitor |
| W-3 | Orientation, the access card and first entry | New member, instructor |
| W-4 | Adding a person to a Family plan | Payer, new person |
| W-87 | A member under 18, and turning 16 or 18 | Young member, guardian |
| W-5 | A renewal succeeds | System |
| W-6 | A renewal fails and is recovered | Member, system, admins |
| W-7 | A renewal fails and is never fixed | System, admins |
| W-8 | A card is about to expire, or a member changes how they pay | Member |
| W-9 | Changing plan | Member |
| W-10 | Pausing and resuming | Member |
| W-11 | Canceling and leaving | Member, admins |
| W-12 | A lapsed member comes back | Former member |
| W-13 | Admins assign a membership without charge | Admins |
| W-14 | Suspending and reinstating a person | Board |
| W-15 | Recording an outside payment, and refunding | Treasurer |
| W-16 | A chargeback arrives | Treasurer |
| W-17 | Month end | Treasurer |
| W-90 | A member moves to another payment provider | Member |
| W-91 | The hackerspace changes payment provider | Treasurer, system admin, members |
| W-101 | A legacy PayPal payment arrives | System, treasurer |
| W-102 | A legacy PayPal subscriber moves to a saved card | Member |
| W-103 | A sale at the Square register reaches the ledger | System, treasurer |
| W-105 | Someone gives a donation | Member, nonmember, treasurer |
| **Waiver** | | |
| W-18 | Publishing a new waiver version | Board |
| W-19 | Recording a waiver signed on paper | Admins |
| **Extra services** | | |
| W-20 | Taking a storage tote or pallet | Member |
| W-21 | No unit is free | Member |
| W-22 | A service expires | System, shop steward |
| W-23 | A tote that comes with a plan or a role | Admins |
| W-24 | "Whose tote is this?" | Shop steward |
| **Access** | | |
| W-25 | Putting the badge on a phone | Member |
| W-26 | Entering the building | Member |
| W-27 | Using a device | Member |
| W-28 | Refused at a reader | Member |
| W-29 | The network is down | Member, reader |
| W-30 | A lost phone or a lost card | Member, admins |
| W-31 | A broken device: reported, out of service, back in service | Member, shop steward |
| W-32 | Putting a new reader into service | System admin |
| W-89 | A volunteer builds a reader for the laser cutter | Volunteer, shop steward, system admin |
| W-33 | Another system asks whether a person may use something | Integration |
| **Certifications** | | |
| W-34 | Setting up a certification, its course and what it unlocks | Events, shop steward |
| W-35 | Signing a person off by hand | Instructor, shop steward |
| W-36 | Renewing a certification, before or after it expires | Member, events |
| W-37 | Earning a certification from an online course (*Next*) | Member |
| W-38 | Revoking a certification | Board, shop steward |
| **Events and classes** | | |
| W-39 | Scheduling a class or an event | Events, instructor |
| W-40 | A member registers | Member |
| W-41 | A nonmember registers and pays | Nonmember |
| W-42 | Refused for a missing requirement | Member, nonmember |
| W-43 | A full class and its waitlist | Member, nonmember |
| W-44 | Canceling a registration | Member, nonmember |
| W-92 | The instructor opens the room and the machine for a class | Instructor |
| W-93 | A nonmember gets in with the code from their confirmation | Nonmember |
| W-94 | An instructor edits the text about their class | Instructor |
| W-45 | Check-in on the day | Instructor, attendees |
| W-46 | After class: completion and attendance | Instructor |
| W-95 | An instructor runs a class from their phone | Instructor |
| W-96 | What an instructor earned is worked out | System, treasurer |
| W-97 | The treasurer reviews and pays instructors | Treasurer |
| W-98 | An instructor checks what they taught and were paid | Instructor |
| W-47 | A no-show | System, board |
| W-48 | Appealing a no-show | Member, board |
| W-49 | The hackerspace moves or cancels an event | Events, instructor |
| W-50 | Asking for a class | Member, nonmember |
| W-51 | A class needs a teacher | Events, instructors |
| W-52 | Proposing a new class (*Next*) | Member |
| W-53 | Open Make Night | Visitors, volunteer |
| W-54 | Booking a room for a private event | Events |
| W-55 | Declaring a closure | Board |
| **Messages** | | |
| W-56 | Sending a blast | Communications |
| W-57 | Joining and leaving a mailing list | Anyone |
| W-58 | An email bounces | System, admins |
| W-59 | Choosing how to be notified | Member |
| W-60 | Linking Slack, and channels that follow the roll | Member, system |
| W-61 | Addressing a notification to a Slack channel | System admin |
| **Sign-in, directory and pages** | | |
| W-79 | Signing in to another tool through the member system (*Future*) | Member |
| W-80 | Connecting a tool (*Future*) | System admin |
| W-81 | The directory: being listed, and finding someone | Member |
| W-82 | Publishing a members-only page | Admins |
| **Admins** | | |
| W-62 | A volunteer sits down to work | Any admin role |
| W-76 | Someone shows up on the night and fills in their own details | Volunteer, person |
| W-83 | Who is behind on what | Membership, treasurer |
| W-84 | A member confirms their details | Member |
| W-63 | The monthly board summary | Board |
| W-64 | The voting roll | Board |
| W-65 | Giving a volunteer a role | System admin |
| W-88 | Changing what a role or an age band may do | System admin |
| W-66 | Adding a provider | Volunteer developer, system admin |
| W-67 | Telling an outside system when something happens | System admin |
| W-68 | A person asks for their data, or to be forgotten | Person, system admin |
| W-69 | Someone is testing stolen cards on the checkout | System, system admin |
| W-70 | A reader is stolen or a key leaks | System admin |
| W-99 | A request from outside the building | Member, admin |
| W-100 | A member writes an app against the API (*Later*) | Member, system admin |
| W-106 | The treasurer sets what is taxed | Treasurer |
| **Leaving Wild Apricot** | | |
| W-77 | Proving the saved cards can be used | Treasurer, volunteers |
| W-85 | Taking an inventory of what is in Wild Apricot | System admin |
| W-104 | Finding the PayPal field and replacing the legacy program | System admin, treasurer |
| W-71 | An import run and its comparison | System admin |
| W-72 | Members claim their records | Member |
| W-78 | Shadow billing, then switching members in groups | Treasurer, system admin |
| W-73 | A saved card that cannot be taken over | Member, membership |
| W-74 | The last group, and the end of billing in Wild Apricot | Board, system admin |
| W-86 | Handing a membership back to Wild Apricot | Treasurer |
| W-75 | Shutting Wild Apricot down | System admin |

---

## Joining and membership

### W-1 A visitor takes the tour
**Who:** a visitor and a volunteer. **Starts when:** a visitor arrives at Open Make Night or a booked tour.
1. The visitor signs the waiver on a tablet or their own phone. A nonmember record is created.
2. The volunteer shows them round.
3. The volunteer records the tour on their phone. The visitor now holds the "Tour" certification.
4. The visitor gets an email with a link to join.

Front desk mode (ADM-8) makes step 1 smoother later.

**Ends with:** a nonmember on record, a signed waiver and the tour recorded.
**Goes wrong:** the visitor was already on record under another email (MEM-14).
**Needs:** MEM-5, AGR-5, CERT-4, EVT-28.

### W-2 Joining online
**Who:** a visitor. **Starts when:** they open the join page.
1. They pick a plan and give their details.
2. They sign the member agreement and the waiver, unless already current.
3. They pay through the payment provider's fields. The method is saved as a token for renewals.
4. They are a member in good standing from this moment, and what membership gives is theirs at once (MEM-5).
5. The page says the one thing still ahead: they cannot let themselves in until they have had the orientation walk-through. They are offered the next sessions and register for one.
6. They are invited to Slack. Linking their account, and the channels that follow, are W-60.

**Ends with:** a member in good standing who does not yet have access, and a seat at orientation.
**Goes wrong:** the payment is declined (they try again; nothing is created twice); the form is abused by a script (SEC-12, SEC-15).
**Needs:** MEM-3, MEM-4, MEM-5, AGR-1 to AGR-5, PAY-1 to PAY-3, PAY-5, PAY-16, SLK-3. **Open:** question 8.

### W-3 Orientation, the access card and first entry
**Who:** a new member and the orientation instructor. **Starts when:** the orientation class begins.
1. The instructor checks the member in from the teacher card (W-95).
2. The member photographs their ID, and proof of address if the ID does not show it, in the portal or on a device handed to them. The instructor checks them against the person and marks them checked.
3. After the session the instructor marks the member as completed. The member now holds the "Orientation" certification.
4. The instructor scans a blank access card to bind it to the member.
5. Access is now granted: the doors and devices, which require the orientation certification, now accept them.
6. The member installs the portal and puts the badge on their phone (W-25).
7. The member lets themselves in with the card or the badge (W-26).

**Ends with:** a member with access: a card, a badge and a first entry on the record.
**Goes wrong:** the card is already bound to someone (refused, ACC-18); the member misses orientation (W-47 applies; the "Members without access yet" queue shows them); the member tries a door before orientation (refused with "Orientation needed", and they are still a member).
**Needs:** MEM-5, MEM-6, MEM-18, SEC-35, CERT-3, ACC-18, EVT-9, EVT-10, QUE-3.

### W-4 Adding a person to a Family plan
**Who:** the payer and the person being added. **Starts when:** the payer adds them in the portal.
1. The payer enters the person's name and email. The plan's limit on people is checked.
2. The person gets a link, sets up their own sign-in and signs their own agreements.
3. They take the tour and orientation like anyone else (W-1, W-3) and get their own card.

**Ends with:** a second member on the same household, with their own credentials, certifications and vote.
**Needs:** MEM-2, MEM-3, AGR-5.

### W-87 A member under 18, and turning 16 or 18
**Who:** a young person and their guardian. **Starts when:** a person under 18 has an account.
1. The date of birth is on the record, and the age band follows from it. The account itself is like anyone else's: they sign in and carry a badge.
2. A guardian is named on the record and signs the waiver for them.
3. At a reader, the answer comes from that device's or room's own line for the member's age: let in alone, let in only when their guardian has badged in shortly before, or refused. The reader says which. A certification they have earned does not change the line.
4. Ahead of a sixteenth or eighteenth birthday, the member and their guardian are told what will change.
5. On the birthday the new band's rules apply by themselves. At 18 the member is asked to sign the waiver for themselves.

**Ends with:** limits that follow the member's age without anyone editing a record.
**Goes wrong:** no guardian on record (the member sits in the membership role's "Guardian missing" queue and in the age report, and is refused where a guardian is required); the date of birth was entered wrong (corrected by an admin, with the change audited).
**Needs:** AGE-1 to AGE-10, PRM-13, AGR-8, ACC-2, SEC-6, MEM-2.

### W-5 A renewal succeeds
**Who:** the system. **Starts when:** a membership's renewal falls due.
1. The system raises the invoice, including any services that fall due on the same day.
2. It asks the payment provider to charge the saved method.
3. The paid-through date moves forward. A receipt is sent.

A legacy PayPal subscriber's payment is W-101.

**Ends with:** nothing for anyone to do.
**Needs:** PAY-5, PAY-6, PAY-7, PAY-13, PAY-16.

### W-6 A renewal fails and is recovered
**Who:** the member, the system, and admins if it comes to that. **Starts when:** the provider declines a renewal charge.
1. The system reads the reason. "Try again later" schedules retries on days 3 and 7; "this method will never work" skips them.
2. A recovery case opens for the dues, and a separate one for each service that was on the same charge (PAY-34). The membership's standing becomes **grace** for 14 days: the member still gets in.
3. The member gets an email and sees a banner in the portal, each with a one-tap link.
4. If nothing changes, the next step adds a Slack direct message and a text.
5. Each time the member badges in, the reader's display says a payment is due.
6. On day 7 the case appears in the "Payments to recover" queue and in the admin channel's daily summary. A volunteer contacts the member and logs it (W-83).
7. The member taps the link, enters a new card in the provider's fields, and everything overdue is charged at once, each case closing as its part is paid.
8. Standing is **good** again. The case closes. Every pending message is dropped.

**Ends with:** dues collected and a record of what it took.
**Goes wrong:** the link has expired (the page offers a fresh one by email); the new card is also declined (the case stays open, the reason is shown); the member says they will pay on a certain day (admins record the promise and the sequence holds until then).
**Needs:** PAY-8, PAY-20 to PAY-27, PAY-31, PAY-34, NTF-4, NTF-6, SEC-32, QUE-3, SLK-6, SLK-9.

### W-7 A renewal fails and is never fixed
**Who:** the system and admins. **Starts when:** the grace period runs out with the case still open (W-6).
1. Before the end, the member gets a final notice. On a Family plan every person on it is told.
2. The grace period ends. Standing is **lapsed** by the date alone. Readers refuse with `membershipLapsed`.
3. The member's services stop renewing.
4. The member is removed from the members' channel automatically, and told (W-60).
5. The "Leaving" queue shows what the person still holds: a tote, registrations.
6. The member gets a short series of messages with a one-tap way back (W-12).

**Ends with:** a lapsed membership, nothing left dangling, and a count in the failed-payment report.
**Needs:** MEM-6, MEM-19, SVC-5, PAY-28, PAY-29, QUE-3, SLK-4.

### W-8 A card is about to expire, or a member changes how they pay
**Who:** a member. **Starts when:** the saved card's expiry falls before the next renewal, or the member opens their payment page.
1. For an expiring card, the member is told ahead with a one-tap link.
2. The member enters a new method in the provider's fields. The old token is removed at the provider.
3. Any overdue invoice is charged at once.

A renewal that has already failed is W-6. Moving to a different provider is W-90.

**Ends with:** a working method before the renewal needs it.
**Needs:** PAY-9, PAY-20, PAY-3.

### W-9 Changing plan
**Who:** a member. **Starts when:** they choose another plan in the portal.
1. The page shows what changes and the proration: the credit, the charge, the difference, when it takes effect and what the next renewal will be.
2. The member confirms.
3. Moving up: the difference is charged at once and the plan changes. Moving down: the change waits for the next renewal, or leaves a credit on the account, as the hackerspace has set.
4. The ledger gains one invoice for the proration (PAY-42). Included services are added or end.

**Goes wrong:** the charge for moving up is declined (the plan stays as it was and the member is told why).
**Needs:** MEM-7, MEM-3, PAY-38 to PAY-44, SVC-11.

### W-10 Pausing and resuming
**Who:** a member. **Starts when:** they ask to pause, where the plan allows.
1. The member picks the period and confirms. They are shown that access stops and what happens to their storage.
2. No charges are made while paused. Readers refuse with `membershipPaused`.
3. On the resume date, or when the member asks, billing restarts.

**Needs:** MEM-8, MEM-6.

### W-11 Canceling and leaving
**Who:** a member, then admins. **Starts when:** the member cancels in the portal.
1. The page shows the last day of access and what they still hold.
2. The member confirms. No further charge is made.
3. On the last paid day, standing becomes **ended**, and they are removed from the members' channel automatically (W-60).
4. The "Leaving" queue lists what is left: storage to empty, the card, registrations.

**Ends with:** a clean departure and a person record that keeps its history.
**Needs:** MEM-9, MEM-19, SVC-8, QUE-3, SLK-4.

### W-12 A lapsed member comes back
**Who:** a former member. **Starts when:** they tap the link in a come-back message or sign in.
1. They see their old plan and what is owed to restart.
2. They pay. Standing is **good**.
3. Certifications that have not expired count again, orientation included. Their card works again if it was not replaced.

**Needs:** PAY-29, MEM-6, CERT-6.

### W-13 Admins assign a membership without charge
**Who:** admins with the permission. **Starts when:** the board grants an honorary, sponsored or volunteer membership.
1. Admins pick the person and the plan, give the reason and an end date if there is one.
2. The membership starts without an invoice. The other start conditions still apply.

**Needs:** MEM-11, MEM-5.

### W-14 Suspending and reinstating a person
**Who:** a board member. **Starts when:** the board decides to suspend.
1. The board member opens the person's page, chooses Suspend, gives the reason and confirms with their second factor.
2. Every reader refuses the person from that moment. Their sessions and sign-ins end.
3. To reinstate, the same in reverse. Standing returns to whatever the dates give.

**Needs:** MEM-10, ACC-2, SEC-2, SEC-3.

### W-15 Recording an outside payment, and refunding
**Who:** the treasurer.
1. For cash or a check: open the invoice, record the payment with a note. The paid-through date moves as for any payment.
2. For a refund: open the payment, choose the amount, confirm with the second factor. The provider returns the money and the ledger gains a refund row.

**Needs:** PAY-10, PAY-12, PAY-5, SEC-2.

### W-16 A chargeback arrives
**Who:** the treasurer. **Starts when:** the payment provider reports a dispute.
1. The dispute is recorded against the payment and appears in the "Disputes" queue and the admin channel.
2. The treasurer sees the member's history, the signed agreements and the access record for the period, and answers the provider.
3. The outcome arrives by webhook and is recorded.

**Ends with:** nothing done to the member automatically.
**Needs:** PAY-11, QUE-3, INT-9.

### W-17 Month end
**Who:** the treasurer.
1. Open the reconciliation for the month: what each provider paid out, its fees, and the ledger, side by side.
2. Look into each difference.
3. Export the totals for the books, which are kept in QuickBooks Online. At launch the export is a plain file.
4. Run the tax report for the period (W-106). Sales at the Square register are already in the ledger (W-103).

**Needs:** PAY-14, PAY-15, PAY-69, REP-4.

### W-90 A member moves to another payment provider
**Who:** a member. **Starts when:** they choose a different way to pay, in the portal or from a link they were sent.
1. They pick the other provider and enter a payment method in that provider's own fields.
2. In one step the new method becomes the one their renewals are charged to. The old method is removed at the old provider.
3. Nothing else about the membership changes (PAY-45). Their next charge goes through the new provider.

**Ends with:** the same membership, paid a different way.
**Goes wrong:** the new method is refused (the old one stays in use and the member is told); a payment was overdue (it is charged to the new method at once).
**Needs:** PAY-45, PAY-46, PAY-47, PAY-6, PAY-9.

### W-91 The hackerspace changes payment provider
**Who:** the treasurer, a system admin, and every member who pays by a saved method. **Starts when:** the board decides to use a different payment company.
1. The new provider is installed and tested (W-66). The old one is set to closing: it saves no new methods and goes on charging the members it already has.
2. If the two companies will hand saved cards over between themselves, that is arranged, and each member's new reference is recorded. Those members do nothing.
3. Everyone else is asked to save a method at the new provider, by the same widening sequence as a failed payment (W-6).
4. A list shows who has moved and who has not. After a set time the ones who have not are in an admin's queue to be contacted.
5. Each member moves as in W-90, in one step when their new method is saved. Nobody is charged by both, and nobody loses access because the move is under way.
6. When nobody is left on the old provider, it is set to history only, so refunds and disputes on past payments can still go through it. It is switched off once nothing can come back to it.

**Ends with:** every member paying through the new provider, with their memberships untouched.
**Needs:** PAY-45 to PAY-51, INT-15, PAY-23, PAY-26.

### W-101 A legacy PayPal payment arrives
**Who:** the system; the treasurer when something does not match. **Starts when:** PayPal takes a legacy subscriber's payment and sends its notification.
1. The listener answers PayPal at once and puts the message on the webhook queue.
2. A worker proves the message with PayPal itself, checks that it was meant for the hackerspace's account, and sets aside one already handled (PAY-54).
3. It finds the member by the subscription's id, or failing that by the payer's email address when exactly one person has it (PAY-55).
4. The payment is recorded against the member's dues and their paid-through date moves forward.

**Ends with:** the member paid up, with nobody having touched anything.
**Goes wrong:** nobody matches, or two people share the email (the payment waits, whole, in the treasurer's queue until it is assigned); PayPal reports a failed or skipped payment (a recovery case opens as in W-6, asking the member to fix it at PayPal or to save a card); no notification comes when one was due (the same case opens once it is some days late); the listener is down (PayPal sends again for up to four days).
**Needs:** PAY-52 to PAY-58, QUE-3, OPS-13, SEC-26.

### W-102 A legacy PayPal subscriber moves to a saved card
**Who:** a member who pays through a PayPal subscription. **Starts when:** they choose to, from the portal or from an invitation.
1. The portal shows that they pay through PayPal, what they pay and when the next payment is expected.
2. They save a card in the payment provider's fields, as in W-90. Nothing is charged: the first charge is set for the day they are paid through to.
3. They are shown how to cancel the subscription at PayPal, with a link to the right page. If the hackerspace's PayPal account can cancel it for them, it is canceled in the same step.
4. From then on they renew like everyone else.

**Ends with:** one way of paying, and it is the one the member system runs.
**Goes wrong:** they do not cancel at PayPal and PayPal charges them again (the payment is recorded as a credit and goes to the treasurer to refund or apply, and the member is told); the saved card fails on its first charge (W-6).
**Needs:** PAY-59, PAY-46, PAY-47, MIG-14.

### W-103 A sale at the Square register reaches the ledger
**Who:** the system; the treasurer reads the result. **Starts when:** someone buys something at the store, or gives a donation there.
1. Square takes the payment at its own register, as it does today.
2. The member system reads the payment in (PAY-61), with the person if Square knows the customer and exactly one member matches.
3. It appears in the treasurer's view of the money and in the accounting export, beside dues and class fees.

**Ends with:** one place to see what came in, with the store still run in Square.
**Goes wrong:** the payment was one the member system itself started at Square (it is known by its id and is not counted again); Square cannot be reached (the payment is read in on the next run, and nothing is lost).
**Needs:** PAY-61 to PAY-64.

### W-105 Someone gives a donation
**Who:** a member or a nonmember; the treasurer reads the result. **Starts when:** they open the donate page, or tick the donation line while paying for something else.
1. They choose an amount, and whether it is once or repeating.
2. They pay through the payment provider's fields, alone or in the same payment as a class or their dues.
3. A receipt is emailed, with the wording the treasurer supplied.
4. A repeating donation is charged on its day by the member system, to the method they saved, and they can stop it from the portal or from a link in any receipt.

**Ends with:** the donation in the ledger as a donation, beside the ones taken at the register (W-103).
**Goes wrong:** a repeating donation's card fails (they are told once, and it is tried again as a renewal would be, but it never affects their membership or their access); a nonmember gives with no account (the receipt goes to the email they typed, and nothing else is kept beyond what the receipt needs).
**Needs:** PAY-18, PAY-6, PAY-61.

## Waiver

### W-18 Publishing a new waiver version
**Who:** a board member. **Starts when:** the waiver text changes.
1. They enter the new text as a new version. The screen asks whether signatures on this agreement expire with time, with "no" already chosen.
2. They confirm. From then on, anyone signing signs the new version.
3. Everyone who signed an earlier version stays current. Nobody is asked to sign again because the wording changed, and no reader refuses anyone over it.
4. The record still shows which version each person signed.

**Needs:** AGR-1, AGR-2, AGR-3.

### W-19 Recording a waiver signed on paper
**Who:** admins.
1. Open the person, choose the agreement and version, enter when it was signed, attach the scan.

**Needs:** AGR-7.

## Extra services

### W-20 Taking a storage tote or pallet
**Who:** a member in good standing. **Starts when:** they open Storage in the portal.
1. They see what is offered, the price and how many units are free.
2. They choose one and confirm. A free unit is assigned and shown: "Tote 14, rack B".
3. They are charged for the days up to their next billing day. From then on the service is billed on that day, on its own term, with whatever else is due then (PAY-33).

**Ends with:** a unit with a known holder and a paid-through date, on the same account as the membership.
**Needs:** SVC-1 to SVC-4, SVC-12, PAY-5, PAY-32, PAY-33. **Open:** question 14.

### W-21 No unit is free
1. The member joins the waiting list for that service.
2. When a unit frees, the first person waiting is offered it for a set time, then the next.

**Needs:** SVC-10.

### W-22 A service expires
**Who:** the system and a shop steward. **Starts when:** a service's paid-through date passes without renewal.
1. The member was told ahead, and is told again now.
2. After the grace period the service is **expired**. It appears in the "Expired services" queue and the admin channel, with its unit and how long it has been expired.
3. A steward deals with the contents under the storage policy and confirms the unit is empty. The unit is free again.

**Needs:** SVC-4, SVC-6, SVC-7, SVC-8, QUE-3, SLK-6.

### W-23 A tote that comes with a plan or a role
1. A member moves to a plan that includes totes, or is given a role that does. They can take that many units without charge.
2. When the plan or role ends, the included units appear in the "Leaving" queue, and the member can keep one by paying for it.

**Needs:** SVC-11, MEM-19.

### W-24 "Whose tote is this?"
1. A steward looks up the unit number on their phone and sees the holder and whether it is paid.

**Needs:** SVC-12.

## Access

### W-25 Putting the badge on a phone
**Who:** a member. **Starts when:** they open the badge in the portal on a phone for the first time.
1. The portal suggests installing to the home screen.
2. The phone creates its key. The public half goes to the server, which records the enrollment.
3. The badge appears and changes every few seconds. It now works without signal.
4. The member is told by their usual channel that a new phone was enrolled.

**Goes wrong:** the phone cannot make the key (the portal says so and asks them to update the browser, and they use the access card meanwhile); the phone's clock is wrong (the portal says so).
**Needs:** ACC-5, POR-2 to POR-5.

### W-26 Entering the building
1. The member taps their access card at the door's reader, or shows the badge on their phone if the reader has a camera.
2. The reader sends the one thing it knows, the credential it scanned, in one request. The server decides and answers true or false.
3. The door opens. The display greets them, with a notice if something needs their attention.

**Needs:** ACC-1, ACC-2, ACC-4, ACC-8, ACC-13, ACC-21, API-11, OPS-2.

### W-27 Using a device
1. The member badges on at the device's reader. The server checks the certifications the device requires.
2. Power comes on and a session starts.
3. On a device set to "on only", it switches off by itself after its set time. On a device set to "on and off", the member badges off or presses Done, and a time limit ends it if they forget. Either way the session is recorded.

**Goes wrong:** someone else has a session (`inUse`); the device is out of service (`outOfService`).
**Needs:** ACC-9, CERT-2, ACC-12.

### W-28 Refused at a reader
1. The reader shows the first reason in two short lines: "Not certified / Take Laser Basics".
2. The member opens the device in the portal and sees every reason and what to do about each, with a link to the next class or the payment page.

**Needs:** ACC-3, CERT-10, POR-7.

### W-29 The network is down
**Starts when:** the building's own network, or the server, is down. Losing the internet alone changes nothing at a door or a device, because the server is inside the building.
1. A device's reader cannot reach the server and refuses. Its display says why.
2. An outside door set to "cached list" accepts access cards it already knows are good, for a limited time. Badges do not work until the network is back.
3. When the network returns, the reader uploads what it decided.

**Needs:** ACC-11, SEC-24, OPS-1.

### W-30 A lost phone or a lost card
1. From any signed-in browser the member revokes the lost phone's enrollment. Admins can do it for them.
2. For a card, admins unbind it and bind a new one.
3. The old credential is refused from that moment.

**Needs:** POR-5, ACC-6, ACC-18.

### W-31 A broken device: reported, out of service, back in service
1. A member reports the problem from the portal or from Slack. It goes to the device's shop steward and its channel.
2. A steward marks the device out of service with a reason. Readers refuse everyone except maintainers, and the display says so.
3. When it is fixed, the steward returns it to service. The channel is told.

**Needs:** ACC-19, ACC-12, SLK-5, SLK-8, QUE-3.

### W-32 Putting a new reader into service
1. The shop steward of that shop, or a system admin, sets up the device or area: what it requires, which credentials it accepts and what it does when the network is down.
2. They create the reader's key, limited to checking access for that device or area, and mark it as expected to call regularly.
3. The key is shown once and loaded into the reader.
4. The reader's first call shows on the list of integration keys with when it was last heard from.
5. A test scan with an admin's badge confirms the relay acts.

Building a reader is W-89.

**Needs:** ACC-7, ACC-10, ACC-11, INT-14, SEC-22. **Open:** question 19.

### W-89 A volunteer builds a reader for the laser cutter
**Who:** a volunteer and the laser's shop steward. **Starts when:** the laser is to be opened only to people signed off on it.
1. The volunteer gathers the parts listed in `design.md` section 10.7.
2. The shop steward sets up the laser as a device: the certification it requires, its line for each age band, and "refuse" for when the network is down.
3. The shop steward creates the reader's key, limited to checking access for that laser, and gives it to the volunteer once (W-32).
4. The volunteer sets the scanner to serial mode, wires the relay into the laser's enable circuit so that off means disabled, and loads the key and the reader's program.
5. They run three tests: a person signed off (the laser is enabled, and Done disables it), a person not signed off (red light, "Not certified"), and the network cable out (the laser stays off).
6. The reader shows on the list of integration keys with when it was last heard from, and the laser's sessions start to appear on its record.

**Ends with:** a laser that runs only for members signed off on it, and a record of who used it and for how long.
**Goes wrong:** the scanner changes characters (it is in keyboard mode; switch it to serial); the badge will not scan (the phone's clock is wrong, or its screen is dim); the reader is taken (one key to revoke, W-70).
**Needs:** ACC-7, ACC-8, ACC-9, ACC-11, ACC-23, INT-14, SEC-22, SEC-24. **Open:** question 19.

### W-33 Another system asks whether a person may use something
1. Another system holding an integration key asks "may this person use this device now?"
2. It makes the same access check a reader makes, saying it is only asking. It gets the same answer and reasons, and nothing is opened or recorded as an entry.

**Needs:** ACC-14, API-7.

## Certifications

### W-34 Setting up a certification, its course and what it unlocks
1. Create the certification: name, how long it stays valid, who may grant it by hand.
2. Create the course that grants it: description, the certifications required first, default price, length and seats, and the certification its teacher must hold. Name a Slack channel for the people who complete it, if it should have one.
3. If it expires, name its refresher course.
4. On each device it unlocks, add it to the device's requirements.
5. On the course, and on each device and area, set the line for each age band: alone, with a guardian present, or not at all. The screen shows who each choice lets in before it is saved.

**Needs:** CERT-1, CERT-2, CERT-5, CERT-7, CERT-11, AGE-4, AGE-10, PRM-13, SLK-12.

### W-35 Signing a person off by hand
1. A person allowed to grant the certification opens the member, chooses it, adds a note and confirms.
2. The member is told and can use what it unlocks at once.

**Needs:** CERT-4, CERT-13. **Open:** question 24.

### W-36 Renewing a certification, before or after it expires
1. When the renewal window opens, the member is told that the certification is due for renewal, with the ways to renew it and the next refresher class. It still counts.
2. If no refresher is scheduled, their need counts on the demand board, and the events role sees it.
3. The member renews: by the refresher, by retaking the course, or by a new grant from someone permitted to give it. Renewing early costs nothing (CERT-7).
4. If they do not, it expires by the date. The device refuses with `certificationExpired`. For a set time it can still be renewed in the same way.
5. After that it has lapsed, and has to be earned again from the start.

**Needs:** CERT-6, CERT-7, CERT-8, CERT-13, EVT-20. **Open:** question 24.

### W-37 Earning a certification from an online course (*Next*)
1. The member, who holds what the certification requires, takes the online course and passes its quiz.
2. The course site reports the pass. The certification is granted with the online course as its source.

**Needs:** CERT-14. **Open:** question 24.

### W-38 Revoking a certification
1. Admins open the member, choose the certification, give the reason and confirm.
2. What it unlocked is refused from that moment. The member is told.

**Needs:** CERT-9, CERT-13.

## Events and classes

### W-39 Scheduling a class or an event
1. For a class, pick the course; its description, requirements, price and seats are filled in and can be changed for this offering. For a general event, start from blank or from a previous one.
2. Set the time or the repeating pattern, the room or "online", prices for members and nonmembers, the cancellation deadline, and whether it is members only.
3. Name the instructor, or instructors. Each must be approved to teach the course. From now on they can edit the text about this class (W-94), see its roster and check people in (W-95).
4. Set how people get in: the instructor opens the room and devices (W-92), a pass with the registration (W-93), or both. For a pass, choose which doors and devices it opens, how long before the start and after the end it works, and for each device whether an instructor has to be there first.
5. The system refuses a room clash and warns if an instructor is already teaching then.
6. Choose where it is posted: the Meetup group, the classes channel in Slack, the hackerspace's Google calendar and social media, each starting from the default for this kind of event. By default only free public events go to Meetup.
7. Publish. It appears on the calendar, in the feeds and in each place chosen. Where a place cannot be posted to by program, the text is prepared and the listing waits in the "Listings to post" queue for a volunteer to post by hand. People who requested this course are told first.

**Needs:** EVT-1, EVT-5, EVT-11, EVT-13, EVT-14, EVT-15, EVT-17, EVT-25, EVT-29, EVT-32 to EVT-34, EVT-38, SLK-5, QUE-3.

### W-40 A member registers
1. The member opens the event in the portal and sees the member price.
2. They confirm. A saved method is charged if there is a fee.
3. They get a confirmation with a code for check-in and a calendar entry.

**Needs:** EVT-3, EVT-5, EVT-12.

### W-41 A nonmember registers and pays
1. The nonmember opens the event on the public calendar and chooses Register.
2. They give a name and email, and sign the waiver if the event needs it.
3. A seat is held while they pay in the payment provider's fields.
4. They get a confirmation with a QR code and a link that manages the registration. No account was needed. The code checks them in on the day and, where the class is set to, is their pass through the door (W-93).

**Goes wrong:** checkout is abandoned (the seat is released when the hold ends); a script is hammering the form (limits, then a challenge; W-69).
**Needs:** EVT-4, EVT-5, EVT-6, AGR-4, AGR-5, PAY-1, PAY-2, SEC-12 to SEC-16.

### W-42 Refused for a missing requirement
1. Registration is refused, and the page says exactly why: a certification not held or expired, members only, an unpaid no-show fee, an age limit.
2. Each reason has its way forward: the class that grants the certification, the join page, the invoice.

**Needs:** EVT-12, CERT-5, PAY-19.

### W-43 A full class and its waitlist
1. The person joins the waitlist and sees their place. No payment is taken.
2. A seat frees. The first person waiting is told at once, on the channels they chose, how long they have to confirm. The seat is held for them.
3. They confirm, paying if there is a fee, and the seat is theirs. Or they decline, and it passes on at once.
4. If they do neither, they are reminded before the time runs out. When it does, the seat is offered to the next person. The first person is told it has passed and keeps their place for the next opening.
5. Close to the start, everyone still waiting is offered the seat together and the first to confirm has it.

**Ends with:** every freed seat filled by someone who said yes, never by someone assumed to have seen a message.
**Goes wrong:** the message cannot be delivered (the next channel is tried, and the clock still runs so the seat is not stuck); two people confirm in the same moment (one gets the seat, the other is told at once and stays first in line).
**Needs:** EVT-6, EVT-31, NTF-1, NTF-6, REP-10. **Open:** question 47.

### W-44 Canceling a registration
1. The person cancels from the portal or the link in their email. The page shows what will be refunded under the event's policy.
2. They confirm. The refund is made, the seat goes to the waitlist, and the instructor's roster updates.
3. After the deadline, canceling is still possible, and the page says it will count as a no-show (W-47).

**Needs:** EVT-7, EVT-6, EVT-21. **Open:** question 27.

### W-92 The instructor opens the room and the machine for a class
**Who:** an instructor of the class. **Starts when:** they arrive to teach.
1. They badge in at the door, as any member does.
2. They badge on to each device the class uses. As an instructor of a class happening now on that device, their session is the class's and runs for the length of the class.
3. The people in the class use the device under the instructor's supervision. None of them has been given any access.
4. At the end the instructor badges off, or the session ends by itself when the class does.

The other way in, a pass with the registration, is W-93.

**Ends with:** the device used for the class, recorded under the instructor and the class.
**Goes wrong:** the device is out of service (the reader says so, and the class's page shows it beforehand); a second instructor needs to take over (any instructor of the class can badge on).
**Needs:** EVT-11, EVT-32, ACC-9, ACC-12.

### W-93 A nonmember gets in with the code from their confirmation
**Who:** a nonmember registered for a class that is set to give a pass. **Starts when:** they arrive on the day.
1. They open the confirmation email and hold its QR code to the reader at the front door.
2. The server checks the pass against the class's limits (EVT-34), and the door opens.
3. In the room, the same code checks them in, by the instructor's phone or the tablet (W-45).
4. At a device on the class's list, the code enables it, or does so only once an instructor has badged on or checked them in, as that device is set for the class.
5. When the window closes after the class, the code opens nothing.

The other way in, the instructor opening the room and the devices, is W-92.

**Ends with:** a person who got to their class without anyone having to let them in, and a record of each door and device the pass was used at.
**Goes wrong:** they arrive too early or on the wrong day (refused: "Not valid yet", with the time it starts to work); they try another door (refused: "Not valid here"); the registration was canceled (refused); the class was moved (the window moved with it); their age needs a guardian at that door (refused until the guardian has badged in).
**Needs:** EVT-33 to EVT-37, ACC-2, ACC-8, AGR-4, AGE-4, SEC-36.

### W-94 An instructor edits the text about their class
**Who:** an instructor of the class. **Starts when:** they want to change what people are told about it.
1. They open the class from their teacher card or their list of classes.
2. They change the description, what to bring and wear, the materials list or the pictures, preview it, and save.
3. The change shows on the class's page and goes out to the outside listings. They can choose to tell the people already registered.
4. For anything else (the price, the seats, the room, the time), they send a request to the events role from the same page.

**Ends with:** the class described by the person teaching it, with the change recorded under their name.
**Needs:** EVT-11, EVT-13, PRM-5, AUD-1.

### W-45 Check-in on the day
**Who:** the instructor and the attendees.
1. Attendees are checked in one of three ways: the instructor taps a name or scans a badge or confirmation code on the teacher card; attendees scan themselves in at a tablet by the door; or someone uses the roster page on a computer. Each shows the roster, who has arrived and each person's waiver state.
2. A person who is not current in the waiver is asked to sign on the tablet or their own phone, and is then checked in.
3. A person not on the roster can be added if a seat is free, paying on their own phone.

The teacher card, with its roster and marks, is W-95.

**Needs:** EVT-9, AGR-6, POR-12, ADM-7.

### W-46 After class: completion and attendance
1. An instructor of the class marks who completed it and hands in attendance from the teacher card.
2. If attendance is not handed in by the deadline, the instructor is reminded, and then it appears in the "Attendance due" queue.

The marks, the Hand in button and what handing in grants are W-95.

**Needs:** EVT-10, EVT-24, CERT-3, QUE-3.

### W-95 An instructor runs a class from their phone
**Who:** an instructor of the class. **Starts when:** they arrive to teach and open the teacher card on their phone.
1. The card shows the class: its time and room, how many are registered, how many have arrived.
2. They press **Start class**. The time they really started is recorded against them.
3. The roster lists everyone registered, with two marks beside each name. As people arrive the instructor taps **showed up**, or scans their badge or pass, which sets it. Anyone whose waiver is not signed is flagged and signs before they are marked.
4. At the end they tap **passed** for each person who completed the class, and press **End class**. The time they stopped is recorded.
5. They press **Hand in**. Attendance is closed, and everyone marked as passed holds the certification from that moment. If the course names a Slack channel, they are added to it.

The other ways to check in, and people not on the roster, are W-45. Attendance that is not handed in is W-46.

**Ends with:** a class on record with who came, who passed, and when its instructor started and stopped. Everything the pay and the no-show rules need follows from it (W-96, W-47).
**Goes wrong:** the instructor forgets Start or End (the scheduled time stands, marked as not recorded, and the treasurer's report lists it); a second instructor is teaching too (each has their own Start and End on their own phone, and either can mark the roster); the internet is down (the card works on the building's network).
**Needs:** POR-12, INS-1, INS-2, EVT-9, EVT-10, EVT-24, AGR-6, SLK-12.

### W-96 What an instructor earned is worked out
**Who:** the system, then the treasurer. **Starts when:** attendance for a class is handed in.
1. The system reads the class's pay arrangement (INS-3).
2. It works out a line for each instructor of the class, and each line shows the facts it was worked from.
3. Where a class has several instructors, the amount is shared as the class says.
4. A no-show fee paid later is added as a line of its own when it is paid. A refund made later adds a line that takes back the share it affects.
5. The lines wait in the treasurer's queue (W-97).

**Ends with:** earnings on record that anyone can check against the class. A class with no pay arrangement produces no money line, and its hours are still counted.
**Needs:** INS-3, INS-4, EVT-23, QUE-3.

### W-97 The treasurer reviews and pays instructors
**Who:** the treasurer. **Starts when:** they open the instructor pay queue, or their usual day for paying comes round.
1. They see the earnings waiting for approval, class by class, each with the facts behind it.
2. They approve them. Where an amount is wrong they change it, with a reason, and the change is a new line.
3. They run the "owed now" report: approved and unpaid earnings by instructor.
4. They pay each instructor outside the system, by check or transfer.
5. They record each payment against the lines it covers: how it was paid and its reference. Those lines now show as paid, to the treasurer and to the instructor.

**Ends with:** every earning either waiting, approved or paid, and a report that matches what left the bank.
**Goes wrong:** a class has no start and stop recorded for an hourly arrangement (it is on the "to look at" report, and the treasurer can correct the times with a reason); a payment was recorded against the wrong lines (it is corrected by a new entry, never by editing).
**Needs:** INS-5, INS-6, INS-8, QUE-3, AUD-1.

### W-98 An instructor checks what they taught and were paid
1. The instructor opens their statement in the portal: each class they taught, its times, what it earned, and whether that is waiting, approved or paid.
2. If a line looks wrong they question it, with a note. It goes to the treasurer's queue.
3. The treasurer answers: either a correcting line, or a note saying why it stands.

**Needs:** INS-7, INS-5.

### W-47 A no-show
1. Attendance is in (W-95). A person who neither canceled in time nor was checked in is a no-show.
2. The system works out which repeat this is for that person and prepares the consequence from the policy: a warning to acknowledge, or a fee.
3. A board member confirms it in the "No-shows to confirm" queue, or it is issued automatically, as the hackerspace chooses.
4. The person is told, with the appeal link (W-48). A fee is an invoice. While it is unpaid they cannot register, and from the configured repeat their other registrations move to the waitlist.
5. When the fee is paid, it is credited to what the instructor of the missed class is owed (W-96).

**Needs:** EVT-21, EVT-23, EVT-30, PAY-19. **Open:** question 26.

### W-48 Appealing a no-show
1. The person opens the appeal link within the window and gives their reason.
2. The appeal appears in the board's queue. A board member waives, reduces or upholds it, with a reason.
3. The ledger is corrected by a new row and the person is told.

**Needs:** EVT-22, PAY-5, SEC-32.

### W-49 The hackerspace moves or cancels an event
1. Admins change the time or room, or cancel, giving a reason. An instructor asks the events role for any of these (W-94).
2. Everyone registered is told. For a cancellation, refunds are made; for a move, each person can keep their seat or cancel with a refund.
3. Outside listings and calendar feeds update. A listing that was posted by hand waits in the "Listings to post" queue to be changed by hand.

**Needs:** EVT-8, EVT-11, EVT-13, EVT-14, EVT-38.

### W-50 Asking for a class
1. A person opens a course that has nothing scheduled and chooses "Ask for this class", with the days and times that suit them. Or they suggest a class that does not exist.
2. The request counts on the demand board. Past a threshold the events role and the instructors channel are told.
3. When the class is scheduled, everyone who asked hears first.

**Needs:** EVT-17, EVT-20, SLK-5. **Open:** question 25.

### W-51 A class needs a teacher
**Starts when:** a course has demand and no instructor, or a scheduled class loses its instructor.
1. It is marked as needing a teacher and appears on the board with the demand behind it.
2. Everyone who holds the course's instructor certification is told, and a post goes to the instructors channel.
3. An instructor offers, from the portal or the link on the Slack post, with dates.
4. The events role confirms. The class is created, or the instructor is assigned to the existing one.
5. If a scheduled class still has no teacher close to its start, the events role is prompted to cancel it (W-49).

**Needs:** EVT-18, CERT-11, SLK-5, SLK-8, QUE-3.

### W-52 Proposing a new class (*Next*)
1. A person describes the class they want to teach.
2. Admins review. Approving creates the course and grants the proposer its instructor certification.

**Needs:** EVT-19.

### W-53 Open Make Night
1. The event repeats weekly on the calendar with no registration.
2. Visitors sign the waiver and are checked in on a tablet, so the hackerspace knows how many came and who.
3. A visitor who takes the tour has it recorded (W-1).

**Needs:** EVT-28, EVT-15, AGR-5.

### W-54 Booking a room for a private event
1. Admins create a private event in the room for the period.
2. The room is held. Scheduling anything else there is refused. The public calendar hides it or shows only that the room is in use.

**Needs:** EVT-25, EVT-26.

### W-55 Declaring a closure
**Who:** a board member. **Starts when:** the board decides to close, as for a storm.
1. They enter the period and the announcement.
2. They see every event in the period and choose for each, or for all: cancel, or ask the instructor to decide.
3. They confirm. Registered people are told and refunded where owed, outside listings update, and the announcement goes out by email, Slack and text.
4. When the closure is lifted, the reopening announcement goes out the same way.

**Needs:** EVT-27, EVT-8, MSG-4, SLK-5.

## Messages

### W-56 Sending a blast
1. Communications writes the message and picks the lists: computed ones (all members in good standing, holders of a certification) or subscribed ones (the newsletter).
2. They preview it, see the number of recipients after duplicates and opt-outs are removed, and send themselves a test.
3. They choose how it goes: by email, to a Slack channel, or by text to the people on the list who agreed to texts.
4. They send now or schedule it. Afterwards they see delivered, bounced, complained and unsubscribed.

**Needs:** MSG-3, MSG-4, MSG-5, MSG-7. **Open:** question 35.

### W-57 Joining and leaving a mailing list
1. Anyone enters their email on the public sign-up. They are added only after confirming from an email.
2. Every blast has a one-click unsubscribe that needs no sign-in.

**Needs:** MSG-3, MSG-5, SEC-14.

### W-58 An email bounces
1. The email service reports the failure. The address goes on the do-not-send list.
2. Notifications for that person fall back to their next channel.
3. If they have none, they appear in the "Unreachable" queue, and the portal asks them to fix their email at next sign-in.

**Needs:** MSG-6, NTF-6, QUE-3.

### W-59 Choosing how to be notified
1. The member opens their preferences and picks channels per kind of notification.
2. For the kinds that cannot be switched off, at least one channel stays on.
3. Agreeing to texts records their consent; replying STOP withdraws it.

**Needs:** NTF-3, MSG-9.

### W-60 Linking Slack, and channels that follow the roll
1. The member links their Slack account from the portal and confirms.
2. They are added to the automatic channels tied to lists they belong to. At the start that is the members' channel; an admin adds and removes automatic channels on a settings screen.
3. When they stop qualifying they are removed from those channels automatically, and told. For the members' channel that is once a membership has lapsed past its grace period, never during it. Coming back adds them again.

A course's own channel is named in W-34 and filled in W-95.

**Goes wrong:** the workspace's Slack plan does not let the system add or remove people (admins get a one-step prompt for each instead).
**Needs:** SLK-2, SLK-3, SLK-4.

### W-61 Addressing a notification to a Slack channel
1. A system admin opens a notification in the catalogue and adds a Slack channel to who it is sent to, with the wording, and sends a test. It is the same screen that sets its email and text wording.
2. From then on each occurrence posts there. Nothing personal can be addressed to a public channel.

**Needs:** SLK-5, SLK-9.

## Sign-in, directory and pages

### W-79 Signing in to another tool through the member system (*Future*)
**Who:** a member. **Starts when:** they open the wiki, the course site, a Google account the hackerspace gave them or another connected tool, and choose to sign in.
1. The tool sends them to the member system. If they are already signed in there, they are not asked again.
2. The first time, they see what the tool will learn about them and agree.
3. They land back in the tool, signed in. The tool knows they are a member in good standing, and their roles or certifications if it was granted those.
4. When their membership lapses, the tool learns it the next time it checks, and members-only parts close to them.

**Goes wrong:** the member system is down (nobody can newly sign in to any tool; people already signed in stay so).
**Needs:** SSO-1, SSO-3, SSO-4, SSO-5, SSO-7.

### W-80 Connecting a tool (*Future*)
1. A system admin registers the tool: its name, the exact addresses it may return people to, and what it may learn.
2. The secret is shown once and entered in the tool's own settings, along with the member system's discovery address.
3. A test sign-in confirms it.

**Needs:** SSO-2, SSO-6, SEC-34. **Open:** question 44.

### W-81 The directory: being listed, and finding someone
1. A member opens their directory settings and chooses to be listed and what to show: name, photo, skills, how to reach them, certifications.
2. Another member searches for a skill or a certification and finds them.
3. When the membership ends, the listing disappears.

**Needs:** DIR-1 to DIR-4, POR-14. **Open:** question 37.

### W-82 Publishing a members-only page
1. Admins write the page, attach any files, and choose its audience.
2. It appears in the portal for the people who may see it. Anyone else following a link is asked to sign in, or told why they cannot see it.
3. Each later change is kept as a version.

**Needs:** CNT-1 to CNT-4, POR-15. **Open:** question 45.

## Admins

### W-62 A volunteer sits down to work
1. They sign in with their second factor and see their role's queues with a count on each.
2. They open a queue, take an item so nobody else duplicates the work, and act on it.
3. The item leaves the queue when the fact behind it changes.

**Needs:** QUE-1 to QUE-4, SEC-2.

### W-63 The monthly board summary
1. On its schedule the summary is built and sent to the board role and posted to the board's channel.
2. Each number links to the report behind it, which can be run for any past date.

**Needs:** REP-1, REP-2, REP-4, REP-5. **Open:** question 36.

### W-64 The voting roll
1. A board member runs the roll for the day of the meeting: who may vote and who may stand, by the rules on continuous good standing.
2. They export it. The vote itself is run outside the member system (`design.md` section 22).

**Needs:** MEM-17, REP-2.

### W-65 Giving a volunteer a role
1. A system admin opens the person and adds a role. The screen shows what the role allows: its level in each area (view, work or manage).
2. They limit it to one shop, course or mailing list if that is all it is for, give it an end if it is temporary, and confirm with their second factor.
3. The volunteer sets up a second factor before the role takes effect.

**Goes wrong:** the admin tries to give a permission they do not hold themselves, or to change their own roles (refused).
**Needs:** PRM-2 to PRM-7, SEC-2, SEC-3, SEC-11.

### W-88 Changing what a role or an age band may do
**Who:** a system admin. **Starts when:** the board changes who is permitted what.
1. They open the permission screen: roles and age bands across the top, areas down the side.
2. For a role, they set its level in each area and tick any of the permissions that stand apart, such as opening identity documents.
3. For the age bands, they set where the lines between them fall and each band's default for a newly added device, room or class. The lines for one particular device, room or class are set on that thing (W-34).
4. Before saving, the screen shows who is affected and what each gains or loses. They confirm with their second factor.
5. The change applies at once, everywhere: screens, the API and the readers.

**Ends with:** one place that says who may do what, and a record of who changed it.
**Needs:** PRM-1 to PRM-3, PRM-8 to PRM-11, AGE-2, AGE-3. **Open:** question 52.

### W-76 Someone shows up on the night and fills in their own details
**Who:** a volunteer and a person at the door. **Starts when:** someone arrives for a class or Open Make Night and their details are missing or out of date: no waiver, an old phone number, a card that failed.
1. The volunteer, signed in on a tablet or laptop, finds the person or starts a new record, and chooses Hand over.
2. The screen changes to that person's own forms and nothing else: contact details, emergency contact, the waiver, a photo of their ID if it is needed, their payment method in the provider's fields, registration for tonight.
3. The person fills in what applies and presses Done. Or the volunteer shows a code instead, and the person does the same on their own phone.
4. The screen locks. The volunteer unlocks it with their own PIN or second factor and sees what was completed.
5. The person is checked in (W-45).

**Ends with:** a complete, current record entered by the person it belongs to, and a volunteer who never typed anyone's card or saw another member's data on a shared screen.
**Goes wrong:** the person walks off with the device mid-form (it locks by itself when idle); the person tries to leave the forms (there is nowhere to go).
**Needs:** ADM-10, ADM-11, SEC-32, SEC-33, AGR-5, MEM-18, PAY-36, EVT-9.

### W-83 Who is behind on what
**Who:** the membership role or the treasurer. **Starts when:** they open the payments board.
1. One list shows everyone who owes anything, dues or a service: the amount, how many days, what is affected, and where the recovery case stands (W-6).
2. They filter (storage only, more than a week, no contact yet) and open a person to see the whole account on one page.
3. They log a contact, send a message from a template, or record a promise to pay.

**Ends with:** nothing owed that nobody is looking at.
**Needs:** PAY-32, PAY-35, PAY-26, QUE-3.

### W-84 A member confirms their details
**Starts when:** a year has passed since they last confirmed, or a message to them failed (W-58).
1. The member is shown one screen with their contact details and emergency contact and asked to confirm or correct them, in the portal or from a one-tap link.
2. A correction to the email address is confirmed from the new address before it replaces the old one.

**Needs:** PAY-37, NTF-6, SEC-32.

### W-66 Adding a provider
1. A volunteer developer writes the provider against the interface, starting from the fake, until the conformance suite passes.
2. A system admin installs it, enters its settings and secrets, and runs its test.
3. It is enabled. Nothing in the core changed.

**Needs:** INT-1 to INT-6, INT-12, SEC-25.

### W-67 Telling an outside system when something happens
1. A system admin adds a webhook: the address and the hooks it should receive.
2. Each delivery is signed, retried on failure and listed in the delivery log, where it can be replayed.

**Needs:** INT-7, INT-8, SEC-26.

### W-68 A person asks for their data, or to be forgotten
1. The person requests a copy from the portal and receives a download.
2. For deletion, a system admin reviews what must be kept (the ledger, signed waivers within their retention) and confirms. Personal details are removed and what remains is detached from the person.

**Needs:** SEC-5, SEC-3. **Open:** question 37.

### W-69 Someone is testing stolen cards on the checkout
1. Declines pile up from a few addresses. Limits slow them and a challenge appears.
2. Past the threshold, public checkout pauses by itself and system admins are alerted in Slack.
3. A system admin blocks the range, reviews what got through, refunds any successful test charges, and resumes checkout.

**Needs:** SEC-7, SEC-12, SEC-15, SEC-28, SEC-29.

### W-70 A reader is stolen or a key leaks
1. The key is revoked in one step: by a system admin, or for a reader by the shop steward of its shop. A reader's key is an integration key like any other, so it is the same step.
2. For a door on a cached list, the static credentials it held are reviewed.
3. The audit trail shows what that credential did.

**Needs:** SEC-22, SEC-29, SEC-3.

### W-99 A request from outside the building
**Who:** a member or an admin who is not at the hackerspace. **Starts when:** they do something from home or from their phone.
1. Their request goes through the filtering front (Cloudflare), which turns away bad traffic and bots, and reaches the server in the building.
2. It is handled exactly as it would be from inside: the same sign-in, the same permission and the same rate limit decide.
3. An admin gives their second factor, and gives it again for a sensitive action such as a refund or opening an identity document.

**Ends with:** people doing from anywhere what they are allowed to do.
**Goes wrong:** the internet or the front is down (people outside wait; doors, readers and check-in inside carry on); a reader's key is stolen and used from outside (it can only ask about the one device it guards, its rate limit slows it, and a system admin revokes it).
**Needs:** SEC-2, SEC-37, SEC-44, SEC-47, SEC-52 to SEC-58.

### W-100 A member writes an app against the API (*Later*)
**Who:** a member who writes software, and a system admin. **Starts when:** the hackerspace has switched on apps for members.
1. The member reads the published documentation and builds against the sandbox, which holds made-up members and nothing real.
2. They register the app: its name and the addresses it returns people to. For their own use that is all.
3. When someone uses the app, the member system shows that person what the app is asking for, and they agree or not. The app gets a token limited to that, and never their password.
4. For other members to use it, a system admin approves the app first.
5. Everything the app does is recorded as done by that app for that member. If it misbehaves it is slowed or cut off alone. A member can take their agreement back at any time.

**Ends with:** members building on the system without being handed anything they could not already do themselves.
**Goes wrong:** the app asks for something no app may have, such as an identity document (it cannot be granted); the app floods the API (its own limit stops it, and nobody else's).
**Needs:** APP-1 to APP-10, SEC-47 to SEC-51, API-2, API-9.

### W-106 The treasurer sets what is taxed
**Who:** the treasurer. **Starts when:** the accountant has confirmed what is taxable, or a rate changes.
1. The treasurer opens the tax table. Every kind of charge is listed, each marked taxed or not. At the start nothing is taxed.
2. They mark class materials as taxed, name the taxes that apply with their rates, and give the day they start. They note on whose advice.
3. From that day a checkout that includes a materials fee shows the tax as its own amount, and so does the receipt.
4. At the end of the period the tax report gives the figures for the return (PAY-69), with the register's sales beside them.

**Ends with:** tax collected where it is owed and nowhere else, and a report that matches the return.
**Goes wrong:** a rate changes during the year (the new rate gets a start day, and invoices already raised keep theirs); a taxed line is refunded (the tax goes back with it, and the report shows it); one class's materials turn out not to be goods (that class's line is put in an untaxed class).
**Needs:** PAY-65 to PAY-72, PAY-15, MIG-40.

## Leaving Wild Apricot

### W-71 An import run and its comparison
1. A system admin starts a dry run. Nothing is written.
2. The comparison shows the counts and totals on both sides, and every record that could not be placed (MIG-3).
3. Problems are fixed at the source or in the importer, and the run is repeated until the comparison is clean. Then it runs for real, and again on a schedule.
4. Nothing is announced because a record was imported, and imported history is kept and never acted on (MIG-22, MIG-23).
5. What is not in Wild Apricot comes in by its own one-off import, each checked by the people who know it (MIG-9).

**Needs:** MIG-2, MIG-3, MIG-6, MIG-9, MIG-22, MIG-23, MIG-25, MIG-29, MIG-30, MSG-11, DIR-5, CNT-6, CERT-12.

### W-72 Members claim their records
1. Each person gets an email with a link to set up their sign-in.
2. They confirm their details, sign any agreement not on file, and install the portal.

**Needs:** MIG-4, MIG-24, AGR-5, MSG-10.

### W-77 Proving the saved cards can be used
**Who:** the treasurer, whoever writes the script, and two or three volunteers. **Starts when:** the specification is under way; this comes before any other payment work.
1. Reading only: with the hackerspace's own AffiniPay credentials, list the saved payment methods and recurring charges on the account. Nothing is changed.
2. Check that the ones Wild Apricot created are in the list, and whether AffiniPay holds a schedule for each member or Wild Apricot starts each charge.
3. A volunteer on automatic renewal agrees to a test. A small amount is authorized on their saved card, not captured, and voided. No money moves.
4. One real charge is taken on that card and refunded. The volunteer reports what their statement shows.
5. In parallel, AffiniPay is asked in writing what revoking Wild Apricot's authorization does to the saved cards.
6. The result is written up and accepted by the treasurer and a second board member. It picks the path: adopt the cards as they are, have them reassigned, or ask members to re-enter them.

**Ends with:** a known answer in place of "should work", before anything is built on it.
**Goes wrong:** step 1 shows nothing (the cards may belong to Wild Apricot's own connection; this is the question for AffiniPay); step 3 is refused (the same). Each step is run only if the one before succeeded, and nothing in Wild Apricot is touched.
**Needs:** MIG-10, MIG-11, MIG-12, MIG-20. **Open:** questions 43 and 46.

### W-85 Taking an inventory of what is in Wild Apricot
**Who:** a system admin with a Wild Apricot API key. **Starts when:** the specification is under way; it shapes what the importer has to bring.
1. The read-only test is run against the account. It reads; it changes nothing.
2. It reports counts (people, members by plan and status, events, invoices, payments), every field the hackerspace has added with how well each is filled, and the rest of what MIG-21 lists. That includes the field that holds the PayPal subscription value (W-104) and whether sales tax is charged today.
3. The report contains no person's data and is shared as it is.
4. What it shows is written into the design: what the importer brings, what has to come from somewhere else, and what Wild Apricot will not give.

**Ends with:** the importer's scope set from what is really there.
**Needs:** MIG-21, MIG-2, MIG-13, MIG-20.

### W-104 Finding the PayPal field and replacing the legacy program
**Who:** a system admin and the treasurer. **Starts when:** the account inventory is run.
1. The inventory test (W-85) names the field in Wild Apricot that holds each legacy member's PayPal subscription value, and checks it against the PayPal payments on record.
2. The legacy program's code, settings and logs are read, and what it does is written down.
3. The live subscriptions in the PayPal account are counted and compared with the field.
4. The importer copies each value across with its member.
5. For a monthly cycle the member system's listener (W-101) is given the same notifications, and what it would have recorded is compared with what Wild Apricot recorded.
6. In one step the notifications are pointed at the member system and the legacy program is turned off. The old address goes on answering for as long as any subscription calls it.

**Ends with:** legacy members paying exactly as before, and one less program to keep alive.
**Goes wrong:** members with PayPal payments and no value in the field (they are matched by email today, and each is given their id from their next notification); a subscription at PayPal that belongs to nobody (explained before the switch); a difference during the comparison (the switch waits).
**Needs:** MIG-33 to MIG-39, MIG-21, PAY-53 to PAY-55.

### W-78 Shadow billing, then switching members in groups
**Who:** the treasurer and a system admin. **Starts when:** the cards are proven (W-77) and billing is built.
1. Every member on automatic renewal is matched to exactly one saved card (MIG-13). Anything unmatched on either side is explained by a person. Members who pay by invoice, cash or check are listed as a group of their own. Legacy PayPal subscribers are W-104.
2. For a full monthly cycle the member system works out each day what it would charge, charges nothing, and is compared with what Wild Apricot really charged. Every difference is explained.
3. The first group, volunteers, is switched. In one step each membership's biller changes, its renewal in Wild Apricot is stopped, and any schedule at AffiniPay is canceled.
4. Their first charges are watched. Then a small group, then everyone else, each watched before the next.
5. Each member is told before their group: nothing to do, and the charge on their statement looks the same.

**Ends with:** every membership billed by exactly one system at every moment.
**Goes wrong:** a member is charged twice or not at all (flagged the same day and put right; that membership can be handed back to Wild Apricot, W-86); the member system is asked to charge a membership Wild Apricot still bills (it refuses).
**Needs:** MIG-13 to MIG-17, MIG-19, MIG-20, MIG-26, MIG-27, MIG-28, PAY-14.

### W-73 A saved card that cannot be taken over
1. The member is asked to enter a card, with the one-tap link, by the same widening sequence as a failed payment (W-6).
2. Until they do, their membership stays billed by Wild Apricot, or is handled by the membership role if Wild Apricot is about to be shut down.

**Needs:** MIG-5, PAY-23, PAY-24, PAY-26.

### W-74 The last group, and the end of billing in Wild Apricot
1. A final import runs and its comparison is clean (W-71).
2. The last memberships are switched (W-78). No membership has Wild Apricot as its biller.
3. A full cycle runs clean, watched daily. Yearly members are told ahead of their first renewal here.
4. Only then, and only after AffiniPay's written answer, is Wild Apricot's authorization on the AffiniPay account revoked.

**Needs:** MIG-7, MIG-14, MIG-17, MIG-18, MIG-20, PAY-6. **Open:** question 39.

### W-86 Handing a membership back to Wild Apricot
**Who:** the treasurer. **Starts when:** something is wrong with a switched membership that cannot be put right quickly.
1. The treasurer chooses to hand the membership back, with the reason.
2. In one step its biller becomes Wild Apricot again, the member system stops charging it, and its renewal in Wild Apricot is switched back on.
3. The member is told only if something they see changes.

**Ends with:** the membership billed by exactly one system, as before the switch.
**Goes wrong:** Wild Apricot's authorization at AffiniPay has already been revoked (there is no way back; the member is asked for a card instead, W-73).
**Needs:** MIG-14, MIG-16, MIG-18.

### W-75 Shutting Wild Apricot down
1. Old addresses redirect to the new pages.
2. A final export is archived read-only.
3. Every item on the checklist in `overview.md` appendix B is marked replaced, moved or dropped.
4. Everything that read from Wild Apricot or linked to it is confirmed gone, one by one. That includes any tool that signed people in through it: each has its own sign-in first.
5. Members and instructors are told the old site and its phone apps are gone.
6. The subscription is canceled.

**Needs:** MIG-1, MIG-8, MIG-20, MIG-31, MIG-41. **Open:** questions 37 and 50.
