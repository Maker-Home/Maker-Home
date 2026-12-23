# Open questions and proposals

What waits for the project lead's answer. A question keeps its number for good, and a proposal its R number, so a citation never shifts. An answered question is written into the requirement that holds the answer and removed from here. Until a proposal is answered, the requirement named beside it stands as it is written.

Each question carries a mark saying who answers it, and when:

| Mark | Meaning |
|---|---|
| **Back end** | The answer shapes how the server is built. These are asked first |
| **Setting** | The server allows every answer, and the choice is made later: by an admin configuring the system, or by whoever designs a frontend. Not asked now |
| **Migration** | Needed before or during the move off Wild Apricot, not to design the server |
| **Project** | About the project itself: who, where, what it is called |

A proposal carries no mark: it is asked when its requirement is next touched.

## The project

- **3** (*Project*) **What are the worst problems with Wild Apricot today,** as the people who do the work see them? Membership and billing matter most and are built first; the rest orders the work inside each phase.
- **4** (*Project*) **How big?** Members, people on record, doors and tools to control, people who will act as admins.
- **5** (*Project*) **Who builds it, who runs it, and on what budget?** Volunteers, a contractor, hosting costs.

## Members

- **8** (*Setting*) **Plans.** Confirm the list of plans (Regular, Family, Supporting; monthly and yearly) and what each includes. Is there a minimum age?
- **30** (*Setting*) **The liability waiver.** Where are the signed ones kept today? Which programs do not need one? How long must signed waivers be kept after a person leaves? *Recommend:* forms on paper today are recorded against their person, with nothing uploaded (AGR-7).
- **101** (*Setting*) **In what form does the website directory come back?** Its pages are out of the reference frontend for now (DIR-1). The project lead's lean, which is no rule yet: most likely instructors and directors, and by opt-in only. Who is listed, who reads it and what an entry shows are decided with the answer.
- **R188** An agreement required for membership holds a membership at pending only until each agreement so required on the day its cover began has been signed once. A signature that later stops counting leaves the member not current and still in good standing (MEM-6).
- **R207** A household's membership belongs to the household. A person's status through it is read from their place in the household on the day asked, the payer's included. A payer who leaves loses status through it from their last day, and the membership stays with the household and its new payer (MEM-2, MEM-6).
- **R480** A change of a profile field to a visibility that more people see is refused while the field has values: the admin retires the field and makes a new one. A change to a narrower visibility goes through. Retiring a field removes its values, through the audit path, in the same change, and the answer says how many. The listing says which of a person's values the website directory shows (MEM-13, DIR-1).

## Store

- **14** (*Setting*) **Store items.** Answered in part (SVC-6, SVC-15): admins are told at expiry, and a unit is cleared after the item's days to clear. Still to answer: Which items exist besides totes and pallets, and how many units of each? For a member who pays by the year, is a tote offered by the year by default, with monthly as a choice? How long is a storage item's grace? *Recommend:* yearly by default for a yearly member, to avoid twelve small charges; a 14-day grace period.

## Payments

- **56** (*Setting*) **What is taxed.** For the treasurer's accountant, using the table under PAY-65: is a class's materials fee taxable, is the hackerspace registered to collect, and does anything else it charges need tax? *Recommend:* start with what Wild Apricot taxes today (MIG-40) and nothing else, and switch on class materials once the accountant confirms.
- **R442** An invoice that an import brought is never charged here, never takes a payment recorded by hand and never has credit spent on it, while its source is on. Whether such an invoice may be waived or voided here meanwhile, and when credit that an import brought may be spent, are not yet ruled (MIG-23, PAY-5, PAY-19).

## Certifications

- **24** (*Setting*) **Certifications.** Answered in part (CERT-4, PRM-7): who may grant one by hand is whoever holds the permission to grant it, within its area or its class, and a certification that carries permissions is granted only by a person who holds them through a role, never to themselves. Still to answer: Which expire, after how long? Does an expired first certification switch off the one built on it? How long before it expires can a certification be renewed, and how long after? Should regular use of a tool count as a refresher? Does the online learning site stay, or do its classes move into the member system once it gives online classes itself (ONL-1)? *Recommend:* renewal opens 60 days before and stays possible for 90 days after, then the full class again; expiry set per certification; an expired prerequisite does not switch off what was built on it; use does not renew at launch; the online learning site stays and reports passes.
- **116** (*Back end*) **Does switching a certification's requirement off ask a reauthentication?** Taking the ID check off an area's list asks a recent reauthentication, as every change to what an area requires does (ACC-30); taking a requirement off a certification asks the permission to manage it and nothing more (CERT-15). The two acts loosen the same check. *Recommend:* a change to a certification's requirements asks a recent reauthentication, as a change to an area's does, and CERT-15 says so.

## Access

- **18** **Who looks after the access card system today, and is anything on a machine controlled today?**
- **19** (*Project*) **Does a microcontroller version of the reader follow** the Raspberry Pi running the reference reader (ACC-23)?
- **114** (*Back end*) **Which of the reference reader's own proposals does the server adopt?** The reader keeps three as its own, each marked to confirm in its code: an optional layout in the access check's answer, naming how the answer is shown; the request naming which tool a reader with several is asking about (ACC-20), until which the device in its settings is kept but not sent; and a link with a note on a device's waiting screen, so a refusal for a missing certification can show the session to sign up for. *Recommend:* adopt the third, since the waiting screen already carries the link and the refusal only reuses it; decide the first two with ACC-20.
- **R7** Offline: refuse by default, a cached list for chosen doors, never open (ACC-11).
- **R520** A reader inside the building has a source of time with the internet down (ACC-23, HW-15).
- **R592** A person stays on the roster of who is in the building for four hours after their last allowed scan, a setting. Each is named by their display name, shortened to fit (HW-10).

## Events

- **25** (*Setting*) **Session requests and teachers.** Can nonmembers ask for a session, or only members? Are instructors paid a share of the fees of a class? *Recommend:* anyone can ask; what instructors are owed is recorded here and paid outside.
- **27** (*Setting*) **Class money.** The standard refund policy, and what happens when too few sign up.
- **28** **Which social networks does the hackerspace post events to?** A fact to find; events are posted as prepared text that an admin posts (EVT-38).
- **47** (*Setting*) **Waitlist offers.** How long does a person have to confirm a seat? After how many missed offers are they taken off the list? How close to the start does the offer go to everyone at once? *Recommend:* 24 hours to confirm; they stay on the list however many they miss; everyone at once inside the last 24 hours.
- **R404** Publishing asks a complete session: an end that has not passed, a place, and, where registration is here, a member's price on its program, with a nonmember's price unless it is for members. A published session is not taken back. It is canceled (EVT-1, EVT-8).
- **R569** The number of guests that one registration may bring is set on the session, and is none by default. It is taken only by a session with no price, that does not ask the agreements of its place (a session of an event whose program does not ask agreements), has no age line and needs no certification: at any other, each person registers by name. A registration states how many guests it brings, up to the session's number, and each takes a seat. A guest is not named and has no record. One check-in of the person checks in their guests with them. The number stored is the one set. The limit in force is worked out: 0 while anything stands in the way. A change is judged for guests only where it sends a number above 0, so a change of anything else never strands it, and a program's agreements turned on takes its sessions' guests to 0 until they are turned off. Guests registered already stay when a program's agreements are turned on afterwards: their registrations keep them, and no new guest is taken (EVT-4, EVT-5).
- **R624** Proving a registration's address. The press of the button in a purchase's confirmation acts once, for every registration of that purchase: it marks the address proven on each, and confirms the email address on the buyer's record. Where no record signs in with that address, it becomes the buyer's sign-in address, so that record is their account (EVT-4). Where one record signs in with it, the buyer's new record is merged into that one by the system, and the record on file and its sign-in are kept. The merge writes into the record on file what the buyer typed: the date of birth and the emergency contact where that record had none, each child typed, as that person's child, and each signature typed for the purchase, which then counts as that person's. The confirmation and the page say none of this, and name nobody. Where the merge is refused, as for two dates of birth that differ, both records stand and the pair is among the possible duplicates for an admin (MEM-14). The press signs nobody in: the person then asks for a sign-in link as anyone does. Opening the link changes nothing, and a second press changes nothing. The press gives a first sign-in address to a record that has none, and changes no address that a record signs in with (SEC-32). Whether the address is on file is asked of the one rule that joining uses (MEM-4), so a record that the move brought, which signs in with no address yet and holds the address confirmed, counts as on file here too (EVT-4, SEC-32).
- **R635** What a seat as a purchase leaves open. What the program asks of a buyer and was not typed is refused as an invalid argument, and a child the caller may not register as an unknown reference, as a member's registration answers. A buyer under 18 is asked no agreement, so signing one is refused where the plan said that a guardian is needed, and they are registered all the same. A registration that a purchase makes names its invoice once its first line is paid. The link that manages a registration still works after a cancel, and reads the registration as canceled. It stops once the press that proves the address has merged the buyer's record away. Three rare cases leave a seat's payment as a credit awaiting a decision (PAY-24): a person on record registers with their saved card between the checkout's order of the charge and its success; a child named on the purchase is merged or removed before the charge succeeds; and a child typed turns 18 before the charge succeeds. Whether a member's registration should refuse a person whose seat purchase is open is open (EVT-4, EVT-6, PAY-24).
- **R678** An online class has one lesson or several, in an order, each a video or a package. The other choice is one lesson to a class, which is less to build, and then a video followed by a quiz is two classes, the second requiring the first's certification (ONL-1).
- **R679** A package that launches several items in an order of its own is refused, and sequencing between a package's items is not built. A package that launches one item is taken (ONL-3).
- **R680** Nothing is charged for taking a class online. A class's prices are for its sessions alone (ONL-1).

## Messages

- **33** **Which plan is the Slack workspace on?** A fact to find, since it decides what Slack's API allows (SLK-3, SLK-4).
- **34** (*Migration*) **Which service sends texts today,** what does it send, where is its record of who agreed kept, and is it already a Twilio account that the hackerspace holds? A fact to find in the first stage of the migration.
- **35** (*Setting*) **Mailing lists.** Which lists exist today and who may send to each?
- **110** (*Back end*) **Does the welcome to a new member go to both addresses,** where the member has a separate address for messages? It is told through the same receivers as a security notice (MSG-2, MEM-21), so it reaches the address they sign in with as well. *Recommend:* leave it: one extra copy of one message, and the member surely hears.
- **R388** A phone number that the import brings together with a consent to texts counts as confirmed, as an address that the import brought does (SEC-14). One brought without a consent does not (MSG-11, SEC-14).
- **R491** The hook for an export is announced for every recorded export, with its path, ids and counts. The board's notice goes for the two acts a person makes with a reauthentication: the download of a report that holds personal data, and a schedule made that sends a report holding personal data. It does not go for each send of a schedule (SEC-59, NTF-5, REP-7).

## Portal

- **45** (*Setting*) **What is on the members-only pages today,** and roughly how many pages and files?

- **115** (*Back end*) **A record's page: links to its sections, or tabs?** The asked design (`reference/architecture.md`, and the overview's row) says a record's sections stand on the page with the head linking to each, everything shown when the page opens, and tabs only between separate lists. The coding standards' Pages section and the code draw a record's sections as tabs under the head, one at a time, every section on the page with script off, held by `RecordPagesTest`. Recommended: tabs, as the code stands, and the asked text reworded to say so.

## Permissions

- **52** (*Setting*) **Starting roles.** Which roles should exist on the first day, and which permissions each holds? *Recommend:* the starting table under PRM-3, corrected by the board.
- **R25** The permissions that few hold; an age band is a limit that no role lifts; the starting table of roles (PRM-3, question 52).
- **R35** Who holds the permissions added to those that few hold (PRM-3, question 52).

## Admin

- **36** (*Setting*) **Reports.** What do the board and the treasurer look at each month today? Those come first.
- **R559** No list of ids is kept in the browser for stepping, and nothing is kept on the server. Every step draws a whole page on the server, and the neighbors are read in that same request, so a list kept in the browser would save nothing that a person feels. It would also leave people's ids in a browser's store after a sign-out, which clears what the portal kept on the device (API-4) (ADM-1, P6).
- **R614** The names of the API, the code, the database and the pages that have no usual name on record, still to be put to the project lead under the rule of ADM-16: `includeWaiting`, `grantedPermissions`, `madeBy`, `makeIntegrationKey`, `words`, `whoCanCome`, `yours` and `ways`. Where no usual name is found for a thing, its name is put to the project lead before it is built, and no name is kept for being plain (ADM-13, INT-14, HW-4, SEC-20, PAY-11, OPS-12, OPS-16).

## Security

- **37** (*Setting*) **Privacy.** Is being listed in the website directory each member's choice? How long is the access record kept? Where is the final archive of Wild Apricot kept, who may open it, and for how long? *Recommend:* website directory by opt-in only; access record kept 12 months.
- **54** **What does Cloudflare's tunnel cost** on the plan the hackerspace would use, and what can Cloudflare read on it (SEC-53, SEC-56)? To confirm before it is set up.
- **57** (*Project*) **What are the two host names,** and do they sit under a registered name of the member system's own? There is one host name for the whole frontend and one for the server, which serves the API and the sign-in pages (SEC-19), and the server's is never changed afterwards (API-13). A browser treats every host under one registered name as the same site, so a fault in the wiki or the public website could reach into the member system if they share a name with it. *Recommend:* a registered name of its own, apart from the wiki and the public website, chosen with the system's name.
- **117** (*Back end*) **The bar of a page's calls on a production site.** The design asked that the bar the reference frontend shows of the calls a page made be drawn only where the frontend runs in development, and that nothing of a call be kept where it does not. The code draws it on any site for a signed-in person who turned it on in Preferences, lists only that browser's calls with every credential masked and no secret, and keeps what it keeps on the frontend's server for that browser session alone, for a short time; SEC-19 says what the code does. *Recommend:* the code's way, since what is kept is bounded, masked and never another person's, and a production site gains a way to follow a fault.
- **R27** A sign-in session lasts while it is used, a year idle. An admin's powers last thirty days after the second factor, and seventy-two hours idle: the organization's choice, longer than NIST SP 800-63B-4 asks for AAL2 (`sources.md`), since admins work from trusted machines, every write is audited and Sign everyone out stands for an incident, and a prompt every hour teaches people to type a code without thinking (SEC-21).
- **R48** The working tables as they now stand: Laravel's own tables, and the tables that hold the working state of what phase 1 builds. Each addition to the list is a review point, and these are still to be reviewed (AUD-1).
- **R119** The check for breached passwords is asked of one small contract when a password is chosen, and a stand-in that knows none fills it until a source is chosen. Which source fills it, a list kept on the server or an outside lookup behind a plugin, is still to confirm (SEC-20).
- **R200** The deletion of a person's details is built once every type of record exists, after phase 4, and after question 37 has said what is kept (SEC-5).
- **R368** An audit entry keeps the names it was written with. When a table, a field, a record's type, a permission or an operation is given another name, no entry is rewritten and no alias joins the two names. A record's history under its new name starts at the change, and the entries before it are found under the name they hold (AUD-1).
- **R424** An action that changes how the person signs in asks for a reauthentication each time: changing the password, changing the sign-in address, setting up or removing a second factor, and making new recovery codes. A change of password or of sign-in address asks for the password in use as well. A reauthentication given for one of these counts for that one call and never stands, and a standing reauthentication never covers one (SEC-59, API-13).

## Operations

- **R84** Two server commands, to be confirmed: `mh backup restore`, which restores a named backup into a named empty database and refuses the live one, and `mh backup decrypt`, which writes a backup's decrypted contents to standard output (OPS-35, `codingStandards.md`).
- **R156** A server command, to be confirmed: `mh db disk-probe` prints the statements by which a database superuser installs the disk probe and lets the server's account use it. It writes nothing itself (OPS-11, `codingStandards.md`).
- **R522** Six people of the sample set can sign in, with a password that the command prints beside the sample admin's, so that a developer sees the pages as a member in each status does. They exist on a development machine only, since the samples load nowhere else, and the command says so where the site is reached from other machines. This reaches past OPS-37, which names the sample admin alone (OPS-37, OPS-24).

## Migration

- **2** (*Migration*) **What outside Wild Apricot reads from it through its API?** Each one becomes a plugin or a webhook, or is dropped (MIG-1).
- **38** (*Migration*) **What history comes across?** How many years of payments and events?
- **39** (*Migration*) **Cutover.** Is there a point in the year that matters, such as Wild Apricot's own renewal? Whether the move goes in stages or in one cutover is decided when the build is done, and the migration plan stands until then.
- **43** (*Migration*) **Who starts each renewal today?** In the AffiniPay dashboard, do members' renewals appear as recurring charges on a schedule, or only as separate charges against saved cards? If AffiniPay holds schedules, each one must be canceled as its member is switched (MIG-14). Found for one renewal, read on the gateway's dashboard: Wild Apricot started the charge itself, from a card it holds, with no schedule at the gateway behind it. To confirm for every member, from the account's list of recurring charges.
- **50** (*Migration*) **Elections after Wild Apricot.** The vote is not part of the member system (VOT-1). How will the board run an election once Wild Apricot is gone, and can shutdown be kept clear of an election?
- **55** (*Migration*) **Legacy PayPal subscribers.** Are they asked to move to a saved card by a date, or left until they stop of their own accord? Is a rate from years ago honored? *Recommend:* ask them in person, with no deadline, and honor what they pay, until few are left; then the board sets a date.
- **96** (*Migration*) **How long is the AffiniPay account kept after Wild Apricot's last charge through it?** Its plugin stays on until nothing can still come back to it (PAY-50). *Recommend:* until a refund of its last charge is no longer allowed and no dispute on one can still arrive. How long that is, is to confirm with AffiniPay (MIG-11).
- **97** (*Migration*) **Whose payment is used for the one real refund that proves AffiniPay's plugin?** A payer who agrees to have part of a past payment given back (MIG-11). *Recommend:* a board member's.
- **98** (*Migration*) **Does Wild Apricot hold a recurring donation?** A donation that recurs there is charged from a card that Wild Apricot holds, as a renewal is, and that card is not taken over either (MIG-11). If there is one, the hackerspace asks its donor in person to give a card again for it (PAY-18). To find on the account.
- **113** (*Migration*) **Should Wild Apricot's webhooks nudge the import?** Wild Apricot sends a notification for a change to a contact, a membership, a renewal, a level, an event, a registration, an invoice, a payment, a refund or a logged email, carrying the ids of what it is about and no record (`sources.md`). A notification of a renewal or of a membership switched off could start a refresh of the one person at once, or an incremental run, in place of waiting for the next due run. *Recommend:* not now. The schedule brings a change within minutes, the import pulls one way and nothing syncs back, and a webhook would be a second trigger of the same run with an address to protect and a sender to prove (OPS-13). Reopen if the minutes between runs turn out to matter at a door or a class, or if the account confirms that a renewal or a suspension moves nothing an incremental run reads.

## Ideas held for later

- **44** **Which connected services sign in through the member system first?** Not needed until the feature is built (SSO-1). For that day the recommendation stands: the wiki, then the online learning site, then Google accounts for the admins who have one.
- **51** **Which library or server carries sign-in for the hackerspace's other services?** None is chosen (SSO-10). The three ways to build it are in `futureIdeas.md`; the choice is made with the feature.
