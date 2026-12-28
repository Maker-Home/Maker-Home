# The glossary

One name per thing, used the same way in documents, screens, the API and code. A thing is called by the name that widely used systems give it, never by a phrase of the build's own, and where the project's word and the usual word differ the entry gives both. A term's rule is its requirement's, cited by id; the entry says only what the word means.

| Word | Meaning |
|---|---|
| **account** | A person's own record as that person meets it: what they sign in to (EVT-4). It is the person record, never a second one, and never a person's money, which is their billing. |
| **action** | A named act a plugin offers on its page, which reaches the plugin through the core's one operation for it (INT-6). |
| **activity** | What a person did and what happened to them, as one list in time order on the person's page (ADM-2). |
| **admin** | A person who signs in to run things: anyone who holds a permission through a role or a certification, paid or not, as against a member; nobody is called staff, and every admin signs in with a second factor (SEC-2). The **system admin** is the role that looks after the system itself. |
| **affiliation** | A record that the organization confirmed a person is a student, an educator or the like, with the day it expires, used for a lower price (MEM-23). |
| **age band** | The range of ages a person falls in, worked out from their date of birth (AGE-2). Each tool, area and program says what a band may do there. |
| **agreement** | A document a person must sign, versioned: the liability waiver, the member agreement. A person is **current** in one when they have signed any version of it and the signature has not run out (AGR-3). |
| **app** | A program that people sign in through: a client, and the admin screens list the clients as Apps. Hardware is never an app (HW-3), and a member's own script uses a personal token (APP-6). |
| **app data** | One JSON object that an app keeps on the server about one person, for its own use (API-27). |
| **area** | The one record for a place that access is controlled to: a building, a room, a zone, or what the hackerspace calls a shop. An area sits inside another or inside none, and one inside none is a building or a site (ACC-29); it lists its certifications (CERT-2) and what a person must have to be there (ACC-30). The API names its shape AccessArea, since area there is the catalogue that permissions are grouped by (PRM-1). |
| **badge** | The rotating code shown on a member's phone (ACC-5). |
| **billing** | Everything one payer pays for, seen together: memberships, recurring items, the payment method, what is owed and what is in credit. A part of the payer's record, worked out when read (P6), and no record of its own. |
| **broadcast** | One message a person writes and sends to one or more mailing lists. |
| **the building's network** | The network ranges that the hackerspace sets as its own, one setting for the whole organization (SEC-60). Being on it grants nothing. |
| **built-in permission** | A permission the code gives and no admin sets: to a person for a record that is theirs by a relationship, or to a member in good standing (PRM-1, PRM-15). |
| **camera barcode reader** | The type of hardware that is a program on the server host watching a camera at a door: a person shows the camera a badge or a session pass, and the program asks the server as a reader does (HW-18). |
| **camera system** | The outside system that holds the recordings of the building's cameras. Linking a person's activity to a recording is a future feature (CAM-1). |
| **capability** | A type of plugin, defined by one interface; its key and its interface are named alike (INT-1). |
| **catch-up** | The scheduled job that brings the search engine's copy back in step with the records (ADM-15). |
| **category** | A name the hackerspace gives a type of program, which the calendar filters on: safety class, meetup (EVT-29). |
| **certification** | A named approval earned by training, "Laser cutter": the one record that a person has completed something and is still current in it. It opens tools and areas and may carry permissions as a role does (CERT-2). A person **holds** it; on the floor people say they are "signed off". |
| **channel** | A way a message reaches one person: email, a text, or a direct message at a chat service, each carried by a plugin (MSG-1). A person chooses the channels each group of notifications goes on (NTF-3), and a message that goes by that choice is sent on their channels, never emailed; email is named alone only where a message goes by email alone. A destination at a chat service is a chat channel. |
| **check against the record** | The last step of a search: each record the engine named is read again, for the caller, by the record's own read (ADM-14). |
| **check-in** | Recording that a registered person arrived. |
| **child** | The person under 18 whom a guardian answers for. The word names the tie to the guardian and not an age band. |
| **class** | A program of type Class: what is taught, by instructors certified to teach it, granting and requiring certifications (CERT-5, CERT-11). The word alone always means the program, never a sitting of it. |
| **client** | A frontend or an app that a system admin has registered to receive people's tokens (API-14). |
| **closure** | A period the board declares the hackerspace closed, as for a storm. |
| **connected service** | Another system or outside service of the hackerspace's that would let people sign in through the member system, a future feature (SSO-2). Never called a tool. |
| **credential** | What a person presents to a reader or to other hardware: the rotating badge, an access card or a session pass, and no other (ACC-4). Also what a caller presents to the API: a token or an integration key (`requirements/api.md`). |
| **credit** | Money held for a payer that they can spend: it comes off their next purchase or dues by itself, or the treasurer pays it out by hand. It is given where money cannot go back to the method that paid (EVT-7, MEM-2, PAY-5, PAY-41), as a referral reward (REF-2), or as a reimbursement the person takes as credit (PAY-75); nobody is offered a choice between a refund and credit. |
| **credit awaiting a decision** | A payment that was received, could be applied to nothing and could not be refunded at once. It can be neither spent nor paid out until the treasurer refunds it or releases it as credit (PAY-24). |
| **custom method** | An operation that none of the standard methods says: a POST whose path ends in its verb (API-10). The word is Google's API design guide's. |
| **database migration** | One change to the structure of the database, written the way Laravel writes them (OPS-11). Called this in full wherever it could be mistaken for the migration, which always means the move off Wild Apricot. |
| **device** | A person's own phone, tablet or computer: what a sign-in session names (SEC-21). Never a tool or a piece of hardware. |
| **directory** | The people the system keeps, each a person's record; the member directory is the members in it. The word alone never means the website directory, and a place on a disk is a folder. |
| **directory sync** | A record that keeps the people in one channel at a chat service in step with the directory or a filtered part of it (SLK-4). A screen names the chat service by the name its plugin gives itself. |
| **display name** | The name other people see, a copy of the legal name until the person changes it (MEM-13). Every person signed in and every integration key is given it beside the person's id wherever a record names the person (SEC-10, API-1); it is never the legal name. |
| **document** | A titled text that the hackerspace writes and keeps in versions, which says who may read it, where it is shown, and whether it must be accepted (CNT-7). |
| **drop-in** | A session of a program whose registration is none: a person just comes (EVT-28). |
| **editable fields** | The personal fields a class's instructors may set for their students, chosen on the class (EVT-1). |
| **enrollment** | One phone's registered badge key. A person can have several (ACC-26). |
| **event** | A program of type Event: Open Make Night, a meetup, a workday. It has no instructor list, no pay arrangement and no certification, and a session of it may name hosts. The word alone always means the program. |
| **first-party frontend** | A frontend that shows the sign-in form itself and passes what a person types to the server (API-13): a registered client whose integration key holds the mark that lets it do so, a **marked key** (API-17). The reference frontend is one. |
| **free month** | A month of a membership for which no dues are charged (PAY-73). |
| **full import run** | An import run that reads the whole source, ends here what the source no longer gives, a conflict excepted, and ends with the comparison (MIG-6). |
| **guardian** | The adult on record for a person under 18, who signs each of the child's agreements beside them (AGR-8) and whose presence a "with a guardian" line asks for. |
| **guest** | A person whom a registered person brings to a session that allows it: counted, taking a seat, not named and with no record (EVT-4). The word is used for nothing else. |
| **hand-over** | An admin passing their device to a person so that person can fill in their own details. A future feature (API-20, SEC-33, ADM-10). |
| **handle** | The value that names one browser's sign-in session at the sign-in part, for a browser that came through a first-party frontend (API-16). Also the browser's handle. |
| **hardware** | What the hackerspace attaches to a tool or places in the building: a reader, a check-in tablet, a wall display, a camera barcode reader. Each piece is a record with a type, and its credential is an integration key made for it and tied to it (HW-2, HW-4). |
| **hook** | A named announcement that something happened, membership.lapsed (INT-7). Never called an event, which means a program of type Event. |
| **household** | Persons whose memberships are paid together by one payer, as on a Family plan. |
| **identity provider** | The system that others trust to say who a person is and whether they are a member; also a single sign-on provider. What the member system would be for the hackerspace's other services, a future feature (SSO-1). |
| **import run** | One reading of an import source and the placing of what it read, dry or real (MIG-3, MIG-6). |
| **in force** | Said of a membership as its import source gives it: the source counts it as held now (MIG-2). |
| **incremental import run** | An import run that brings what changed at the source since the newest finished run, and compares nothing (MIG-6). |
| **instructor** | A person recorded as teaching a session. A class's instructors are the people certified to teach it, and its **active** instructors those chosen as teaching it these days (CERT-11); an event's session names its hosts the same way, from the whole roll. |
| **instructor application** | An ask to be evaluated to teach a class, made with "Interested in teaching a class" (EVT-41). Not an offer to teach, which a person already certified makes for a class or a session that needs a teacher (EVT-18). |
| **integration key** | A named credential for something that is not a person: a script, an outside system, a piece of hardware, a frontend. Also called a key, or an API key (API-22). |
| **interface** | The contract a plugin implements for one type of job: one PHP interface named for the job and ending in Interface (INT-1). PHP's construct in general is written "PHP interface". A word of the code and of these documents, never of a screen, which says what a plugin does in plain words: Payments, Email and chat. |
| **item** | One thing in the Store: a storage tote, a pallet, a donation of a set amount, a donation of any amount. An item is paid once, or recurs, or the person chooses which, and it is a donation or it is not (SVC-1); a recurring item is billed with the dues (PAY-33). |
| **legacy hardware** | Hardware in place that cannot speak HTTPS and calls the server over plain HTTP, for three calls and no other, while a setting allows it (HW-2, SEC-68). It is not secure, and it is kept only until it is removed. |
| **legacy subscription** | A recurring payment that a member set up at a payment company before this system, which the company runs itself (PAY-53). Recorded, never made. |
| **lesson** | One part of an online class: a video, or a SCORM package, a lesson packed as one file in the standard format online lessons are exchanged in (ONL-2, ONL-3). One go at a lesson is an **attempt**. |
| **liability waiver** | The hackerspace's own agreement that a person signs before they use the space, the waiver for short. To the system an agreement like any other, which the hackerspace ticks as required for joining, for classes and events and for the building and its tools (AGR-4). |
| **linked registrations** | A registration and the registrations of the same person that a cancel of it cancels with it, because one rests on the other for a certification on its way (CERT-5, EVT-7). |
| **mailing list** | A named set of recipients, either computed from the roll or subscribed to (MSG-3). |
| **MakerHome** | The name of the system these documents specify. They also call it the member system. |
| **member** | A person who holds a membership. |
| **membership** | One person's holding of a plan over time. |
| **neighbors** | The record before and the record after a given record, in a list as it is filtered and ordered now: what a person steps to from a record's page (ADM-1). |
| **no-show** | A registration whose person neither canceled in time nor was checked in. |
| **nonmember** | A person with no membership: someone taking a class, a visitor, someone a member brought along. Never called a guest. |
| **notification** | A message the system sends by itself because something happened, to the person concerned or to a role. |
| **online class** | A class that holds lessons, so that a person takes it online, in their own time, with no session and no instructor (ONL-1). A class like any other, which may have sessions as well. Next. |
| **outline** | What an import source's list shows of an invoice or a payment: its id, payer, days and amounts, with no lines (MIG-3). |
| **outside system** | A company's or a service's own system that a plugin connects: an email service, a chat workspace, a payment company's servers. Never called a plugin. In code a name for a thing that belongs to one holds the word external, as externalId. |
| **page** | A piece of written content with an audience: everyone, members, a role. |
| **paid in full** | Where a line of an invoice stands when nothing is owed of it and it was not voided whole (PAY-5). A line is never called settled. Forgiving what is owed of a line is **waiving an amount**, never "a waiver", which means only the liability waiver. |
| **pass** | The fixed QR code in the confirmation of a registration made by a person who is not a member (EVT-33); in the API and the code it is the registration's session pass, sessionPass. It checks the person in and may let them through named doors and onto named tools on the day. |
| **payer** | The person whose payment method is charged: usually the member; on a Family plan, one of them. |
| **payment company** | An outside system that takes payments: it holds the cards, the charges, the subscriptions it runs itself and its own register. A payment plugin connects one. In code a name for a thing that belongs to one holds the word provider, as providerReference. |
| **payout** | The lump a payment company sends to the hackerspace's bank for many payments at once, less its fees (PAY-14). |
| **permission** | One named thing a person or a key may do: a resource and an action, view, create, edit or delete, or a named verb, for every record or for one's own (PRM-1). Every API operation requires one and declares it. |
| **person** | Any human the system knows: member, nonmember, instructor, admin. One record per human. |
| **person earning** | One line of what the hackerspace owes a person: an instructor's pay for a session, a correction of it, or a reimbursement (INS-4). Lines are only ever added (P7). |
| **person payment** | A record that money was handed to one person outside the system, by cash, check or transfer, against their approved person earnings (INS-6). Voided with a reason, never removed. |
| **pin** | An announcement kept shown at a destination, such as a chat channel, from its start to its end (MSG-12). How a transport keeps a pin is its own. |
| **plan** | A type of membership: its price, term and what it grants. Wild Apricot's word for it is a level. |
| **plugin** | An installable folder that connects one outside system to the core: a manifest and the classes that implement one interface (INT-2). It is on or off, and nothing else is its state (INT-15). Never the outside system itself: PayPal is a payment company, and the PayPal plugin connects it. Other tools' plugins are named with their owner, never alone. |
| **points** | What a counting violation adds to its person's tally; a person's points now are the sum over their counting violations, worked out when asked (VIO-3). |
| **portal** | The member-facing part of the reference frontend. |
| **pricing level** | One of the ways a program is registered for, which widely used systems call a ticket type or a registration type: Regular and VIP, a class with one of three kits. Each has its own prices and materials fee, and a person registers as exactly one (EVT-43). |
| **private photo** | A photo of the person that only the person, admins and the instructors who see the person through a class see; the organization takes it in person (MEM-13). |
| **private session** | A private use of an area, a session of an Event program, which the public calendar shows only as a block (EVT-26). |
| **program** | What the hackerspace offers on its calendar, of one of two types, Class or Event, holding what is true of every session of it (EVT-1). The software sense of the word always carries its owner: a reader's program, a Go program, the referral program. |
| **purchase** | What a person buys before an invoice exists, a seat or a membership, paid by a checkout, which is one attempt to pay at one payment plugin (PAY-24). Never called an order, which means an instruction that waits to be carried out. |
| **reader** | The type of hardware at a tool or an area that scans a credential and asks the server. To the API it is an integration, as all hardware is (HW-2). |
| **reauthentication** | A person proving again who they are when an action asks for it (SEC-59); a screen says "confirm it is you". A **standing reauthentication** covers every action that asks for one for a set time, and an action that changes how the person signs in asks **each time**. |
| **recovery case** | The open record of one renewal that failed, or was invoiced and not paid, until it is paid or the membership ends. |
| **recurrence** | The rule by which a session repeats, in the calendar standard's terms: how often, on which days, and when it ends (EVT-15). |
| **recurring** | The list, shown with a person's membership, of every recurring item they have: a storage tote, a monthly donation (POR-20). |
| **reference frontend** | The example PHP web application: public pages, portal and admin screens. The first-party example of a client, and not the only one the API is built for (`reference/architecture.md`). |
| **referral** | A member's bringing of a new member, recorded when the new member joins through the member's referral link or code (REF-1). |
| **referral reward** | What the referring member is given once a referral qualifies: credit or free months (REF-2). |
| **registration** | One person's seat at a session. |
| **registration panel** | The part of a session's own page, as the reference frontend draws it, where people register: the side for a person who is not a member and the side where a member signs in (`reference/architecture.md`). Also the panel. |
| **reimbursement request** | A person's ask to be paid back for something they bought for the organization, with a picture of the receipt (PAY-74); approved, it is paid out or given as credit (PAY-75). A reimbursement is never income (PAY-79). |
| **renewal** | Extending something for another period: a membership or a recurring item by its next payment, a certification by its refresher. |
| **requirement** | What a person must have: to be in a place, listed on the place's area (ACC-30), or before a certification is granted to them, listed on the certification (CERT-15). These documents also call each of their own numbered statements a requirement; with an id, as "the requirement CERT-15", the word means the second. |
| **resource** | What a permission is about, named as the API's path names it: a person, an invoice, a session. |
| **review** | One person's answers about one session of a class they attended (EVT-47). Never called a survey. |
| **role** | A named list of permissions given to a person by appointment: treasurer, shop steward. It may need certifications, and then counts only while they do (PRM-7). |
| **room** | An ordinary word for a place a session happens in. In the member system that place is an area, and a room is no record of its own (EVT-25). |
| **roster** | The list of a session's registered people as its instructors work it, and, through a class's roster scope, the other people its instructors see (POR-12, EVT-1). |
| **roster scope** | Which people a class's instructors see, chosen on the class: People registered for their sessions, or Members who have not completed the class (EVT-1). |
| **roster type** | Which page a session's instructors use for its people, chosen on its class: Standard roster or Onboarding (EVT-1). |
| **rule** | A plugin's typed say inside a decision, such as an extra access rule (INT-10). |
| **run** | The sessions that one recurrence made, each a session of its own (EVT-15). |
| **sample set** | The made-up people, plans, programs, sessions and money among the sample data that a development site loads (OPS-38), beside the sample admin and what a development site needs to run (OPS-37). Loaded on a development machine and nowhere else. |
| **scope** | The named list of operations a token is good for: everything its person may do, or less (API-24). |
| **search document** | What the search engine's copy holds of one record. Always written in full; the documents of one type are a **collection** (ADM-14, ADM-15). |
| **search engine** | A service of the system's own that keeps a copy of what can be found and answers one search across every type of record (ADM-13). |
| **search group** | The results of one type of record in a search's answer, under their heading: People, Sessions, Invoices (ADM-13). |
| **second factor** | A second proof at sign-in: a code from an authenticator app, or a passkey or security key (SEC-2). |
| **section** | One typed part of a plugin's page, as the contract names it: the core's problems, settings and facts, a capability's own, or a text, a table, a form, actions or facts the plugin describes (INT-6). |
| **service of the system's own** | A program that the install runs beside the server and that only the server reaches: the search engine is the first (SEC-65, OPS-6). It is not an outside system, and it has nothing to do with an item a member pays for. |
| **service provider** | Laravel's class that wires up one part of an application. Always written in full; provider alone is used only in code, for a payment company. |
| **session** | One dated sitting of a program, which reads its name, prices and seats from the program at each answer (EVT-1). One person's use of a tool is a **tool session** (ACC-9), and one browser signed in is a **sign-in session** (SEC-21), each always written in full. |
| **session request** | A person's ask for a session of a program, or a suggestion of a program that does not exist yet (EVT-17). |
| **shop** | What the hackerspace calls a part of the building with its tools: the wood shop. In the member system it is an area, and no record of its own (ACC-29). |
| **shop steward** | The admin responsible for an area and every area inside it, with the tools and the hardware there, by a role limited to that area or a certification of it (ACC-29, PRM-5). Also the area's steward. |
| **sign-in session** | One browser signed in as one person, from the sign-in until it ends (SEC-21). A session alone is a dated sitting of a program. |
| **signature request** | An ask for one person's signature of one document at one session, made at check-in and given as a code on a screen or a link by email (AGR-6). One signature spends it. |
| **site text** | A short piece of the hackerspace's own words that the system shows in a set place, such as the reasons to join: a setting of the organization, not a document (CNT-7, OPS-9). |
| **sponsored membership** | A membership an admin assigns without charge, with a recorded reason (MEM-11). The only membership without charge. |
| **status** | Where a membership stands right now, from pending to ended (MEM-6), always derived (P6). A member whose status is good is in good standing. |
| **store** | The pages where a person takes or gives what the hackerspace offers beyond dues and classes, and where an admin keeps the list of it: the Store (POR-20). It holds items paid once and items that recur. |
| **student** | A person an instructor sees through a class: registered for a session of it, or a member who has not completed it where the roster scope says so (EVT-1, PRM-15). |
| **task** | One thing that needs a person, on a list a role works. It is there because of a fact and leaves when the fact changes (QUE-2). |
| **task list** | The tasks of one type of fact, named by its key, given to the roles that work it (QUE-3); the home heads them "Needs Attention" (QUE-1). Queue alone is no word of this project: the server's lines are the **job queue** and the **webhook queue**, in full. |
| **threshold** | A number of points at which the board is asked to act: the suspension threshold and the ending threshold (VIO-4). Reaching one applies nothing by itself. |
| **tip** | Money that a person chooses to give the instructor of a session they attended, passed on to the instructor. A future feature (FBK-5). |
| **token** | The signed value that stands for a signed-in person at the API (API-15). A **personal token** is one a member makes for their own scripts (API-18). |
| **tool** | A physical machine that people use in the shop and that access is controlled to: a laser cutter, a table saw. A record of its own, in an area or in none (ACC-29). |
| **type** | What sort of thing a record is, from a fixed list: a hardware's type, an invoice line's type. Never called a kind, in the API, the code, the database, the screens or these documents. |
| **unit** | One numbered thing that an item hands out: tote 14, pallet 3 (SVC-12). |
| **verb** | The last word of a custom method's path, and always the action of its permission: publish, refund, merge. |
| **violation** | A record that a person broke a rule of the hackerspace, of one violation type, with what happened and the evidence (VIO-2). It counts for its type's points while its type's days run. Never called an incident, an infraction or a strike. |
| **violation type** | One entry of the catalogue of the rules a violation can break, Safety violation, Harassment (VIO-1): its points, how long it counts, and whether the person is told. |
| **volunteer** | A person who gives their time to the hackerspace and holds no role in the system. The word never means an admin and names no type of membership (MEM-11). |
| **walk-in** | A person whom an instructor or a host lets into a session at the door, by scanning the walk-in code on the instructor's card to register and pay on their own phone (EVT-40). It is not the session pass, which a person already registered shows. |
| **webhook** | A hook delivered to an outside URL, or a call an outside system makes to us, which in code is an incoming webhook (INT-9). |
| **website directory** | The list of members who chose to be listed, shown to other members (DIR-1). |
