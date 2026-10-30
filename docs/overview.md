# MakerHome, the Tampa Hackerspace member system: read this first

**Status: draft, for review.** MakerHome replaces Wild Apricot. This page lists what it does, what it leaves out, the order it would be built in, how the move off Wild Apricot goes, and what is still undecided. The appendices hold the full lists. The last one says why it is built the way it is.

## 1. What it does

### For members

- **Join online** and be a member right away. Their own way into the building comes at the orientation walk-through, with the access card.
- **Sign in** with an email address and a password, or with a link sent by email. Each person uses an email address of their own.
- **Get in** with the access card they carry today, or with a badge on their phone: a QR code that changes every few seconds and works with no signal.
- **Use the tools** they are signed off on with the same card or badge. A refusal says why and what to do, such as "Take Laser Basics".
- **A member page on their phone** that installs like an app: membership, payments, classes and sign-offs.
- **One bill.** Dues and storage are on one account and charged together when they fall due on the same day.
- **A failed payment is fixed in one tap.** A message, by email and then Slack and text, carries a link. The card entered there pays what is owed and becomes the saved card. Access continues for 14 days while it is put right.
- **Classes and events on one calendar.** A full class has a waitlist that offers a freed seat and waits for a yes. Members can ask for a class that is not scheduled.
- **A QR code in the class confirmation** checks them in. Where a class is set up for it, the same code opens the door and the class's machines once the instructor has arrived, for nonmembers too.
- **Sign-offs can expire.** Members are told ahead and renew with a short refresher class.
- **The liability waiver** is signed once, on screen. New wording does not ask anyone to sign again.
- **Messages** by email or Slack, as each person chooses. Texts for urgent things, and for announcements if they agreed to texts. One click leaves a mailing list.
- **Slack.** Members are added to the members' channel by themselves, matched by email address, and removed when a membership ends. A class can have a channel for the people who completed it.
- **Younger members.** Each machine, room and class says what a person under 16, and a person of 16 or 17, may do: use it alone, only with a guardian present, or not at all. A guardian signs the waiver and registers them for classes.
- **Family accounts.** Any adult on the account can see the whole account.
- **A member directory and members-only pages,** as today. Being listed is each member's choice.
- **Donations** from a donate page, or added when paying for something else.
- **Stronger sign-in for those who want it:** a code from an authenticator app, or a passkey.
- **A key for their own scripts.** A member who writes software can make a personal key, so their own programs can read their records and register them for a class.

### For the people who run things

- **A to-do list for each role.** Treasurer, membership, events and each shop steward open to their own list: payments to chase, expired storage, waivers missing for tonight's class, classes with no teacher. An item leaves the list when the thing is done.
- **Failed payments** are retried and chased automatically. A person follows up from day 7, and nothing drops off the list until it is paid or the membership ends.
- **Who owes what.** One list of everyone behind on dues or storage.
- **The money in one place.** Dues, storage, class fees and donations go through MakerHome. Sales at the Square store are read in. Sales tax follows a table the treasurer keeps, and nothing is taxed until the treasurer switches it on. Totals go to QuickBooks.
- **Storage.** Who holds which tote and pallet, whether it is paid, and what has expired.
- **Teaching a class.** A simple screen on the instructor's phone: Start and End, the roster, and two marks for each person, showed up and passed. Passing grants the sign-off.
- **Paying instructors.** Each class says how its instructors are paid, if at all. What each earned is worked out from the hours, who showed up and the fees. The treasurer approves it and has the reports.
- **No-shows.** The written policy carried out by the system: the warning, the fees, the block on registering, the appeal.
- **Planning classes.** Which classes people asked for, which keep filling up, which sign-offs are about to expire with no refresher scheduled, and which classes need a teacher.
- **Waivers.** Who is current, which version each person signed, and who is registered for an event without one.
- **At the door.** Hand a tablet to someone who turns up on the night. They fill in their own details, sign the waiver and pay, and see nothing else.
- **Nonmembers** register and pay for a class from the public calendar without joining.
- **Email blasts and mailing lists,** with a preview and a test first. A blast can also go to a Slack channel, or by text to people who agreed to texts.
- **Events posted for you** to Meetup, a Slack channel, Google Calendar and social media. Where a place cannot be posted to automatically, the text is prepared for a volunteer.
- **Reports.** A monthly summary to the board by email or in Slack. Any report can be run for a past date.
- **Who may do what.** Each role can view, do the everyday work, or manage, area by area. A treasurer can refund; a shop steward cannot. Only a system admin gives someone a role. Everyone who holds a role signs in with a second proof, an app code or a passkey.
- **A full record.** Every change is recorded: who made it, when, and what it was before and after.
- **Closing the building.** One action cancels the classes, refunds, and tells everyone.

### At the doors and machines

- **A small scanner at each door and machine** sends the code it read and gets back yes or no. One can be built from inexpensive parts: `design.md` section 10.7 shows one for the laser cutter.
- **Today's access card system** asks the same question about each card, and learns only yes or no.
- **A machine can be marked out of service** in one step. Its scanner then refuses everyone but the people who maintain it.
- **Time on each machine is recorded,** which also answers who was using it when something went wrong.
- **Shop stewards set up their own shop:** its machines, its doors and their scanners. A system admin does the same for what belongs to no shop, such as the front door.
- **Guessing at a door does not work.** A scanner shown codes that belong to nobody stops answering them and the admins are alerted. A real card or badge is always answered at once.
- **The internet going down changes nothing** at a door or a machine, because the server is in the building. If the building's own network goes down, each door and machine does what was chosen for it ahead of time: refuse everyone, or go on accepting the access cards on a stored list for a while.
- **Every door opens from the inside,** whatever the system is doing.
- **The access card is expected to be retired** in favor of the phone badge, one door at a time, once nobody depends on it.

## 2. What is not planned

| Not planned | Instead |
|---|---|
| A website builder | The public website stays as it is and can show the calendar |
| Signing in with a Google account | Not wanted. People sign in to MakerHome itself |
| Selling goods | The store stays in Square |
| Running board elections | A future feature. Until then the system produces the voting roll and the vote is run another way |
| Signing in to the wiki and other tools through MakerHome | A future feature. Those tools keep their own sign-ins |
| Apps that members write for other members | A future feature. A member's key for their own scripts is there from the first day |
| Booking time on a machine | A future feature |
| Charging by use, such as laser time or printer filament | A future feature. Time on each machine is recorded from the start |

A future feature is not scheduled. The design leaves room for it.

## 3. The order of work

Nothing is built yet. The work so far is these documents, and building waits until they are agreed.

Two small tests come first, because the rest of the plan leans on their answers:

1. **Can the saved cards be used?** Members' cards are saved with AffiniPay, in an account the hackerspace owns. The test shows whether MakerHome can see and charge them, so that nobody has to enter a card again.
2. **What is in Wild Apricot?** A test that changes nothing counts what is there. It also finds the field that ties a member to their PayPal subscription, and whether sales tax is charged there today.

Then, in this proposed order:

| Phase | What is built | Wild Apricot meanwhile |
|---|---|---|
| 1. Foundation | Sign-in, roles, messages, the to-do lists, and a copy of Wild Apricot's data kept up to date | In use |
| 2. Access | Sign-offs, doors, machines, the badge, the member page | In use |
| 3. Events | The calendar, registration, check-in, waivers, no-shows | Events move |
| 4. Membership and billing | Joining, dues, storage, failed payments, mailing lists, reports | Billing moves, in groups |
| 5. Shutdown | Old web addresses redirected, an archive kept | Gone |

## 4. Moving off Wild Apricot

The full plan is `migrationPlan.md`. The rules that keep the move safe:

- Nothing in Wild Apricot is switched off until its replacement has run beside it on real data.
- Each membership is billed by one system at a time, so nobody can be charged twice.
- Before any member is switched, MakerHome spends at least a month working out what it would charge, charging nothing, and is compared with what Wild Apricot really charged.
- Members are switched in groups, the volunteers who run things first, and each group is watched.
- Existing members need to do nothing new to keep getting in. Their access cards go on working.
- Members who pay through a PayPal subscription go on paying exactly as they do.
- Each stage ends with a short written result that two people accept: the treasurer and a second board member where money moves.

What could go wrong, and the answer to each:

- **The saved cards cannot be taken over.** The first test finds out before anything else is built. If it fails, members are asked to enter a card again.
- **A member is charged twice, or not at all, during the switch.** One system bills each membership, the month of comparison comes first, and the first groups are small.
- **A stage goes badly.** Until the very end, a membership can be handed back to Wild Apricot.
- **Everything depends on one server in the building.** It has a battery and backups kept elsewhere, and restoring from a backup is tested.

## 5. What is still open, and where the detail is

The decisions made so far are listed in `design.md` section 19, and the open questions in section 20. The whole draft, decisions included, is for review. The open questions that shape the most:

- Who builds it, who looks after it, and on what budget.
- Whether members on a PayPal subscription are asked to move to a saved card, and when.
- Which extra services are offered besides storage, and whether each is billed by the month or the year.
- Which admin roles exist, and what each may do.
- Whether MakerHome gets a registered name of its own for its web addresses.

The files below are in the `docs/` folder, next to this one.

| To find | Read |
|---|---|
| Every feature, with when it is planned | Appendix A, below |
| Everything Wild Apricot does today, to be checked off | Appendix B |
| The other systems in use and what happens to each | Appendix C |
| Ideas held for later | Appendix D |
| Why it is built the way it is | Appendix E |
| Every requirement, the decisions, the open questions, and what each word means | `design.md` |
| Each task step by step, as a person would do it | `workflows.md` |
| The move off Wild Apricot, stage by stage | `migrationPlan.md` |
| How the code is to be written and tested | `codingStandards.md` |
| The two tests to run first | The `proofOfConceptsToTestFirst/` folder |

---

Everything below is reference.

## Appendix A. Every feature, and when it is planned

### How to read the tables

**When:**
- **First** means before any other work starts.
- **Launch** means it must exist before Wild Apricot can be turned off, or it was asked for by name.
- **Next** means soon after, once launch is stable.
- **Later** means a good idea with no commitment.
- **Future** means not planned at all. It is written up in `design.md`, in section 22 or, for sign-in to other tools, section 5.6, only so the architecture leaves room for it.
- **Out** means deliberately not done.

**Why:**
- **Asked**: the project lead asked for it or decided it. A decision in `design.md` section 19 stands behind it.
- **WA**: Wild Apricot does it today and the hackerspace would miss it.
- **Hand**: done by hand or in a separate tool today.
- **Useful**: not asked for by name, but it makes the rest work well.
- **Safe**: needed to run a public site that takes money.

The last column gives the requirement, decision, section or question in `design.md`. The tables use the words its section 4 defines: the portal is the member page, a device is a machine, and a certification is a sign-off.

### Members and plans
| Feature | When | Why | Requirement |
|---|---|---|---|
| One record per person, member or nonmember, with full history | Launch | WA | MEM-1 |
| Plans with price, term, people covered and what they include | Launch | WA | MEM-3 |
| Family plans: several people, one payer, each with their own card and vote | Launch | WA | MEM-2 |
| Joining online with payment and agreements | Launch | WA | MEM-4 |
| A member from the moment of joining; access granted at the orientation walk-through | Launch | Asked | MEM-5, D44 |
| Identity checked at orientation, and the access card bound to the member and handed over | Launch | Hand | MEM-18, ACC-18 |
| What is kept of an identity document is a setting: only the record that it was checked, or the image as well, encrypted and behind its own permission | Launch | Asked | MEM-18, SEC-35 |
| Each person signs in with an email address of their own; a payer or a guardian acts for another person from their own sign-in, as far as the relationship on record allows, and any adult on a family account can view the whole account | Launch | Asked | MEM-20, PRM-15, D142 |
| Changing a sign-in address: by the person, proving again who they are, or by a volunteer who first checks a photo ID; the old address is told | Launch | Asked | MEM-21 |
| Standing worked out from dates, never set by hand | Launch | Useful | MEM-6 |
| Change plan, pause, cancel from the portal | Launch | WA | MEM-7 to MEM-9 |
| Suspend a person at once | Launch | Hand | MEM-10 |
| Sponsored and volunteer memberships | Launch | WA | MEM-11 |
| Duplicate warning and merge | Launch | WA | MEM-14 |
| What a departing member still holds | Launch | Hand | MEM-19 |
| Age bands (under 16, 16 to 17, 18 and over) worked out from date of birth; an account is the same at any age | Launch | Asked | AGE-1 to AGE-3 |
| A guardian on record for a person under 18, who signs the waiver for them | Launch | Asked | AGE-8, AGR-8 |
| Age rules set on each device, room and class: alone, with a guardian present, or not at all | Launch | Asked | AGE-4, PRM-13 |
| Age and guardian presence enforced at doors, devices and registration | Launch | Asked | AGE-5, AGE-6, AGE-10 |
| Rules change by themselves on a sixteenth and eighteenth birthday | Launch | Asked | AGE-7 |
| The voting roll for any date | Launch | Hand | MEM-17 |
| Running board elections | Future | WA | `design.md` section 22.1 |
| Nonmember sign-in at a visit, and nonmembers a member brings | Next | Useful | MEM-15 |
| Member directory in the portal, by each member's choice | Launch | WA | DIR-1 to DIR-5, POR-14 |
| Finding a member by skill or certification | Launch | Useful | DIR-3 |

### Liability waiver and agreements
| Feature | When | Why | Requirement |
|---|---|---|---|
| Versioned agreements with the exact signed text kept | Launch | Asked | AGR-1, AGR-2 |
| Who has signed, and which version; a signature expires only where the agreement is set to | Launch | Asked | AGR-3 |
| Required by default for classes, events, membership and access | Launch | Asked | AGR-4 |
| Signing at registration, in the portal, on a tablet, from a link | Launch | Asked | AGR-5 |
| Checked at check-in, signed on the spot | Launch | Asked | AGR-6 |
| Paper waivers recorded with a scan | Launch | Hand | AGR-7 |
| Guardian signature for a minor | Launch | Useful | AGR-8 |
| Waiver reports and reminders | Launch | Asked | AGR-9, AGR-10 |

### Extra services (storage)
| Feature | When | Why | Requirement |
|---|---|---|---|
| Services with price, billing period and numbered units | Launch | Asked | SVC-1 |
| Take or end a service in the portal | Launch | Hand | SVC-2, SVC-8 |
| Billed through the same ledger as dues | Launch | Hand | SVC-3 |
| Expiry, with member and admins told | Launch | Asked | SVC-4, SVC-6 |
| Reports: expired with unit still held, expiring, free units | Launch | Asked | SVC-7 |
| Waiting list for a unit | Launch | Hand | SVC-10 |
| Units included with a plan or a role | Launch | Hand | SVC-11 |
| Look up who holds a unit | Launch | Hand | SVC-12 |
| A service that opens a door | Next | Useful | SVC-9 |

### Payments
| Feature | When | Why | Requirement |
|---|---|---|---|
| No card data held: provider-hosted entry, tokens only | Launch | Asked | PAY-1 to PAY-3 |
| Payment providers as drop-in parts: AffiniPay, PayPal and Square | Launch | Asked | PAY-4, section 8.2 |
| Legacy PayPal subscriptions: each payment PayPal reports is recorded against the right member, in place of the legacy program | Launch | Asked | PAY-52 to PAY-58, PAY-60 |
| A legacy PayPal subscriber can move to a saved card when they choose | Launch | Asked | PAY-59 |
| Sales at the Square register read into the one ledger; the store stays in Square | Launch | Asked | PAY-61 to PAY-64 |
| Sales tax worked out by the member system from a table the treasurer keeps: untaxed until switched on, shown as its own amount, with a report for the return | Launch | Asked | PAY-65 to PAY-72 |
| Append-only ledger of invoices, payments, refunds, credits | Launch | WA | PAY-5 |
| One account page: membership, every service, method, history | Launch | Useful | PAY-32 |
| One billing day for an account, each item on its own term, and one charge and one receipt for whatever falls due together | Launch | Asked | PAY-33 |
| The payments board: everyone behind on anything, in one list | Launch | Asked | PAY-35 |
| Updating payment and details in the portal, with a volunteer's help in person, or with a new card from the link in a failed-payment message | Launch | Asked | PAY-36, PAY-9 |
| Automatic renewals on the system's own schedule, never the payment company's | Launch | Asked | PAY-6, PAY-7 |
| A member moved from one payment provider to another with the membership untouched | Launch | Asked | PAY-45 to PAY-47 |
| The whole hackerspace moved to a new payment company, with a list of who has moved | Launch | Asked | PAY-49, INT-15 |
| Refunds, outside payments, one-off charges | Launch | WA | PAY-10, PAY-12, PAY-19 |
| Plan changes prorated to the day, with the figures shown before confirming | Launch | Asked | PAY-38 to PAY-44 |
| Disputes recorded and queued | Launch | Safe | PAY-11 |
| Reconciliation against provider payouts | Launch | Hand | PAY-14 |
| Plain file export for accounting | Launch | WA | PAY-15 |
| Direct export to the accounting package, QuickBooks Online first | Next | Hand | PAY-15 |
| Discount codes | Launch | WA | PAY-17 |
| Donations taken by the member system: a donate page and a line at checkout, with receipts; register donations read in | Launch | Asked | PAY-18 |

### Failed payments
| Feature | When | Why | Requirement |
|---|---|---|---|
| Warning before a card expires; notice before a yearly renewal | Launch | Asked | PAY-20, D150 |
| Retries chosen by the reason for the failure | Launch | Asked | PAY-21 |
| A recovery case that stays open until resolved | Launch | Asked | PAY-22 |
| A separate follow-up for each thing on a failed charge: dues and each service have their own case, messages and link | Launch | Asked | PAY-34 |
| A sequence that widens: email, portal, Slack, text, the door | Launch | Asked | PAY-23 |
| One-tap link to fix it: the card entered is charged at once and becomes the saved card | Launch | Asked | PAY-24 |
| Handed to a person after a set time, with a queue and notes | Launch | Asked | PAY-26 |
| Daily summary in the admin channel | Launch | Asked | PAY-27, D150 |
| Come-back messages after lapse | Launch | Asked | PAY-29, D150 |
| Recovery measured: rate, days, amount, which step worked | Launch | Asked | PAY-31, D150 |
| A second payment method tried when the first fails | Next | Useful | PAY-20 |

### Certifications
| Feature | When | Why | Requirement |
|---|---|---|---|
| Certifications that devices and areas require | Launch | Asked | CERT-1, CERT-2 |
| Granted by completing a class | Launch | Asked | CERT-3 |
| Granted by hand after a one-to-one check | Launch | Hand | CERT-4 |
| Order: this class before that one | Launch | Asked | CERT-5 |
| Certifications that expire: current, due for renewal, expired, lapsed | Launch | Asked | CERT-6 |
| Renewal by a refresher, a retake or a new grant, with the new period running from the end of the old | Launch | Asked | CERT-7 |
| Warning before expiry, feeding class demand | Launch | Asked | CERT-8, D150 |
| Revocation | Launch | Useful | CERT-9 |
| "What can I use, and what would it take" for each member, in the portal | Launch | Useful | CERT-10, POR-7 |
| Who may teach a course | Launch | Hand | CERT-11 |
| Existing sign-offs brought in | Launch | Hand | CERT-12 |
| Granted from an online course and quiz | Next | Hand | CERT-14 |
| Regular use counts as a refresher | Later | Useful | question 24 |

### Access to devices and areas
| Feature | When | Why | Requirement |
|---|---|---|---|
| One decision used by every reader, screen and integration | Launch | Asked | ACC-1, ACC-2 |
| A refusal always gives a reason and a way forward | Launch | Useful | ACC-3 |
| A simple reader API a small device can call: one request with a scanned credential, true or false back | Launch | Asked | ACC-7, ACC-8, API-11 |
| One reader guarding several devices | Launch | Useful | ACC-20 |
| Rotating badge on the phone, made offline | Launch | Asked | ACC-5 |
| Let in by either the QR badge, where the reader has a camera, or the assigned access card | Launch | Asked | ACC-4 |
| Today's access card system asks the member system's API: card number in, approval or not out, and nothing else | Launch | Asked | ACC-21 |
| Card access switched off device by device and retired over time, with a report of who still uses it | Launch | Asked | ACC-22 |
| Device sessions, set for each device: on only for a set time, or on and off | Launch | Asked | ACC-9 |
| Out of service: one step, shown at the device | Launch | Useful | ACC-12 |
| Reporting a problem with a device, from the portal or from Slack | Launch | Hand | ACC-19, SLK-8 |
| A reader is an ordinary integration with a key limited to what it guards | Launch | Asked | ACC-7, D38 |
| A reader's key has one fixed shape: a reader's own work for what it guards, and nothing else | Launch | Safe | ACC-24 |
| The shop steward sets up the devices and areas of their own shop and makes and revokes its readers' keys; a system admin does the same for what belongs to no shop | Launch | Asked | ACC-7, ACC-29 |
| Unknown codes at a reader are capped by the hour and by the day, with admins alerted; a card or badge on record is always answered at once | Launch | Asked | ACC-25 |
| Chosen behavior when the network is down | Launch | Safe | ACC-11 |
| The access record | Launch | Useful | ACC-13 |
| Asking "may this person use this?", for other systems | Launch | Asked | ACC-14 |
| Pushing access into an outside door system | Later | Useful | ACC-15 |
| Readers that verify the badge with no server | Later | Useful | section 10.5 |
| Holding a device while its class runs | Next | Hand | section 11.5 |
| Booking time on a device | Future | Asked | `design.md` section 22.2 |
| Billing by use: laser time, printer filament | Future | Asked | `design.md` section 22.3 |

### Events and classes
| Feature | When | Why | Requirement |
|---|---|---|---|
| Classes and general events on one public calendar | Launch | Asked | EVT-1, EVT-2 |
| Member registration at member prices | Launch | WA | EVT-3 |
| One or several instructors recorded on each class, with the right to edit its text, see its roster and run its check-in | Launch | Asked | EVT-11 |
| The instructor opens the room and machines for a class with their badge | Launch | Asked | EVT-32 |
| A QR code in the confirmation that grants limited access on the day: named doors and devices, inside set times. An outside door waits for an instructor of the class unless the class is set otherwise, and a door opens only once the registration's email address is proven | Launch | Asked | EVT-33 to EVT-37 |
| Nonmember registration and payment without an account | Launch | Asked | EVT-4, EVT-5 |
| Members-only events; free-to-members classes | Launch | WA | EVT-5, EVT-12 |
| Seat holds, and waitlists that offer a freed seat by themselves | Launch | WA | EVT-6 |
| A waitlist offer must be confirmed in time, or it passes to the next person | Launch | Asked | EVT-31 |
| Cancellation deadline and refund policy per event | Launch | WA | EVT-7 |
| Moving or canceling an event tells everyone and refunds | Launch | WA | EVT-8 |
| Requirements checked at registration, with the way forward | Launch | Asked | EVT-12 |
| Series and repeating events | Launch | WA | EVT-15 |
| Drop-in events with no registration | Launch | WA | EVT-28 |
| Categories, rooms and online events | Launch | WA | EVT-29 |
| Room clashes refused; private room bookings | Launch | Hand | EVT-25, EVT-26 |
| Posted to Meetup, a Slack channel, Google Calendar and social media: by program where the place allows it, as prepared text for a volunteer where it does not | Launch | Asked | EVT-13, EVT-38 |
| Calendar feeds anyone can subscribe to | Launch | Asked | EVT-14 |
| Calendar embedded in the hackerspace's website | Launch | WA | EVT-16 |
| Closure: cancel, tell and refund in one action | Launch | Hand | EVT-27 |

### Check-in, completion and no-shows
| Feature | When | Why | Requirement |
|---|---|---|---|
| Teacher card on the instructor's phone | Launch | Asked | POR-12, EVT-9 |
| Tablet check-in at the room: set up for one event and left at the door, it shows no roster | Launch | Asked | ADM-7, EVT-9 |
| Web page roster check-in | Launch | Asked | EVT-9 |
| The instructor marks who completed the class | Launch | Asked | EVT-10 |
| Attendance chased until handed in | Launch | Hand | EVT-24 |
| The no-show policy carried out: warning, rising fees, blocks | Launch | Hand | EVT-21 |
| Appeals | Launch | Hand | EVT-22 |
| No-show fees credited to the instructor | Launch | Hand | EVT-23 |
| Start and stop times recorded for each instructor of a class | Launch | Asked | INS-2 |
| A pay arrangement on each class: none, a set amount, by the hour, by the head, or a share of the fees | Launch | Asked | INS-3 |
| Earnings worked out when attendance is handed in, each showing the facts behind it | Launch | Asked | INS-4 |
| The treasurer approves, records payments, and reports what is owed, what was paid and each year's totals | Launch | Asked | INS-5, INS-6, INS-8 |
| Instructors see what they taught, earned and were paid | Launch | Asked | INS-7 |

### Class requests and teachers
| Feature | When | Why | Requirement |
|---|---|---|---|
| Ask for a class; suggest a new one | Launch | Asked | EVT-17 |
| Requesters told first when it is scheduled | Launch | Asked | EVT-17, D150 |
| Needs-a-teacher board; instructors told | Launch | Asked | EVT-18 |
| Offer to teach from the portal or from Slack | Launch | Asked | EVT-18, SLK-8 |
| Demand board: requests, expiring certifications, waitlists | Launch | Useful | EVT-20 |
| Courses that regularly start with people still waiting are flagged as not meeting demand | Launch | Asked | REP-10 |
| Propose a brand-new course to teach | Next | Hand | EVT-19 |

### Member portal
| Feature | When | Why | Requirement |
|---|---|---|---|
| Fully responsive | Launch | Asked | POR-1 |
| Installs on a phone like an app | Launch | Asked | POR-2 |
| Opens with no network; badge works offline | Launch | Asked | POR-3, POR-4 |
| Managing enrolled phones | Launch | Safe | POR-5 |
| Sign-in and security: seeing where they are signed in and ending any one or all, turning a second factor on or off | Launch | Safe | POR-16, SEC-21 |
| Membership, services, payments, receipts | Launch | WA | POR-6 |
| Events, registrations, class requests | Launch | WA | POR-8 |
| Profile, agreements, notification choices, Slack link | Launch | WA | POR-9 |
| Members-only pages and files | Launch | WA | POR-15, CNT-1 to CNT-6 |
| Accessible, to the WCAG 2.1 AA standard | Launch | Safe | POR-11 |
| Device board: free, in use, out of service | Next | Useful | POR-10 |
| Notification list and push notifications | Next | Useful | POR-13 |

### Notifications, mailing lists and blasts
| Feature | When | Why | Requirement |
|---|---|---|---|
| A messaging interface with Amazon SES first | Launch | Asked | MSG-1 |
| One catalogue of notifications, editable wording | Launch | Asked | NTF-1, MSG-2 |
| Per-person channel choices | Launch | Asked | NTF-3, D150 |
| Multi-step sequences that stop when the reason goes away | Launch | Asked | NTF-4 |
| Fallback to another channel; unreachable people flagged | Launch | Asked | NTF-6, D150 |
| Security notices sent on every channel a person has: a phone enrolled, a card changed, a sign-in address changed, a second factor reset, a record claimed | Launch | Safe | NTF-9 |
| Mailing lists that follow the roll by themselves | Launch | WA | MSG-3 |
| Subscribed lists with confirmed opt-in | Launch | WA | MSG-3 |
| Blasts: preview, test, schedule, results | Launch | Asked | MSG-4 |
| One-click unsubscribe and consent records | Launch | Safe | MSG-5 |
| Bounce and complaint handling | Launch | Safe | MSG-6 |
| Text messages for the urgent few: a payment problem, a waitlist place to confirm, a closure | Launch | Asked | MSG-9 |
| A blast sent by text to the people who agreed to texts | Launch | Asked | MSG-4 |

### Slack
Slack is one of the message channels, beside email and text, not a separate kind of integration (`design.md` section 14.4). It has a table of its own here only so its features are easy to find.

| Feature | When | Why | Requirement |
|---|---|---|---|
| A member's Slack account found automatically by their email address, with nothing for the member to do | Launch | Asked | SLK-2 |
| Invited to Slack at joining | Launch | Hand | SLK-3 |
| The members' Slack channel follows the roll, adding and removing people automatically; a settings screen adds and removes automatic channels | Launch | Asked | SLK-4 |
| A Slack channel for everyone who completed a course, named in the course's settings | Launch | Asked | SLK-12 |
| Notifications addressed to a channel | Launch | Asked | SLK-5 |
| Admin alerts and queue summaries | Launch | Asked | SLK-6, D150 |
| Personal notifications by direct message | Launch | Asked | SLK-7 |
| Links on posts that open the right page, where the person signs in and acts: offer to teach, mark contacted | Launch | Asked | SLK-8, D150 |
| Commands typed in Slack: my standing, what can I use, coming classes | Later | Useful | SLK-8 |

### Admin screens, queues and reports
| Feature | When | Why | Requirement |
|---|---|---|---|
| Lists with search, filters, saved views, export | Launch | WA | ADM-1 |
| The person page | Launch | WA | ADM-2 |
| Admin roles with a level in each area: view, work, manage | Launch | Asked | PRM-2, PRM-3 |
| Roles limited to one shop, course or list, or given for a time | Launch | Asked | PRM-5, PRM-6 |
| Only a system admin gives, changes or ends a role | Launch | Asked | PRM-7, D141 |
| Who may do what, and which role gives it | Launch | Useful | PRM-8 |
| Age bands set on the same permission screen, as limits no role lifts | Launch | Asked | PRM-9, PRM-10 |
| Queues per role that empty by fact | Launch | Asked | QUE-1 to QUE-3 |
| Reports with written definitions | Launch | Asked | REP-1, D150 |
| Any report for any past date | Launch | Asked | REP-2, D150 |
| The report catalogue, board summary first | Launch | Asked | REP-4 |
| Reports sent on a schedule, by email or to a Slack channel | Launch | Asked | REP-5, SLK-10, D150 |
| Reports through the API | Launch | Asked | REP-6 |
| Hand-over: a person fills in their own details on a volunteer's device, on forms that start empty. It can save a payment method where none is saved, and changes neither a saved one nor the sign-in address | Launch | Asked | ADM-10, SEC-33 |
| The same forms on the person's own phone, from a scanned code that works once and for a few minutes | Launch | Asked | ADM-11 |
| Front desk mode | Next | Useful | ADM-8 |

### Sign-in for other tools

Not built now. At launch people sign in to the member system only, and the wiki and other tools keep their own sign-ins. The three ways this could be built are listed in `design.md` section 5.6, and none is chosen.

| Feature | When | Why | Requirement |
|---|---|---|---|
| The member system is the sign-in for the hackerspace's other tools, and for outside services such as its Google accounts | Future | Asked | SSO-1, question 48 |
| OpenID Connect, so a tool is connected by configuration | Future | Asked | SSO-1, SSO-2 |
| A tool can learn standing, roles and certifications, where granted | Future | Asked | SSO-3 |
| A lapsed membership closes members-only parts of other tools | Future | WA | SSO-4 |
| A person sees and ends their sign-ins to tools | Future | Safe | SSO-5 |
| Accounts that already exist in a tool tied to the right person at first sign-in | Future | Safe | SSO-11 |
| Built on an established library and run against the public conformance tests | Future | Safe | SSO-10 |
| Signing in to the member system with a Google or other outside account | Out | | D37 |
| Other sign-on standards | Future | Useful | SSO-8 |
| Prepared at launch: one stable id for each person, one part that signs people in, one place that checks a token | Launch | Asked | SSO-12 to SSO-20 |

### Security
| Feature | When | Why | Requirement |
|---|---|---|---|
| A permission and a rate limit on every operation | Launch | Asked | SEC-1, SEC-7 |
| The server inside the building, with the website and the API open to the internet from the first day | Launch | Asked | OPS-1, SEC-37 |
| The public comes in through Cloudflare, which filters bad traffic and bots, by a tunnel that the server opens outward and by no other route; the system's own protections are complete with no front at all | Launch | Asked | SEC-52 to SEC-58 |
| Two domain names: one for the whole frontend (the public pages, the portal and the admin screens), and one for the back end (the API and the server's own sign-in pages) | Launch | Asked | SEC-19, D138 |
| Where a request comes from grants nothing: the same sign-in, permission and second factor inside the building and outside. The one limit by place: a reader's key and the card system's key work only from the building's own network | Launch | Asked | SEC-44, SEC-60 |
| Signing in with an email address and a password or an emailed link, only on the server's own sign-in pages; a website or an app sends the person there and never sees the password | Launch | Asked | API-13, API-14, SEC-20 |
| The API safe on the internet: it protects itself, with limits on size and cost | Launch | Asked | APP-1 to APP-3, SEC-47, SEC-48 |
| A personal token a member makes for their own scripts: it reads their own records and the public calendar, acts for them, and can be revoked at any time | Launch | Asked | APP-6, API-18 |
| Members' apps for other people: consent, scopes, registering an app, a sandbox, limits for each app | Later | Asked | APP-4, APP-5, APP-7 to APP-10 |
| Limits by source and by target | Launch | Asked | SEC-7 |
| Members reach only their own records, and another person's only through a relationship on record, tested per operation | Launch | Safe | SEC-10 |
| Card-testing defenses: a challenge on checkout first, and an automatic pause of public checkout past a higher threshold | Launch | Safe | SEC-12 |
| Challenge on public forms when needed | Launch | Safe | SEC-15 |
| A second factor for everyone who holds a role, and for a member who turns one on: a code from an authenticator app, or a passkey or security key. A system admin resets a lost one | Launch | Safe | SEC-2, SEC-61 |
| Sensitive actions ask a person to prove again who they are at that moment: changing a sign-in address or a saved card, a refund, a change of role, an export and the like. Each is then done at once and recorded, and the board is told afterwards of the five with the most at stake | Launch | Asked | SEC-59 |
| Single-purpose links in messages | Launch | Safe | SEC-32 |
| Full audit of every change and of sensitive reading, which nobody can alter | Launch | Asked | AUD-1 to AUD-9 |
| Detailed logs, tied together by one id for each request | Launch | Asked | LOG-1 to LOG-6 |
| All secrets from environment variables; none in code or the repository | Launch | Asked | SEC-4 |
| Data export and deletion on request. Deleting a person's data never deletes a liability waiver they signed | Launch | Safe | SEC-5, AGR-2 |
| One-step emergency actions | Launch | Safe | SEC-29 |
| Independent security test before taking money | Launch | Safe | SEC-30 |
| The server protected where it stands: a locked enclosure, an encrypted disk, and copies of its keys held off the premises by roles, never by one person | Launch | Safe | OPS-29, OPS-30 |
| The first system admin is made from the command line on the server, which is also the way back in when no system admin can sign in | Launch | Safe | OPS-31 |
| Each outside account the system stands on is owned by a role, has a second factor, and can be entered by at least two people | Launch | Safe | OPS-32 |
| Signing in with a passkey in place of a password | Next | Safe | question 32 |

### The integration platform
| Feature | When | Why | Requirement |
|---|---|---|---|
| A PHP interface per capability | Launch | Asked | INT-1 |
| Drop-in provider directories with a manifest | Launch | Asked | INT-2 |
| Dependency injection | Launch | Asked | INT-3 |
| Conformance suite and fake for each interface | Launch | Useful | INT-5 |
| Hooks through an outbox | Launch | Asked | INT-7 |
| Signed outgoing webhooks with a delivery log | Launch | Asked | INT-8 |
| Rules: extra say in access, price and tax decisions | Launch | Asked | INT-10 |
| Published API documentation | Launch | Asked | API-9 |
| Every integration key, a reader's included, shows when it last called, and going quiet is announced | Launch | Safe | INT-14, ACC-10 |

### Leaving Wild Apricot
| Feature | When | Why | Requirement |
|---|---|---|---|
| A repeatable import with a comparison against Wild Apricot | Launch | Asked | MIG-2, MIG-3 |
| An early proof that the saved cards can be used | First | Asked | MIG-10 |
| A read-only inventory of what is in the Wild Apricot account | First | Asked | MIG-21 |
| The checklist of everything Wild Apricot does, each row decided | First | Useful | MIG-1 |
| An import announces nothing to members | Launch | Safe | MIG-22 |
| Imported history is kept and never acted on | Launch | Safe | MIG-23 |
| Existing members are not treated as new on the first day | Launch | Safe | MIG-24 |
| One system in charge of each kind of record while both run | Launch | Safe | MIG-25 |
| Cards matched to members by last digits, amount and day | Launch | Safe | MIG-13 |
| Storage moved by a count of the racks, with one biller per unit | Launch | Hand | MIG-28 |
| Every door rehearsed before it changes over | Launch | Safe | MIG-32 |
| Members told, and volunteers shown, before each stage | Launch | Safe | MIG-31 |
| A written result accepted by two people at the end of each stage | Launch | Safe | MIG-20 |
| Opt-outs and consent to texts brought across before the first blast | Launch | Safe | MSG-11 |
| Saved cards taken over where they are; nobody re-enters a card | Launch | Asked | MIG-5, MIG-12 |
| One biller per membership, so nobody is charged twice | Launch | Safe | MIG-14 |
| Shadow billing compared with Wild Apricot before any switch | Launch | Safe | MIG-15 |
| Members switched in groups, each watched | Launch | Safe | MIG-16, MIG-17 |
| Members claim their records by an emailed link that works once and only sets up their sign-in; a person whose address is dead or shared is given a sign-in at the door, after a photo ID check | Launch | WA | MIG-4, MEM-21 |
| Legacy PayPal subscribers keep paying as they do: the field that ties each to their subscription is found and checked, and the small program that records their payments in Wild Apricot today is replaced in one step | Launch | Asked | MIG-33 to MIG-39 |
| Whatever Wild Apricot taxes today stays taxed, unless the treasurer decides it should stop | Launch | Safe | MIG-40 |
| No tool is left depending on Wild Apricot to sign people in | Launch | Safe | MIG-41 |

## Appendix B. Everything Wild Apricot does

The hackerspace uses nearly every feature of Wild Apricot, so every row below has to be replaced, moved somewhere else or deliberately dropped before Wild Apricot can be turned off. This is the checklist for that (MIG-1). Ids, sections and questions are those of `design.md`.

| Wild Apricot does | What happens to it |
|---|---|
| Contact and member database | Replaced: MEM-1 |
| Membership levels and automatic renewals | Replaced: MEM-3, PAY-6 |
| Family bundles | Replaced: MEM-2 |
| Online join form and onboarding paperwork | Replaced: MEM-4, section 7.1 |
| Card payments and saved cards | Replaced: section 8. The saved cards are taken over, not re-entered: section 16.1 |
| Invoices, payment records, receipts | Replaced: PAY-5, PAY-13 |
| Discount codes | Replaced: PAY-17 |
| Donation page | Replaced: PAY-18 |
| Sales tax on invoices | Replaced: PAY-65 to PAY-72. The account inventory reports whether it is in use today (MIG-40) |
| Event calendar and event pages | Replaced: EVT-1, EVT-2 |
| Event registration with member prices | Replaced: EVT-3 to EVT-5 |
| Members-only events | Replaced: EVT-12 |
| Waitlists | Replaced: EVT-6, EVT-31 |
| Event calendar feed | Replaced: EVT-14 |
| Member phone app (register, cancel) | Replaced: the portal, POR-2 |
| Admin phone app (scan attendees) | Replaced: the teacher card, POR-12 |
| Email blasts and newsletters | Replaced: MSG-3, MSG-4 |
| Automatic emails (renewals, event reminders) | Replaced: NTF-1 |
| Text messages | Replaced: MSG-9 |
| Web pages on the membership site | Replaced by the member system's public pages |
| Members-only pages and files | Replaced: section 12.1 |
| Member directory | Replaced: section 7.3 |
| Custom member fields | Replaced: MEM-13 |
| Saved searches and built-in reports | Replaced: ADM-1, section 13.2 |
| Exports to spreadsheets | Replaced: ADM-1 |
| Sign-in for other sites | Not replaced at launch: each tool is confirmed to sign people in by itself before shutdown (MIG-41). Signing in through the member system is a future feature (section 5.6) |
| Board election voting | Not replaced. The voting roll comes from the member system (MEM-17), and the vote is run by other means (section 22.1, question 50) |
| Forums or discussion | Dropped: Slack does this |
| Online store | Moved: the store is on Square |
| Anything outside Wild Apricot that reads from it through its API | Each one becomes a provider or a webhook, or is dropped |

## Appendix C. The other systems in use

Ids, sections and questions are those of `design.md`.

| System | Used for today | What happens |
|---|---|---|
| Square | Storage fees, the store, donations | Becomes one of the payment providers. The store stays in Square, and what is taken there is read into the member system's ledger. Storage moves into the member system as a service (section 7.2), and the member system takes donations itself (PAY-18). |
| PayPal | Legacy members' dues, through subscriptions that PayPal runs itself | Stays for them. The member system records each payment PayPal reports, and they can move to a saved card when they choose. Also a payment provider for one-time payments. |
| The legacy PayPal program | Receives PayPal's notifications and tries to record each payment in Wild Apricot | Replaced by the member system. |
| AffiniPay | The payment company Wild Apricot charges members' saved cards through, in an account the hackerspace owns | Stays, as the first payment provider. The saved cards are taken over where they are (section 16.1). |
| QuickBooks Online | The treasurer's books | Stays. It gets a plain file export at launch and a direct export after (PAY-15). |
| Meetup | Promoting free and public events | Stays, fed by the `eventPublisher` provider if the group's subscription allows API access, and by prepared text for a volunteer to post otherwise (EVT-38). |
| Slack | The main channel for members and volunteers | Stays, and becomes a first-class place the system reaches people (section 14.4). |
| Online course site (Moodle) | At least one certification's video and quiz | Stays. Passes are reported in through `learningProvider` (CERT-14). Question 24. |
| Wiki | Policies, tool pages, how-to | Stays. The member system links to tool pages from devices. |
| Shared drives | Release forms, manuals, the storage policy | Signed release forms come into the member system (AGR-7). The rest stays. |
| Text message service | Announcements and reminders to people who opted in | Becomes the SMS provider of `messageTransport`, or is replaced by one. Question 34. |
| Access card system | Reads the access cards and looks them up in a database of its own | Stays. It will ask the member system's API about each card and learn only yes or no (ACC-21). Most likely retired over time (ACC-22). |
| The public website | Information, links to join and to classes | Stays, and can embed the calendar (EVT-16). |

## Appendix D. Ideas held for later

Not designed and not promised. Each is here so it is not forgotten, and so the design does nothing that would rule it out.

| Idea | Note |
|---|---|
| Booking time on a device | Written up in `design.md` section 22.2, with what the architecture keeps open for it. |
| Billing by use: laser time, printer filament | Written up in `design.md` section 22.3. Session length is recorded from launch. |
| Selling consumables and merchandise | Stays on Square for now. |
| Running board elections | Written up in `design.md` section 22.1, with what the architecture keeps open for it. |
| Signing in to the wiki and other tools through the member system | Written up in `design.md` section 5.6, with three ways to build it and what the architecture keeps open for it. |
| Volunteer hours and workday attendance | A workday is already an event with check-in. |
| Incident and safety reports | Would join the access record and sessions. |
| Maintenance schedules per device | Device hours are recorded from launch. |
| A minimum of two people present for dangerous tools | Would be an `accessRule`. |
| A member card in the phone's wallet | A static credential only. |
| Occupancy display: who is in the building | From the access record, with privacy rules. |
| Gift memberships and gift certificates for classes | Needs the coupon work (PAY-17). |
| Youth programs with guardian accounts | Age bands and guardians are on record from launch (`design.md` section 7.4). |
| Outside groups renting the classroom, with invoicing | Private events hold the room at launch (EVT-26). |
| Label printing for totes and pallets | Units and holders are known from launch. |
| A printed or on-screen "today at the hackerspace" board | From the calendar and device states. |

## Appendix E. Why it is built this way

For whoever builds it. The reasons behind the plan, and the ideas the design holds to.

**Why replace Wild Apricot.** Dues are in Wild Apricot and storage is in Square, so chasing what a member owes means looking in two places. Failed payments are followed up by hand. The access cards are checked against a list of their own, not against the member roll. And Wild Apricot cannot do the one thing the building needs: say who may come in and who may use which machine.

**One system, with everything else plugged in.** MakerHome holds the member roll, dues, storage, waivers, tool sign-offs, classes and messages. Everything else the hackerspace already uses plugs into it: the payment companies, email, Slack, Meetup.

**Built for Tampa Hackerspace, and not tied to it.** One copy serves one organization. The hackerspace's name, plans, prices and wording are settings, not code, so another organization could run a copy of its own.

**How it is put together:**

- **A server with a published API, and a separate website that uses only that API.** An API is the list of operations a program can ask the server to carry out. Anything the website can do, another program can do too, once the hackerspace has registered it or given it a key.
- **Plug-in parts for everything outside.** Payments (AffiniPay first, then PayPal and Square), messages (Amazon SES for email, then Slack and text), event listings (Meetup, Google Calendar, Slack, social media). Each is a separate part, called a provider, that can be added or swapped without changing the rest.
- **The hackerspace owns its own business.** When a renewal is due, what is owed and who is in good standing are decided by MakerHome. A payment company only takes a payment when told, so a member, or the whole hackerspace, can move from one payment company to another and the memberships are untouched. The one exception is the PayPal subscriptions some members set up long ago, which PayPal runs and MakerHome only records.
- **The server is inside the building.** Doors, machines and check-in keep working when the internet is down. It is kept in a locked enclosure, has a battery for short power cuts, and its backups are kept somewhere else. People outside reach it through Cloudflare, a service that filters out bad traffic and bots before they reach the building. The server opens that connection outward itself, as a tunnel, and there is no other way in from the internet. Where a person is makes no difference to what they can do: that depends on who they are and what their role allows.
- **One address for the website, and one place to sign in.** The public pages, the member page and the admin screens are one website, on one address. The server has an address of its own, for the API and for its sign-in page. A password is typed only on that sign-in page: the website, or any other program, sends the person there and never sees it.
- **A key for each scanner.** Each scanner at a door or machine, and the card system, has a key of its own that it presents with every question. The key works only from inside the building and only for what it guards.
- **No card numbers, ever.** Cards are typed into the payment company's own fields. The system keeps only a reference.
- **Secure from the first line.** Class registration and payment are open to the internet, so nothing can be added to the server without first stating who may use it and how often.

**Why this order of work.** Access comes early because it is what Wild Apricot does not do at all, and it moves no money. Billing comes last because it is the riskiest thing to move.
