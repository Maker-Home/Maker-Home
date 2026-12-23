# Everything Wild Apricot does

The hackerspace uses nearly every feature of Wild Apricot, so every row below has to be replaced, moved somewhere else or deliberately dropped before Wild Apricot can be turned off. This is the checklist for that (MIG-1).

| Wild Apricot does | What happens to it |
|---|---|
| Contact and member database | Replaced: MEM-1 |
| Membership levels and automatic renewals | Replaced: MEM-3, PAY-6. Wild Apricot records on each member whether they renew automatically, and the import brings that, to name who gives a card (MIG-5) |
| Family bundles | Replaced: MEM-2. A bundle becomes a household on a family plan, and its coordinator the payer (MIG-2) |
| Online join form and onboarding paperwork | Replaced: MEM-4, MEM-22, AGR-1 |
| Card payments and saved cards | Replaced: PAY-1. Wild Apricot starts each renewal itself, from a card that it holds. That card is not taken over: each member who renews by card gives a card again, once (MIG-5, MIG-11) |
| Invoices, payment records, receipts | Replaced: PAY-5, PAY-13 |
| Discount codes | Replaced: PAY-17 |
| Donation page | Replaced: PAY-18 |
| Sales tax on invoices | Replaced: PAY-65 to PAY-72. The account inventory found no tax on the newest invoices. Whether any tax is set up is to confirm on Wild Apricot's own tax screen (MIG-40) |
| Event calendar and event pages | Replaced: EVT-1, EVT-2 |
| Event registration with member prices | Replaced: EVT-3 to EVT-5 |
| Members-only events, which a visitor is asked to log in to see | Replaced: EVT-12. A visitor sees one whole, with the way to join in place of registering (EVT-2) |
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
| Members-only pages and files | Replaced: CNT-1 |
| Member directory | Replaced: DIR-1 |
| Custom member fields | Replaced: MEM-13. The fields the hackerspace keeps there for its other systems are brought across by the import |
| Member groups, which record today each orientation, tool sign-off, door and role | Replaced: certifications (CERT-1) and the access decision (ACC-2). The groups are the record of sign-offs that the import brings, and the import makes a certification for each group an admin has not marked as standing for none or mapped by hand (CERT-12, MIG-21). A group that is a role gives nobody a role: a system admin gives roles (PRM-7). A door is never read from a group (ACC-2) |
| Saved searches and built-in reports | Replaced: ADM-1, REP-1 |
| Exports to spreadsheets | Dropped: no list or report is exported; the voting roll and the accounting file are the only files, each read into another system (REP-3) |
| Sign-in for other sites | Not replaced at launch: each other service is confirmed to sign people in by itself before shutdown (MIG-41). Signing in through the member system is a future feature (SSO-1) |
| Board election voting | Not replaced. The voting roll comes from the member system (MEM-17), and the vote is run by other means (VOT-1, question 50) |
| Forums or discussion | Dropped: Slack does this |
| Online store | Moved: the store is on Square |
| Anything outside Wild Apricot that reads from it through its API | Each one becomes a plugin or a webhook, or is dropped |
