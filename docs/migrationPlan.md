# MakerHome, the Tampa Hackerspace member system: migration plan

**Status: draft, for review.** A high-level plan for moving Tampa Hackerspace off Wild Apricot: the stages in order, what each is for, and how to tell it is done. It is not a runbook and it has no timetable. It adds no requirement and makes no decision: anything it suggests beyond the design is marked "proposed". Where it depends on something not yet settled it says so. Section 8 lists what the design did not answer when this plan was written, and where each of those gaps stands now.

Companion documents: `design.md` (the specification), `workflows.md` and `overview.md`. An id such as MIG-14 is a requirement in `design.md`. W-78 is a workflow in `workflows.md`. "Question 43" is a question in `design.md` section 20. "Gap 5" is a row in section 8.1 of this plan.

## 1. What the migration is

The hackerspace runs its membership on Wild Apricot. A new system, MakerHome, called the member system in these documents, replaces it completely (D5). The migration is everything that has to move, be decided or be switched off for that to happen. Most of it is in Wild Apricot today: the member roll, sign-ins, saved cards and billing, events, mailing lists, members-only pages and the directory. Some of it is kept elsewhere and comes in at the same time: storage fees paid through the Square store, signed release forms on a shared drive, certifications (the record that a person is signed off on a tool), and the PayPal subscriptions that legacy members pay through, with the small legacy program that records their payments (D89).

The migration is done when Wild Apricot is switched off and its subscription canceled with nothing still depending on it: no membership billed by it, no page or link served by it, no tool reading from it, and an archive of what it held that can be read without it.

| Term | Meaning in this plan |
|---|---|
| Import | A run that reads Wild Apricot and brings what changed into the member system. It can be repeated. A dry run reports what it would do and writes nothing (rule 7). |
| Comparison | The report every import run produces, setting the member system against Wild Apricot: counts and totals on both sides, and every record it could not place (MIG-3). |
| Mirror | The member system kept in step with Wild Apricot by an import on a schedule. Wild Apricot is still in charge; the mirror is a copy to test against (MIG-6). |
| Saved card | A member's card as stored at AffiniPay, the payment company, in an account the hackerspace owns. Neither Wild Apricot nor the member system holds the card number. |
| Biller | The one system that charges a membership: Wild Apricot or the member system (MIG-14). |
| Shadow billing | The member system works out each day what it would charge, charges nothing, and is compared with what Wild Apricot really charged (MIG-15). |
| Kept active | A membership the member system bills, left active in Wild Apricot with nothing charged for it there, for as long as its member still uses something in Wild Apricot or the card system at the doors still follows it (MIG-26, MIG-42). |
| Written result | A short note at the end of a stage: what was checked, what was found, what is still open (rule 4). |
| Hook | The member system's announcement that something happened. Notifications and Slack posts are sent because of hooks. |

Roles are the design's (ADM-3): system admin, board member, membership, treasurer, events, instructor, shop steward, communications, front desk. "Board" means the board deciding as a body. The project lead answers the open questions. The developer is whoever builds the member system (question 5).

## 2. The rules the migration runs by

| # | Rule | From the design |
|---|---|---|
| 1 | Every membership has exactly one biller at every moment. The member system refuses to charge a membership that Wild Apricot bills. | MIG-14 |
| 2 | The saved cards are proven usable before anything is built on them. | D26, MIG-10, MIG-12 |
| 3 | Nothing in Wild Apricot is switched off until what replaces it has run beside it on real data and the stage's written result is accepted. | MIG-6, MIG-15, MIG-18, MIG-20 |
| 4 | Every stage ends with a written result that two people accept before the next stage starts: the treasurer and a second board member for a stage that moves money, and two people the board names for the others. | MIG-20 |
| 5 | Wild Apricot's authorization on the AffiniPay account is the last billing arrangement removed: only after AffiniPay has said in writing what revoking it does, and after a full monthly cycle has run clean without it being used. Whatever Wild Apricot still charges for goes through it, class fees included (to confirm). So it stays until events have moved, and it is revoked in stage 8. | MIG-18; gap 33 |
| 6 | A membership can be handed back to Wild Apricot at any point until rule 5 is carried out. | MIG-16; gap 7 |
| 7 | An import is a dry run by default, and no stage starts with a row of its comparison unexplained. | MIG-3, MIG-13 |
| 8 | No card number moves or is asked for. The member system uses only the reference AffiniPay gives for a saved card (a token), and a member who must give a card types it into the payment company's own fields. | PAY-1, PAY-2, D4 |
| 9 | Nobody who opted out is contacted again. Unsubscribes and text consent are in the member system before it sends its first blast. | MSG-11, MSG-9 |
| 10 | Passwords do not come across. Each person claims their record through a link sent to the email address on file, and signs in with an address that is theirs alone. | MIG-4, MEM-20 |
| 11 | What is kept of an identity document is a setting: the record that it was checked, or the image as well. An image never passes through a list, an export, a message or a shared folder. | MEM-18, SEC-35 |
| 12 | The two tests change nothing in Wild Apricot. The saved-card proof reads before it writes, and each of its steps runs only after the one before succeeded. | MIG-10, MIG-21 |
| 13 | Work belongs to a role, never to one person, and nothing about one member is said in a public channel. | P13, SLK-9 |
| 14 | Running a board election is not part of the member system. This plan covers only what the board must arrange before Wild Apricot goes. | D32, section 22 |
| 15 | Billing moves first, then events, then access. | D151, MIG-26 |
| 16 | While events, mailing lists, pages or the directory are still in Wild Apricot, or the card system at the doors still follows it, a member whose billing has moved is kept active there at no charge and loses nothing they use there. Wild Apricot still never bills them (rule 1). How Wild Apricot is made to do this is confirmed first, and tried on the first group before any other is switched. | MIG-26, MIG-42, MIG-14 |
| 17 | Nothing changes at the doors until stage 7. Until then the access cards work through the existing card system exactly as they do today. | D151, section 18 |
| 18 | The member system takes no real payment until its public side, the API included, has been tested by someone independent. | SEC-30, SEC-50 |

## 3. The stages at a glance

The design's phases (section 18) say what is built in what order. The stages here say what moves in what order. The phases are built back to back, and whether the move then goes in these stages or in one cutover is decided when the build is done (D183). This plan stands until then. The last column ties the two together. Membership and billing move first, events follow, and access moves last (rule 15).

| Stage | What it achieves | Depends on | Done when | Phase |
|---|---|---|---|---|
| 1. Checklist and decisions | Everything Wild Apricot and the other systems do today is listed, and each item has a decision and an owner | Nothing; it starts now | Every checklist row is marked and decided, and the questions that stages 2 and 3 wait on are answered | 0 |
| 2. Saved-card proof and account inventory | A known answer to whether the saved cards can be used, and a count of what is really in the Wild Apricot account, which also confirms the fields the import brings, the legacy PayPal fields among them, and reports sales tax | The hackerspace's own AffiniPay credentials, read access to Wild Apricot's data, two or three members who agree to the test. Runs beside stage 1 | The results are written into the design, AffiniPay's written answers are on file, and a path for the cards is chosen | 0 |
| 3. The mirror | The member system holds the same people, memberships and money records as Wild Apricot, and members notice nothing | Stages 1 and 2; phase 1 built. A step that brings in what a later phase builds waits for that phase, since the mirror grows with the phases (D179) | For what phase 1 mirrors (people, households, plans and memberships), scheduled imports end with a clean comparison several runs in a row; no member has been sent anything; the written result names as open each step that waits for a later phase: the invoices and payments of step 3.3, and steps 3.7 to 3.11 | 1 |
| 4. Sign-in and billing | Members claim their records and sign in. Every membership and every storage unit is billed by the member system on the saved cards, legacy members' PayPal payments are recorded by it, and new members join in it. A switched member is kept active in Wild Apricot at no charge | The stage 2 result; stage 3 accepted; the sign-in and billing parts of phase 2 built. The stage 3 steps that waited for phase 2 are finished and accepted before step 4.8 | Every member in good standing has claimed their record or is on a list the membership role is working; no membership has Wild Apricot as its biller; a full monthly cycle has run with expected charges equal to actual ones; no switched member has lost anything they use in Wild Apricot | 2 |
| 5. Events and classes | The calendar, registration, check-in, certifications and no-shows run in the member system, which takes the class fees from here on | Stage 4; phase 3 built | Wild Apricot has no event open for registration; a class of each kind has run from posting to attendance handed in; the certifications brought in are accepted by the shop stewards; outside listings point to the member system; the stage 3 steps still open (3.9, 3.10 and the rest of 3.11) are accepted with this result | 3 |
| 6. Messages, pages, directory and tools | Everything else a member uses in Wild Apricot has moved | Stage 4; the matching parts of phase 2 built. Can start before stage 5 or run beside it | A blast has gone to each mailing list from the member system with no opted-out person contacted; pages and the directory are checked by their audiences; no tool depends on Wild Apricot to sign people in | 2 |
| 7. Doors and devices | The member system decides who may enter and who may use a device. Today's access cards keep working, and the badge works beside them | Stages 4 and 5; phase 4 built | Every door and device answers from the member system; the time doors run side by side (section 5) has passed with every refusal explained | 4 |
| 8. Shutdown | Wild Apricot is gone | Stages 5, 6 and 7 | Wild Apricot's authorization at AffiniPay is revoked and the charges after it succeed; every checklist row is closed with proof; old addresses lead somewhere; the archive has been opened and read; the subscription is canceled | 5 |

## 4. The stages, step by step

Each table lists the steps to cover, the role that owns each, and what it relies on in the design. Gap 31 lists the steps that had no requirement behind them when this plan was written.

### Stage 1. Checklist and decisions

Nothing here needs the member system to exist.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 1.1 | Go through every row of the checklist of what Wild Apricot does (`overview.md` appendix A). Nearly all of it is in use (D52), so confirm for each row what happens to it: replaced, moved elsewhere or dropped. | Board, with each role that uses the function | MIG-1; question 2 |
| 1.2 | Do the same for each of the other systems in use (`overview.md` appendix B). | Board | MIG-9; questions 11, 18, 24, 28, 33, 34 |
| 1.3 | List everything that reads from Wild Apricot or links to it: tools that use its data, links on the public website and the wiki, Meetup listings, calendar subscriptions, printed codes, the two phone apps. | System admin | MIG-8; the checklist's last row |
| 1.4 | Name the role that owns each stage, and the two people who accept each written result. | Board | MIG-20, P13 |
| 1.5 | Decide how a board election is run once Wild Apricot is gone, using the voting roll from the member system, and that shutdown will not fall inside an election. | Board | MEM-17, W-64, section 22.1; question 50 |
| 1.6 | Set out what members and admins are told at each stage, by whom, and which role they ask. | Communications | MIG-31, MIG-19 |
| 1.7 | Answer the open questions each stage waits on (section 7). | Project lead | `design.md` section 20 |

### Stage 2. Saved-card proof and account inventory

The two tests are small and run before any payment work.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 2.1 | Run the saved-card proof: its four steps in order, from listing what is saved on the AffiniPay account to one real charge, refunded, on a member who agreed. | Treasurer, developer, two or three members | MIG-10, W-77; question 46 |
| 2.2 | Find out who starts each renewal today: Wild Apricot, or a schedule held at AffiniPay. This decides what has to be stopped when a member is switched. | Treasurer | Question 43, MIG-14 |
| 2.3 | Get AffiniPay's answers, in writing, to the points the documentation leaves open about the saved cards. | Treasurer | MIG-11 |
| 2.4 | Run the account inventory, reading only: what is in the Wild Apricot account, and what cannot be got out of it at all. | System admin | MIG-21, W-85 |
| 2.5 | Choose the path for the cards from the proof's result, one of the three the design sets out. If members must re-enter their cards, this plan is revised. | Treasurer and a second board member | MIG-12, MIG-20 |
| 2.6 | Write both results into the design and delete the two tests. | Project lead, developer | MIG-10, MIG-21 |
| 2.7 | Legacy PayPal subscribers. The fields that hold each one's PayPal subscription id and PayPal address are named (step 2.9). From the account inventory, confirm them, and check the subscription id against the PayPal payments on record. Read the legacy program that passes PayPal's notifications to Wild Apricot. Count the live subscriptions in the PayPal account and compare them with the field. Write the result into the design with the others. | System admin, treasurer | MIG-33 to MIG-35, W-104 |
| 2.8 | Sales tax. From the account inventory, find whether tax is charged in Wild Apricot today, on which kinds of invoice and at what rates. The treasurer's accountant confirms what should be taxed in the member system. | Treasurer | MIG-40, PAY-72; question 56 |
| 2.9 | The fields the hackerspace keeps on each contact for its other systems (D193, MIG-2). The table below names them. From the account inventory, confirm each name, how many contacts fill it and the shape of its values, and write them into the import's field map. | System admin, project lead | MIG-2, MIG-21 |

The fields of step 2.9, as the project lead named them. Each is to confirm with the account inventory.

| Field in Wild Apricot | What it holds | Where it goes in the member system |
|---|---|---|
| `primary_hidcardno` | The number of the member's access card, as the card system knows it | An access card of the person, when the doors move (stage 7) |
| `primary_memberid` | The member id kept beside the first card. What uses it today is to confirm | To confirm |
| `secondary_hidcardno` | The number of the member's second access card, where they have two (D195) | A second access card of the same person (stage 7) |
| `secondary_memberid` | The member id kept beside the second card | To confirm |
| `meetupid` | The member's id at Meetup | Kept with the person, to match who came to an event that was listed there (stage 5) |
| `slackid` | The id of the member's Slack account | The person's chat account, tied by the import. Matching by email address serves a member with none (step 6.6) |
| `Paypal Email` | The address of the PayPal account a legacy subscriber pays from | Matches a legacy PayPal payment to its member where the subscription id does not (step 2.7) |
| `Paypal Subscription ID` | The id of a legacy subscriber's PayPal subscription | The tie between a PayPal payment and its member (step 2.7) |

Beside those fields, the import reads how Wild Apricot groups members: a membership bundle becomes a household on a family plan, and the bundle's coordinator becomes its payer (D194, MIG-2). The account inventory confirms how the bundle and the coordinator appear on a contact.

### Stage 3. The mirror

The mirror grows with the phases (D179). After phase 1 alone it holds people, households, plans and memberships. A step that brings in any other kind of record says so, and waits for the phase that builds it. The stage is accepted without those steps: its written result names each as open, and stages 4 and 5 say when each is finished and accepted.

Claiming a record is built in phase 2, so nobody claims one during the mirror. The admins who work in the member system meanwhile are each given a first sign-in by hand: an admin checks a photo ID and sets their sign-in address (MEM-21), or the command line tool makes a system admin and prints their one-time link (OPS-31). That is enough, and no invitation feature is built (D178, MIG-4). Each is then given their role (step 3.12).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 3.1 | Make the server fit to hold real personal data before the first real import: the machine in the building, in a locked enclosure with its disk encrypted; the Cloudflare tunnel in place as the only route in from the internet; the two domain names set, one for the website and one for the server's API and sign-in page; encrypted backups with a tested restore, and copies of the keys held off the premises; each outside account the system stands on owned by a role; the first system admin made from the command line, and the website registered there with the key that lets it sign people in (API-17); a written threat review, `threatReview.md`, signed off as MIG-30 says, with every row of its closing table settled. The member system makes the backups and the off-server copy of the audit trail itself. Their destination is a folder, and how that folder is set up decides whether a copy leaves the premises (D180). The folder is set, and a restore is tested with the command line tool, before the import. The steps of the install on the real host are written with the production arrangement, in `production/README.md`: the server runs the system in containers (OPS-19, D196). | System admin | MIG-30, OPS-1, OPS-3, OPS-19, OPS-29 to OPS-32, OPS-34 to OPS-36, AUD-6, API-17, SEC-19, SEC-30, SEC-52, SEC-53; questions 54, 57 |
| 3.2 | Enter the plans as they are today, so every membership has a plan to land on. Only the treasurer's role creates or changes a plan, its price included, so the membership role asks the treasurer for what it needs (D175). | Treasurer | MEM-2, MEM-3, PRM-2, PRM-3, D175; question 8; gap 38 |
| 3.3 | Run the import as a dry run until the comparison is clean, then for real, then on a schedule: people, households, plans, memberships and renewal dates, invoices and payments. A person is matched by their email address, and a record the import cannot place is linked by hand (D189). Invoices and payments wait for phase 2, which builds their records (D179). | System admin | MIG-2, MIG-3, MIG-6, W-71, D179, D189; gap 37 |
| 3.4 | Decide how much history of payments and events comes across. | Board | Question 38; gap 15 |
| 3.5 | Review the likely duplicates the import reports, and merge them. | Membership | MEM-14 |
| 3.6 | Keep the member system silent while it mirrors: nothing is sent or posted because a record was imported. | System admin | MIG-22, MIG-23 |
| 3.7 | Bring across unsubscribes, opt-outs and text consent, and count them against the source. Waits for phase 2, which builds mailing lists and texts (D179). | Communications | MSG-11, MIG-2, MSG-9, D179; questions 34, 35; gaps 12, 13, 37 |
| 3.8 | Storage: record which member holds which tote or pallet and how each is paid for, from the Square store's records and a count on the floor. Charging stays at Square for now. Waits for phase 2, which builds extra services (D179). | Shop stewards, treasurer | MIG-9, SVC-11, SVC-12, D179; question 14; gaps 11, 37 |
| 3.9 | Signed release forms on the shared drive: record each against its person as a waiver signed on paper, with the scan. Waits for the phase that builds waivers (D179). | Membership | MIG-9, AGR-7, W-19, D179; question 30; gap 37 |
| 3.10 | Identity documents: set what the member system keeps of an ID, the record of the check alone or the image as well. Confirm whether any copies exist today, and where. Where the image is kept, any that exist go straight into the protected store. Where the record alone is kept, no copy is brought in. Waits for the phase that builds the record of an ID check and the protected store (D179). | Membership, system admin | MEM-18, SEC-35, D179; gaps 28, 37 |
| 3.11 | Produce the monthly reports the board and the treasurer use from the mirror, and compare them with Wild Apricot's. Waits for the reports: phase 2 builds the money reports and phase 3 the rest (D179). | Treasurer, board | MIG-6, REP-1, D179; question 36; gap 37 |
| 3.12 | Give each admin who works in the member system during the mirror their role, once they have a first sign-in. Each sets up a second factor before the role's powers start. This is done before the first real import (step 3.3) and before any step here that a role other than the system admin carries out. | System admin | ADM-3, PRM-7, SEC-2, MIG-4, MIG-30, W-65, D178; question 52 |

### Stage 4. Sign-in and billing

The first thing members see, and the first money the member system takes. Sign-in comes first in this stage, because a member must be able to sign in to look after their own payment. The first real payment is dues, so the independent security test comes before it (rule 18, step 4.5).

The mirror grows with the phases (D179), and stage 3 is accepted on what phase 1 mirrors. So this stage starts with some of its steps still open. Those that waited for phase 2 are finished and accepted before shadow billing starts (step 4.8): the invoices and payments of step 3.3, the opt-outs and text consent of step 3.7, the storage records of step 3.8, and the money reports of step 3.11. An import among them ends with a clean comparison, and a one-off import is accepted by the people who know the records.

Billing moves before anything else a member uses (rule 15). From a member's switch until stages 5 and 6 are done, that member is billed here and still uses Wild Apricot for the rest: they register for classes there at the member price, read the members-only pages and the directory there, and stay on its mailing lists. Wild Apricot shows their membership as active, charges nothing for it and never bills them (rule 16). They have a sign-in for each system. What Wild Apricot shows and sends a member it no longer bills is to confirm (gap 5). Their access card works exactly as it does today (rule 17).

Joining moves at one point: after shadow billing is clean and before the first group is switched (MIG-26, step 4.11). A person who joins from then on pays here. Orientation and the access card are given as they are today until stages 5 and 7 move them. Meanwhile that person is added in Wild Apricot as a member, unbilled, so that what still reads its roll knows them (MIG-42).

Two steps of stage 6 bear on this stage. The automatic emails about dues are checked before the first group is switched (step 6.3). And until step 6.2 is done, the failed-payment sequence sends no text (PAY-23).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 4.1 | Give admins their roles, where step 3.12 has not already. Each sets up a second factor (a second proof at sign-in: a code from an authenticator app, or a passkey or security key) before the role's powers start. Train them on the person page, the queues and hand-over. | System admin | ADM-3, PRM-7, W-65, SEC-2, MIG-31; question 52 |
| 4.2 | Start sending admin alerts and queue summaries to a private admin channel in Slack. | System admin | SLK-6, QUE-4 |
| 4.3 | Tell members what is coming. Then send each person the link to claim their record, members in good standing first. The link sets up their sign-in and nothing else. Signed in, they confirm their details, sign any agreement not on file and install the portal. | Communications, membership | MIG-4, MEM-20, W-72, MSG-10; gap 18 |
| 4.4 | Help the people the link does not reach: a dead address, an address shared with another person, no reply, or someone not seen for so long that no link was sent. At the door an admin checks a photo ID and gives the person a sign-in at an address of their own. A hand-over covers their other details, not their sign-in. | Membership, front desk | MIG-4, MEM-20, MEM-21, ADM-10, W-76, NTF-6 |
| 4.5 | Have the public side, the API included, tested by someone independent before the first real payment, and set up the first payment provider. No payment provider has yet been run against a real account or a sandbox: before one is switched on, its tests are run in the payment company's sandbox and each point it lists as still to confirm is settled (proposed; `design.md` section 8.2). The threat review is brought up to date and signed off again first (`threatReview.md`). | System admin, treasurer | SEC-30, SEC-50; question 11 |
| 4.6 | Set the billing settings as decided: when members are charged (D78), and the retries, the grace period and when a person steps in (D63). | Board | PAY-6, PAY-23; questions 9, 10, 12 |
| 4.7 | Match every member on automatic renewal to exactly one saved card, and every saved card to a member or mark it unused. Explain everything unmatched. | Treasurer, system admin | MIG-13, MIG-27, W-78 |
| 4.8 | Run shadow billing for at least one full monthly cycle, and explain every difference from what Wild Apricot charged. | Treasurer | MIG-15 |
| 4.9 | Train the membership role and the treasurer on the recovery queue, the payments board, refunds and month end. | System admin | PAY-26, PAY-35, W-17, MIG-31 |
| 4.10 | Confirm how Wild Apricot is made to keep a membership active without charging it, and what it then shows and sends the member. The first group of step 4.13 is the trial: before any other group is switched, each of its members is checked in Wild Apricot for the member price, the members-only pages and their place on each list. Confirm also how a lapse, a departure and a new member are carried into Wild Apricot the same day, since the card system at the doors follows Wild Apricot. | Treasurer, system admin | MIG-26, MIG-42, MIG-14; gap 5 |
| 4.11 | Move joining: from a stated point, new members join in the member system. | Membership | MIG-26, MEM-4, W-2; gap 32 |
| 4.12 | Tell each group before it is switched: what changes, what does not, who to ask. | Communications | MIG-19 |
| 4.13 | Switch in groups: admins, then a small group, then everyone else. One step per membership changes its biller, stops its renewal in Wild Apricot and cancels any schedule at AffiniPay. The membership is left active in Wild Apricot at no charge (rule 16). | Treasurer, system admin | MIG-14, MIG-16, MIG-26, W-78; gap 5 |
| 4.14 | Watch each group's first cycle daily, expected charges against actual. Anyone charged twice or not at all is put right the same day. | Treasurer | MIG-17, PAY-14 |
| 4.15 | A saved card that cannot be taken over: the member is asked for a card by the same sequence as a failed payment, and stays billed by Wild Apricot until they give one. The message leads to their payment page in the portal, where they sign in (proposed and asked, PAY-49). The card they enter becomes their saved card. | Membership | MIG-5, W-73, PAY-9, PAY-23, PAY-49 |
| 4.16 | Tell yearly members ahead of their first renewal here, and ask them to check their card. | Membership | MIG-17, PAY-20; gap 8 |
| 4.17 | Storage: put each member's units on their account, stop the charge at Square, and tell the member how their charge changes. | Treasurer, shop stewards | MIG-28, SVC-3, PAY-33; questions 11, 14 |
| 4.18 | Keep the books whole while two systems charge through one AffiniPay account: month end is reconciled across both. That lasts until Wild Apricot charges for nothing, which is at the earliest when events have moved (stage 5). | Treasurer | PAY-14, PAY-15, W-17; question 16; gap 17 |
| 4.19 | Legacy PayPal subscribers, switched as a group of their own before the last group (step 4.20). Check that each subscription value came across with its member. Run the member system's listener beside the legacy program for the time in section 5, and compare what it would have recorded with what Wild Apricot recorded. Then, in one step, point PayPal's notifications at the member system and turn the legacy program off. Keep the old address answering while any subscription calls it. | Treasurer, system admin | MIG-36 to MIG-39, PAY-54, PAY-55, W-104 |
| 4.20 | The last group: a final import of memberships with a clean comparison, no membership left with Wild Apricot as its biller, then one full cycle watched daily. The import goes on bringing what Wild Apricot is still in charge of (MIG-25). | Board, system admin | MIG-7, MIG-17, MIG-25, W-74 |

### Stage 5. Events and classes

Certifications move with the classes that grant them. Until an event has moved, Wild Apricot takes its fee, and a member billed by the member system gets the member price there because Wild Apricot still shows them as active (rule 16). An event posted in the member system takes its fee here and works out the member price from standing here.

A person who joined in the member system during stage 4 is not an existing member in the sense of step 5.3. If they have had orientation, it comes in with step 5.2, from wherever it is recorded today.

The stage 3 steps still open by now are finished in this stage and accepted with its written result: the signed release forms of step 3.9, the identity documents of step 3.10, and the reports of step 3.11 other than the money reports. Each waited for the phase that builds its records (D179).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 5.1 | Set up certifications and courses. | Events, shop stewards, system admin | CERT-1, W-34 |
| 5.2 | Certifications: bring in who holds what, with the original dates, from wherever it is recorded today, the online course site included. Each shop steward checks the list for their own area. | Shop stewards | MIG-9, CERT-12; questions 24, 38; gap 29 |
| 5.3 | Give existing members what they start with, as decided (D39): members who came across from Wild Apricot in good standing are granted the Tour and Orientation certifications, and a waiver on file counts. A waiver where none is on file, and each member's ID check, are asked for over the following weeks, and nobody paid-up is refused for lacking them. What is kept of the ID is the setting from step 3.10. | Membership | MIG-24, MEM-5, ACC-2, AGR-3, MEM-18; question 30 |
| 5.4 | Enter courses, rooms, prices, the refund policy and the no-show policy as settings. | Events, board | EVT-1, EVT-21, EVT-25; questions 25, 26, 27, 47 |
| 5.5 | Choose the changeover rule. Proposed: an event already open in Wild Apricot finishes there, and every new event is posted in the member system. | Events | MIG-25 |
| 5.6 | Bring across past events, registrations and attendance, and each person's place on the no-show ladder, without the past producing new no-shows, fees or queue items. | Events, board | MIG-2, MIG-9, MIG-23, EVT-21; question 38 |
| 5.7 | Train instructors on the three ways to check in, on setting a tablet up for one event so that it can be left at the door, and on handing in attendance. Wild Apricot's admin app is no longer used at the door. | Events | EVT-9, POR-12, ADM-7, EVT-24, POR-2 |
| 5.8 | Point Meetup listings, the public website's links and calendar subscriptions at the member system. | Events, communications | EVT-13, EVT-14, EVT-16; question 28; gap 22 |
| 5.9 | Tell members, nonmembers with open registrations and instructors where to register and check in from now on. | Communications | MIG-31 |

### Stage 6. Messages, pages, directory and tools

These are the last things a member uses in Wild Apricot. Until each has moved, a member billed by the member system is kept active in Wild Apricot so as not to lose it (rule 16). When this stage and stage 5 are both done, no member uses anything there. A switched member still stays active there until stage 7 moves the doors, since the card system follows Wild Apricot (MIG-42). The parts this stage needs are built in phase 2, so it can start before stage 5 or run beside it.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 6.1 | Mailing lists: set up each list as computed from the roll or subscribed to, take a final import of unsubscribes, then send that list only from the member system. An admin marks the final import by taking the list into the member system's charge, and no blast goes to it from here before that (proposed, MIG-25). | Communications | MSG-3, MSG-5, MSG-11, MIG-25, W-56; question 35; gap 4 |
| 6.2 | Text messages: choose the service, and send no text until each person's consent is on record. | Communications | MSG-9; question 34; gap 12 |
| 6.3 | Automatic emails: check that each one Wild Apricot sends today has a notification in the member system, and review its wording. The ones about dues are checked before the first group is switched in stage 4, and the ones about events before the first event is posted in stage 5. | Communications | NTF-1, MSG-2 |
| 6.4 | Members-only pages and files: move each, set its audience, and have someone in the audience and someone outside it try the link. | Communications | CNT-1, CNT-3, CNT-6, W-82; question 45 |
| 6.5 | Directory: listings come across with each member's choices, anything unclear is not shown, and members are asked to review their listing. | Membership | DIR-1, DIR-5, W-81; question 37 |
| 6.6 | Slack: a member whose Slack account id the import brought is tied to that account already (step 2.9, D193). Each other member's account is found by matching their email address (D149). The members' channel then starts following the roll, adding and removing people automatically (D96). | Communications, system admin | SLK-2, SLK-4, MIG-2, W-60; question 33 |
| 6.7 | Tools that sign people in: confirm that the wiki, the online course site and the hackerspace's Google accounts each sign people in without Wild Apricot. One that depends on it is given a sign-in of its own before shutdown, since signing in to them through the member system is a future feature (D100). Until the course site can report a pass by itself, the certification is granted by hand. That grant waits for phase 3, which builds certifications (stage 5). | System admin | MIG-41, CERT-4, CERT-14; question 24 |
| 6.8 | For each checklist row that is not replaced by launch (board election voting, forums), confirm in writing what takes its place when Wild Apricot stops. The donation page and discount codes are replaced at launch (D52, D91). | Board | MIG-1, PAY-17, PAY-18; questions 15, 50 |
| 6.9 | Tell members where the pages, the directory and their mailing list choices now live, and train the communications role on sending a blast. | Communications, system admin | POR-9, W-56, MIG-31 |

### Stage 7. Doors and devices

The last of the launch features to move (rule 15), and the first thing the member system does that Wild Apricot never did. No money moves. Until this stage the card system decides at the doors as it does today, on each member's status in Wild Apricot, which the member system keeps right (rule 17, MIG-42). From this stage the member system decides, on its own record of standing: by now no membership is billed by Wild Apricot, so nothing at a door waits on the mirror.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 7.1 | Set up devices and areas, and what each device requires. A shop steward sets up what is in their own shop, and a system admin what belongs to no shop. | Shop stewards, system admin | CERT-2, ACC-7, ACC-29, W-34 |
| 7.2 | Access cards: record which cards each member carries, from the numbers the import brought (step 2.9), a second card included where a member has two (D195), so that today's cards keep working beside the badge. | Membership, system admin | ACC-6, ACC-18, MIG-2; questions 18, 21; gap 19 |
| 7.3 | Before any door or device changes over, ask the access decision about every member in good standing and explain every refusal. | System admin | MIG-32, ACC-1, ACC-14 |
| 7.4 | Tell members what changes at the doors and what does not. A member who is signed in can now put the badge on their phone, and today's card goes on working. | Communications, membership | MIG-31, W-25 |
| 7.5 | Doors and devices. First set the list of the building's own network ranges, since a reader's key and the card system's key work from nowhere until it is set, and find the type of card in use, the length of its number and where the card system would keep its key. Then have the existing access card system ask the member system's API about each card, in place of its own database (D49, ACC-21), put a reader into service wherever the badge is to be accepted, and choose for each what happens when the network is down. The caps on unknown codes are set once each door's real traffic is known. | System admin, shop stewards | ACC-7, ACC-8, ACC-11, ACC-21, ACC-24, ACC-25, ACC-29, SEC-60, W-32; questions 18, 19, 20 |

### Stage 8. Shutdown

Wild Apricot's authorization at AffiniPay is revoked here, once Wild Apricot has charged nothing through it for a full monthly cycle (rule 5).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 8.1 | Revoke Wild Apricot's authorization at AffiniPay, once rule 5 is met. | Treasurer and a second board member | MIG-18, MIG-11; gap 33 |
| 8.2 | Close the checklist: every row marked replaced, moved or dropped, each with the written result that shows it. | Board | MIG-1, W-75 |
| 8.3 | Confirm that nothing reads from Wild Apricot any more, item by item from step 1.3. | System admin | MIG-8 |
| 8.4 | Redirect the old web addresses: joining, events, sign-in and members-only pages lead to their new homes. | System admin | MIG-8; gap 22 |
| 8.5 | Take the final export and archive it read-only. Open it once without Wild Apricot to show it can be read. Record where it is, who may open it and for how long. | System admin, board | MIG-8; question 37; gap 23 |
| 8.6 | Confirm the election arrangement from step 1.5 is ready, with a voting roll produced from the member system. | Board | MEM-17, W-64 |
| 8.7 | Tell members and instructors that the old site and its phone apps are gone. | Communications | POR-2, MIG-31 |
| 8.8 | Cancel the subscription, having first confirmed what Wild Apricot does with the account's data afterwards. | Treasurer, board | MIG-8; question 39 |

## 5. What runs side by side, and the way back

A length marked "proposed" is this plan's suggestion and is not in the design.

| What (stage) | Both systems run for | In charge meanwhile | Way back |
|---|---|---|---|
| The checklist and the two tests (1, 2) | The member system holds no real data yet | Wild Apricot | Nothing to undo. Wild Apricot is not changed (rule 12), and the one real charge in the proof is refunded |
| Member roll: people, memberships, dates, payment history (3) | From stage 3 until the last membership is switched in stage 4. The import then goes on for what Wild Apricot is still in charge of, until each of those moves (MIG-25) | Wild Apricot. The mirror is a copy (gap 4) | Stop the scheduled import. Nothing in Wild Apricot has changed |
| Reports (3, 4) | At least one monthly board report produced from both and compared, while Wild Apricot still bills everyone (proposed; MIG-6 gives no length) | Wild Apricot's numbers, until every difference is explained | Keep using Wild Apricot's reports, until the first group is switched. After that they no longer hold all the money |
| Sign-in (4) | From claiming in stage 4 until shutdown. Members have two sign-ins for that time, and need Wild Apricot's until stages 5 and 6 are done | Each system for its own | None needed. Wild Apricot's sign-in is untouched |
| Billing, shadow (4) | At least one full monthly cycle before anyone is switched (MIG-15) | Wild Apricot bills everyone | Nothing to undo. No charge was made |
| Billing, groups (4) | Each group through its first charges before the next begins (MIG-16). For monthly members that is up to one monthly cycle a group | One biller for each membership (MIG-14) | Hand the membership back to Wild Apricot (MIG-16, gap 7) |
| A switched member's membership in Wild Apricot (4 to 7) | From the member's switch until events, lists, pages, the directory and the doors have all moved | The member system, for dues and standing. It keeps the member's status in Wild Apricot matching that standing: active at no charge (MIG-26), and ended the same day on a lapse, a departure or a suspension (MIG-42) | Hand the membership back to Wild Apricot (MIG-16) |
| Billing, after the last group (4 to 8) | One full cycle watched daily after the last group (MIG-17). Then until Wild Apricot has charged nothing through its authorization for a full monthly cycle, which cannot begin while it takes class fees (MIG-18, gap 33) | The member system | Hand back, until the authorization is revoked in step 8.1. After that Wild Apricot can no longer charge, so there is none |
| Yearly members (4 and after) | Up to a full year before each has had a first charge in the member system (MIG-17) | The member system | Ask the member for a new card (W-73). Handing back ends when the authorization is revoked (gap 8) |
| Storage fees (4) | No overlap: each unit changes hands in one step (MIG-28) | Square, until a member's units are on their account | Keep charging at Square |
| Legacy PayPal payments (2, 4) | One monthly cycle, with the listener given the same notifications and nothing it records counting yet (MIG-37) | The legacy program, recording into Wild Apricot | Point PayPal's notifications back at the legacy program, until Wild Apricot is shut down |
| Events (5) | Until the last event opened in Wild Apricot has ended and its attendance is in (proposed) | One system for each event (proposed). Each takes the fees for its own events | Post new events in Wild Apricot again. Registrations already taken in the member system finish there |
| Mailing lists (6) | No overlap for any one list (proposed) | Wild Apricot until a list's final unsubscribe import, then the member system | Send from Wild Apricot again, after carrying new unsubscribes back by hand. To confirm |
| Pages and directory (6) | From the move until shutdown, with Wild Apricot's copy no longer edited (proposed) | The member system, once each audience has checked | Wild Apricot's copy is still there until shutdown |
| Doors, before they move (3 to 6) | Nothing runs beside the card system | The card system, exactly as today (rule 17). It takes standing from Wild Apricot, which the member system keeps right once billing has moved (MIG-42) | Nothing to undo |
| Doors and devices (7) | Until the stage 7 result is accepted. A week is proposed | The member system, on its own record of standing | Return each door to what controlled it before. To confirm when the card system is connected (question 18) |
| Shutdown (8) | Nothing: Wild Apricot is off | The member system | None once the subscription is canceled. The archive is what remains |

## 6. The main risks

The middle column says how far the design itself is sure.

| Risk | Where the design stands | What reduces it |
|---|---|---|
| The saved cards cannot be charged with the hackerspace's own credentials | Unproven. The vendors' documents leave it open (section 16.1) | The proof runs first (MIG-10). If it fails, members re-enter cards through the failed-payment sequence and this plan is revised (MIG-12) |
| A member is charged twice, or not at all, during the switch | Who starts each renewal today is unknown (question 43) | One biller for each membership, shadow billing, small groups first, the first cycle watched daily (MIG-14 to MIG-17) |
| A member billed by the member system loses what they still use in Wild Apricot: the member price on a class, the members-only pages, their place on a list | Covered in principle: they are kept active there at no charge (MIG-26). How Wild Apricot is made to do it is to confirm | Confirmed before the first group and tried on it before any other is switched (step 4.10); a membership can be handed back (MIG-16); it ends when stages 5, 6 and 7 are done |
| Wild Apricot bills, invoices or chases a member it no longer bills, or ends their membership at its old renewal date | To confirm from Wild Apricot's own documentation (gap 5) | One biller for each membership (MIG-14); the trial on the first group (step 4.10); the first cycle watched daily (MIG-17) |
| Wild Apricot's record of who is a member is wrong while it is still used: a person who joined in the member system is not in it, and a switched member who lapsed or left still shows as active | Covered in principle: the member system keeps Wild Apricot's roll in step with its own (MIG-42). Whether Wild Apricot's API allows it is to confirm | Confirmed before the first group is switched (step 4.10); a daily comparison lists every person whose status differs between the two (MIG-3), and each is worked from the "Wild Apricot out of step" queue (QUE-3). It lasts from the first switched group until stage 7 is done |
| The doors answer from the card system's own database after billing has moved, so a member who lapses in the member system may keep getting in, and a new member may not | Covered: the card system follows each member's status in Wild Apricot automatically (section 2.1), and the member system keeps that status right until stage 7 (MIG-42). Whether Wild Apricot's API allows it is to confirm | Confirmed before the first group is switched (step 4.10); the daily comparison of the two rolls (MIG-42) |
| The first real payments the member system takes are dues, the hackerspace's main income | By design (D151). The public side, the API included, is tested by someone independent first (SEC-30, SEC-50) | The test is step 4.5, before joining moves; admins are switched first, then a small group (MIG-16) |
| Revoking Wild Apricot's authorization breaks the saved cards | Unknown. The documents say only that it can be revoked | AffiniPay's written answer first; revoked last, after a clean cycle (MIG-11, MIG-18) |
| Wild Apricot's authorization stays on the AffiniPay account long after billing has moved | It cannot be revoked while Wild Apricot takes class fees through it (MIG-18; to confirm; gap 33) | One biller for each membership (MIG-14); month end reconciled across both systems (step 4.18); the way back stays open for as long (MIG-16) |
| Cards cannot be matched to members | By its documentation Wild Apricot holds no link to the saved card, which the account inventory confirms for this account (MIG-13, MIG-21) | Cards are matched from the payment side, and no switch starts with a row unexplained (MIG-13); gap 9 |
| A legacy PayPal payment is recorded against nobody, or against the wrong member | The field that ties a subscription to its member is named and not yet checked against the account (step 2.9), and some members are matched by email today | The inventory confirms the field and checks it (MIG-33). The email fallback acts only when exactly one person has the payer's address, and a payment that matches nobody, or more than one person, is held for the treasurer's role to assign (PAY-55). Matches made by email are listed in a report (PAY-60) |
| PayPal goes on sending to the legacy program's old address | Not documented whether the address an existing subscription notifies can be changed | The old address keeps answering for as long as any subscription calls it (MIG-38) |
| A yearly member's card fails long after the way back has closed | Accepted. It cannot be proven sooner by a charge | Told ahead and asked to check their card (MIG-17, PAY-20); gap 8 |
| The import announces itself to members: notifications, Slack posts, duplicate listings | An import writes no hook, so nothing follows from it (MIG-22; gap 1) | Step 3.6 keeps the member system silent while it mirrors |
| Someone who opted out gets an email or a text | Where text consent is recorded is unknown (gap 12) | Opt-outs in place before the first blast; one sender for each list; consent asked again where it cannot be shown |
| Members are refused at the door on the first day | Reduced: existing members need nothing new to get in (D39, MIG-24) | The access decision is asked about every member before each door changes over (ACC-14); the building's network list is set before any reader or the card system calls (SEC-60); the old way in stays until the result is accepted |
| Members do not claim their records, or the address on file is dead, shared or no longer theirs | Expected for some. A sign-in address belongs to one person (MEM-20) | A claim link works once and only sets up the sign-in, and none is sent to a person not seen for a long time (MIG-4); a sign-in given at the door after a photo ID check (MEM-21); the Unreachable queue (NTF-6); gap 18 |
| The first large mailings are held back or land in spam | Amazon SES limits and approval are not yet checked (section 21) | Sending health in place before the claim links go out (MSG-10); paced sending (MSG-4) |
| History that rules depend on is incomplete: six months of standing for the voting roll, the no-show ladder, certification dates | Unknown until the account inventory reports (MIG-21) | Question 38 answered early; each import checked by the people who know the records; gaps 14, 15, 29 |
| What outside services allow is assumed: Slack's plan, PayPal charging a saved card, phones that can show the badge. Meetup is known: the group's standard plan gives no API access, so its listing is posted by hand | To confirm (questions 33, 11, 42) | The design has a fallback for each: a prompt to admins, AffiniPay first, the access card |
| The migration rests on a few people | Question 5 is open | Stage owners are roles; each stage ends in a written result another person can pick up; keys and outside accounts are held by roles, never by one person (OPS-30, OPS-32) |
| Doors and checkout stop when one server stops | By design (OPS-10) | The server is in the building, with a battery for short power cuts (D84, OPS-1); outside doors on a cached list; nightly backups and a tested restore, with copies of the keys kept off the premises (OPS-3, OPS-30, OPS-35). Whether a backup is off the premises depends on how its folder is set up (OPS-34) |
| An election falls due after shutdown with no way to run it | Section 22.1 says "by other means" and no more | Decided in stage 1, confirmed in stage 8 (question 50); gap 16 |

## 7. What must be decided or confirmed before each stage

Question numbers are `design.md` section 20. The table lists only what still holds a stage up: an answered question and a closed gap are left out. "The fact under question 34" means the question is answered and section 20 still names a fact to find.

| Before stage | Decide or confirm first |
|---|---|
| 1 | Questions 3, 4, 5 and 39. |
| 2 | Questions 43 and 46. Which role holds the AffiniPay credentials and the read access to Wild Apricot's data is to confirm. |
| 3 | Questions 8, 14, 30, 35, 37, 38, 52 and 57. The facts under questions 34 and 54. |
| 4 | Questions 14, 36, 52, 55 and 56, and the stage 2 result, which answers question 13. The facts under question 11. How Wild Apricot is made to keep a membership active without charging it (MIG-26). Gaps 5, 7 and 17. |
| 5 | Questions 24, 25, 26, 27 and 47. The fact under question 28. Gaps 4 (MIG-25 is still a proposal) and 14. |
| 6 | Questions 35, 37 and 45. The facts under questions 33 and 34. Gap 12. |
| 7 | Question 19. The facts under questions 18 and 42. |
| 8 | Question 37 for the archive, question 39, and question 50 for how elections are run. Gaps 16, 22 and 23, and gap 17 for refunds on Wild Apricot's charges once its authorization is gone. |

## 8. Gaps found while writing this plan

For the project lead. Each gap is something this plan needed and the documents did not say, a step with no requirement behind it, or a place where the documents disagreed. The table in section 8.1 gives each gap in a line and where it stands now. "Closed" means the design has a requirement for it, "Partly" says what is left, and "Open" means it waits on a question. What is still open is given in full.

### 8.1 What has been done about each gap

| # | Where | The gap | Status |
|---|---|---|---|
| 1 | `design.md` MIG-2, MIG-3, MIG-6; INT-7, NTF-1, EVT-13, SLK-5 | Nothing said whether an import run writes hooks, sends notifications, posts to Slack or pushes imported events to Meetup. | Closed: MIG-22, an import is silent. |
| 2 | P6, EVT-21, EVT-24, PAY-29, QUE-3 | No rule said what in imported history predates the member system and is exempt from derived states: no-shows, attendance due, come-back messages. | Closed: MIG-23, history is not acted on. |
| 3 | MEM-5, ACC-2, AGR-3, CERT-12, MEM-18 | Nothing said what existing members start with: the Tour and Orientation certifications, old waiver signatures, the identity check. Without an answer they would have been refused on the first day. | Closed: MIG-24 and D39. Existing members need to have done nothing new on the first day. |
| 4 | MIG-3, MIG-14 | Which system is in charge of each kind of record while both run was settled for billing only. | Closed, as a proposal: MIG-25 names the system in charge of each kind of record. |
| 5 | MIG-14, section 18 | What stopping a renewal in Wild Apricot leaves behind: the member's status there, any automatic emails Wild Apricot then sends, and access to whatever still lives there. Section 18 gave events, lists, pages and the directory no order against billing. | Partly: MIG-26 sets the order: billing first, with a switched member kept active in Wild Apricot at no charge. How Wild Apricot is made to do that, and what it then shows and sends the member, is still to confirm from Wild Apricot's own documentation (step 4.10). |
| 6 | MIG-7 against MIG-16, W-78, W-74 | MIG-7 described cutover as one planned step while MIG-16 switches members in groups, and neither said when the join form moves. | Closed: MIG-7 reworded; MIG-26 says when joining moves. |
| 7 | MIG-16, W-78 | Handing a membership back to Wild Apricot was promised until shutdown, with no workflow. It is unclear whether it still works after the member has entered a new card in the member system, or after a schedule at AffiniPay was canceled. | Partly: MIG-16 now ends handing back when the authorization is revoked, and W-86 describes it. Whether it works after a new card was entered is for the saved-card proof. |
| 8 | MIG-17, MIG-18 | "A full cycle" was not said to be monthly, so the way back could close before any yearly member's card had been charged by the member system. | Closed: MIG-17 and MIG-18. The cycle is monthly, and yearly members' cards are checked by an authorization that is not captured, if the proof shows that works. |
| 9 | MIG-13, MIG-21 | MIG-13 named no way to match cards, and no bar for accepting a match, if Wild Apricot does not show each member's link to their saved card. | Closed: MIG-13. Wild Apricot's documentation says it holds no link to the saved card, so cards are matched from the payment side. |
| 10 | MIG-13 to MIG-17; section 2.1; D3, question 11 | How memberships not renewed through a saved card at AffiniPay change biller was not described: those paid by invoice, cash or check, and any paid through PayPal. | Closed: MIG-27 covers members who pay by invoice, cash or check. Members who pay through a PayPal subscription are `design.md` sections 8.8 and 16.4 (PAY-52 to PAY-60, MIG-33 to MIG-39). |
| 11 | MIG-9, MIG-14, MIG-19, PAY-33 | Storage had one line. Missing: how a Square customer is matched to a member, what stops Square's charge, how units and holders are established, the member's agreement to storage joining the dues charge, and what MIG-19 tells a member whose amount changes. | Closed: MIG-28 for storage; MIG-19 reworded. |
| 12 | MSG-11, MIG-9, section 2.1, `overview.md` appendices A and B | Text consent: the separate text message service was not listed as a source to import from. | Partly: MSG-11 and MIG-9 bring consent from wherever it is kept. Which service sends texts is question 34. Whether consent given to one sending service carries to another is to confirm (MSG-9). |
| 13 | MIG-3 | The comparison measured plans, statuses and money, and not whether events, registrations, mailing lists and opt-outs came across complete. | Closed: MIG-3 now counts events, registrations, list members and opt-outs. |
| 14 | MIG-2, MIG-9, EVT-21, EVT-30 | No-show history (each person's place on the ladder, unpaid fees, what instructors are already owed) was in neither import list. | Partly: MIG-9 brings the no-show tally. Where it is kept today is not yet known, and section 2.1 does not say. |
| 15 | MEM-17, MIG-2, question 38 | The voting roll needs six consecutive months of standing. For the first six months after billing moves, that history is Wild Apricot's. | Partly: MIG-2 asks for the history. Whether past lapses can be rebuilt from what is imported is for the account inventory, and question 38 does not mention it. |
| 16 | Section 22.1; `overview.md` appendix A | Elections after shutdown are "by other means". No decision names the means, and the bylaws have not been read (section 21). Nothing says shutdown must avoid an election. | Open: question 50. |
| 17 | PAY-10, PAY-11, PAY-14, MIG-2, MIG-11 | Refunds and chargebacks on charges Wild Apricot made, arriving after the switch or after shutdown: whether imported payments carry AffiniPay's id for the charge, whether the hackerspace's own credentials can refund such a charge, and how reconciliation reads an account that both systems charge through. | Partly: MIG-11 asks AffiniPay about refunds on Wild Apricot's charges, and MIG-2 brings the payment company's reference where one exists. Reconciling one account that two systems charge through is still to design. |
| 18 | MIG-4, W-72, MSG-10 | Claiming: whether every person on record or only members get the link, and what happens with an address two people share, a dead address, a minor, or a person who never claims. Sending health was needed by then. | Closed: MIG-4, MEM-20, MEM-21 and MSG-10. Minors waited on question 29, which D73 answers. |
| 19 | ACC-6, ACC-15, ACC-18, MIG-9; questions 18, 21 | No requirement imported existing access cards and their holders, and the access card system was neither listed as a source nor planned for in stage 7. | Closed: the importer brings the card numbers kept on each Wild Apricot contact (MIG-2, D193), MIG-9 brings what the card system holds beyond them, and the card system will ask the member system's API about each card (ACC-21, D49). |
| 20 | MIG-6 | Mirror freshness: no requirement said how often the import runs, or what a member who has just paid in Wild Apricot is told at a reader. How Wild Apricot treats a late renewal and how the member system does (question 10) can also disagree. | Closed: MIG-29. |
| 21 | Section 18, MIG-6, OPS-6, SEC-30 | Section 18 against the migration: the mirror and standing needed records that the phases delivered later, event payments began during the mirror, and nothing said which protections must exist before the first import of real personal data. | Closed: section 18 revised; MIG-30 for protecting real data. |
| 22 | MIG-8 | Old web addresses: events and joining move long before shutdown, but redirects were a shutdown step. The membership site's host name can point at one system at a time, and the member system's host name while both run was not stated. | Partly: MIG-8 gives the member system web addresses of its own from the start, one domain name for the website and one for the server. Whether they sit under a registered name of its own is question 57. Whether Wild Apricot can redirect single pages while still in use is to confirm. |
| 23 | MIG-8, SEC-5, question 37 | The final archive: where it is kept, who may open it, for how long, in what form it stays readable, and how a deletion request applies to it. What Wild Apricot does with the account's data after cancellation is to confirm. | Open: question 37. |
| 24 | MIG-20, MIG-16 | MIG-20 read as covering the saved-card stages only, while this plan applies it, and rule 3, to every stage. The second acceptor for a stage without money may need to be another role. Only memberships had a stated way back. | Closed: MIG-20 now covers every stage. The ways back for doors, events and lists are in section 5 of this plan only. |
| 25 | MIG-7, MIG-17, MIG-19 | Members were told about billing only. No requirement covered telling them when sign-in, doors, events or lists change, named the role they ask, or covered training admins, instructors among them, on the screens that replace Wild Apricot's. | Closed: MIG-31. |
| 26 | `overview.md` appendices A and B; PAY-17, PAY-18 | The donation page and discount codes were planned for after launch, so shutdown would have removed them. A recurring donation in Wild Apricot would also appear as an unexplained saved card in MIG-13. | Closed: nearly every Wild Apricot feature is in use (D52), so discount codes, donations and texts are planned for launch. |
| 27 | SSO-2, SSO-3, SLK-2, SLK-4; `overview.md` appendix A | No requirement tied the accounts that already exist in the wiki, the online course site, Google and Slack to people in the member system, beyond Slack's match by email. Section 2.1 does not say how those tools sign people in today. Nothing covered people in a Slack channel who are not on the roll when the channel first follows it. | Closed for now: sign-on for other tools is a future feature (D100), so each tool keeps its own accounts. How each signs people in today is confirmed in step 6.7 (MIG-41). Slack channels are SLK-4. |
| 28 | MIG-2, MIG-9, MEM-18; question 30 | Joining paperwork signed in Wild Apricot's join form was in neither import list. Section 2.1 does not say whether copies of identity documents exist today, or where. | Partly: MIG-2 brings paperwork signatures, and what is kept of an ID is a setting (MEM-18). Where copies of identity documents are today is not yet known. |
| 29 | CERT-6, CERT-11, CERT-12; question 24 | Certifications come across with their original dates, so a validity period set afterwards would have expired old ones on the first day. Instructor certifications had no stated source. | Closed: CERT-12. |
| 30 | Section 18; MIG-1, MIG-21; section 21; W-74, W-75 | Smaller points. Phase 0 did not list the account inventory. "Inventory" named both the checklist of MIG-1 and the count of MIG-21. Section 21 cited no source for Wild Apricot's API and exports. MIG-18 called the authorization "the last thing removed", though W-75 follows it with redirects, the archive and cancellation. | Closed: phase 0 lists the inventory; MIG-1 is "the checklist"; Wild Apricot's API sources are in section 21; MIG-18 reworded. |
| 31 | This plan, section 4 | Steps with no requirement behind them: 1.3 in part, 1.4, 1.5, 1.6, 3.6, the training in 4.1, 4.9, 5.7 and 6.9, then 4.11, 5.5, 5.9, 7.3 and 8.7. Each is covered by a gap above except 1.3, 1.4 and 7.3, which are new. | Partly: steps 1.4 and 7.3 now have requirements (MIG-20, MIG-32). Step 1.3 does not. |
| 32 | MIG-26, MIG-14, MEM-5 | With billing first, Wild Apricot's record of who is a member is still used after it has stopped being kept. MIG-26 covers a member whose billing has moved. It does not cover a person who joins in the member system once joining has moved: they have no membership in Wild Apricot, where the classes at member prices, the members-only pages and the mailing lists still are. It also does not say what is done in Wild Apricot when a switched member lapses, leaves or changes plan, since Wild Apricot goes on showing them active. | Closed: MIG-42. A person who joins after joining has moved is added in Wild Apricot unbilled, and a switched member who lapses, leaves or is suspended is ended there the same day. To confirm: whether Wild Apricot's API allows it, or the membership role does it from a queue. |
| 33 | MIG-18, MIG-16; W-74 | Where the revoking of Wild Apricot's authorization at AffiniPay falls when billing moves before events. Whatever Wild Apricot still charges for, class fees included, would go through the same authorization (to confirm). MIG-18 waits for a full monthly cycle without it being used, which cannot then begin until events have moved, while W-74 reads as if the revocation follows the last group's first cycle. | Closed: MIG-18 now waits until nothing in Wild Apricot takes a payment through the authorization, which is after events have moved, and W-74 says the same. The revocation is step 8.1. |
| 34 | Section 18, section 2.1; question 18 | Until stage 7 the card system decides at the doors as it does today. Section 2.1 says its database is its own, and not how that database learns that a member has joined, lapsed or left. Once billing has moved those facts are the member system's, and Wild Apricot shows every switched member as active. | Closed: the card system follows membership status in Wild Apricot automatically (`design.md` section 2.1), and MIG-42 keeps that status right from stage 4 until the doors move in stage 7. |
| 35 | MIG-6, MIG-29; question 39; R10 | Places where `design.md` still describes access moving before billing: readers and badges going live on standing from the mirror (MIG-6), a member refused at a reader because the mirror is behind (MIG-29), "access first as section 18 proposes" (question 39), and the proposal that access goes live before billing moves (R10). | Closed: MIG-6, MIG-29, question 39 and R10 now follow D151. |
| 36 | MIG-30, OPS-3, OPS-30, AUD-6; step 3.1 | Backups, a tested restore and a copy of the audit trail kept off the server are required before the first import of real people. Nothing said how any of them is made: there was no design for them, no command, and no role that answered for them. | Closed: D156. The member system makes them itself (OPS-3, OPS-34 to OPS-36, AUD-6). Who watches them and who holds the keys is the hackerspace's own operating procedure (D139). |
| 37 | Section 18, MIG-6; steps 3.3 and 3.7 to 3.11 | Stage 3 depends on phase 1 alone, and phase 1 builds people, households, plans and memberships. The stage also brings in invoices and payments, opt-outs and text consent, storage, waivers signed on paper, identity documents and the monthly reports, whose records are built in phases 2 and 3. Stage 4 waits for stage 3 to be accepted, and billing moves in phase 2, so a stage 3 that had to finish every one of those steps could never be accepted before stage 4. | Closed: D179. The mirror grows with the phases (MIG-6). Each of those steps waits for the phase that builds its records, stage 3 is accepted on what phase 1 mirrors, the steps that waited for phase 2 are accepted before step 4.8, and the rest with stage 5's result. |
| 38 | PRM-2, PRM-3; step 3.2 | Step 3.2 had the membership role enter the plans. A plan's price is at the manage level in money, which the starting table of roles gives to the treasurer alone. | Closed: D175. Only the treasurer's role creates or changes a plan (PRM-3), so step 3.2 is the treasurer's. |
