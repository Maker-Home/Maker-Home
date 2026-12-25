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

One thin Laravel application with three faces, the public pages, the member portal and the admin screens, all built on the published API: it has no database (P2), reaches the API through its generated client (API-1), draws its pages as Blade templates styled with the Tabler kit, and is a first-party frontend, which shows the sign-in form itself and passes what the person typed to the server (API-13). It is called a reference because it is replaceable: another frontend could be written, or the calendar embedded (EVT-16), without asking anything new of the server (API-25). How it behaves, its faces, the kit, the page shell, a record's page, how a write is answered and how a press acts in place, is `reference/frontend.md`.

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
