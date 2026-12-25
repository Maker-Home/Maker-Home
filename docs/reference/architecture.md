# How the system is put together

The parts of the member system, what each is for, how a request goes through the API, what the reference frontend is and is not, how work runs outside a request, and what a member building on the API can lean on. The rules are the API ids in `requirements/api.md` and the OPS and SEC ids; this page explains how they fit together and why, and cites them.

## The components

```
 Visitors          Members             Admins         Hardware             Other clients
 (public)       (phone, desktop)                    (readers, screens)    (scripts, apps)
    |                 |                  |                  |                   |
    v                 v                  v                  |                   |
 +----------------------------------------------+           |                   |
 |  Reference frontend (Laravel, Blade)         |           |                   |
 |  public pages | member portal | admin screens|           |                   |
 +----------------------+-----------------------+           |                   |
                        |  HTTPS, JSON                      |                   |
                        v                                   v                   v
 +---------------------------------------------------------------------------------+
 |  Sign-in part     checks every password; serves its own pages to other clients  |
 |  API  /api/v1     the only way in: permission, rate limit, input check, audit   |
 +---------------------------------------------------------------------------------+
 |  Core: people, memberships, the Store, ledger, certifications, access decision, |
 |        programs and sessions, notifications, mailing lists, reports, search     |
 |  Plugin registry   | Hooks (outbox) | Rules | Jobs and scheduler | Audit        |
 +------+----------+----------+----------+----------+----------+----------+--------+
        |          |          |          |          |          |          |
  Payment    MessageTransport SessionPublisher Accounting  Challenge  Backup      Storage    ImportSource
  Interface  Interface        Interface        Exporter    Interface  Destination Interface  Interface
                                               Interface              Interface
    PayPal     SES email        Google Calendar  QuickBooks  Turnstile  Folder      Local disk Wild Apricot
    AffiniPay  Slack
    Square     Twilio text
```

Both parts are built on Laravel. The **server** is an API-only Laravel application: the API, the sign-in pages, the core, the plugin registry, a job queue with workers, and the database, which is PostgreSQL from the start. It serves the API, the sign-in pages and the published contract's documentation page (API-9), and no other page. The **reference frontend** is a second, thin Laravel application that can run on the same machine or another: its pages are Blade templates, Laravel's page templates, styled with the Tabler kit, which is built on Bootstrap, the base chosen for the first frontend. The two are separate applications in separate folders of one repository, and they share no code (`codingStandards.md`, Repository layout): the frontend's API client is generated from the contract (API-1), as any other client's can be. Naming, folder layout and formatting follow Laravel's conventions, checked by a formatter and a code checker; the rules of substance, everything typed, a doc comment on every function, derived not stored, one audit path, prevention not janitors, nothing names the organization, are the project's own, and `codingStandards.md` says where the two part.

The server runs inside the building, so doors and machines keep working when the internet is down (P9), and the frontend, the sign-in pages and the API are all open to the internet from the first day: people outside come in through a tunnel that the server opens outward (SEC-53), and no operation is limited to the building's network (P12). The frontend's three faces are served together on one host name, the frontend's, and the server's API and sign-in pages on another, the server's (SEC-19). **Hardware** and every other client talk to the same API, each with a credential of `reference/identityAndSignIn.md`: a reader is an ordinary integration with a key, and nothing is built for one type of device (HW-2, API-11).

One organization per install. The system is built for Tampa Hackerspace alone, and nothing in the code says so: its name, branding, addresses, plans, policies and wording are settings or data (OPS-9), so another organization could start an instance of its own by configuring it, and a second organization means a second instance. The one exception is the sample set a development site loads, which is styled after the hackerspace (OPS-38).

## The API, from both ends

The API has to serve two very different callers well, and it is designed from both ends.

| | The simplest caller | The most demanding caller |
|---|---|---|
| Who | A reader at a door or a machine, holding the key that the system made for it | An outside service that trusts the member system to say who a person is |
| What it sends | One scanned credential: the number from a barcode, a card, or the badge on a phone | A person arriving to sign in |
| What it needs back | One answer: may this person use this tool, true or false | Proof of who the person is, and what they are entitled to |
| How much of the API it must implement | One request | A published standard, so nothing is written specially for it |
| Where | The access check (ACC-8, API-11) | Sign-in for the hackerspace's other services, a future feature (SSO-1) |

Everything else in the API sits between these two. If either end stops being easy, the design has gone wrong. What holds the middle together: one contract generated from the code (API-1), one version that only grows (API-2), one error shape (API-3), idempotency keys where a repeat would cost something (API-4), lists paged by cursor and cut to the caller before the page (API-5), reads shaped for the client, whole where that makes sense and by include where not (API-25), and a version tag on every record so that a save is made from the version it was drawn from (API-26).

## A request's path through the API

The API layer is middleware, and its order is fixed in one place, the server's bootstrap. Every request takes the outer steps; a request to an operation then takes the operation's steps, each a declaration on the route and the step that enforces it (API-10), so a declaration cannot be stated and not enforced. Nothing a caller sends is looked at before the steps that need nothing of it.

```
 every request
   timing of the answer -> connector listener marked secure -> OAuth terms at the two
   standard addresses -> request id and log line (LOG-2) -> origin rule -> time limit ->
   no-store (SEC-62) -> plain HTTP allowed only for legacy hardware's three calls (SEC-68) ->
   size limit (SEC-48) -> the connection and its address (SEC-54)
       |
       v
 an operation
    1  who is calling: token or key, checked in one place (SSO-14)
    2  the caller's address, believed from a frontend's key alone (API-17, SEC-54)
    3  a key's allowed networks (API-22); the rule for legacy hardware
    4  rate limit by source, with the failure count (SEC-7)
    5  first-party only, where declared (API-13)
    6  scope (API-24); the closure of a token or a key, where declared (PRM-14)
    7  permission, of the one permission function (SEC-1, PRM-11)
    8  the path's records, each judged as it is resolved, parent first (SEC-10)
    9  the permission for a path that names no record
   10  the target's count, where the limit counts one (SEC-7)
   11  the input, checked against the form request (SEC-17)
   12  idempotency key required, where declared; If-Match required, where declared
   13  every id the input names, resolved and judged (API-1)
   14  a repeat with a kept answer, answered with it (API-4)
   15  reauthentication (SEC-59)
   16  one transaction: claim the reauthentication, compare the version tag under the
       record's lock (API-26), run the operation, keep the first answer, commit;
       run it again, up to three tries, when the database stopped it (API-28)
       |
       v
 the answer: the operation's declared status and refusals, written as the contract says (API-3)
```

The order carries the reasons. The caller is known before anything is counted against it, so a refused credential is counted against the connection's address alone. The permission is asked before any record is looked for, and each record of the path is judged as it is resolved, parent first, so a part is never looked for under a parent the caller does not reach and a record of another person is answered exactly as one that does not exist (SEC-10). A target's count moves only once the caller is known to be allowed, so nobody who may not make the call can hold a target over its number. The input is checked before the ids in it are resolved, and a repeat with a kept answer is judged again up to that point, so a repeat is answered only to a caller who could still make the call. The reauthentication comes after the kept answer, so a repeat of a call that asked for one is answered and not refused. The one transaction is where a reauthentication given each time is claimed, a version tag compared and a first answer kept, so a refused call changes nothing and a kept answer exists exactly when its change does; an operation that checks a secret keeps its own transactions, since a guess must be counted whatever becomes of the rest (SEC-20).

## The reference frontend

One thin Laravel application with three faces, all built on the published API. It has no database (P2): it reaches the API through its generated client (API-1), and its pages are Blade templates. It is a first-party frontend: it shows the sign-in form itself, with the second factor's step, the pages an emailed link opens, the reset and the security settings, passes what the person typed to the server, which checks it (API-13), keeps none of it (SEC-19), and once the person is signed in exchanges a one-time code for their token (API-14). Confirming it is you is one dialog, drawn over the page the person is on (SEC-59).

- **Public pages:** the calendar, session and program pages, registration and checkout, joining, mailing list sign-up.
- **Portal:** the member's own pages, responsive, installable on a phone, with the badge (the POR ids).
- **Admin screens:** task lists, the roll, the ledger, certifications, tools and integration keys, programs and sessions, messages, reports, plugins (the ADM ids).

It is called a reference because it is replaceable: another group could write a different frontend, or the hackerspace's website could embed the calendar (EVT-16), without asking anything new of the server. Nothing in the API is matched to it alone (API-25).

**The kit.** The first version is built with the Tabler kit while the kit meets the project's needs, which every page proves: it passes the automated accessibility check, works at 360 pixels wide, and runs under the content security policy with no inline script and no style attribute (POR-1, POR-11, SEC-18). What is taken from the kit, and how a page is laid out, is `codingStandards.md`, Pages. Two parts that stand on many pages are specified with their features, the search box in the header (ADM-13) and the links by which a person steps to a record's neighbors (ADM-1), and every page shows a link to the system's source (POR-17).

**Theme and preferences.** A signed-in person chooses the theme, Light, Dark or Auto, which follows the device's own setting; Dark is the start for a person who has not chosen. The choice is kept in a cookie of the browser and as the frontend's app data (API-27), so it follows them wherever they sign in, and the page changes at once. A page for nobody signed in, the public pages, the sign-in's and the server's own pages, is light whatever the cookie says and offers no control. Preferences, the one entry of the account menu for it, opens in a modal over the page and holds every choice a signed-in person makes for themselves about the site, each acting as it is pressed: Appearance, the theme; Advanced, whether the development bar is drawn, on from the start on a development site and off elsewhere. The account menu holds who the person is, their own pages, Preferences, Sign-in and security, signing out, and past them the Developer group, closed until pressed, from the one definition of the admin menu's Developer group (ADM-20); it is the one place where a control a person lacks the permission for is left out rather than drawn disabled, since API keys, Apps and Webhooks stand in the admin menu alone.

**A press acts in place.** A press changes the page in place: only the parts that show what changed are drawn again, the page does not move, and the result is seen where the person is looking; a short notice is shown only where the page looks as it did before, as after a Save. A record's page is one page under a head that stays in view, which carries the way back to the list, Previous, Next and the place in the list; what the page shows stands in sections drawn as tabs under the head, one shown at a time, every section on the page with script off (`codingStandards.md`, Pages); the record is edited there, every field ready to change, with Save and Discard and a question before the page is left with changes unsaved, and no separate Edit. A form of five fields or fewer, and an "are you sure", opens in a modal over the page; a form of more than five is a page that is its form; a page of its own is for another record, a step of a flow, a form that holds a sign-in secret, a payment, or a secret shown once. A filter, a view switch or a pager draws its list again in place with the address following, and Back returns the list before; a page does not redraw itself while it stands open, but for a part that waits for one thing to settle and the screen of a device left on, as a check-in tablet's (HW-11); every page has a Back to the top button once it is scrolled; and each works with script off, as an ordinary form and a page drawn whole. How a record's page is laid out, how a form's fields are counted, how a picture is taken and made smaller in the browser before it is sent, and how all of it is tested is `codingStandards.md`, Pages. On a phone a list that drops down from a button opens as a sheet from the foot of the screen over a dimmed page, titled with the button's words, with Cancel at its foot, and a menu's groups keep one open at a time, the group that holds the page shown opening with the page.

**The development bar.** A signed-in person who has the bar on sees it at the foot of each page, closed until opened: a table of the calls to the API the page made, with the operation, the method and path, the status with a refusal's code, the time, a timeline and the request id, and never a secret or a body. The timeline is the page's time, each call's bar standing where the call went out, in the phases the answer's timing header gives: the server's boot, its work with the time and count of its database statements, and the wire. A call can be opened to show the request as sent and the response as it came back, whole but for a credential, which shows only that it was sent, and a field that holds a password, a code, a token or a key, which is masked; what is kept for this stays on the frontend's own server side, for the browser session that made the call, for a short time and bounded in size. The bar is the project's own code, inside the content security policy, and a plain table with script off.

**The look of the public calendar and of registering.** The calendar and the two sides of registering look as the project lead approved them in three sketches, and the session's own page that holds the sides is laid out as a program's page (POR-8). The sketches hold no picture, so each is said here in words; the measures are the kit's, and nothing else about how the frontend looks is fixed.

- *The calendar a visitor sees first.* Under the header a block runs across the page: a small line, the organization's headline and one line under it, two settings (OPS-9), the organization's name standing in for an empty headline. Then the calendar, titled "Coming up", with a choice of list, month and week, and under the title one row of filters kept to one line: everything, classes, events, what needs no sign-up and free, then one for each category the organization entered, the most used first (EVT-29), the rest behind More, the chosen filter always on the line (EVT-2, EVT-28). The list is grouped by day, a tile leading each day with its weekday, number and month. A session is a card, the whole card one link: on its left the marks that say what it is, a drop-in, a class, or its categories, then its title, when and where it is and what it asks; on its right, past a rule, the price with the other price small under it, how the seats stand with a dot whose color says many, few, full or no sign-up needed (EVT-6), and one small button, Register where the server says the signed-in caller may register and Details otherwise. Beside the list stands a month, a mark on each day that has something on and a ring round today, and under it short cards of the system's own, such as the one that says members pay less; a day with something on opens a popover listing that day's sessions, on hover, on focus, or on a tap of a small count where the screen has no pointer that rests, and with script off the list holds every session. On a phone the right part of a card goes under the left, the filters shrink to keep one line, and neither the view choice nor the month is drawn.
- *The registration panel.* A session's own page is a page of its own, laid out as a program's page (POR-8): its head has the way back to the calendar, the title and the marks; one column holds the picture, the facts (when, where, how long, the prices, who can come, who teaches it, the seats) and the description with the session's note, then the registration panel, the column's width, then the documents. The panel has two sides, side by side where it is wide and one above the other on a phone, with "or" between: on one a person who is not a member registers (EVT-4), the nonmember's price, a name, an email address typed twice, the offer to sign what the event asks, now or later, and one wide button that goes on to payment; on the other a member signs in at the member's price, an email address, a password and a button, with the two links of the sign-in form, the sign-in carrying this page's path and coming back to it. A refusal is drawn in the panel, and nothing typed is kept (API-13). A closing line under both says what holds for either side, such as the terms for canceling (EVT-7). The nonmember's side comes first, headed "Not a member? Register here", and a link at the top leads a member to theirs; each agreement a purchase asks is listed with whom it is for, by position and never by name, "for you" or "for your first child".
- *The member's panel.* For a member who is signed in the panel has one side: its head says Register, names the person and gives their price, marked as the member price; the saved card and another card are two rows, the chosen one tinted (EVT-3); then the offer to sign what the event asks where the person has not signed it, one wide button whose words carry the amount, and the closing line. On the calendar a session the person is registered for carries a mark; a person who is registered reads so in the panel, with when and where, and cancels there: Cancel opens a box that first says what is given back, a late cancel that gives nothing back keeps its button with a box that says so, and whether Cancel is drawn is the server's answer (EVT-7), so once the session has started the panel says it is too late and draws none.
- *What follows a press.* Everything that follows a press in the panel is drawn on the session's own page: that the person is registered, the wait for a charge, a card that was not charged, signing an agreement, and canceling. A press that registers, pays or cancels loads the page again; the waiting list's buttons, the discount code and the donation redraw the panel in place, and an agreement opens over the page and redraws the panel when signed. "Keep my registration" closes the box that asked; with script off every press loads the page, which shows the same words.
- *For members, and not signed in.* A person who is not signed in and opens something that is for members is shown the same two sides: the reasons to join on the left, and the sign-in on the right (POR-18). A session that nobody registers for draws one line in place of the two sides, which says to just come (EVT-28).

A page draws what the server answers and nothing else: no button, link or field that does nothing, and a control the person lacks the permission for drawn disabled and saying so (`codingStandards.md`, Pages).

## Background work

Work that does not belong inside a request is of two types, and each has its own mechanism (OPS-12, OPS-20).

- **Work that happens on the clock,** charging renewals that fall due, announcing that something has lapsed or expired, sending a scheduled report or broadcast, making the nightly backup, purging old logs, is a scheduled job. Laravel's scheduler fires the jobs that are due, and every run leaves a row (OPS-12).
  - A built-in job declares its own frequency. A job a person schedules runs once at a given time or on one of eight named schedules, the cases of `Schedule`: `minutely`; `10minutely`, when the minute divides by ten; `once`, for a one-off job whose time has passed, run in the background and removed after it runs; `hourly`, at minute 00; `daily`, at midnight in the organization's time zone; `midnight` and `morning`, at 00:00 and 08:00 UTC; and `weekly`, on Sunday at 00:00 UTC. Each minute the scheduler adds the rows to the schedule.
  - A run's row holds which job, its state, the process id, the host, the start and the end; the admin page shows each job's history and its last successful run, and rows older than a week are purged.
- **Work that follows from something that happened,** delivering a hook, sending a message, pushing a session to a calendar, processing an incoming webhook, building a heavy report, goes on the job queue, which worker processes drain. The job queue is Laravel's queue, kept in the database, so a job put on it inside a transaction is committed with the change that caused it, or not at all, which is how a hook is announced only after its change is committed (INT-7). A job is retried with increasing delays and ends in a visible failed state that admins can see and retry. The workers are one service run several times, and any worker takes any job (OPS-20); calls to a payment company and deliveries to outgoing webhooks each wait on a queue of their own, and a worker takes a call to a payment company first and a delivery last, so that a payer does not wait behind slower work. A job that may run longer than the job queue allows, an import run first among them (MIG-3), goes on a queue connection of its own for long jobs, which the long worker drains, and a long job its worker loses is taken up again only after the longest time a long job may run, so no job that a person waits on goes there. One call can hold a worker for its whole time limit, and an import run can hold its worker for an hour, and neither may keep a payer waiting at a checkout page (PAY-16).
  - A worker is `artisan queue:work`. It ends itself after a set number of jobs or a set time, and when new code arrives, and its service brings it straight back (OPS-23). A job that has failed for good is a row in Laravel's table of failed jobs.
  - A job on the long connection declares its own limit, read from a setting, and is tried twice, so that a second try after its worker was killed finds its run settled and leaves it. The time after which a connection hands a claimed job to another worker is above the longest limit any job on it declares, on the default connection and on the long one.

A watchdog reports a stuck worker; it never does the worker's job.

## Building on the API

Members of a hackerspace like making software: a wall display of tonight's sessions, a bot, a phone widget. The API is on the internet from the first day, a member's own script has a personal token (APP-6), and the organization's own systems have integration keys (API-22). Nothing relies on the API being hidden (APP-1), it is described well enough for a stranger to use it (APP-2), and the contracts a client needs, one sign-in part, one token check, the standard's exchange and a scope on every token, are there (APP-3).
