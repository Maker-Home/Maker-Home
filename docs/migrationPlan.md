# MakerHome, the Tampa Hackerspace member system: migration plan

**Status: draft, for review.** A high-level plan for moving Tampa Hackerspace off Wild Apricot: the stages in order, what each is for, and how to tell it is done. It is not a runbook and it has no timetable. It adds no requirement and makes no decision: anything it suggests beyond the design is marked "proposed". Where it depends on something not yet settled it says so. Section 8 lists what the design did not answer when this plan was written, and where each of those gaps stands now.

Companion documents: `design.md` (the specification), `workflows.md` and `overview.md`. An id such as MIG-14 is a requirement in `design.md`. W-78 is a workflow in `workflows.md`. "Question 43" is a question in `design.md` section 20. "Gap 5" is a row in section 8.1 of this plan.

## 1. What the migration is

The hackerspace runs its membership on Wild Apricot. A new system, MakerHome, called the member system in these documents, replaces it completely (D5). The migration is everything that has to move, be decided or be switched off for that to happen. Most of it is in Wild Apricot today: the member roll, sign-ins, saved cards and billing, events, mailing lists, members-only pages, the directory, and certifications (the record that a person is signed off on a tool), which are kept there as member groups. Some of it is kept elsewhere and comes in at the same time: storage fees paid through the Square store, signed release forms on a shared drive, any certification recorded outside Wild Apricot, and the PayPal subscriptions that legacy members pay through, with the small legacy program that keeps those members current in Wild Apricot (`design.md` section 8.8).

The migration is done when Wild Apricot is switched off and its subscription canceled with nothing still depending on it: no membership billed by it, no page or link served by it, no other system reading from it, and an archive of what it held that can be read without it.

| Term | Meaning in this plan |
|---|---|
| Import | A run that reads Wild Apricot and brings what changed into the member system. It can be repeated. A dry run reports what it would do and writes nothing (rule 7). |
| Comparison | The report every import run produces, setting the member system against Wild Apricot: counts and totals on both sides, and every record it could not place (MIG-3). |
| Mirror | The member system kept in step with Wild Apricot by an import on a schedule. Wild Apricot is still in charge; the mirror is a copy to test against (MIG-6). |
| Saved card | A member's card as it is kept for their renewals. Today Wild Apricot holds it and charges it through AffiniPay, a payment company, in an account the hackerspace owns. AffiniPay cannot charge it without Wild Apricot, so it is not taken over (D276). In the member system a member's saved card is the one they give again, at the payment company that takes payments from here on (MIG-5). The member system never holds a card number. |
| Biller | The one system that charges a membership: Wild Apricot or the member system (MIG-14). |
| Shadow billing | The member system works out each day what it would charge, charges nothing, and is compared with what Wild Apricot really charged (MIG-15). |
| Kept active | A membership the member system bills, left active in Wild Apricot with nothing charged for it there, for as long as its member still uses something in Wild Apricot or the card system at the doors still follows it (MIG-26, MIG-42). |
| Written result | A short note at the end of a stage: what was checked, what was found, what is still open (rule 4). |
| Hook | The member system's announcement that something happened. Notifications and Slack posts are sent because of hooks. |

Roles are the design's (ADM-3): system admin, board member, membership, treasurer, events, shop steward, communications, employee. An instructor holds no role and acts through their class (PRM-3). "Board" means the board deciding as a body. The project lead answers the open questions. The developer is whoever builds the member system (question 5).

## 2. The rules the migration runs by

| # | Rule | From the design |
|---|---|---|
| 1 | Every membership has exactly one biller at every moment. The member system refuses to charge a membership that Wild Apricot bills. | MIG-14 |
| 3 | Nothing in Wild Apricot is switched off until what replaces it has run beside it on real data and the stage's written result is accepted. | MIG-6, MIG-15, MIG-18, MIG-20 |
| 4 | Every stage ends with a written result that two people accept before the next stage starts: the treasurer and a second board member for a stage that moves money, and two people the board names for the others. | MIG-20 |
| 5 | Wild Apricot's authorization on the AffiniPay account is the last billing arrangement removed: only after AffiniPay has said in writing whether a charge that Wild Apricot made can still be refunded afterwards, and after a full monthly cycle has run clean without it being used. Whatever Wild Apricot still charges for goes through it, class fees included (to confirm). So it stays until events have moved, and it is revoked in stage 8. | MIG-18; gap 33 |
| 6 | A membership can be handed back to Wild Apricot at any point until rule 5 is carried out. | MIG-16; gap 7 |
| 7 | An import is a dry run by default, and no stage starts with a row of its comparison unexplained. | MIG-3 |
| 8 | No card number moves, and none reaches the member system. Each member who renews by card gives a card once more, typed into the payment company's own fields, and the member system keeps only the reference that the payment company gives for it (a token). Until a member has done so and is switched, Wild Apricot goes on billing them (rule 1). | PAY-1, PAY-2, MIG-5, D4, D276 |
| 9 | Nobody who opted out is contacted again. Unsubscribes and text consent are in the member system before it sends its first broadcast. | MSG-11, MSG-9 |
| 10 | Passwords do not come across. Each person signs in with the email address on their record in Wild Apricot, which is theirs alone, and sets a password by the ordinary "forgot password" link sent to that address. | MIG-4, MEM-20 |
| 11 | No image of an identity document comes into the member system. It keeps the record that an ID was checked, and nothing of the document. | MEM-18 |
| 12 | The account inventory changes nothing in Wild Apricot: it reads only. | MIG-21 |
| 13 | Work belongs to a role, never to one person, and nothing about one member is said in a public channel. | P13, SLK-9 |
| 14 | Running a board election is not part of the member system. This plan covers only what the board must arrange before Wild Apricot goes. | D32, section 22 |
| 15 | Billing moves first, then events, then access. | D151, MIG-26 |
| 16 | While events, mailing lists, pages or the directory are still in Wild Apricot, or the card system at the doors still follows it, a member whose billing has moved is kept active there at no charge and loses nothing they use there. Wild Apricot still never bills them (rule 1). The member system writes this to Wild Apricot itself, in production alone, and a development site never writes there. What is still to confirm of those writes is confirmed first, and they are tried on the first group before any other is switched (step 4.10). | MIG-26, MIG-42, MIG-14 |
| 17 | Nothing changes at the doors until stage 7. Until then the access cards work through the existing card system exactly as they do today. The first slice of access, built ahead of phase 4 for a reader on a bench, changes nothing there. | D151, section 18 |
| 18 | The member system takes no real payment until its public side, the API included, has been tested by someone independent. | SEC-30, SEC-50 |

## 3. The stages at a glance

The design's phases (section 18) say what is built in what order. The stages here say what moves in what order. The phases are built back to back, and whether the move then goes in these stages or in one cutover is decided when the build is done (D183). This plan stands until then. The last column ties the two together. Membership and billing move first, events follow, and access moves last (rule 15).

Two slices are built ahead of their phases: the first slice of events, beside phase 2, and a first slice of access, for the reference reader (`design.md` section 18). A slice is a part of a phase that can be built and used before the rest. Neither changes the order of the move. Events still move in stage 5 and the doors in stage 7, and each stage still waits for the whole of its phase.

| Stage | What it achieves | Depends on | Done when | Phase |
|---|---|---|---|---|
| 1. Checklist and decisions | Everything Wild Apricot and the other systems do today is listed, and each item has a decision and an owner | Nothing; it starts now | Every checklist row is marked and decided, and the questions that stages 2 and 3 wait on are answered | 0 |
| 2. The account inventory, and AffiniPay's answers on refunds | A count of what is really in the Wild Apricot account, which also confirms the fields the import brings, the legacy PayPal fields among them, and reports sales tax. A written answer on whether what Wild Apricot charged can be refunded with the hackerspace's own key | Read access to Wild Apricot's data, and the hackerspace's own AffiniPay account. Runs beside stage 1 | The inventory's result is written into the design, AffiniPay's written answers on refunds are on file, and what the account inventory left open is confirmed (step 2.10) | 0 |
| 3. The mirror | The member system holds the same people, memberships and money records as Wild Apricot, and members notice nothing | Stages 1 and 2; phase 1 built. A step that brings in what a later phase builds waits for that phase, since the mirror grows with the phases (MIG-6) | For what phase 1 mirrors (people, households, plans and memberships), scheduled imports end with a clean comparison several runs in a row; no member has been sent anything; the written result names as open each step that waits for a later phase: the invoices and payments of step 3.3, and steps 3.7 to 3.11 | 1 |
| 4. Sign-in and billing | Members set a password and sign in. Every membership and every storage unit is billed by the member system on a card that each member gives again, legacy members' PayPal payments are recorded by it, and new members join in it. A switched member is kept active in Wild Apricot at no charge | The stage 2 result; stage 3 accepted; the sign-in and billing parts of phase 2 built; the payment company's plugin set up (`design.md` D277, D294). The stage 3 steps that waited for phase 2 are finished and accepted before step 4.8 | Every member in good standing has signed in or is on a list the membership role is working; no membership has Wild Apricot as its biller; a full monthly cycle has run with expected charges equal to actual ones; no switched member has lost anything they use in Wild Apricot | 2 |
| 5. Events and classes | The calendar, registration, check-in, certifications and no-shows run in the member system, which takes the class fees from here on | Stage 4; phase 3 built | Wild Apricot has no event open for registration; a session of each type of program has run from posting to attendance handed in; the certifications brought in are accepted by the shop stewards; outside listings point to the member system; the stage 3 steps still open (3.9, 3.10 and the rest of 3.11) are accepted with this result | 3 |
| 6. Messages, pages, website directory and other services | Everything else a member uses in Wild Apricot has moved | Stage 4; the matching parts of phase 2 built. Can start before stage 5 or run beside it | A broadcast has gone to each mailing list from the member system with no opted-out person contacted; pages and the website directory are checked by their audiences; no other service depends on Wild Apricot to sign people in | 2 |
| 7. Doors and tools | The member system decides who may enter and who may use a tool. Today's access cards keep working, and the badge works beside them | Stages 4 and 5; phase 4 built | Every door and tool answers from the member system; the time doors run side by side (section 5) has passed with every refusal explained | 4 |
| 8. Shutdown | Wild Apricot is gone | Stages 5, 6 and 7 | Wild Apricot's authorization at AffiniPay is revoked and a refund of a charge that Wild Apricot made still goes through; every checklist row is closed with proof; old addresses lead somewhere; the archive has been opened and read; the subscription is canceled | 5 |

## 4. The stages, step by step

Each table lists the steps to cover, the role that owns each, and what it relies on in the design. Gap 31 lists the steps that had no requirement behind them when this plan was written.

### Stage 1. Checklist and decisions

Nothing here needs the member system to exist.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 1.1 | Go through every row of the checklist of what Wild Apricot does (`overview.md` appendix A). Nearly all of it is in use (`design.md` section 2.1), so confirm for each row what happens to it: replaced, moved elsewhere or dropped. What the hackerspace runs today as events, and how its sign-offs and door access are recorded, is in `design.md` section 2.1. What is not yet established about events today is listed in its section 21, to ask the events role and the treasurer. | Board, with each role that uses the function | MIG-1, MIG-21; question 2 |
| 1.2 | Do the same for each of the other systems in use (`overview.md` appendix B). For texts, find which service sends them today, what it sends, where its record of who agreed is kept, and whether it is already a Twilio account that the hackerspace holds. | Board | MIG-9; questions 11, 18, 24, 28, 33, 34 |
| 1.3 | List everything that reads from Wild Apricot or links to it: other systems that use its data, links on the public website and the wiki, calendar subscriptions, printed codes, the two phone apps. | System admin | MIG-8; the checklist's last row |
| 1.4 | Name the role that owns each stage, and the two people who accept each written result. | Board | MIG-20, P13 |
| 1.5 | Decide how a board election is run once Wild Apricot is gone, using the voting roll from the member system, and that shutdown will not fall inside an election. | Board | MEM-17, W-64, section 22.1; question 50 |
| 1.6 | Set out what members and admins are told at each stage, by whom, and which role they ask. | Communications | MIG-31, MIG-19 |
| 1.7 | Answer the open questions each stage waits on (section 7). | Project lead | `design.md` section 20 |

### Stage 2. The account inventory, and AffiniPay's answers on refunds

The account inventory has been run, reading only, and its result is in `design.md` section 16.2 (MIG-21). No card is taken over, so there is no saved-card proof (D276). What is still asked of AffiniPay is about refunds: its plugin is kept to give back what Wild Apricot charged (MIG-11).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 2.2 | Find out who starts each renewal today: Wild Apricot, or a schedule held at AffiniPay. This decides what has to be stopped when a member is switched. Found for one renewal, read on AffiniPay's dashboard: Wild Apricot started it itself, from a card that it holds, with no schedule at AffiniPay behind it. Confirm it for every member, from the account's list of recurring charges. | Treasurer | Question 43, MIG-14 |
| 2.3 | Put the questions of MIG-11, on refunds, to AffiniPay's support, in writing, and keep the answers with the sources: whether a charge that Wild Apricot made can be given back with the account's own key, for how long after the charge, and whether it still can be once Wild Apricot's authorization is revoked. | Treasurer | MIG-11 |
| 2.4 | The account inventory, reading only: what is in the Wild Apricot account, and what cannot be got out of it at all. It has been run, and what it found for this plan is below. | System admin | MIG-21, W-85 |
| 2.6 | Write the inventory's result into the design. It is written. | Project lead, developer | MIG-21 |
| 2.7 | Legacy PayPal subscribers. The fields that hold each one's PayPal subscription id and PayPal address are named, and the account inventory has confirmed them (step 2.9). Wild Apricot holds no payment from the legacy program, so the subscription id cannot be checked against payments there. Count the live subscriptions in the PayPal account and check the field against them: once the import has brought the subscribers, the member system's comparison with what PayPal took names each difference (`design.md` MIG-35), and each is explained. Read the legacy program that receives PayPal's notifications, and find what it writes into Wild Apricot in place of a payment. Write the result into the design with the others. | System admin, treasurer | MIG-33 to MIG-35, W-104 |
| 2.8 | Sales tax. The account inventory found no tax on the invoices it read, which were the newest, and Wild Apricot's API shows no tax settings. The treasurer confirms on Wild Apricot's own tax screen whether any tax is set up. The treasurer's accountant confirms what should be taxed in the member system. | Treasurer | MIG-40, PAY-72; question 56 |
| 2.9 | The fields the hackerspace keeps on each contact for its other systems (MIG-2). The table below names them, and the account inventory found each under its name. Write them into the import's field map: the card numbers as `accessCard` and `secondAccessCard`. A dry run lists every card that cannot be assigned, with the reason and no number, and those are settled before the real run. Where a later run finds a new number in a field, it brings the new card and unassigns as replaced the one it brought from that field before. An emptied field unassigns nothing and is listed, and a card an admin assigned or changed by hand is never touched. | System admin, project lead | MIG-2, MIG-21 |
| 2.10 | Confirm what the account inventory left open, each on the account itself. An admin reads on one paid invoice whether the renewal day is the last paid day or the first unpaid one, and tries on a test contact whether a deleted contact answers as not found by its id, and what a merge leaves behind. The treasurer confirms whether the tender that the account calls a special discount is money received. Whether any tax is set up is step 2.8, and what the legacy program writes is step 2.7. | An admin, treasurer | MIG-21 |

The fields of step 2.9, as the project lead named them. The account inventory found each under its name (MIG-21, MIG-33).

| Field in Wild Apricot | What it holds | Where it goes in the member system |
|---|---|---|
| `primary_hidcardno` | The number of the member's access card, as the card system knows it: a 26-bit card's facility code and card number, written like 123-45678, which the import keeps as 12345678 (ACC-6) | An access card of the person, assigned by the import with the record's link and this field kept on it (MIG-2). It opens doors once they move (stage 7) |
| `primary_memberid` | The member id kept beside the first card. It is all but empty in the account | Not brought (MIG-2) |
| `secondary_hidcardno` | The number of the member's second access card, where they have two (ACC-6) | A second access card of the same person, assigned the same way (MIG-2) |
| `secondary_memberid` | The member id kept beside the second card. It is all but empty in the account | Not brought (MIG-2) |
| `slackid` | The id of the member's Slack account | The person's chat account, linked by the import. Matching by email address serves a member with none (step 6.6) |
| `Paypal Email` | The address of the PayPal account a legacy subscriber pays from | Matches a legacy PayPal payment to its member where the subscription id does not (step 2.7) |
| `Paypal Subscription ID` | The id of a legacy subscriber's PayPal subscription | The tie between a PayPal payment and its member (step 2.7) |

Beside those fields, the import reads how Wild Apricot groups members: a membership bundle becomes a household on a family plan, and the bundle's coordinator becomes its payer (MIG-2). The account inventory counted the bundles and the contacts in them (MIG-21).

The import brings each of these fields but the two member ids (MIG-2). A card that the source names and that cannot be assigned, such as one assigned to another person here, is listed and not assigned.

What stage 2 has found so far is given below, a line each, with the step of this plan that takes it up. The findings themselves are in `design.md`: the account inventory's in section 16.2 (MIG-21), and what is known of how Wild Apricot charges in section 16.1. What the inventory left open is step 2.10.

| Found | Taken up in |
|---|---|
| A contact is a member only while Wild Apricot has their membership switched on. A contact whose membership is switched off keeps a level and a status that say nothing | Step 3.3 |
| Wild Apricot gives the first day a person ever became a member and the day their present term runs to. It gives no first day of the present term and no record of a lapse | Step 3.3; R494 |
| Reading every invoice and payment in full does not fit in one run of the import | Step 3.3 |
| Wild Apricot keeps refunds as documents of their own | Step 3.3; R498 |
| No field holds a date of birth | Step 3.3 |
| Wild Apricot holds no payment from the legacy PayPal program | Steps 2.7 and 4.19; MIG-37 |
| Wild Apricot records on each member whether they renew automatically | Steps 4.13 and 4.21 |
| Certifications and door access are recorded as member groups: a group for each orientation, tool sign-off, door and role | Steps 5.2 and 7.2; gap 39 |
| Consent to email and consent to texts are fields on the contact, and so are directory choices | Steps 3.7 and 6.5 |
| The API gives no web pages and no file library | Step 6.4 |
| The newest invoices carry no tax | Step 2.8 |
| One renewal, read on AffiniPay's dashboard: Wild Apricot started it itself, from a card that it holds, with no schedule behind it, and the charge carries Wild Apricot's id for the member and its invoice number. To confirm for the rest | Steps 2.2 and 4.23 |
| AffiniPay cannot charge the cards that members saved through Wild Apricot without it, so no card is taken over (D276) | Steps 4.15 and 4.21 |
| Wild Apricot gives no payment company's id for a charge, so the import brings none | Step 4.23; gap 17 |

### Stage 3. The mirror

The mirror grows with the phases (MIG-6). After phase 1 alone it holds people, households, plans and memberships. A step that brings in any other type of record says so, and waits for the phase that builds it. The stage is accepted without those steps: its written result names each as open, and stages 4 and 5 say when each is finished and accepted. Events are mirrored with their registrations (MIG-6).

Members are not asked to sign in during the mirror: they are told how in stage 4 (step 4.3). The admins who work in the member system meanwhile are each given a first sign-in by hand: an admin checks a photo ID and sets their sign-in address (MEM-21), or the command line tool makes a system admin and prints their one-time link (OPS-31). That is enough for them, and no invitation is built for giving a first sign-in (OPS-31). Each is then given their role (step 3.12).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 3.1 | Make the server fit to hold real personal data before the first real import: the machine in the building, in a locked enclosure with its disk encrypted; the Cloudflare tunnel in place as the only route in from the internet; the two domain names set, one for the website and one for the server's API and sign-in page; encrypted backups with a tested restore, and copies of the keys held off the premises; each outside account the system stands on owned by a role; the first system admin made from the command line, and the website registered there with the key that lets it sign people in (API-17); a written threat review, `threatReview.md`, signed off as MIG-30 says, with every row of its closing table settled. The member system makes the backups and the off-server copy of the audit trail itself. Their destination is a folder, and how that folder is set up decides whether a copy leaves the premises (OPS-34). The folder is set, and a restore is tested with the command line tool, before the import. The steps of the install on the real host are written with the production arrangement, in `production/README.md`: the server runs the system in containers (OPS-19, D196). | System admin | MIG-30, OPS-1, OPS-3, OPS-19, OPS-29 to OPS-32, OPS-34 to OPS-36, AUD-6, API-17, SEC-19, SEC-30, SEC-52, SEC-53; questions 54, 57 |
| 3.2 | Enter the plans as they are today, so every membership has a plan to land on. Of the starting roles, only the treasurer's creates or changes a plan, its price included (`members.plan.create`, `members.plan.edit`), so the membership role asks the treasurer for what it needs (PRM-3). | Treasurer | MEM-2, MEM-3, PRM-3; question 8; gap 38 |
| 3.3 | Run the import as a dry run until the comparison is clean; its lines show the plan each membership level, the certification each member group and the program each event title would get, with the certification each class would grant, so the system admin marks first in the certification map the groups that stand for no certification and maps by hand those that stand for one already here, the two door-access groups to the one orientation among them; the first real run then makes the rest, which the system admin and the treasurer tidy (MIG-2, CERT-12); then for real, then on the schedule, an incremental run every few minutes and a full run every few days (MIG-6): people, households, plans, memberships and renewal dates, invoices and payments. A person is matched by their email address, and a record the import cannot place is linked by hand (MIG-3). A contact with no email address is linked by hand too, since the account holds no date of birth to match by. Every contact comes as a person, and only a membership that Wild Apricot has switched on comes as a membership. Past terms come from paid membership invoices, and from PayPal's record for a legacy subscriber (R494); refunds come across marked as Wild Apricot's word (R498). Invoices and payments wait for phase 2, which builds their records (MIG-6). Reading them all in full is longer than one run, so the first bring of them takes several runs (MIG-3). A legacy PayPal subscriber comes as any other member, and no payment is claimed for them (MIG-37). | System admin | MIG-2, MIG-3, MIG-6, MIG-21, MIG-37, W-71, R494, R498; gap 37 |
| 3.4 | Decide how much history of payments and events comes across (question 38). | Board | Question 38 |
| 3.5 | Review the likely duplicates the import reports, and merge them. | Membership | MEM-14 |
| 3.6 | Keep the member system silent while it mirrors: nothing is sent or posted because a record was imported. | System admin | MIG-22, MIG-23 |
| 3.7 | Bring across unsubscribes, opt-outs and text consent, and count them against the source. In Wild Apricot, consent to email is in its own fields and consent to texts is a field on the contact (MIG-21). What the service that sends texts today keeps of who agreed is brought from that service, once it is known which service that is (step 1.2). Where consent to texts cannot be shown, it is asked for again before any text is sent. Waits for phase 2, which builds mailing lists and texts (MIG-6). | Communications | MSG-11, MIG-2, MIG-9, MIG-21, MSG-9, MIG-6; questions 34, 35; gaps 12, 13, 37 |
| 3.8 | Storage: record which member holds which tote or pallet and how each is paid for, from the Square store's records and a count on the floor. Charging stays at Square for now. The count is brought in by `mh oneoff bring-recurring-items`, each holding billed by the store and paid through its last day there (MIG-28). | Shop stewards, treasurer | MIG-9, SVC-11, SVC-12, MIG-6; question 14; gaps 11, 37 |
| 3.9 | Signed release forms on the shared drive: record each against its person as a waiver signed on paper; the scan stays on the shared drive and is not uploaded. Waits for the phase that builds waivers (MIG-6). | Membership | MIG-9, AGR-7, W-19, MIG-6; question 30; gap 37 |
| 3.10 | Identity documents: confirm whether any copies exist today, and where. The member system keeps no image of an identity document, so no copy is brought in. | Membership, system admin | MEM-18; gap 28 |
| 3.11 | Produce the monthly reports the board and the treasurer use from the mirror, and compare them with Wild Apricot's. Waits for the reports: phase 2 builds the money reports and phase 3 the rest (MIG-6). | Treasurer, board | MIG-6, REP-1; question 36; gap 37 |
| 3.12 | Give each admin who works in the member system during the mirror their role, once they have a first sign-in. Turn on the Security group's notifications before the first admin is given a sign-in, so each is told of a new device or a changed password. Each sets up a second factor before the admin's powers start. This is done before the first real import (step 3.3) and before any step here that a role other than the system admin carries out. | System admin | ADM-3, PRM-7, SEC-2, MIG-4, MIG-30, W-65, NTF-1; question 52 |
| 3.13 | Name, in the Wild Apricot plugin's field map, the agreement here that each of the account's waiver and agreement fields stands for, under `signatures`, once the agreements are written here. The next run records each member whom the account holds as having signed as having signed it here, on the day they joined, of the version in force that day; a dry run counts them first. A person who signed here already is left as they are. | System admin | MIG-2, AGR-2, MIG-24 |

### Stage 4. Sign-in and billing

The first thing members see, and the first money the member system takes. Sign-in comes first in this stage, because a member must be able to sign in to look after their own payment. The first real payment is dues, so the independent security test comes before it (rule 18, step 4.5).

No card is taken over (D276). Each member who renews by card gives one again, at the payment company that takes payments from here on, and stays billed by Wild Apricot until their membership is switched (steps 4.21 and 4.13). That is PayPal, for now (`design.md` D277, D294). AffiniPay's plugin is kept for one thing, to give back what Wild Apricot charged (steps 4.22 and 4.23). A step added to this stage keeps the next free number and stands in the table where it falls in the order, so steps 4.21 to 4.23 come before step 4.12.

The mirror grows with the phases (MIG-6), and stage 3 is accepted on what phase 1 mirrors. So this stage starts with some of its steps still open. Those that waited for phase 2 are finished and accepted before shadow billing starts (step 4.8): the invoices and payments of step 3.3, the opt-outs and text consent of step 3.7, the storage records of step 3.8, and the money reports of step 3.11. An import among them ends with a clean comparison, and a one-off import is accepted by the people who know the records.

Billing moves before anything else a member uses (rule 15). From a member's switch until stages 5 and 6 are done, that member is billed here and still uses Wild Apricot for the rest: they register for classes there at the member price, read the members-only pages and the directory there, and stay on its mailing lists. Wild Apricot shows their membership as active, charges nothing for it and never bills them (rule 16). They have a sign-in for each system. What Wild Apricot shows and sends a member it no longer bills is to confirm (gap 5). Their access card works exactly as it does today (rule 17).

Joining moves at one point: after shadow billing is clean and before the first group is switched (MIG-26, step 4.11). A person who joins from then on pays here. Orientation and the access card are given as they are today until stages 5 and 7 move them. Meanwhile that person is added in Wild Apricot as a member, unbilled, so that what still reads its roll knows them (MIG-42).

Two steps of stage 6 bear on this stage. The automatic emails about dues are checked before the first group is switched (step 6.3). And until step 6.2 is done, the failed-payment sequence sends no text (PAY-23).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 4.1 | Give admins their roles, where step 3.12 has not already. The notices to a role go as their groups are turned on: the admins' notices about classes, billing and security go as each of those groups is turned on (steps 3.12 and 6.3), and this step turns nothing on itself. Each sets up a second factor (a second proof at sign-in: a code from an authenticator app, or a passkey or security key) before the admin's powers start. Train them on the person page and the task lists. | System admin | ADM-3, PRM-7, W-65, SEC-2, MIG-31, NTF-1; question 52 |
| 4.2 | Start sending admin alerts and task list summaries to a private admin channel in Slack. | System admin | SLK-6, QUE-4 |
| 4.3 | Tell members what is coming, and how to get in. Each signs in with the email address on their record in Wild Apricot, and sets a password by the ordinary "forgot password" link, which is sent to that address. Signed in, they confirm their details, sign any agreement not on file and install the portal. This is built (`design.md` MIG-4, D283). | Communications, membership | MIG-4, MEM-20, W-72, MSG-10; gap 18 |
| 4.4 | Help the people the link does not reach: a dead address, an address shared with another person, no reply, or someone not seen for so long that no link was sent. At the door an admin checks a photo ID and gives the person a sign-in at an address of their own. Signed in, the person brings their other details up to date themselves. | Membership, employee | MIG-4, MEM-20, MEM-21, NTF-6 |
| 4.5 | Have the public side, the API included, tested by someone independent before the first real payment, and set up the plugin of the payment company that takes payments from here on (`design.md` D277, D294). No real payment has been taken through any payment plugin, not at a real account and not in a sandbox. Before one is switched on, its tests are run in the payment company's sandbox and each point it lists as still to confirm is settled (proposed; `design.md` section 8.2). Once it is on, it is given its yes in the payment settings' customer columns, which start empty, so no checkout can be paid until then (`design.md` PAY-4). An independent review has read the money side, and before the first real payment the fixes it asked for that are not built yet are built (proposed; `design.md` PAY-22, and `threatReview.md`). A second independent review has read buying before there is an account, and no real payment is taken until what it found is closed and read again (`threatReview.md` section 22). The threat review is brought up to date and signed off again first (`threatReview.md`). | System admin, treasurer | SEC-30, SEC-50, PAY-4; questions 11, 95 |
| 4.6 | Set the billing settings as decided: when members are charged (PAY-33), and the retries, the grace period and when a person steps in (PAY-23). | Board | PAY-6, PAY-23; questions 9, 10, 12 |
| 4.8 | Run shadow billing for at least one full monthly cycle, and explain every difference from what Wild Apricot charged. It proves amounts and days, and never a card. | Treasurer | MIG-15 |
| 4.22 | Enable AffiniPay's plugin, with the hackerspace's own key, leave it at no in every column of the payment settings, and name it there for Wild Apricot's payments. It takes no payment, and no address of the member system is set at the gateway (proposed; `design.md` INT-9). | System admin, treasurer | INT-15, INT-9, PAY-4, PAY-10, PAY-50, ADM-18 |
| 4.23 | Prove one refund, before a refund through AffiniPay's plugin is trusted and before the first group is switched. Show that the key is the live key of the hackerspace's own merchant, by reading a charge that Wild Apricot made. Then give back part of one past payment, of a payer who agrees, and check that the ledger, the gateway and the payer's statement agree. Wild Apricot gives no id for a charge, so the treasurer gives it with the refund, from AffiniPay's own dashboard (proposed; `design.md` PAY-10). | Treasurer, system admin | MIG-11, PAY-10, W-15; question 97; gap 17 |
| 4.21 | Ask each group for a card, in person (`design.md` PAY-9), once step 4.5 is done and the group has been told (step 4.12): admins, then a small group, then everyone else. Who gives one: the payer of each membership in force that Wild Apricot bills and renews automatically, which the import brings, a household's payer for the household, and a payer whose storage joins their billing. None is needed from a payer who already holds a card here that can be charged, from the members who pay by invoice, cash or check, who are listed as a group of their own, or from legacy PayPal subscribers (step 4.19). Saving a card charges nothing, so it runs beside shadow billing. The list of the move shows who has saved a card (proposed; `design.md` MIG-16). | Membership, treasurer | MIG-2, MIG-5, MIG-16, MIG-27, PAY-9, W-78, W-73 |
| 4.9 | Train the membership role and the treasurer on the recovery list, the payments board, refunds and month end. | System admin | PAY-26, PAY-35, W-17, MIG-31 |
| 4.10 | Set up the writing of Wild Apricot's roll, which the member system does itself in production alone, by three writes and no others: a membership in force, a membership not in force, and a member added (`design.md` MIG-42). A full administrator of the Wild Apricot account authorizes a second server application with full access. Its key is entered on the production site as the second secret of the plugin that imports from Wild Apricot, and the job that writes the roll alone uses it. Try each write on a test contact, and confirm with them: whether Wild Apricot's API takes the renewal day that keeps a membership in force without charging it; which of a contact's fields the card system at the doors follows; whether a member who is added is sent an email, and whether the level's approval applies; and what Wild Apricot then shows and sends a member who is kept active. The first group of step 4.13 is the trial: before any other group is switched, each of its members is checked in Wild Apricot for the member price, the members-only pages and their place on each list. Writing stays off until an admin turns on its one setting, which is read only on a site whose environment is named exactly production. While it is off, each task of the list says what would have been written, and the trial reads those first. A contact that renews automatically at Wild Apricot, or whose way of renewing cannot be read, is never put in force; confirm the values of the renewal field and name the manual ones in the plugin's field map. Until the key is set and writing is on, and for whatever a write could not do, the membership role works the "Out of step with the source" list by hand. | Treasurer, system admin | MIG-26, MIG-42, MIG-14; gaps 5 and 32 |
| 4.11 | Move joining: from a stated point, new members join in the member system. Joining online is built, on the server and on its pages. A member whose membership has lapsed or ended joins again online. A person under 18 joins at the desk, with their guardian on record first (`design.md` MEM-4, MEM-11). | Membership | MIG-26, MEM-4, W-2; gap 32 |
| 4.12 | Tell each group before it is asked for a card, and again before it is switched: that their card cannot be moved and they save it once more, signed in, in the portal, what changes, what does not, the day of the switch, and who to ask. | Communications | MIG-19 |
| 4.13 | Switch in groups: admins, then a small group, then everyone else. An admin switches one membership at a time, with a reauthentication. The member's record is refreshed from Wild Apricot first. The switch is refused while Wild Apricot still renews the membership automatically, so its renewal there is stopped first, through Wild Apricot's API or by hand, which is to confirm. It is refused as well while the payer holds no card here that can be charged, unless the membership renews by invoice, is paid by a legacy subscription, or is one that the admin names with a reason. The record must have been refreshed in the last 15 minutes, with no import running. The step writes the biller and the billing day; a payment company holds no schedule, which is to confirm (question 43). The membership is left active in Wild Apricot at no charge (rule 16). Once the groups run smoothly, an admin may turn on the automatic switch on the production site: each hour it switches every membership that is ready, by the same rule and step, refreshing from Wild Apricot first one not refreshed in the last 15 minutes, and leaves for an admin one that is not ready, needs a reason or was handed back. Built, on the admin's Billing switch page, with the automatic switch off (`design.md` MIG-14, MIG-16). | Treasurer, system admin | MIG-14, MIG-16, MIG-26, MIG-29, W-78; question 43; gap 5 |
| 4.14 | Watch each group's first cycle daily, expected charges against actual. Anyone charged twice or not at all is put right the same day. A payment that Wild Apricot still takes for a switched membership is listed that day and given back through AffiniPay's plugin (proposed; `design.md` MIG-17). | Treasurer | MIG-17, PAY-14 |
| 4.15 | Every member who renews by card gives a card again, once. Each saves it themselves, signed in, on their Billing page, and stays billed by Wild Apricot until they have saved one and are switched. The card they enter becomes their saved card. A member who has saved none is asked again, in person, by the membership role. | Membership | MIG-5, W-73, PAY-9 |
| 4.16 | Yearly members are asked for a card with their group (step 4.21). Tell each ahead of their first renewal here, and tell a member with no saved card ahead of theirs. | Membership | MIG-17, PAY-20; gap 8 |
| 4.17 | Storage: put each member's units in their billing, stop the charge at Square, and tell the member how their charge changes. Each holding is switched with the day Square is paid through now, and is billed here from the day after (MIG-28). Square's charge is stopped at Square. Until then, what Square takes on each storage invoice is read in daily as a sale made elsewhere (PAY-64). | Treasurer, shop stewards | MIG-28, SVC-3, PAY-33; questions 11, 14 |
| 4.18 | Keep the books whole while two payment companies take dues, with one system charging at each: Wild Apricot through the AffiniPay account, and the member system through the payment company chosen. Month end is reconciled across both. The reconciliation reads Square's and PayPal's payouts, the lump each sends to the bank less its fees. AffiniPay's API reports no payouts, so the ledger is compared with its own list of charges and refunds, payment by payment, the payments the import brought from Wild Apricot among them where the setting names AffiniPay as their source (`design.md` PAY-14). That lasts until Wild Apricot charges for nothing, which is at the earliest when events have moved (stage 5). | Treasurer | PAY-14, PAY-15, W-17; question 16; gap 17 |
| 4.19 | Legacy PayPal subscribers, switched as a group of their own before the last group (step 4.20). Check that each subscription value came across with its member. Run the member system's listener beside the legacy program for the time in section 5, and check what it would have recorded. The legacy comparison sets each shadow row beside PayPal's own record of the payments (MIG-37). Then, in one step, point PayPal's notifications at the member system and turn the legacy program off. Keep the old address answering while any subscription calls it. | Treasurer, system admin | MIG-36 to MIG-39, PAY-54, PAY-55, W-104 |
| 4.20 | The last group: a final import of memberships with a clean comparison, no membership left with Wild Apricot as its biller, then one full cycle watched daily. The last group is the members who gave no card. Each is told, and is switched by name, with a reason, and their next renewal is one with no saved card: an invoice, a case and its pay link. The import goes on bringing what Wild Apricot is still in charge of (MIG-25). | Board, system admin | MIG-7, MIG-17, MIG-25, W-74 |

### Stage 5. Events and classes

Certifications move with the classes that grant them. Until an event has moved, Wild Apricot takes its fee, and a member billed by the member system gets the member price there because Wild Apricot still shows them as active (rule 16). A session posted in the member system takes its fee here and works out the member price from status here.

The first slice of events is built beside phase 2, so that the calendar on the landing page shows real sessions (`design.md` section 18). So is a member's registration, and so is the registration of a person who is not a member, on the server and on the session's panel (`design.md` EVT-3, EVT-4). They move nothing: events move in this stage, once the rest of phase 3 is built.

A person who joined in the member system during stage 4 is not an existing member in the sense of step 5.3. If they have had orientation, it comes in with step 5.2, from wherever it is recorded today.

The stage 3 steps still open by now are finished in this stage and accepted with its written result: the signed release forms of step 3.9, and the reports of step 3.11 other than the money reports. Each waited for the phase that builds its records (MIG-6).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 5.1 | Set up certifications and programs. | Events, shop stewards, system admin | CERT-1, W-34 |
| 5.2 | Certifications: bring in who holds what, with the original dates, from wherever it is recorded today, the online learning site included. Wild Apricot records them as member groups, a group for each orientation and tool sign-off, and the import brings the groups once certifications are built. Whether a group carries the day a sign-off was given is to confirm (gap 39). A group that is a role gives nobody a role. Each shop steward checks the list for their own area. | Shop stewards | MIG-2, MIG-9, MIG-21, CERT-12; questions 24, 38; gaps 29, 39 |
| 5.3 | Give existing members what they start with, as decided (MIG-24): members who came across from Wild Apricot in good standing or in grace are granted the Tour and Orientation certifications, by `mh oneoff grant-starting-certifications --tour=<id> --orientation=<id>` once the import has brought them, and a signature on file counts. The grant asks none of what the orientation or the building requires of a new member (`design.md` CERT-15, ACC-30). Each agreement a door at the top asks, those required for entering the building and using tools and those the areas at the top list, that a member has not signed, and the ID check where the areas at the top list it, are asked for over the following weeks, with reminders, once the system admin turns on `importedMembersAskingEnabled`, and nobody paid-up is refused for lacking them: at the doors that is the day step 7.6 sets for the agreements, and no door asks the ID check on any day. Each run of the import also grants what entering requires to each member it places in good standing or in grace (MIG-24). | Membership | MIG-24, MEM-5, ACC-2, ACC-30, AGR-3, MEM-18; question 30 |
| 5.4 | Enter programs, categories, prices, the refund policy and the no-show policy as settings, and the areas that sessions are held in, which a system admin makes. They are the same areas that step 7.1 gives their doors and tools, so a place is entered once (`design.md` EVT-25). What a class requires beforehand is written in its description today and checked by nobody, so a person enters each as a certification that the class requires. | Events, board, system admin | EVT-1, EVT-12, EVT-21, EVT-25, EVT-29, ACC-29, MIG-6; questions 25, 26, 27, 47 |
| 5.5 | Choose the changeover rule. Proposed: an event already open in Wild Apricot is brought across as a live session, which takes registrations and payment here too until it ends, its registrations from Wild Apricot holding their seats (MIG-6), and every new session is posted in the member system. | Events | MIG-6, MIG-25 |
| 5.6 | Bring across past events, registrations and attendance, without the past producing new no-shows, warnings, blocks or tasks. No-show history stays in Wild Apricot, and every person starts the ladder clean: a no-show is a registration of a session whose attendance was handed in here (EVT-21), and Wild Apricot's groups that count no-shows stand for nothing (section 9.3). An event comes in as a session of the program whose name its whole title matches, compared without regard to case, spacing or punctuation, where exactly one program in use matches; any other makes a program of its own, of type Class or Event as its marks say (section 9.4), and every run lists it. A matched session takes its program's description, picture, prices and seats. The run lists each price or seat limit where Wild Apricot's differs from a class's, and an Event program the import made follows Wild Apricot's title, description, who can come, prices, seats and categories until one of them is changed here (MIG-6). Its hosts on a class's list are named its instructors, and a session of a class with none of them waits for a later run; a session of an event names its hosts from the whole roll. A session changed or canceled here is left alone by later runs, and counted. The import brings events as sessions of classes and of events, with their hosts and their registrations, which the Wild Apricot plugin reads, and only reads; an event whose registrations Wild Apricot does not give whole in a run waits for the next (MIG-6). A registration comes in as a real one, given at no charge since it is paid or owed in Wild Apricot, and a session that had ended before it was brought is passed over for attendance, so a registration in it is never a no-show and never a certification on its way (MIG-23, CERT-5). How a host's ticket, a seat limit and a tag are brought is MIG-6. `mh oneoff publish-registered-sessions` publishes once each class brought as a draft before the import published a class that holds registrations. | Events, board | MIG-2, MIG-6, MIG-9, MIG-23, EVT-21; question 38 |
| 5.7 | Train instructors on the three ways to check in, on pointing a check-in tablet at their own session so that it can be left at the door, and on handing in attendance. Each check-in tablet is set never to sleep while it is in use (HW-11). Wild Apricot's admin app is no longer used at the door. | Events | EVT-9, POR-12, ADM-7, HW-11, EVT-24, POR-2 |
| 5.8 | Point the public website's links and calendar subscriptions at the member system. | Events, communications | EVT-13, EVT-14, EVT-16; question 28; gap 22 |
| 5.9 | Tell members, nonmembers with open registrations and instructors where to register and check in from now on. | Communications | MIG-31 |

### Stage 6. Messages, pages, website directory and other services

These are the last things a member uses in Wild Apricot. Until each has moved, a member billed by the member system is kept active in Wild Apricot so as not to lose it (rule 16). When this stage and stage 5 are both done, no member uses anything there. A switched member still stays active there until stage 7 moves the doors, since the card system follows Wild Apricot (MIG-42). The parts this stage needs are built in phase 2, so it can start before stage 5 or run beside it.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 6.1 | Mailing lists: set up each list as computed from the roll or subscribed to, take a final import of unsubscribes, then send that list only from the member system. An admin marks the final import by taking the list into the member system's charge, and no broadcast goes to it from here before that (proposed, MIG-25). | Communications | MSG-3, MSG-5, MSG-11, MIG-25, W-56; question 35; gap 4 |
| 6.2 | Text messages. Texts leave through a plugin, and Twilio is the first (MSG-9). Open the account at the text service, owned by a role, or take up the one the hackerspace holds if texts are sent through Twilio today (proposed; step 1.2). Register the sender with the carriers there, before the first text. What that registration asks of the hackerspace, and how long its review takes, is to confirm. Then switch the plugin on. Send no text until the person's number is confirmed and their consent is on record. A number that the import brought together with a consent counts as confirmed (proposed, MSG-11). Any other number is confirmed by a code texted to it, which is built on the server and has no screen yet (MSG-9). | Communications, system admin | MSG-1, MSG-9, MSG-11, OPS-32; questions 34, 80; gap 12 |
| 6.3 | Automatic emails: check that each one Wild Apricot sends today has a notification in the member system, and review its wording. The ones about dues are checked before the first group is switched in stage 4, and the ones about sessions before the first session is posted in stage 5. Each notification is off until an admin turns it on, by itself or with every notification of its group from the catalogue page: the Membership and account group's notifications are turned on before the first group of members is switched, the Billing group's before the first membership's billing is switched to the member system (step 4.13), and the Classes and events group's and the Teaching group's before the first session is posted. A post to a chat channel is in no group and is turned on by itself. | Communications | NTF-1, MSG-2 |
| 6.4 | Members-only pages and files: move each by hand, since Wild Apricot's API gives neither its pages nor its file library. Make each a document and set its audience, and have someone in the audience and someone outside it try the link. | Communications | CNT-1, CNT-3, CNT-6, MIG-21, W-82; question 45 |
| 6.5 | Website directory: listings come across with each member's choices, anything unclear is not shown, and members are asked to review their listing. A member under 18, or one whose date of birth is not on record, is not in the website directory, so a member whose date of birth the import did not bring gives it before they can be listed. The website directory's pages are out of the reference frontend for now, and come back later in a form the project lead decides (`design.md` section 7.3): until it is, no member has a page to review a listing on. | Membership | DIR-1, DIR-5, MIG-21, W-81; questions 37 and 101 |
| 6.6 | Slack: a member whose Slack account id the import brought is linked to that account already (step 2.9, MIG-2). Each other member's account is found by matching their email address (SLK-2). The members' channel then becomes a directory sync, adding and removing people automatically (SLK-4). | Communications, system admin | SLK-2, SLK-4, MIG-2, W-60; question 33 |
| 6.7 | Other services that sign people in: confirm that the wiki, the online learning site and the hackerspace's Google accounts each sign people in without Wild Apricot. One that depends on it is given a sign-in of its own before shutdown, since signing in to them through the member system is a future feature (D100). Until the online learning site can report a pass by itself, the certification is granted by hand. That grant waits for phase 3, which builds certifications (stage 5). | System admin | MIG-41, CERT-4, CERT-14; question 24 |
| 6.8 | For each checklist row that is not replaced by launch (board election voting, forums), confirm in writing what takes its place when Wild Apricot stops. The donation page and discount codes are replaced at launch (`design.md` section 2.1, PAY-18). | Board | MIG-1, PAY-17, PAY-18; questions 15, 50 |
| 6.9 | Tell members where the pages, the website directory and their mailing list choices now live, and train the communications role on sending a broadcast. | Communications, system admin | POR-9, W-56, MIG-31 |

### Stage 7. Doors and tools

The last of the launch features to move (rule 15), and the first thing the member system does that Wild Apricot never did. No money moves. Until this stage the card system decides at the doors as it does today, on each member's status in Wild Apricot, which the member system keeps right (rule 17, MIG-42). From this stage the member system decides, on its own record of status: by now no membership is billed by Wild Apricot, so nothing at a door waits on the mirror.

A first slice of access is built ahead of phase 4, so that the reference reader on a bench asks the real server (`design.md` section 18). It changes nothing at the hackerspace's doors (rule 17), and every step below still waits for phase 4.

| Step | What | Owner | Relies on |
|---|---|---|---|
| 7.1 | Set up the areas, then the tools, and attach to each the certifications it asks. The building has the orientation attached and marks it as required (`design.md` CERT-2). The area at the top lists the ID check (ACC-30), and the liability waiver is ticked, on its own page, as required for membership, for classes and events and for entering the building and using tools (AGR-4). From then on every door and tool asks the waiver, and so does every session, at registration and check-in, but a session of an event whose program's `agreementsAsked` is off, no reader asks the ID check, and the orientation is granted to no new member without both. A shop that needs a document of its own lists it on the shop. The areas that sessions are held in were entered in step 5.4. A system admin makes the building and each area at the top, and gives each shop steward a role limited to their area. A shop steward then sets up what is inside their own area, and a system admin what is in no area. | Shop stewards, system admin | CERT-2, ACC-7, ACC-29, ACC-30, AGR-4, W-32, W-34 |
| 7.2 | Access cards: record which cards each member carries, from the numbers the import brought (step 2.9), each in the one form of ACC-6, a second card included where a member has two (ACC-6), so that today's cards keep working beside the badge. Door access is recorded today as member groups in Wild Apricot, a group for each door. What a door's group becomes in the member system is to confirm (gap 39). | Membership, system admin | ACC-6, ACC-18, MIG-2, MIG-21; questions 18, 21; gaps 19, 39 |
| 7.3 | Before any door or tool changes over, ask the access decision about every member in good standing and explain every refusal. | System admin | MIG-32, ACC-1, ACC-14 |
| 7.4 | Tell members what changes at the doors and what does not. A member who is signed in can now put the badge on their phone, and today's card goes on working. | Communications, membership | MIG-31, W-25 |
| 7.5 | Doors and tools. First set the list of the building's network ranges, since hardware is set up only once it is set and a key that names it works from nowhere until then. The readers in place at the doors are kept. Each is added as a legacy reader, located at its door's area. A system admin sets `legacyHardwareServerAddress`, the address at which legacy hardware reaches this server over plain HTTP, and turns on plain HTTP for legacy hardware, which is taken once a legacy reader is added. Each reader is then switched on and, within its first hour, set up with Set up and Send, which makes its key and sends it to the reader's address with the server's address and the reader's settings (HW-4, HW-17). From then each asks the member system's access check about every card (ACC-21). Plain HTTP is not secure and is known not to be: it is as the doors are today, and it ends when the readers are replaced (SEC-68). Add a reader as hardware and set it up wherever the badge is to be accepted: Set up on the Hardware page, pressed by a person who holds the permission to manage keys, makes its key and shows it once, as text and as a QR code that carries the server's address, which the reader scans. A check-in tablet is set up the same way, its key scanned or pasted on the frontend's set-up page. A reader that cannot reach the server refuses (ACC-11). | System admin, shop stewards | ACC-7, ACC-8, ACC-11, ACC-21, ACC-24, ACC-29, API-22, HW-2, HW-4, HW-17, SEC-7, SEC-60, SEC-65, SEC-68, W-32; questions 18, 19, 20 |
| 7.6 | Before step 7.3, so that the access decision is asked as it will answer at the doors. First see that the liability waiver is ticked as required for entering the building and using tools (step 7.1), since where no agreement is so ticked and no area lists one the doors ask for none. Prove it before any door changes over: ask the access decision about a member who has not signed the waiver, at a door and at hardware placed in no area, and read the refusal `agreementMissing` (ACC-14). Then set the day from which imported members are asked, at a door or a tool, for the agreements a place requires, the setting `importedMembersAgreementsAskedFrom`, some weeks after the changeover, so that the reminders of step 5.3 go out first. While that setting is empty they are asked of everyone. Until that day an imported member in good standing gets in unsigned, and each such entry is marked on its record as not asked. One day covers every agreement, and the ID check needs none, since no door asks it. | System admin, membership | MIG-24, ACC-2, ACC-14, ACC-30, AGR-4 |
| 7.7 | Before the first reader is set up in step 7.5: make the reader type's signing key on the server with `mh hardware make-release-key --type=reader`, and install the public half it prints on each reader as `release.pub` when it is set up, so that a reader takes an update from the server only when the server signed it (HW-15). A reader set up without it takes no update until someone installs it there by hand. | System admin | HW-15, ACC-23, W-133 |
| 7.10 | Once the server sends hooks to hardware (HW-7): see that the building's network lets the server reach each reader at the port it takes hooks at, 8437 unless its settings say otherwise, and that the list of the building's network ranges holds the readers' addresses, since the server sends a hook nowhere else (SEC-65). A reader that the server cannot reach still works: a change reaches it at its heartbeat, within a minute. | System admin | HW-7, SEC-65, SEC-60 |

### Stage 8. Shutdown

Wild Apricot's authorization at AffiniPay is revoked here, once Wild Apricot has charged nothing through it for a full monthly cycle (rule 5).

| Step | What | Owner | Relies on |
|---|---|---|---|
| 8.1 | Revoke Wild Apricot's authorization at AffiniPay, once rule 5 is met. Then show that a charge that Wild Apricot made can still be given back. How long the AffiniPay account is kept after that is question 96. | Treasurer and a second board member | MIG-18, MIG-11; question 96; gap 33 |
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
| The checklist and the account inventory (1, 2) | The member system holds no real data yet | Wild Apricot | Nothing to undo. Wild Apricot is not changed (rule 12) |
| Member roll: people, memberships, dates, payment history (3) | From stage 3 until the last membership is switched in stage 4. The import then goes on for what Wild Apricot is still in charge of, until each of those moves (MIG-25) | Wild Apricot. The mirror is a copy (gap 4) | Stop the scheduled import. Nothing in Wild Apricot has changed |
| Reports (3, 4) | At least one monthly board report produced from both and compared, while Wild Apricot still bills everyone (proposed; MIG-6 gives no length) | Wild Apricot's numbers, until every difference is explained | Keep using Wild Apricot's reports, until the first group is switched. After that they no longer hold all the money |
| Sign-in (4) | From stage 4, when members first sign in here, until shutdown. Members have two sign-ins for that time, and need Wild Apricot's until stages 5 and 6 are done | Each system for its own | None needed. Wild Apricot's sign-in is untouched |
| Billing, shadow (4) | At least one full monthly cycle before anyone is switched (MIG-15) | Wild Apricot bills everyone | Nothing to undo. No charge was made |
| Asking for a card (4) | From the day a group is asked until each of its members is switched (MIG-5) | Wild Apricot bills each member until their switch | Nothing to undo. Asking charges nothing, and a card that was saved is not charged for dues before the switch |
| Billing, groups (4) | Each group through its first charges before the next begins (MIG-16). For monthly members that is up to one monthly cycle a group | One biller for each membership (MIG-14) | Hand the membership back to Wild Apricot (MIG-16, gap 7). Whether Wild Apricot still holds the member's card once its renewal there is stopped is to confirm |
| A switched member's membership in Wild Apricot (4 to 7) | From the member's switch until events, lists, pages, the directory and the doors have all moved | The member system, for dues and status. It keeps the member's status in Wild Apricot matching that status: active at no charge (MIG-26), and ended the same day on a lapse, a departure or a suspension (MIG-42) | Hand the membership back to Wild Apricot (MIG-16) |
| Billing, after the last group (4 to 8) | One full cycle watched daily after the last group (MIG-17). Then until Wild Apricot has charged nothing through its authorization for a full monthly cycle, which cannot begin while it takes class fees (MIG-18, gap 33) | The member system | Hand back, until the authorization is revoked in step 8.1. After that Wild Apricot can no longer charge, so there is none |
| Yearly members (4 and after) | Up to a full year before each has had a first charge in the member system (MIG-17) | The member system | A card that fails at its first charge is recovered as any failed payment is (W-6). Handing back ends when the authorization is revoked (gap 8) |
| Storage fees (4) | No overlap: each unit changes hands in one step (MIG-28) | Square, until a member's units are in their billing | Keep charging at Square |
| Legacy PayPal payments (2, 4) | One monthly cycle, with the listener given the same notifications and nothing it records counting yet (MIG-37). It is checked against PayPal's own record of the payments, through the legacy comparison | The legacy program, which keeps each member current in Wild Apricot and records no payment there. The mirror sees only a last paid day move | Point PayPal's notifications back at the legacy program, until Wild Apricot is shut down |
| Events (5) | Until the last event opened in Wild Apricot has ended and its attendance is in (proposed) | An event opened in Wild Apricot takes registrations in both until it ends, each system the fees of its own registrations; a new session is the member system's alone (proposed) | Post new events in Wild Apricot again. Registrations already taken in the member system finish there |
| Mailing lists (6) | No overlap for any one list (proposed) | Wild Apricot until a list's final unsubscribe import, then the member system | Send from Wild Apricot again, after carrying new unsubscribes back by hand. To confirm |
| Pages and website directory (6) | From the move until shutdown, with Wild Apricot's copy no longer edited (proposed) | The member system, once each audience has checked | Wild Apricot's copy is still there until shutdown |
| Doors, before they move (3 to 6) | Nothing runs beside the card system | The card system, exactly as today (rule 17). It takes status from Wild Apricot, which the member system keeps right once billing has moved (MIG-42) | Nothing to undo |
| Doors and tools (7) | Until the stage 7 result is accepted. A week is proposed | The member system, on its own record of status | Return each door to what controlled it before: its reader asks the card system again. |
| Shutdown (8) | Nothing: Wild Apricot is off | The member system | None once the subscription is canceled. The archive is what remains |

## 6. The main risks

The middle column says how far the design itself is sure.

| Risk | Where the design stands | What reduces it |
|---|---|---|
| Members do not give a card | Expected for some. No card is taken over (D276), so each member who renews by card is asked for one, once. Until a member gives one, Wild Apricot goes on charging the card that it holds | The membership role asks again, in person (step 4.15). The list of the move shows who has given none (step 4.21). Such a member is switched last, by name, and their next renewal opens a case with its grace period (step 4.20, PAY-23) |
| A member is charged twice, or not at all, during the switch | Found for one renewal: Wild Apricot starts it itself, with no schedule at AffiniPay behind it. To confirm for every member (question 43) | One biller for each membership, shadow billing, small groups first, the first cycle watched daily (MIG-14 to MIG-17). The switch is refused while Wild Apricot still renews the membership, and a payment that Wild Apricot still takes afterwards is given back (steps 4.13 and 4.14) |
| A member billed by the member system loses what they still use in Wild Apricot: the member price on a class, the members-only pages, their place on a list | Covered: they are kept active there at no charge, by a write that the member system makes itself in production (MIG-26, MIG-42). Whether Wild Apricot's API takes the renewal day that the write moves ahead is to confirm | Confirmed before the first group and tried on it before any other is switched (step 4.10); a membership can be handed back (MIG-16); it ends when stages 5, 6 and 7 are done |
| Wild Apricot bills, invoices or chases a member it no longer bills, or ends their membership at its old renewal date | The write that keeps a member in force asks Wild Apricot for no invoice, and moves the renewal day ahead, since a level's overdue setting there lapses or suspends a member whose day passes (MIG-42). Whether the API takes the renewal day, and what Wild Apricot then shows and sends the member, are to confirm (gap 5) | One biller for each membership (MIG-14); the trial on the first group (step 4.10); the first cycle watched daily (MIG-17) |
| Wild Apricot's record of who is a member is wrong while it is still used: a person who joined in the member system is not in it, and a switched member who lapsed or left still shows as active | Covered: in production the member system writes Wild Apricot's roll itself, every hour, by three writes and no others: in force, not in force, and a member added (MIG-42). Whether an added member is sent an email, and whether the level's approval applies, are to confirm | Confirmed and tried on a test contact before the first group is switched (step 4.10); a daily comparison lists every person whose status differs between the two (MIG-3), and what a write could not do is worked by hand from the "Out of step with the source" list (QUE-3). It lasts from the first switched group until stage 7 is done |
| The doors answer from the card system's own database after billing has moved, so a member who lapses in the member system may keep getting in, and a new member may not | Covered: the card system follows each member's status in Wild Apricot automatically (section 2.1), and the member system keeps that status right until stage 7, by its own writes (MIG-42). Which of a contact's fields the card system follows is to confirm | Confirmed before the first group is switched (step 4.10); the daily comparison of the two rolls (MIG-42) |
| The first real payments the member system takes are dues, the hackerspace's main income | By design (D151). The public side, the API included, is tested by someone independent first (SEC-30, SEC-50) | The test is step 4.5, before joining moves; admins are switched first, then a small group (MIG-16) |
| Revoking Wild Apricot's authorization ends the refunding of what Wild Apricot charged | Unknown. The documents say only that it can be revoked | AffiniPay's written answer first; revoked last, after a clean cycle (MIG-11, MIG-18). How long the account is kept after that is question 96 |
| A payment that Wild Apricot took cannot be refunded from the member system | Open. Wild Apricot gives no id for a charge, and whether the hackerspace's own key gives back a charge that Wild Apricot made is to confirm (MIG-11) | AffiniPay's written answers and one proven refund first (steps 2.3 and 4.23). Until then such a payment is given back on AffiniPay's own dashboard, as it is today |
| The payment company's plugin has taken no real payment when billing is ready to move | The payment settings offer PayPal at checkout, for now (`design.md` D277, D294, PAY-4). The plugins for Square and PayPal are written, and neither has taken a payment | Step 4.5, where the plugin is run in the company's test account before it is switched on |
| Wild Apricot's authorization stays on the AffiniPay account long after billing has moved | It cannot be revoked while Wild Apricot takes class fees through it (MIG-18; to confirm; gap 33) | One biller for each membership (MIG-14); month end reconciled across both systems (step 4.18); the way back stays open for as long (MIG-16) |
| A legacy PayPal payment is recorded against nobody, or against the wrong member | The field that ties a subscription to its member is named, and the account inventory confirmed it (MIG-33). It cannot be checked against payments in Wild Apricot, which holds none from the legacy program, and some members are matched by email today | The field is checked against the live subscriptions at PayPal (MIG-35). The email fallback acts only when exactly one person has the payer's address, and a payment that matches nobody, or more than one person, is held for the treasurer's role to assign (PAY-55). The audit trail says which matches were made by email (PAY-55) |
| The listener records a legacy PayPal payment wrongly, and nothing shows it before the switch | Wild Apricot holds no record of those payments to set the listener beside, so the legacy comparison sets each shadow row beside PayPal's own record of the payments (MIG-37) | The listener runs beside the legacy program for a full monthly cycle before the switch, and the way back is to point PayPal's notifications at the legacy program again (MIG-37) |
| PayPal goes on sending to the legacy program's old address | Not documented whether the address an existing subscription notifies can be changed | The old address keeps answering for as long as any subscription calls it (MIG-38) |
| A yearly member's card fails long after the way back has closed | Accepted. A card is checked when it is saved, and is not charged until the renewal | Told ahead of the renewal (MIG-17, PAY-20); a failure is recovered as any failed payment is (W-6); gap 8 |
| The import announces itself to members: notifications, Slack posts, duplicate listings | An import writes no hook, so nothing follows from it (MIG-22; gap 1) | Step 3.6 keeps the member system silent while it mirrors |
| Someone who opted out gets an email or a text | Consent to texts is a field on the Wild Apricot contact (MIG-21). What the service that sends texts today keeps of who agreed is not known (question 34; gap 12) | Opt-outs in place before the first broadcast; one sender for each list; a text goes only to a confirmed number of a person who agreed, and a reply of stop ends it (MSG-9); consent asked again where it cannot be shown (MSG-11) |
| No text can be sent when the failed-payment sequence first needs one | The plugin that sends texts is built, and has sent no real text. No screen confirms a phone number yet: the texted code that does is built on the server alone (MSG-9). What the carriers' registration asks, and how long its review takes, is to confirm | The registration is made before the first text (step 6.2). Until texts can be sent, the sequence's other channels carry it (PAY-23) |
| Members are refused at the door on the first day | Reduced: existing members need nothing new to get in (MIG-24) | The access decision is asked about every member before each door changes over (ACC-14); the building's network list is set before any reader calls (SEC-60); the day imported members are first asked for the agreements a place requires is set some weeks out (step 7.6); the old way in stays until the result is accepted |
| The doors ask for no waiver, because it is not ticked as required for entering the building and using tools and no area lists it | By design, nothing ticked and an empty list ask for nothing: requiring none is the organization's own choice (`design.md` AGR-4, ACC-30). A tick taken off by mistake, or a list emptied, lets in every member unsigned | The waiver is ticked before any door changes over, proven by asking the access decision about a member who has not signed it and reading `agreementMissing` (step 7.6); only whoever manages agreements changes the tick, and only whoever manages the area changes its list, with a reauthentication, and each change is in the audit trail; an agreement that an area requires is not retired, and signing is not turned off on it (CNT-7) |
| Members do not set a password, or the address on file is dead, shared or no longer theirs | Expected for some. A sign-in address belongs to one person (MEM-20) | A link that sets a password is sent only when the person asks for it, to the address on file (MIG-4); a sign-in given at the door after a photo ID check (MEM-21); the Unreachable list (NTF-6); gap 18 |
| The first large mailings are held back or land in spam | Amazon SES limits and approval are not yet checked (section 21) | Sending health in place before the first messages to members go out (MSG-10); paced sending (MSG-4) |
| History that rules depend on is incomplete: six months of status for the voting roll, certification dates | Found for status: Wild Apricot gives no record of past lapses, so the import claims no status from before the mirror's first run (MIG-2, MIG-21). Whether a sign-off's group carries its day is not known | Questions 38 and 82 answered early; each import checked by the people who know the records; gaps 14, 15, 29, 39 |
| What outside services allow is assumed: Slack's plan, PayPal charging a saved card, phones that can show the badge. | To confirm (questions 33, 11, 42) | The design has a fallback for each: a prompt to admins, PayPal for one-time payments only, the access card |
| The migration rests on a few people | Question 5 is open | Stage owners are roles; each stage ends in a written result another person can pick up; keys and outside accounts are held by roles, never by one person (OPS-30, OPS-32) |
| Doors and checkout stop when one server stops | By design (OPS-10) | The server is in the building, with a battery for short power cuts (D84, OPS-1); nightly backups and a tested restore, with copies of the keys kept off the premises (OPS-3, OPS-30, OPS-35). Whether a backup is off the premises depends on how its folder is set up (OPS-34) |
| An election falls due after shutdown with no way to run it | Section 22.1 says "by other means" and no more | Decided in stage 1, confirmed in stage 8 (question 50); gap 16 |

## 7. What must be decided or confirmed before each stage

Question numbers are `design.md` section 20. The table lists only what still holds a stage up: an answered question and a closed gap are left out. "The fact under question 34" means the question is answered and section 20 still names a fact to find.

| Before stage | Decide or confirm first |
|---|---|
| 1 | Questions 3, 4, 5 and 39. |
| 2 | Question 43. Which role holds the AffiniPay credentials and the read access to Wild Apricot's data is to confirm. |
| 3 | Questions 8, 14, 30, 35, 37, 38, 52, 57, 82 and 85. The facts under questions 34 and 54. What the account inventory left open (step 2.10). |
| 4 | Questions 14, 36, 52, 55, 56, 83, 84, 97 and 98. AffiniPay's answers on refunds (step 2.3). The facts under question 11. How Wild Apricot is made to stop renewing one membership (MIG-26). What is still to confirm of the writes that keep Wild Apricot's roll in step (MIG-42, step 4.10). Gaps 5, 7 and 17. |
| 5 | Questions 24, 25, 26, 27 and 47. The fact under question 28. What is not yet established about events today (`design.md` section 21). Gaps 4 (MIG-25 is still a proposal), 14 and 39. |
| 6 | Questions 35, 37, 45, 80 and 86. The facts under questions 33 and 34. What the carriers' registration for texts asks (step 6.2). Gap 12. |
| 7 | The facts under questions 18 and 42. Gap 39, for what a door's group becomes. |
| 8 | Question 37 for the archive, question 39, question 50 for how elections are run, and question 96 for how long the AffiniPay account is kept. Gaps 16, 22 and 23, and gap 17 for refunds on Wild Apricot's charges once its authorization is gone. |

## 8. Gaps found while writing this plan

For the project lead. Each gap is something this plan needed and the documents did not say, a step with no requirement behind it, or a place where the documents disagreed. The table in section 8.1 gives each gap in a line and where it stands now. "Closed" means the design has a requirement for it, "Partly" says what is left, and "Open" means it waits on a question. What is still open is given in full.

### 8.1 What has been done about each gap

| # | Where | The gap | Status |
|---|---|---|---|
| 1 | `design.md` MIG-2, MIG-3, MIG-6; INT-7, NTF-1, EVT-13, SLK-5 | Nothing said whether an import run writes hooks, sends notifications, posts to Slack or publishes imported sessions elsewhere. | Closed: MIG-22, an import is silent. |
| 2 | P6, EVT-21, EVT-24, PAY-29, QUE-3 | No rule said what in imported history predates the member system and is exempt from derived states: no-shows, attendance due, come-back messages. | Closed: MIG-23, history is not acted on. |
| 3 | MEM-5, ACC-2, AGR-3, CERT-12, MEM-18 | Nothing said what existing members start with: the Tour and Orientation certifications, old waiver signatures, the identity check. Without an answer they would have been refused on the first day. | Closed: MIG-24. Existing members need to have done nothing new on the first day. |
| 4 | MIG-3, MIG-14 | Which system is in charge of each type of record while both run was settled for billing only. | Closed, as a proposal: MIG-25 names the system in charge of each type of record. |
| 5 | MIG-14, section 18 | What stopping a renewal in Wild Apricot leaves behind: the member's status there, any automatic emails Wild Apricot then sends, and access to whatever still lives there. Section 18 gave events, lists, pages and the directory no order against billing. | Partly: MIG-26 sets the order: billing first, with a switched member kept active in Wild Apricot at no charge. The member system makes it so by a write of its own, in production alone, which asks for no invoice and moves the renewal day ahead (MIG-42). Still to confirm (step 4.10): whether Wild Apricot's API takes the renewal day, and what Wild Apricot then shows and sends the member. |
| 6 | MIG-7 against MIG-16, W-78, W-74 | MIG-7 described cutover as one planned step while MIG-16 switches members in groups, and neither said when the join form moves. | Closed: MIG-7 reworded; MIG-26 says when joining moves. |
| 7 | MIG-16, W-78 | Handing a membership back to Wild Apricot was promised until shutdown, with no workflow. It is unclear whether it still works after the member has entered a new card in the member system, or after a schedule at AffiniPay was canceled. | Partly: MIG-16 ends handing back when the authorization is revoked, and W-86 describes it. Every switched member has given a card here by then. What is left to confirm is whether Wild Apricot still holds a member's card once its renewal there is stopped (MIG-16). |
| 8 | MIG-17, MIG-18 | "A full cycle" was not said to be monthly, so the way back could close before any yearly member's card had been charged by the member system. | Closed: MIG-17 and MIG-18. The cycle is monthly. A yearly member's card is checked when it is saved, and the member is told ahead of their renewal. |
| 10 | MIG-14 to MIG-17; section 2.1; question 11 | How memberships not renewed through a saved card at AffiniPay change biller was not described: those paid by invoice, cash or check, and any paid through PayPal. | Closed: MIG-27 covers members who pay by invoice, cash or check. Members who pay through a PayPal subscription are `design.md` sections 8.8 and 16.4 (PAY-52 to PAY-59, MIG-33 to MIG-39). |
| 11 | MIG-9, MIG-14, MIG-19, PAY-33 | Storage had one line. Missing: how a Square customer is matched to a member, what stops Square's charge, how units and holders are established, the member's agreement to storage joining the dues charge, and what MIG-19 tells a member whose amount changes. | Closed: MIG-28 for storage; MIG-19 reworded. |
| 12 | MSG-11, MIG-9, section 2.1, `overview.md` appendices A and B | Text consent: the separate text message service was not listed as a source to import from. | Partly: MSG-11 and MIG-9 bring consent from wherever it is kept, and the account inventory found a field for it on the Wild Apricot contact (MIG-21). The member system sends its texts through a plugin, Twilio first (MSG-9). Which service sends texts today, and where its record of who agreed is kept, is the fact under question 34. Whether consent given to one sending service carries to another is to confirm (MSG-9). A phone number is confirmed by a code texted to it, which is built on the server and has no screen yet (MSG-9). |
| 13 | MIG-3 | The comparison measured plans, statuses and money, and not whether events, registrations, mailing lists and opt-outs came across complete. | Closed: MIG-3 now counts events, registrations, list members and opt-outs. |
| 14 | MIG-2, MIG-9, EVT-21 | No-show history, which is each person's place on the ladder, was in neither import list. | Closed: it is not brought. Every person starts the ladder clean, and the groups that count no-shows stand for nothing (step 5.6, section 9.3). |
| 15 | MEM-17, MIG-2, question 38 | The voting roll needs six consecutive months of status. For the first six months after billing moves, that history is Wild Apricot's. | Closed: R494. |
| 16 | Section 22.1; `overview.md` appendix A | Elections after shutdown are "by other means". No decision names the means, and the bylaws have not been read (section 21). Nothing says shutdown must avoid an election. | Open: question 50. |
| 17 | PAY-10, PAY-11, PAY-14, MIG-2, MIG-11 | Refunds and chargebacks on charges Wild Apricot made, arriving after the switch or after shutdown: whether imported payments carry AffiniPay's id for the charge, whether the hackerspace's own credentials can refund such a charge, and how reconciliation reads an account that both systems charge through. | Partly: AffiniPay's plugin is kept to give back what Wild Apricot charged (D276, PAY-50), and MIG-11 asks AffiniPay whether the hackerspace's own key can. Wild Apricot gives no id for a charge, so an admin gives it with the refund (proposed, PAY-10). A chargeback on such a charge is brought by no report, since no address of the member system is set at the gateway, and is recorded by hand (PAY-11). The member system charges through another payment company, so no account is charged by both systems, and month end is reconciled across the two (step 4.18). |
| 18 | MIG-4, W-72, MSG-10 | Getting in after the move: what happens with an address two people share, a dead address or a minor. Sending health was needed by then. | Closed: MIG-4, MEM-20, MEM-21 and MSG-10. Minors waited on question 29, which AGE-3 answers. |
| 19 | ACC-6, ACC-15, ACC-18, MIG-9; questions 18, 21 | No requirement imported existing access cards and their holders, and the access card system was neither listed as a source nor planned for in stage 7. | Closed: the importer brings the card numbers kept on each Wild Apricot contact (MIG-2), MIG-9 brings what the card system holds beyond them, and the door readers in place ask the member system's access check about each card themselves (ACC-21). |
| 20 | MIG-6 | Mirror freshness: no requirement said how often the import runs, or what a member who has just paid in Wild Apricot is told at a reader. How Wild Apricot treats a late renewal and how the member system does (question 10) can also disagree. | Closed: MIG-29. |
| 21 | Section 18, MIG-6, OPS-6, SEC-30 | Section 18 against the migration: the mirror and status needed records that the phases delivered later, event payments began during the mirror, and nothing said which protections must exist before the first import of real personal data. | Closed: section 18 revised; MIG-30 for protecting real data. |
| 22 | MIG-8 | Old web addresses: events and joining move long before shutdown, but redirects were a shutdown step. The membership site's host name can point at one system at a time, and the member system's host name while both run was not stated. | Partly: MIG-8 gives the member system web addresses of its own from the start, one domain name for the website and one for the server. Whether they sit under a registered name of its own is question 57. Whether Wild Apricot can redirect single pages while still in use is to confirm. |
| 23 | MIG-8, SEC-5, question 37 | The final archive: where it is kept, who may open it, for how long, in what form it stays readable, and how a deletion request applies to it. What Wild Apricot does with the account's data after cancellation is to confirm. | Open: question 37. |
| 24 | MIG-20, MIG-16 | MIG-20 read as covering the saved-card stages only, while this plan applies it, and rule 3, to every stage. The second acceptor for a stage without money may need to be another role. Only memberships had a stated way back. | Closed: MIG-20 now covers every stage. The ways back for doors, events and lists are in section 5 of this plan only. |
| 25 | MIG-7, MIG-17, MIG-19 | Members were told about billing only. No requirement covered telling them when sign-in, doors, events or lists change, named the role they ask, or covered training admins, instructors among them, on the screens that replace Wild Apricot's. | Closed: MIG-31. |
| 26 | `overview.md` appendices A and B; PAY-17, PAY-18 | The donation page and discount codes were planned for after launch, so shutdown would have removed them. A recurring donation in Wild Apricot would also appear as an unexplained saved card. | Closed: nearly every Wild Apricot feature is in use (`design.md` section 2.1), so discount codes, donations and texts are planned for launch. No saved card is taken over (D276). Whether Wild Apricot holds a recurring donation, whose donor gives a card again, is question 98. |
| 27 | SSO-2, SSO-3, SLK-2, SLK-4; `overview.md` appendix A | No requirement linked the accounts that already exist in the wiki, the online learning site, Google and Slack to people in the member system, beyond Slack's match by email. Section 2.1 does not say how those services sign people in today. Nothing covered people in a Slack channel who are not on the roll when the channel first follows it. | Closed for now: sign-on for other services is a future feature (D100), so each keeps its own accounts. How each signs people in today is confirmed in step 6.7 (MIG-41). Slack channels are SLK-4. |
| 28 | MIG-2, MIG-9, MEM-18; question 30 | Joining paperwork signed in Wild Apricot's join form was in neither import list. Section 2.1 does not say whether copies of identity documents exist today, or where. | Partly: MIG-2 brings paperwork signatures. The member system keeps no image of an identity document, so no copy is brought in (MEM-18). Whether copies of identity documents exist today, and where, is not yet known (step 3.10). |
| 29 | CERT-6, CERT-11, CERT-12; question 24 | Certifications come across with their original dates, so a validity period set afterwards would have expired old ones on the first day. Instructor certifications had no stated source. | Closed: CERT-12. |
| 30 | Section 18; MIG-1, MIG-21; section 21; W-74, W-75 | Smaller points. Phase 0 did not list the account inventory. "Inventory" named both the checklist of MIG-1 and the count of MIG-21. Section 21 cited no source for Wild Apricot's API and exports. MIG-18 called the authorization "the last thing removed", though W-75 follows it with redirects, the archive and cancellation. | Closed: phase 0 lists the inventory; MIG-1 is "the checklist"; Wild Apricot's API sources are in section 21; MIG-18 reworded. |
| 31 | This plan, section 4 | Steps with no requirement behind them: 1.3 in part, 1.4, 1.5, 1.6, 3.6, the training in 4.1, 4.9, 5.7 and 6.9, then 4.11, 5.5, 5.9, 7.3 and 8.7. Each is covered by a gap above except 1.3, 1.4 and 7.3, which are new. | Partly: steps 1.4 and 7.3 now have requirements (MIG-20, MIG-32). Step 1.3 does not. |
| 32 | MIG-26, MIG-14, MEM-5 | With billing first, Wild Apricot's record of who is a member is still used after it has stopped being kept. MIG-26 covers a member whose billing has moved. It does not cover a person who joins in the member system once joining has moved: they have no membership in Wild Apricot, where the classes at member prices, the members-only pages and the mailing lists still are. It also does not say what is done in Wild Apricot when a switched member lapses, leaves or changes plan, since Wild Apricot goes on showing them active. | Closed: MIG-42. A person who joins after joining has moved is added in Wild Apricot unbilled, and a switched member who lapses, leaves or is suspended is ended there the same day. In production the member system writes both there itself, every hour, and the membership role works from a task list whatever a write could not do (MIG-42). To confirm (step 4.10): which of a contact's fields the card system follows, whether a member who is added is sent an email, and whether the level's approval applies. |
| 33 | MIG-18, MIG-16; W-74 | Where the revoking of Wild Apricot's authorization at AffiniPay falls when billing moves before events. Whatever Wild Apricot still charges for, class fees included, would go through the same authorization (to confirm). MIG-18 waits for a full monthly cycle without it being used, which cannot then begin until events have moved, while W-74 reads as if the revocation follows the last group's first cycle. | Closed: MIG-18 now waits until nothing in Wild Apricot takes a payment through the authorization, which is after events have moved, and W-74 says the same. The revocation is step 8.1. |
| 34 | Section 18, section 2.1; question 18 | Until stage 7 the card system decides at the doors as it does today. Section 2.1 says its database is its own, and not how that database learns that a member has joined, lapsed or left. Once billing has moved those facts are the member system's, and Wild Apricot shows every switched member as active. | Closed: the card system follows membership status in Wild Apricot automatically (`design.md` section 2.1), and MIG-42 keeps that status right from stage 4 until the doors move in stage 7. |
| 35 | MIG-6, MIG-29; question 39; section 18 | Places where `design.md` still describes access moving before billing: readers and badges going live on status from the mirror (MIG-6), a member refused at a reader because the mirror is behind (MIG-29), "access first as section 18 proposes" (question 39), and the proposal that access goes live before billing moves (section 18). | Closed: MIG-6, MIG-29, question 39 and section 18 now follow D151. |
| 36 | MIG-30, OPS-3, OPS-30, AUD-6; step 3.1 | Backups, a tested restore and a copy of the audit trail kept off the server are required before the first import of real people. Nothing said how any of them is made: there was no design for them, no command, and no role that answered for them. | Closed: the member system makes them itself (OPS-3, OPS-34 to OPS-36, AUD-6). Who watches them and who holds the keys is the hackerspace's own operating procedure (D139). |
| 37 | Section 18, MIG-6; steps 3.3, 3.7 to 3.9 and 3.11 | Stage 3 depends on phase 1 alone, and phase 1 builds people, households, plans and memberships. The stage also brings in invoices and payments, opt-outs and text consent, storage, waivers signed on paper and the monthly reports, whose records are built in phases 2 and 3. Stage 4 waits for stage 3 to be accepted, and billing moves in phase 2, so a stage 3 that had to finish every one of those steps could never be accepted before stage 4. | Closed: the mirror grows with the phases (MIG-6). Each of those steps waits for the phase that builds its records, stage 3 is accepted on what phase 1 mirrors, the steps that waited for phase 2 are accepted before step 4.8, and the rest with stage 5's result. |
| 38 | PRM-3; step 3.2 | Step 3.2 had the membership role enter the plans. Creating and changing a plan, its price included, are `members.plan.create` and `members.plan.edit`, which the starting table of roles gives to the treasurer alone, beside the System admin, who always has all (PRM-3). | Closed: of the starting roles, only the treasurer's creates or changes a plan (PRM-3), so step 3.2 is the treasurer's. |
| 39 | MIG-2, MIG-21, CERT-12, ACC-2; steps 5.2 and 7.2 | Certifications and door access are recorded in Wild Apricot as member groups, and the import brings the groups once certifications and access are built. CERT-12 brings certifications with their original dates, and nothing says whether a group carries the day a sign-off was given. Nothing says what a door's group becomes in the member system, where the access decision works a door out from a person's status, plan and certifications and keeps no list for a door. | Open: whether a group carries a day is to confirm on the account. What a door's group becomes has no question in `design.md` section 20. |

## 9. A worked example: the settings Tampa Hackerspace used

The import is configured by settings alone, per import source, and nothing of an organization is in the code (OPS-9). This section is the one place the documents show a real account's settings: the ones Tampa Hackerspace used for its first bring on its first real host, kept as a worked example for the next organization that moves off Wild Apricot. The ids of levels and groups are the account's own, as its API gives them; the names are the account's words. No key or secret appears here.

### 9.1 The Wild Apricot plugin's field map

The plugin's setting `fieldMap`. The last line of `people`, `groups`, is the one that brings a contact's member groups; a map without it brings no certification, silently, which is why it stands first in the mind of whoever draws the next one.

```json
{
  "people": {
    "name": [
      "FirstName",
      "LastName"
    ],
    "email": "Email",
    "phone": "Phone",
    "householdRef": "Bundle ID",
    "householdPayer": {
      "from": "Member role",
      "equals": "Bundle Administrator"
    },
    "chatAccount": {
      "from": "slackid",
      "matches": "^U[A-Z0-9]{8,10}$"
    },
    "accessCard": "primary_hidcardno",
    "secondAccessCard": "secondary_hidcardno",
    "groups": "Group participation"
  },
  "memberships": {
    "planRef": "MembershipLevel.Id",
    "paidThrough": "Renewal due",
    "inForce": "MembershipEnabled",
    "memberSince": "Member since",
    "renewsAutomatically": {
      "from": "MemberRenewalType",
      "equals": "Automatic"
    },
    "status": {
      "from": "Status",
      "values": {
        "Active": "good",
        "PendingRenewal": "grace",
        "Lapsed": "lapsed",
        "PendingNew": "pending",
        "PendingUpgrade": "good"
      }
    }
  },
  "invoices": {
    "personRef": "Contact.Id",
    "raisedOn": "DocumentDate",
    "paidAmount": "PaidAmount",
    "total": "Value",
    "invoiceType": {
      "from": "OrderType",
      "values": {
        "MembershipRenewal": "renewal",
        "MembershipApplication": "joining",
        "MembershipLevelChange": "planChange",
        "EventRegistration": "checkout",
        "Undefined": "byHand"
      }
    }
  },
  "invoiceLines": {
    "words": "Notes",
    "amount": "Value",
    "type": {
      "from": "OrderDetailType",
      "values": {
        "MemberLevel": "membershipTerm",
        "EventRegistration": "classSeat",
        "Unspecified": "fee"
      }
    }
  },
  "payments": {
    "personRef": "Contact.Id",
    "amount": "Value",
    "receivedOn": "DocumentDate",
    "paymentMethod": {
      "from": "Tender.Name",
      "values": {
        "8am Affinipay Recurring Payment": "plugin",
        "8am Affinipay Payment": "plugin",
        "PayPal": "plugin",
        "PayPal Express Checkout": "plugin",
        "Cash": "cash",
        "Check": "check",
        "Wire transfer": "transfer"
      }
    },
    "cardLastDigits": "PaymentMethodID",
    "note": "PublicComment",
    "refundedAmount": "RefundedAmount",
    "paymentType": {
      "from": "Type",
      "values": {
        "DonationPayment": "donation"
      }
    }
  }
}
```

### 9.2 Membership levels to plans

The setting `importPlanMap`, keyed by the source's name, each level's id to the plan's id here. The six plans were made first, with their price, term and people covered, and the map drawn after.

| Level id | Level, as the account names it | Plan here | Price | Term | People |
|---|---|---|---|---|---|
| 1041540 | Regular Monthly | Regular Monthly | 50.00 USD | monthly | 1 |
| 1041547 | Regular Annual | Regular Annual | 500.00 USD | yearly | 1 |
| 1050446 | Family Monthly | Family Monthly | 75.00 USD | monthly | 3 |
| 1050447 | Family Annual | Family Annual | 750.00 USD | yearly | 3 |
| 1041546 | Supporting Monthly | Supporting Monthly | 100.00 USD | monthly | 1 |
| 1041548 | Supporting Annual | Supporting Annual | 1000.00 USD | yearly | 1 |

### 9.3 Member groups to certifications

The setting `importCertificationMap`, keyed by the source's name, each group's id to the list of certifications it stands for. The account keeps three things as member groups: its one orientation, held by the two door-access groups; its tool sign-offs, one group each; and its roles, which are no certification here. The orientation certification is attached to the top area as required, so building access is a membership in force and the orientation (ACC-2).

| Group id | Group | Stands for |
|---|---|---|
| 487827 | Access - 4931 | New Member Orientation |
| 487828 | Access - 4935 | New Member Orientation |
| 487829 | Access - MachineShop | nothing yet (to decide) |
| 696593 | Access - Magic Key | nothing yet (to decide) |
| 487830 | Access - ServerCloset | nothing yet (to decide) |
| 487761 | Orientation - 3D Printer | a certification of the same name |
| 502635 | Orientation - CNC Shop Bot | a certification of the same name |
| 487758 | Orientation - Laser Cutter | a certification of the same name |
| 766227 | Orientation - MIG Welding | a certification of the same name |
| 487759 | Orientation - Machine Shop | a certification of the same name |
| 904809 | Orientation - Metal Shop | a certification of the same name |
| 519318 | Orientation - Plasma CNC | a certification of the same name |
| 519317 | Orientation - TIG Welding | a certification of the same name |
| 519333 | Orientation - VCarve | a certification of the same name |
| 860646 | Orientation - Vacuum Former | a certification of the same name |
| 759749 | Orientation - Vinyl Cutter | a certification of the same name |
| 487760 | Orientation - Wood Shop | a certification of the same name |
| 519337 | Electronics - Bench Tools | a certification of the same name |
| 519334 | Electronics - Microscope | a certification of the same name |
| 519336 | Electronics - Oscilloscope | a certification of the same name |
| 519338 | Electronics - Reflow Oven | a certification of the same name |
| 519335 | Electronics - Rework Station | a certification of the same name |
| 693181 | Laser Cutter - Advanced | a certification of the same name |
| 845884 | Laser Cutter - Blue | a certification of the same name |
| 845885 | Laser Cutter - Fiber Laser | a certification of the same name |
| 841125 | Metal Shop - Ironworker | a certification of the same name |
| 519314 | Metal Shop - Knee Mill | a certification of the same name |
| 519315 | Metal Shop - Lathe | a certification of the same name |
| 907633 | Metal Shop - Sand Blaster | a certification of the same name |
| 519316 | Metal Shop - Tormach 770 | a certification of the same name |
| 689787 | Sewing - Babylock Embroiderer | a certification of the same name |
| 882404 | Sewing - Rug Tufting | a certification of the same name |
| 519322 | Wood Shop - Band Saw, Jointer, Planer | a certification of the same name |
| 519327 | Wood Shop - Drill Press | a certification of the same name |
| 519328 | Wood Shop - Drills | a certification of the same name |
| 904820 | Wood Shop - Grizzly Drill Press | a certification of the same name |
| 758370 | Wood Shop - Lathe | a certification of the same name |
| 519330 | Wood Shop - Mini Lathe | a certification of the same name |
| 519320 | Wood Shop - Miter Saw | a certification of the same name |
| 519324 | Wood Shop - Router | a certification of the same name |
| 519325 | Wood Shop - Router Table | a certification of the same name |
| 519329 | Wood Shop - Sander | a certification of the same name |
| 519319 | Wood Shop - Saw Stop | a certification of the same name |
| 519326 | Wood Shop - Scroll Saw | a certification of the same name |
| 519332 | Wood Shop - Shapeoko 4 | a certification of the same name |
| 487756 | Board Member | nothing: a role |
| 705906 | Instructor | nothing: a role |
| 705905 | Shop Steward | nothing: a role |
| 904811 | Steward - 3D Printing | nothing: a role |
| 886486 | Steward - Laser | nothing: a role |
| 904812 | Steward - Metal Shop | nothing: a role |
| 904810 | Steward - Sewing | nothing: a role |
| 886485 | Steward - Woodshop | nothing: a role |
| 886487 | Employee - Site Operations Manager | nothing: a role |
| 884829 | No Show | nothing: a flag |
| 913849 | No-show 1 | nothing: a count of no-shows, which the ladder does not take (step 5.6) |
| 913850 | No-show 2 | nothing: a count of no-shows |
| 913851 | No-show 3 | nothing: a count of no-shows |
| 913852 | No-show 4 | nothing: a count of no-shows |
| 913853 | No-show 5 | nothing: a count of no-shows |

The tool certifications were made as never expiring, each attached to the area its group's prefix names: the Wood Shop groups to the wood shop, Electronics to the electronics lab, Laser Cutter to the laser shop, Metal Shop and the machine shop orientation to the machine shop, Sewing to textiles, the welding and plasma orientations to the welding shop.

### 9.4 Events to programs

The setting `importEventTags`, keyed by the source's name, lists the tags that mark an event of type Event; an event with no tag is of type Event too; every other event is of type Class. Each is a session of the program its whole title names, which the import makes, of that type, where none exists (MIG-2). Wild Apricot's events carry no age rule, so a program the import makes is for 18 and over until an admin changes its age lines, and the dry run's line for each program made says so (EVT-1). The account's 27 tags, and the starting list of those that mark an event of type Event, proposed from the names and confirmed by the admin from the dry run's lines before the first real run:

| Tag | Proposed as |
|---|---|
| anniversary party, challenge, cosplay, event, games, gaming, member meeting, open make night, potluck, public event, trivia, workday | an event: a session of a program of type Event |
| 3d modeling, 3d printing, ceramics, clay, electronics, entrepreneur, fiber laser, hand building, laser cutter, machine shop, metal shop, sewing and textiles, sign-off, welding, woodshop | a subject: the event is a session of a class, and the tag is the class's category |

The setting `importEventTitles`, keyed by the source's name, lists the titles of events that are of type Event whatever their tags. Its first entries are the account's five gatherings that carry a subject tag: Entrepreneur Meetup, Teardown Tuesday!, FreeCAD Study Room, Spin It to Win It: Carbide Woodturning Demo Night, and Teach The World To Sew Day.

The setting `importProgramCertificationMap`, keyed by the source's name, each class's title as it is compared to the certifications it grants, is drawn for the titles whose words do not find their certification, after the dry run lists them. The setting `importUntaggedEventCategory`, keyed by the source's name, names the category the account's untagged events are given.

The setting `importCategoryAreaMap`, keyed by the source's name, each category's name to an area. A class's instructor certification starts in the area the map gives for the first of the class's categories it names, and an admin moves it afterwards as any certification. The account's entries:

| Category | Area |
|---|---|
| 3d modeling, 3d printing | 3d Printing |
| laser cutter, fiber laser | Laser |
| welding | Welding shop |
| machine shop, metal shop | Machine shop |
| sewing and textiles | Sewing |
| woodshop | Wood shop |
| electronics | Electronics |
| ceramics, clay, hand building, sign-off, entrepreneur | none |

### 9.5 The rest

- `importChatTransport`: the Slack plugin, keyed by the source's name, so the account's `slackid` field links each person to their chat account.
- The areas: one building at the top with its postal address, the shops under it, the rooms under the shops; the plans carry no area or hour limits.
- The pace and the schedule: the plugin's `requestsPerMinute` and the settings `importIncrementalRunMinutes` and `importFullRunDays` at their defaults (MIG-6).
- The first bring of this account, about 1,300 contacts, 350 events and 10,000 each of invoices and payments, took several full runs of about eighteen minutes each, as MIG-3 says; each run read about two thousand documents in full.

### 9.6 The QuickBooks Online plugin's mappings

Settings picked on the plugin's page (`design.md` QBO-2), written here once chosen: `paymentMethodAccounts`, `lineItems`, `taxAccounts`, `creditAccount`, `instructorPayAccount` (the one on the 1099 box), `reimbursementAccount` and `customer`, and `processors` (QBO-8). `accountingExportFrom` follows the last month the books took by hand.
