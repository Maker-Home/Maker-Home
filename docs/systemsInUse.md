# The other systems in use

What the hackerspace runs beside Wild Apricot, what each is used for today, and what happens to it.

| System | Used for today | What happens |
|---|---|---|
| Square | Storage fees, the store, donations | Becomes one of the payment companies. The store stays in Square, and what is taken there is read into the member system and kept beside its ledger. Storage moves into the member system as a service (SVC-1), and the member system takes donations itself (PAY-18). |
| PayPal | Legacy members' dues, through subscriptions that PayPal runs itself | Stays for them. The member system records each payment PayPal reports, and they can move to a saved card when they choose. Also a payment company for one-time payments. |
| The legacy PayPal program | Receives PayPal's notifications and keeps each member current in Wild Apricot. It records no payment there: only the member's last paid day moves | Replaced by the member system, which records each payment (PAY-54). |
| AffiniPay | The payment company Wild Apricot charges members' cards through, in an account the hackerspace owns. Wild Apricot starts each renewal itself, from a card that it holds | Kept, to refund past payments. It cannot charge those cards without Wild Apricot, so it takes no new payment: its plugin is on, the payment settings offer it nowhere, and it is named for the refunds of Wild Apricot's payments (PAY-50). |
| QuickBooks Online | The treasurer's books | Stays. It gets the plain file and a direct export (PAY-15). |
| Slack | The main channel for members and admins | Stays, and becomes a first-class place the system reaches people (SLK-1). |
| Online learning site (Moodle) | At least one certification's video and quiz | Stays. Passes are reported in through a plugin (CERT-14). Once MakerHome gives online classes itself, its online classes can move there (ONL-1). Question 24. |
| Wiki | Policies, tool pages, how-to | Stays. The member system links from a tool to its page on the wiki. |
| Shared drives | Release forms, manuals, the storage policy | Signed release forms come into the member system (AGR-7). The rest stays. |
| Text message service | Announcements and reminders to people who opted in | The member system sends its texts through a plugin, and Twilio is the first (MSG-9). Still to find: which service sends texts today, what it sends, where its record of who agreed is kept, and whether it is already a Twilio account that the hackerspace holds (question 34). |
| Access card system | Reads the access cards and looks them up in a database of its own | Its readers stay at the doors and ask the member system's access check themselves, over plain HTTP, until they are replaced (ACC-21, SEC-68). Most likely retired over time (ACC-22). |
| The public website | Information, links to join and to classes | Stays, and can embed the calendar (EVT-16). |
