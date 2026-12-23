# Workflows: payments

The workflows about money: renewals, failed payments, paying by card, ending a membership, outside payments and refunds, chargebacks, month end, moving between payment companies, the legacy PayPal subscribers, the Square register and donations. How to read one is `README.md`, which also holds the index. The requirements are the PAY ids, and the membership rules they lean on are `../requirements/members.md`.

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
1. The system reads the reason. "Try again later" schedules retries on days 3 and 7; "this method will never work" skips them. "Payment company fault" is retried the same way, and "the payer must act" is not retried (PAY-21).
2. A recovery case opens for the dues, and a separate one for each recurring item that was on the same charge (PAY-34). The membership's status becomes **grace** for 14 days: the member still gets in.
3. The member is told on every channel they have, whatever they chose (NTF-9): an email, a banner in the portal, a Slack direct message where they have linked Slack, and a text where they agreed to texts, at a confirmed number. Each carries a one-tap link.
4. If nothing changes, the next steps tell them again, on every channel each time.
5. Each time the member badges in, the reader's display says a payment is due.
6. On day 7 the case appears on the "Payments to recover" list and in the admin channel's daily summary. An admin contacts the member and logs it (W-83).
7. The member taps the link. The page shows what is owed on that case, and opening it does nothing more. They enter a card in the payment company's fields and pay.
8. In that one step the card pays what is overdue and becomes their saved card for later renewals, with nothing more to prove. Anything else overdue in their billing is tried on it at once, each case closing as its part is paid.
9. Status is **good** again. The case closes. Every pending message is dropped.

A member who renews by invoice has no charge to decline, so step 1 does not apply. Their invoice is raised on its due day and told to them (W-5). Where it is still not paid on the day after, a recovery case opens for it, with a cause of its own. Status is **grace** by the dates, and the steps from 3 on follow as for any case. Nothing is charged, and the case closes when the invoice is paid, by the link or by cash or a check that an admin records (W-15).

While a payment is still due, every portal page shows a banner for it, with what it owes, what it is for, the day the membership stays active through, and Pay now, which leads to To pay on the Billing page (PAY-23). Replacing a saved card any other way asks for a reauthentication, and is W-8. The page that the link opens shows what is owed on the case and for what, and its press leads to the checkout page (W-122).

**Ends with:** dues collected and a record of what it took.
**Goes wrong:** the link is opened after the case was paid (it has stopped working); the new card is also declined (the case stays open, the reason is shown); card after card is tried through one link (the declines are counted against that link, which is refused past its number until the window passes, and in the one count of every public payment form together, W-69); the member says they will pay on a certain day (admins record the promise and the sequence holds until then); the card was replaced, or a part was paid by hand, while the renewal's charge waited to be sent (nothing failed, so the charge is ordered once more on the present card with no failure message, and where it cannot be the cases open, PAY-22).
**Needs:** PAY-8, PAY-9, PAY-12, PAY-13, PAY-20 to PAY-27, PAY-31, PAY-34, MIG-27, NTF-3, NTF-4, NTF-6, MSG-9, SEC-12, SEC-32, QUE-3, SLK-6, SLK-9.

### W-7 A renewal fails and is never fixed
**Who:** the system and admins. **Starts when:** the grace period expires with the case still open (W-6).
1. Before the end, the member gets a final notice, by email and direct message, and by text where the setting for it is on and they agreed to texts; outside the decent hours the text waits for them and goes once. On a Family plan every person on it is told, by email and direct message, never by text, even while the payer's text waits (PAY-23, PAY-28).
2. The grace period ends. Status is **lapsed** by the date alone. Readers refuse with membershipLapsed. What is left of the unpaid term's bill is dropped: the invoice stays on the ledger and is voided by an entry of its own (PAY-29). While Wild Apricot is still used, their membership there is ended the same day, so the card system stops their card (MIG-42).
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

A renewal that has already failed is W-6: the card entered from its link is saved with no reauthentication asked. Moving to a different payment company is W-90. The Billing page shows what is owed, the next charge, the invoices and the receipts, and the saved card with the ways to save, replace or remove it. The card itself is entered at the checkout page (W-122).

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

A member's invoice paid with the saved card needs none of this: it is charged from the Billing page, which waits for the charge the same way (PAY-2, POR-6).

**Goes wrong:** the card is declined (the same checkout is tried again); card after card is tried (W-69); a check that the payer is a person is asked (a payer who is not signed in answers the check on the page they are on, and Pay waits for it; a person signed in is never asked, SEC-15); the invoice's term is of a membership that has lapsed or of a recurring item that has ended (it is refused when the checkout is completed, PAY-25); the payment is received and what it was for cannot be given any more (the money is refunded at once to the method that paid, and the payer is told; where no refund can be made it is kept as a credit awaiting a decision, and the treasurer refunds it or releases it, W-123).
**Needs:** PAY-2, PAY-9, PAY-16, PAY-24, PAY-25, SEC-12, SEC-18, SEC-32.

### W-137 A student or an educator gets the lower price
**Who:** a person with a student ID or an educator's ID, and whoever checks IDs. **Starts when:** the person shows the document, at the desk, at orientation or at a session.
1. The person who checks IDs opens the person's page and records the affiliation: which one, and the day it expires. Nothing of the document is kept.
2. From then on the person sees the lower price wherever a discount for that affiliation applies, with its name: on a session's page as they register, and on their membership's next charge. They type no code.
3. A set time before the affiliation expires the person is told, so that they show the document again. Where they do not, the next term is charged at the plan's price and a seat at its program's.

**Ends with:** a lower price given to the people it is meant for, by a record that says until when.
**Goes wrong:** an affiliation was recorded by mistake (whoever records one ends it, with a reason; what was already paid stands); a code is typed as well (the one that takes more off applies, and not both).
**Needs:** MEM-23, PAY-17, EVT-43, MEM-3, NTF-1.

### W-124 An admin ends a membership
**Who:** an admin who may assign memberships. **Starts when:** a membership has to stop: a sponsored one before its end date, one assigned by mistake, or a paid one that the hackerspace ends.
1. The admin opens the membership's page and chooses End membership. It is offered for any membership that has not ended and that the import source is not in charge of.
2. They give the reason, which only admins read, and a last day where it is not to end at once. An end only moves earlier: a last day after the end that the membership already has is refused.
3. They reauthenticate (W-108). The membership ends after its last day, and its end is announced once.
4. Ending moves no money, and the box says that it refunds nothing. Where money is to go back, the refund is an act of its own (W-15).
5. Nothing renews after the end. Where renewal was on hold because the last term was refunded or voided, the page says so, and offers Resume renewal to an admin who may run billing, with End membership beside it. An end ends the hold with the membership.

**Ends with:** a membership with a last day and a reason, and nothing more charged for it.
**Goes wrong:** the import source is still in charge of the membership (refused: it is ended there, MIG-25); the membership has ended already (an end at once is answered with the membership as it stands, and a named day is refused); the person wants to come back later (they join again, W-12).
**Needs:** MEM-9, MEM-11, PAY-7, PAY-10, PAY-28, SEC-59, MIG-25.

### W-15 Recording an outside payment, and refunding
**Who:** the treasurer.
1. For cash or a check: open the invoice, record the payment with a note. The paid-through date moves as for any payment.
2. For a refund: open the payment and choose the amount. A refund asks for a reauthentication (W-108): where one is asked, the dialog names the amount and the person. The payment company then returns the money and the ledger gains a refund row. For a refund of the whole of a term's dues, the form asks whether the member's paid-through day moves back, and left as it is offered the day does not move. With a yes the membership's renewal is held from then on: the schedule does not charge that term again until an admin resumes it or the membership ends. Where the membership should also stop, it is ended as a second act (PAY-10, W-124).
3. To correct an invoice: open it and adjust the line, with a reauthentication (W-108). Waiving an amount forgives what is owed of the line, and the payer keeps what the line was for. A void takes the line, or part of it, back, and what was paid of a line voided whole comes back as a credit to whoever paid it (PAY-5).
4. For money that went back outside the system and that no report brought, as cash handed back or a refund made in the payment company's own pages: open the payment and record the refund by hand, with the amount, the day it went back and the reason, with a reauthentication (W-108). What the payment left as credit is taken first, then what it paid of its lines. So a payment made outside that was recorded twice by mistake is undone, with no credit left to spend (PAY-10).
5. For a payment that Wild Apricot took: the import brings it with no id of the payment company's for its charge, since Wild Apricot gives none. The treasurer finds the charge on AffiniPay's own dashboard, by Wild Apricot's invoice number, and gives its id with the refund, with a reauthentication (W-108). The plugin reads that charge first, and gives nothing back unless it is a charge of the payment's amount and currency. The money then goes back through AffiniPay's plugin, which is kept for this and takes no payment (PAY-10, PAY-50).

**Goes wrong:** the invoice is one that the import brought (while its source is on it is never charged here, takes no payment recorded by hand and has no credit spent on it, MIG-23); a refund was sent and the payment company never answered (past a set age since it was first sent it is reported as a fault on every run, until an admin settles it by hand as a stuck charge is, W-5, stating whether the money was given back, PAY-10); a line is voided while a refund of it is under way (the void is refused until the refund is settled, PAY-10); the payment's dispute is open or lost (the refund is refused, W-16); the id given for a payment that Wild Apricot took is one that another payment carries (it is refused), or names a charge of another amount (nothing is given back).

A held renewal is resumed on the membership's page (W-124). No such refund is trusted until AffiniPay's answers on refunds are in and one refund is proven (MIG-11).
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

A payment received for something that cannot be given is refunded at once to the method that paid, with nobody asked, and the payer is told. Only where no refund can be made, because the payment came by no method that takes one or the payment company refuses it, does it wait for the treasurer as below (PAY-24).
1. What could not be applied is kept in the payer's billing, as a credit awaiting a decision. It can be neither spent nor paid out. The payer is told in one message why, and that the rest is held as credit, and no receipt is sent where nothing was applied.
2. The payment appears on the "Payments with no member" list, about its payer, and stays there until it is decided.
3. The treasurer decides. To give back the money, they order a refund of it, whole or in part, and confirm it with a reauthentication (W-108): it goes back to where it came from, out of that credit first and only then from the lines it paid. To keep it, they release the credit, with a reason and a reauthentication, and the next invoice that the payer owes spends it.
4. The payment leaves the list once nothing of it awaits a decision.

**Ends with:** the money back where it came from, or a credit that the payer can spend, and a row on the ledger for each.
**Goes wrong:** a refund of the credit is still under way (a release is refused until it is settled); a credit was released and is then to go back (an order does not refund it any more, and it is paid out as any credit is, PAY-41); the payment paid a line and left the credit beside it (an order that names no lines takes the credit first, so the line that was given keeps its money).
**Needs:** PAY-24, PAY-10, PAY-41, QUE-3, SEC-59.

### W-17 Month end
**Who:** the treasurer.
1. Open the reconciliation for the month: the payments on the ledger beside each payment company's, and, where its API reports them, each payout, the lump it sent to the bank for many payments less its fees.
2. Look into each difference.
3. Nothing stands on the list Accounting postings, and the plugin's page shows nothing of the month waits (W-150). Match each payout's bank line in QuickBooks and prove each clearing account.
4. Run the tax report for the period (W-106), and read the sales at the Square register and on its invoices in Sales made elsewhere (W-103).

For the reconciliation of step 1, Square's and PayPal's payouts are read daily and set beside the ledger in two reports, each difference named. AffiniPay's API reports no payouts, so its list of charges and refunds is read daily and the ledger is compared with it payment by payment, in the same report of differences (PAY-14). The register's sales of step 4 are counted in the tax report, the export and the other money reports that count them (W-103).

**Needs:** PAY-14, PAY-15, PAY-69, REP-4, QBO-7, QBO-8, QUE-3.

### W-90 A member moves to another payment company
**Who:** a member. **Starts when:** they choose a different way to pay on their Billing page in the portal, signed in (W-107).
1. The move replaces a saved method, so they reauthenticate (W-108).
2. They pick the other payment company and enter a payment method in that company's own fields.
3. In one step the new method becomes the one their renewals are charged to. The old method is removed at the old payment company.
4. Nothing else about the membership changes (PAY-45). Their next charge goes through the new payment company.

A card entered from a failed-payment link is W-6. From then on their renewals are charged through the company that holds the method, whichever company held it before (PAY-45 to PAY-47). Square and PayPal are both payment companies of the system, and the payment settings offer PayPal at checkout (PAY-4). Where the payment settings offer more than one company for saving a card, the page shows "Pay with" and the member chooses.

**Ends with:** the same membership, paid a different way.
**Goes wrong:** the new method is refused (the old one stays in use and the member is told); a payment was overdue (it is charged to the new method at once).
**Needs:** PAY-45, PAY-46, PAY-47, PAY-6, PAY-9, SEC-59.

### W-91 The hackerspace changes payment company
**Who:** the treasurer, a system admin, and every member who pays by a saved method. **Starts when:** the board decides to use a different payment company.
1. The new payment company's plugin is installed, set up and tested, and a system admin enables it (W-66).
2. In the admin's Payment settings, a system admin gives the new company a yes where the old one had one, and the old one a no (PAY-4, ADM-18). From then on every checkout and every new saved method goes to the new company. Members who have not moved are still charged at the old one, by their saved method. Nothing is staged in the plugin.
3. If the two companies will hand saved cards over between themselves, that is arranged, and each member's new reference is recorded. Those members do nothing.
4. The hackerspace asks everyone else, in person, to save a method at the new payment company (PAY-9). Each does it themselves on their Billing page in the portal, signed in (W-90), which replaces the old method and orders its removal there.
5. The People list's filter of people with a saved payment method at a company not offered at checkout shows who has not moved. Nobody is charged by both, and nobody loses access because the move is under way.
6. The old plugin stays on, so refunds and disputes on past payments still go through it. Disable refuses it while it keeps a saved method or has anything not settled (INT-15), and a system admin disables it once nothing can come back to it.

Giving the old company its yes again undoes the move.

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
A job reads the register's sales daily and keeps each beside the ledger, with its donation, and the money reports count them (PAY-61).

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
