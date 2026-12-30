# Workflows: leaving Wild Apricot

The workflows of the move off Wild Apricot. How to read one is `README.md`, which also holds the index. The requirements are `../requirements/migration.md`, and the order of the move, stage by stage, is `../migrationPlan.md`.

### W-71 An import run and its comparison
1. A system admin starts a dry run. Nothing is written. A person at the source is matched to a person here by their email address (MIG-3).
2. Every contact comes as a person. A membership comes only where the source has it in force, which in Wild Apricot is a membership that is switched on, whatever its level and status say; a record that is not in force opens no membership here, and is counted (MIG-2).
3. The comparison shows the counts and totals on both sides, every record that could not be placed, each named and linked here, with the step that settles it and the fields that differ, the records the source keeps switched off, none of which may still stand good or in grace here, and what the source gave back of its payments beside the refunds brought here (MIG-3).
4. Problems are fixed at the source or in the importer, and the run is repeated until the comparison is clean. Then a full run runs for real, and the schedule takes over for every import source that is on: an incremental run every few minutes and a full run every few days, both intervals settings, and sooner while the last full run left documents still to bring (MIG-6). Until an admin has confirmed on the account that a membership switched off moves the contact's profile moment, the days between full runs are set to one. A mirror run a person scheduled is a full run, and the two schedules never run at once.
5. A real account is too large to read in full in one run, so each full run reads the contacts and the outlines of the documents whole, and in full only what is new here or changed at the source, the people whose membership is in force first; the first bring of an account takes several full runs, and the comparison says how many documents are still to bring (MIG-3, MIG-6). A full run ends here what the source ended or deleted, and lists only a conflict (MIG-3).
6. Nothing is announced because a record was imported, and imported history is kept and never acted on (MIG-22, MIG-23). The import keeps what the source says of each membership, whether it renews automatically among it, to name who gives a card and to hold the switch (MIG-2, W-78).
7. What is not in Wild Apricot comes in by its own one-off import, each checked by the people who know it (MIG-9). Each member's access cards come with their contact and are assigned through the one place cards are assigned; a card that cannot be assigned is listed with the reason and the value the source gives, so that it is corrected there (MIG-2, ACC-6). On a fresh install the import makes what the account needs here: a plan for each membership level the plan map does not name, a certification for each member group the certification map does not name, and a program for each event title that names none, and the Slack ids are linked at the one chat transport in use where no setting names one (MIG-2, CERT-12, SLK-2). The dry runs list each plan, certification and program a real run would make, so before the first real run the system admin marks in the certification map, with an empty entry, any group that stands for no certification, maps by hand each group that stands for a certification already here, lists the tags and titles that mark an event, and names a class title's certification where its words do not find it (MIG-2). The first real run makes the rest, lists each thing it made and tells the Membership role once, and the admin tidies them after it.
8. Each person whom the source holds as having signed an agreement is recorded as having signed it here, by the import, on the day the source gives or the day they joined, of the version in force that day; which field stands for which agreement is a setting the system admin draws, and a person who signed here already is left as they are (MIG-2, AGR-2).

**Goes wrong:** the source switches a membership off (a membership here that the source bills is ended at once and reads ended, never in grace; one this system bills is left and listed; switched on again, the record is placed afresh); an invoice paid in part, dated after the last paid day or dated inside a term placed already gives no term (listed with the reason, MIG-2); a refund the source changed since it was brought (listed and left, MIG-3); the source cannot show one of its lists whole (the run fails and counts nothing as gone); the source has allocated a payment since it was brought (listed as refused, since the import never rewrites a row of the ledger); a source record's email address is held here only as an address a person typed for their own messages, or by two people (listed as not placed, and a system admin links it to a person from the list of the newest whole run, with a reauthentication, W-108); a record was linked to the wrong person (a system admin undoes the link, with a reauthentication, and the person's details stay as they stand); a run is cut short or fails (it is marked failed, the run then due starts again, and the moment an incremental run reads from stays at the newest run that finished, so nothing is missed); an incremental run is asked for before any full run has finished for real (refused: a full run comes first); a document is voided, adjusted or deleted at the source, or a membership switched off or its renewal day moved by hand, with no new document (an incremental run does not see it; the next full run brings it); a person or a membership here is gone from the source (the run ends it; one this system bills is listed and left); a registration is gone from a session's list whose person was checked in here (listed and left, MIG-6); an event is deleted at the source (canceled here with its registrations; one that has ended is left, MIG-6); a mapped group is deleted or emptied at the source (the certification is revoked for everyone the import gave it to, so the map entry is taken out first when sign-offs stop being kept there, CERT-12); a payment is deleted at the source (voided here; one with a refund or a dispute here is listed for the treasurer, MIG-3); the source shortens a paid period it gave before (the period stays as written, and a correction says when it now ends); a member changes level at the source (a new membership is opened, and the old one ends on the day the source says); the payer of a household leaves it (they lose status through it from their last day, and the membership stays with the household and its new payer, MEM-2); a membership level has no fee, an unusual period or another currency (no plan is made, its memberships are listed as not placed, and an admin makes the plan by hand and names it in the plan map); a made plan or certification is not wanted (the admin names another in the map, or deletes the certification and marks the group with an empty entry, and the next run makes nothing for it); a class's title names a certification by other words than its name (the class grants nothing, listed; the admin names the certification in the map before the first real run, or on the class after it); a session of a class has no host who can teach it here and no registration (it is brought as a draft, listed, and published by the run that first finds a host who is a person here, whom it adds to the class's list, or a registration); an event has no tag and the setting names no category (listed as not placed); a real run was made before the tags that mark an event were listed (every gathering's title made a class, which an admin retires, since a program keeps its type; the dry run's lines guard it, so it is run first); a person made a program named as one the import made (the person's program is the session's program from then on, and the made one is a difference line until it is retired).
**Needs:** MIG-2, MIG-3, MIG-6, MIG-9, MIG-22, MIG-23, MIG-25, MIG-29, MIG-30, MEM-2, MEM-17, SEC-59, MSG-11, DIR-5, CNT-6, CERT-12, SLK-2, AGR-2.

### W-72 A member brought over sets a password
1. The import records the email address on a person's record in Wild Apricot as the address they sign in with here.
2. On the sign-in page they choose "Forgot your password?", as anyone does, and a link is sent to that address (W-107).
3. The link leads to the page where they set a password.
4. Signed in, they confirm their details, sign any agreement not on file, and install the portal.

Nothing is sent to a person until they ask for the link (MIG-4).

**Goes wrong:** two people share the address on file (only one of them signs in with it; for the other it is kept for messages alone, the import's run lists it, and that person gives an address of their own); the address is dead or shared (they keep their record, and an admin gives them a sign-in at the door after checking a photo ID, W-110).
**Needs:** MIG-4, MIG-24, MEM-20, MEM-21, API-13, AGR-5.

### W-85 Taking an inventory of what is in Wild Apricot
**Who:** a system admin with a read-only Wild Apricot API key. **Starts when:** before the importer is built; it shapes what the importer has to bring.
1. The read-only test is run against the account. It reads; it changes nothing.
2. It reports counts (people, members by plan and status, events, invoices, payments), every field the hackerspace has added with how well each is filled, and the rest of what MIG-21 lists, the field that holds the PayPal subscription value (W-104) and whether sales tax is charged today among them.
3. The report contains no person's data and is shared as it is.
4. What it shows is written into the requirements: what the importer brings, what has to come from somewhere else, and what Wild Apricot will not give (MIG-21).
5. What the account could not answer is confirmed by a person, each named in MIG-21: whether any tax is set up, which the treasurer reads on Wild Apricot's own tax screen; which day a renewal falls on; what the legacy program writes in place of a payment; what a deleted or a merged contact leaves behind; and whether one type of tender is money received.

**Ends with:** the importer's scope set from what is really there.
**Needs:** MIG-21, MIG-2, MIG-20, MIG-40.

### W-104 Confirming the PayPal fields and replacing the legacy program
**Who:** a system admin and the treasurer. **Starts when:** the account inventory is run.
1. The fields in Wild Apricot that hold each legacy member's PayPal subscription id and PayPal address are named (`../migrationPlan.md` section 9) and the inventory confirms them (W-85). Wild Apricot holds no payment from the legacy program, so the id is checked against the live subscriptions at PayPal, in step 3.
2. The legacy program's code, settings and logs are read, and what it does is written down, what it writes into Wild Apricot in place of a payment among it (MIG-34).
3. The live subscriptions in the PayPal account are counted and compared with the field (MIG-35).
4. The importer copies each value across with its member. A legacy subscriber is brought as any other member, with their terms from PayPal's record of the subscription's payments (MIG-2): no payment is claimed for them, and nothing is made up from a paid day that moved.
5. For a monthly cycle the member system's listener (W-101) is given the same notifications, and what it would have recorded is checked against PayPal's own record of the payments: the legacy comparison sets each shadow row beside the payment it answers, and lists a payment with no row, a row with no payment and an amount that differs (MIG-37).
6. In one step the notifications are pointed at the member system and the legacy program is turned off. The old address goes on answering for as long as any subscription calls it (MIG-38).

**Ends with:** legacy members paying exactly as before, and one less program to keep alive.
**Goes wrong:** members with PayPal payments and no value in the field (they are matched by email today, and each is given their id from their next notification); a subscription at PayPal that belongs to nobody (explained before the switch); a difference during the comparison (the switch waits).
**Needs:** MIG-33 to MIG-39, MIG-21, PAY-53 to PAY-55.

### W-78 Asking for a card, shadow billing, then switching in groups
**Who:** the treasurer, the membership role and a system admin. **Starts when:** billing is built, the payment company is chosen, its plugin is on and the payment settings offer it (PAY-4).
1. The list of the move shows every membership that Wild Apricot bills: how it renews there, the day it is paid through, and where it stands in the move (MIG-16). Who renews automatically comes from the import (W-71).
2. For a full monthly cycle the member system works out each day what it would charge, charges nothing, and is compared with what Wild Apricot really charged; every difference is explained (MIG-15). Meanwhile the hackerspace asks members for a card, in person.
3. The first group, admins, is told what is coming and is then asked for a card, in person (MIG-19). Who gives one: the payer of each membership that renews automatically, a household's payer for the household; none is needed from a payer who already holds a card here that can be charged, from a member who pays by invoice, cash or check, or from a legacy PayPal subscriber (MIG-5, W-104). Each saves a card on their Billing page, signed in (W-73).
4. The group is told again before it is switched: the day, the card that will be charged, and what their statement will show (MIG-19).
5. An admin switches each membership, one at a time, with a reauthentication (W-108), from the Billing switch page: the record refreshed from Wild Apricot in the last 15 minutes, no import running, Wild Apricot's renewal of it stopped first, and a card here that can be charged unless the membership renews by invoice, is paid by a legacy subscription or is named with a reason (MIG-14). Once the hackerspace turns the automatic switch on, a job does the same each hour, as the system, for every membership that is ready, and leaves for an admin one that is not ready, one that needs a reason and one handed back (MIG-16).
6. The group's first charges are watched daily (MIG-17). Then a small group is asked and switched, then everyone else, each watched before the next. Members who pay by invoice, cash or check are switched as a group of their own, with no card, and a renewal of theirs that is not paid is followed as a failed one is (MIG-27, W-6).
7. A member who has saved no card stays billed by Wild Apricot, which goes on charging the card that it holds, until the last group (W-74).
8. From its switch, a membership is kept in step in Wild Apricot for as long as Wild Apricot is still used: in force there at no charge while it stands good or in grace here, and not in force otherwise. In production the member system writes this there itself, every hour, once an admin turns writing on, and a development site never writes; what is out of step is a task of the "Out of step with the source" list, which the membership role works by hand for whatever a write could not do (MIG-42).

**Ends with:** every membership billed by exactly one system at every moment.
**Goes wrong:** a member is charged twice or not at all (flagged the same day and put right; that membership can be handed back to Wild Apricot, W-86); Wild Apricot takes a payment for a membership that is already switched (it is listed the same day and given back through AffiniPay's plugin, W-15); the member system is asked to charge a membership Wild Apricot still bills (it refuses); a member gives no card (W-73); a schedule at a payment company stands behind a renewal (none was found behind the one renewal read, which is to confirm for every member, question 43).
**Needs:** MIG-2, MIG-5, MIG-14 to MIG-17, MIG-19, MIG-20, MIG-26, MIG-27, MIG-28, MIG-29, MIG-42, PAY-9, PAY-14, PAY-22, PAY-51, QUE-3, SEC-59. **Open:** questions 43 and 95.

### W-73 A member gives a card again
**Who:** a member who renews by card, and the membership role. **Starts when:** their group is asked (W-78).
1. The hackerspace tells the member, and asks them in person: their card cannot be moved from Wild Apricot, they save it once more, nothing is charged when they do, and their dues, their renewal day and their access card do not change (MIG-19, PAY-9).
2. The member signs in, opens their Billing page and saves a card there, in the payment company's fields or on the payment company's page; no method was saved before, so no reauthentication is asked (PAY-9). The page says that the card is saved and that nothing was charged.
3. Until they do, their membership stays billed by Wild Apricot, which goes on charging the card that it holds.
4. A member who has still saved no card when the last group is switched is told, and is switched with no card (W-74). Their next renewal raises an invoice and opens a case, and the card they enter from its link pays the term and becomes the saved one (W-6).

**Goes wrong:** the member cannot sign in (they set a password first, W-72); the member saves no card (step 4).
**Needs:** MIG-4, MIG-5, MIG-7, MIG-19, PAY-8, PAY-9, PAY-20, PAY-24.

### W-74 The last group, and the end of billing in Wild Apricot
1. A last import of memberships runs and its comparison is clean (W-71). The import goes on for what is still in Wild Apricot, such as events (MIG-25).
2. The last memberships are switched (W-78). The last group is the members who saved no card: each is told, and is switched by name, with a reason (MIG-7). No membership has Wild Apricot as its biller.
3. A full cycle runs clean, watched daily (MIG-17). A member with no saved card, and a yearly member, are told ahead of their first renewal here.
4. Wild Apricot's authorization on the AffiniPay account is revoked later still: only after AffiniPay's written answer on whether a charge that Wild Apricot made can still be given back afterwards, and only once nothing in Wild Apricot takes a payment through it, which means after events have moved too (MIG-18).

**Needs:** MIG-7, MIG-11, MIG-14, MIG-17, MIG-18, MIG-20, PAY-6, PAY-20. **Open:** question 39.

### W-86 Handing a membership back to Wild Apricot
**Who:** the treasurer. **Starts when:** something is wrong with a switched membership that cannot be put right quickly.
1. The treasurer chooses to hand the membership back, with the reason, on the Billing switch page.
2. In one step its biller becomes Wild Apricot again and the member system stops charging it. It is refused while anything is unpaid here, until the record was refreshed in the last 15 minutes, while an import is running, and while Wild Apricot's last paid day is before the last day paid here (MIG-16). Its renewal in Wild Apricot is switched back on there, by hand. The automatic switch leaves a membership handed back, so only an admin switches it again.
3. The member is told only if something they see changes.

**Ends with:** the membership billed by exactly one system, as before the switch.
**Goes wrong:** Wild Apricot's authorization at AffiniPay has already been revoked (there is no way back, and what is wrong is put right here); Wild Apricot does not still hold the member's card, since its renewal there was stopped (whether it does is to confirm, MIG-16: if it does not, a membership handed back is not charged there by itself).
**Needs:** MIG-14, MIG-16, MIG-18.

### W-75 Shutting Wild Apricot down
1. Old addresses redirect to the new pages.
2. A final export is archived read-only.
3. Every item on the checklist, `../wildApricotFeatures.md`, is marked replaced, moved or dropped (MIG-1).
4. Everything that read from Wild Apricot or linked to it is confirmed gone, one by one. That includes any other service that signed people in through it: each has its own sign-in first (MIG-41).
5. Members and instructors are told the old site and its phone apps are gone (MIG-31).
6. The subscription is canceled.

**Needs:** MIG-1, MIG-8, MIG-20, MIG-31, MIG-41. **Open:** questions 37 and 50.
