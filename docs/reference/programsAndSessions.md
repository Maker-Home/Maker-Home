# Programs and sessions

How the calendar works: a program and its sessions, the path a registration takes from the calendar to the roster, the nonmember's checkout, the three ways to check in, no-shows, what an instructor is paid, closures, and how a session reaches the hackerspace's other calendars. The rules are the EVT, INS and ONL ids in `requirements/events.md`; this page explains how they fit together and why, and cites them.

## One program, many sessions

Everything on the calendar is a session: one dated sitting of a program (EVT-1). The program is the parent, and it comes in two types, Class or Event, set once. A class is what is taught, so it carries the things teaching needs: instructors, the certification it grants and those it requires, a pay arrangement, a roster type and scope, and whether it asks for reviews. An event is Open Make Night, a meetup, a workday, and carries none of those; an operation that only makes sense for a class refuses an event with one code, `notAClass`.

The split exists so that a fact true of every sitting is typed once: it lives on the program and is read from there, which is the name, the description and the picture, who can come, the pricing levels, how people register, the length and the seats. A session holds only what is its own: its times, the areas it books, its instructors, its note and its links, whether it is private, and its terms for canceling, which it copies from the program when it is made so that a later change of the program moves nobody's deadline (EVT-7). Every answer about a session carries its program's facts in one shape, so a client reads the session and nothing else, and a write of a program's fact on a session is refused in words that say where to set it.

So a change to a program's prices or seats reaches every session still to come at once, and nobody already registered loses a seat or owes more: what a person paid is fixed by their registration's lines (EVT-43, PAY-5). A session that is over keeps copies of what it ran at, so a later edit of the program changes no session gone by.

Where a session is held is an area, the same record that access is controlled to (EVT-25, ACC-29). A session names one area or several, each for the part of the session it is held there, and a double booking is warned of, never refused: the hackerspace sometimes wants two things in one room. A private use of a room is a session too, of an event, shown to the public only as a block that says "Private event" (EVT-26). A recurrence makes a run of sessions by the rule a calendar application uses, and an admin changes this session, this and following, or all of them (EVT-15).

## A registration's path

```
  calendar (EVT-2)
      |
      | Register
      v
  the checks (EVT-12): audience, age, certifications, a block for no-shows
      |
      +-- member, saved card (EVT-3) ------> registration confirmed
      |
      +-- member with another card,          purchase holds the seat (EVT-6)
      |   or a nonmember (EVT-4)  ---------> checkout (PAY-24) --paid--> registration confirmed,
      |                                                                  person put on record,
      |                                                                  confirmation sent (EVT-33)
      +-- full session -----> waiting list (EVT-31) --seat frees--> told, or offered in turn
      |
      +-- at the door -----> walk-in code (EVT-40) --> the person registers on their own phone
      v
  the roster: check-in (EVT-9), completion (EVT-10), attendance submitted
      |
      +--> earnings worked out (INS-4) --> treasurer approves (INS-5) --> payment recorded (INS-6)
      +--> no-shows settled (EVT-21) --> warning, or a block that waits for an admin
      +--> reviews asked (EVT-47)
```

The checks come first and refuse by name (EVT-12). They are the same whoever registers: a member for themselves and their household, an admin for anyone, an integration key, or a person at the door with a walk-in code. What differs is how the seat is paid.

A member with a saved payment method is charged and confirmed in one step (EVT-3). Everyone else goes through a purchase (PAY-24): the seat is held while the purchase is open, what was typed is kept encrypted as the purchase's working state, and nothing of a person is made until the payment succeeds. Then, in one transaction, the buyer and each child are put on record, the registrations are made and the seat is counted. This is why seats are never stored as a number: the seats taken are summed from registrations, held seats and offered seats whenever anyone asks (EVT-6, P6), so a hold that expires needs no job to release it and two buyers for the last seat take turns under the session's lock.

The nonmember's record is their account, of the simplest type (EVT-4). The confirmation carries three separate things because they have three different strengths: a link that manages the registration, which reads and cancels that one registration; a button that proves the email address, which is what lets the registration join a record the address already has; and the pass, a fixed code that checks the person in and, where the session is set to, opens the doors the session names (EVT-33). The link's page shows the person's name only once the address is proven, so a mistyped address learns nothing.

A member's household registers in one go, each seat at its own person's price, one payment for all (EVT-3). Each adult still signs their own agreements, and whoever paid learns nothing of what another adult has signed.

## Check-in, three ways

Attendance is one record whatever takes it (EVT-9). The teacher card on the instructor's phone taps a name or scans the code the attendee shows; a check-in tablet at the door, hardware pointed at the session, lets people scan or type their name themselves and shows no roster, since it is left unattended (HW-11); and the roster page on any computer has a control on each row.

The code an attendee shows is their ticket: a member's rotating badge, or a nonmember's pass. A scan takes those two and nothing else, so an access card checks nobody in, and a badge's code is spent only where the scan checks the person in. Check-ins are counted for the person who takes them in a rate limit class of their own, so whoever shows an instructor enough codes that belong to nobody stops that instructor's scans until the minute ends, and nobody else's (SEC-7).

A person who still has something to sign is checked in the moment they sign, and the ways to sign on the spot, a code the person scans or a link sent to them, are AGR-6. A person who is not on the roster is let in with a walk-in code (EVT-40): the instructor types nothing and takes no money; the person registers and pays on their own phone, and appears on the roster once the seat is paid. The code lifts what the instructor is there to judge, a full session, closed registration, a missing certification, a session for members, and never what the system must still hold, an agreement, a block, a suspension, an age the program does not take.

What an instructor of a session may do, and may not, is the whole of their reach (EVT-11):

| An instructor of a session may | And may not |
|---|---|
| Edit the description and the picture of a class they teach, where what to bring and wear and the materials are written, while they are on the class's list of instructors | Change anything else of the program, or a session's price, number of seats, refund terms or where it is published. Those stay with the events role |
| Write the session's note, which extends the program's description for that one sitting | |
| Move or cancel it while nobody is signed up | Move or cancel it once somebody is signed up. From then on an instructor makes a request, which an admin approves |
| See the roster and send a message to the people registered | See more about an attendee than the session needs: their name, their photo, whether they have arrived, what they still have to sign |
| Check people in, mark a person as late, as having left early or as a no-show, mark who completed, and hand in attendance | |
| Add a walk-in: let a person in at the door, at any time until attendance is handed in, whatever would stop that person registering themselves (EVT-40) | Check in a person whose seat is not paid, put a person on the roster by typing them in, or take money (EVT-40) |
| Add, edit and remove the links of a session they teach | Add to, change or take from the documents of its program |

After the session the instructor marks who completed and submits attendance (EVT-10). That one press grants the class's certification to each completed person, records each instructor's stop time where the session is timed (INS-2), works out the earnings (INS-4), settles the no-shows (EVT-21) and asks for reviews (EVT-47). Submitting is final, so each of those happens once. An instructor who never submits loses the roster a few days after the session ends, and an admin takes it (EVT-11, EVT-24).

## No-shows

A no-show is not a mark anyone makes. It follows from the facts: the session ended, the person did not cancel in time and was not checked in (EVT-21). Because it is worked out, it can be worked out again: a check-in recorded late turns a no-show back into an attendance, and the block it had called for is withdrawn.

The policy is settings, not code: which sessions count, how many days a no-show counts for, and the ladder of consequences. The system acts alone only on the mild end, a warning the person must acknowledge. A block, which stops the person registering for a time, is called for and waits for the board, who sees the person's whole history before approving it (QUE-3). No fee is ever raised: nothing is owed for a no-show, as nothing is ever owed for a seat.

A block is checked at every way to register, with the day it ends. The one place it shows to an outsider is the nonmember's form: typing the address of a blocked person refuses on the page in words that give no reason, and the reason goes to that mailbox alone (EVT-4). That tells a stranger one fact about an address, and the check costs the same whatever is on file, so its timing tells nothing more (SEC-16). An appeal is a request to lift the no-show or its block, decided by the same permission, and moves no money (EVT-22).

## Instructors' time and pay

Who taught is recorded on every session, paid or not, so the hours people give are counted (INS-1). Pay starts from the class's arrangement and can be changed on the session (INS-3): nothing, a set amount, by the hour, by the head, or a share of the fees. The hackerspace pays a flat fee today, so that is where a class starts and nothing is timed; choosing pay by the hour is what puts Start session on the teacher card (INS-2).

Nothing bounds the recorded times to the schedule. That is deliberate: the treasurer reviews every earning before it is owed (INS-5), and that review is the check. When attendance is submitted the session freezes its arrangement and the percents among its instructors, and the earnings are worked from those, so a later change to the class or to who teaches it changes nothing already earned. Earnings are lines that are only ever added (INS-4, P7): a refund made later, or the treasurer's change, is a new line that says what it corrects.

Money is recorded, not moved (INS-6). The treasurer pays by cash, check or transfer outside the system and records a payment against the approved lines of one person, pay and reimbursements alike; a payment recorded by mistake is voided and kept, and its lines are owed again. A person who is owed only a reimbursement may teach nothing, which is why a payment names a person and never an instructor. Instructors see their own lines, times and payments and nobody else's (INS-7), and the treasurer's reports answer what is owed, what each year paid, and what still needs checking (INS-8).

## Getting into a session

People at a session often have no access of their own. The design gives them three ways in, each as strong as it needs to be. The instructor badges on to the room and the tools as anyone with access does (ACC-9). A registered member's own badge is let through the doors and onto the tools the session names, inside its window, by their registration (EVT-36). A nonmember's pass does the same, within limits set on the session (EVT-34): named doors and tools, a window around the session or the part of it held in that area, the registration's address proven, an instructor already let in at an outside door, and the place's own age line and agreements. A pass is a fixed code sent in a message, so it is weaker than the badge, and that is why it is narrow (SEC-36); it follows its registration and stops the moment the registration is canceled or refunded, with nothing to revoke by hand, since the window and the list are read at the moment it is shown (EVT-35).

A session can also keep a door unlocked, or a tool switched on, for a set time, so that nobody is asked anything (EVT-39). The one decider answers whether a place is unlocked at a moment (ACC-1), the hook tells the hardware at the second it begins and ends (HW-7), and one entry of the access record says that it was unlocked, for which session and until when (ACC-13). While it is unlocked who came in is on no record, and whoever sets it is told so.

## Closures

A closure is one action for a storm or a holiday (EVT-27): the period and the reason, every session in it kept, canceled or left to its instructor, then a check. It is announced by an announcement posted with it (MSG-12), which is why declaring one asks the closure's permission and the announcement's. A closure does not change access unless the board says so: the doors are the access decision's business, not the calendar's.

## Publishing to other calendars

The member system is the source (EVT-13). Each session says where it is posted, and publishing pushes it through the chosen session publisher plugins; a change or a cancel updates each listing, and each listing links back to the session's page here. A publisher that fails is retried and then waits for a person, and never blocks the session.

The places are of two types (EVT-38). Where software has a way in, a chat channel through the chat transport and the hackerspace's Google calendar through its own plugin, the system posts; the Google Calendar plugin makes each date of a listing one calendar event, keyed by the post's idempotency key so a repeated post makes no second one, and deletes them all on a cancel. Where there is no way in, social media, the publisher prepares the text, the picture and the link, and the listing waits on a task list for an admin to post by hand and mark as posted (QUE-3). Each place has a default by type of session, and publishing fixes the choice, so a default changed later moves nothing already published.

Beside the listings stand the iCalendar feeds, public, by category, and one per person reached by a secret address that is a credential in its own right (EVT-14, API-23), and the hackerspace's own website shows the calendar from the public operations or a small embed (EVT-16).

