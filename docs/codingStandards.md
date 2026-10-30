# MakerHome, the Tampa Hackerspace member system: coding standards

**Status: draft, for review.** The one document for how this project's code is written, for the people who write it and the people who review it. The mechanical PHP rules are enforced by parse (see **Enforcement and review**); everything else is what a standards review checks by reading. Nothing is built yet. Until it is, these rules govern every code sample in the other documents and the tests under `proofOfConceptsToTestFirst/`.

The system is MakerHome (`docs/design.md` D143). Its command line tool is `mh`, and every environment variable begins with `MH_`.

## Repository layout
One repository, with a folder for each part that is deployed, named for its role and not for its technology (`docs/design.md` D113). Paths in this document are given from the repository root.

| Path | What it holds |
|---|---|
| `docs/` | The specification |
| `api/openapi.yaml` | The API contract, written first. The server and the frontend are both tested against it |
| `server/` | The PHP API server: `classes/`, `interfaces/`, `providers/`, `setup/patches/`, `oneOffScript/`, `public/` (the one entry point, for `/api/v1` and for the sign-in pages, `docs/design.md` API-13) and `tests/` |
| `referenceFrontend/` | The reference frontend: `classes/`, `pages/`, `assets/` and its own `tests/` |
| `reader/` | The reference reader (`docs/design.md` section 10.7) |
| `tests/e2e/` | The browser tests, which drive the frontend against a real server |
| `dev/` | Entrypoints and service configuration for the containers |
| `compose.yml`, `compose.override.yml` | The containers (**Containers**) |
| `mh` | The command line tool, run from the root |

- **The server and the frontend are separate folders and share no code** (**API**). Nothing under `referenceFrontend/` includes anything under `server/`, and the standards check fails a file that does. What they share is the client generated from `api/openapi.yaml`.
- **Each has its own `composer.json`,** its own autoloading and its own container.
- **Another client is another folder beside these,** added when someone builds it. It uses the published API and nothing else.

## PHP

### Files
- `declare(strict_types=1)` in every file.
- One class, interface or enum per file, in a file of the same name, autoloaded by name through Composer. No code runs at file scope except in an entry point (the API front controller, the worker, the command line tool).
- The minimum PHP version is pinned in `composer.json` and is 8.3 or later.

### Functions
- **Every function is fully declared.** Each parameter carries a type declaration and a descriptive lowerCamelCase name. Every function and method declares its return type, `: void` included. Only `__construct` and `__destruct` are excepted, because PHP forbids a return type there.
- **The declared type is what the function really returns:** `true|refusal`, `?int`, `membership|refusal`. Read every `return` statement and every caller before writing it. Never a convenient `mixed`. Never widen a type to make a caller fit: a caller passing the wrong type is the bug and gets its cast at the value's source (a value read from a query string is a string).
- **PHPDoc on every function** says what the types cannot: meaning, units, and what each refusal means. A test method's name is its sentence and needs no docblock; neither do PHPUnit's lifecycle methods.
- Every property is typed. A value object's properties are `readonly`.
- Closures and arrow functions are not checked by the parser; type them where the type is known.

### Naming and words
- lowerCamelCase in code and in the API: functions, methods, variables, parameters, properties, class, interface and enum names, namespaces, JSON fields, URL path segments, hook names (`membership.lapsed`). No `$_` throwaways: `foreach (array_keys($plans) as $planId)` says what is meant.
- Two exceptions. Class constants and enum cases are UPPER_SNAKE_CASE. Database names are snake_case (**Database and data**).
- A fixed list of values is a backed enum or a set of class constants, never free text compared against string literals.
- **Nothing names the organization.** No code, page template, built-in text, default setting or test contains the hackerspace's name, logo, address, plan names, room names or chat channel names. They are settings or data, read where they are needed (`docs/design.md` OPS-9). The documents under `docs/` are the one place the hackerspace is named.
- The project's words are the vocabulary in `docs/design.md` section 4, and they are the same words in code, in the API, on screens and in documents. The ones that are easy to get wrong: a **device** is a machine or tool that access is controlled to. The small controller that scans a credential at a device or door is a **reader**. A member's phone is a **phone**, and its registered badge key is an **enrollment**. Anything on the calendar is an **event**, and a class is an event that teaches a **course**. A named announcement of something that happened is a **hook**, never an "event". The record that a person is signed off on something is a **certification**. An extra a member pays for is a **service**, and the numbered thing it hands out is a **unit**. A person without a membership is a **nonmember**, never a guest. The QR code in a registration's confirmation is a **pass**. American spelling (`color`).

### Answers, failures and guards
- A function that can refuse answers with the one envelope, a `refusal` object carrying `code` (a stable lowerCamelCase string that the API returns unchanged), `message` (for the person) and `devMessage` (for the developer who called, **API**), and declares it in its return type (`true|refusal`, `registration|refusal`). Never a bare `false` or `null` that says nothing.
- Exceptions are for the unexpected (a bug, the database gone). A refusal is an expected answer and is returned, not thrown.
- **Prevention, not janitors.** An invariant is enforced by construction: one transaction around create-plus-mutate, a guard that throws outside its safe context, read interfaces that cannot write. Never a recurring sweep that repairs what should have been impossible. A one-off script that fixes existing damage is fine; a scheduled job that keeps fixing it is not.
- **Derived, not stored.** A value that follows from recorded facts is computed when asked, and no column, cache or flag records it. Membership standing, a person's age and age band (from the date of birth), whether a certification or a waiver is current, whether a seat is free and whether an item belongs in a queue are never kept up to date by a job, or by a person ticking a box.
- **A notification step checks its reason first.** Any message sent later than the hook that caused it (a reminder, a step in a sequence) asks whether its reason still holds at the moment it sends, so nobody is chased for something already done.
- **Nothing personal goes to a shared channel.** Code that posts to a chat channel or a mailing list takes a list or a channel, never a person's payment state, standing or record.
- **Watchdogs alert and reclaim; they never do the work.** A supervisor may reclaim stuck state, report health and alert. It never runs the watched component's workload as a fallback.
- **A "nothing changed" fast path compares the exact write-set** the writer would produce, built by the same function the writer uses, against what is stored. When equality cannot be proven, treat it as changed.
- **Guards are for automation, not people.** Hard allowlists and environment refusals belong on unattended paths (workers, readers, scripted imports) and name the one hazard they prevent. A person pressing a button behind a confirm that shows the exact change is the gate.
- **One decider per decision; the ledger is the record; everything downstream carries it out.** Two pieces of code answering the same question is a disagreement waiting to happen.
- **Every write goes through the one audit path.** No code changes a stored record by a route that does not write the audit entry in the same transaction: everything `docs/design.md` AUD-1 lists, the request id, and each field before and after as its audit class allows (**Database and data**). A direct `UPDATE` or `DELETE` outside that path is a defect. Audit entries are only ever inserted.
- **One function answers "may this caller do this, to this record?"** from the person's roles, their age band, any exception, their relationship to the record and the scope of the credential they came with (`docs/design.md` PRM-11). Nothing checks a role's name, a person's age, a level, a relationship or a scope by itself.

### Dependencies, providers and hooks
- **No framework, and a short list of libraries.** The project is built from its own code plus a small, written list of libraries, each there for a stated reason (`docs/design.md` OPS-18). A library earns its place when it does one job that would be risky or wasteful to write by hand, such as a security protocol or a logging backend. Adding one, or bringing in a framework, needs a major reason and is the project lead's call.
- **Dependencies arrive through the constructor, typed by interface.** No `global`, no static lookup of a service, no `new` of a collaborator inside a method (value objects are fine). The container is touched only where the application is assembled.
- **Every outside system is reached through a capability interface** under `server/interfaces/` (`paymentProvider`, `messageTransport`, `eventPublisher`, `accessController`, `importSource`, and the rest listed in `docs/design.md` section 6). An interface is for a capability, never for one product: Slack is a `messageTransport` beside email and text, and a reader at a door is an ordinary API caller with an integration key. Dispatch through the interface, never `method_exists()` or `instanceof` against a concrete provider.
- **The core never names a provider.** No `if ($providerName === 'paypal')`. What a provider can optionally do is a declared ability the core asks about (`docs/design.md` INT-4).
- **A provider acts when told and decides nothing.** It carries out one action at a time: take this payment, send this message, publish this event. It holds no schedule, no rule and no status that the system runs on. When a renewal is due, what is owed and who is in good standing are worked out by the core and never read back from a provider, so a provider can be swapped with nothing else changing (`docs/design.md` P14).
- **A provider is a self-contained directory** under `server/providers/`, with a manifest, in its own namespace. It reads and writes core data only through the services handed to it, keeps its own state in the store the core gives it, and declares in its manifest every setting and secret it needs, with the least authority its key needs at the outside system (`docs/design.md` INT-6). It never opens its own database connection to core tables.
- **A provider is accepted when it passes the conformance suite for its interface.** Each interface ships with that suite and with a fake implementation under `server/tests/support/`.
- **Every provider call that can be repeated carries an idempotency key** made from the row it serves, so a retry never charges twice, sends twice or publishes twice.
- **A call out checks who it reaches** (`docs/design.md` SEC-65). Every call to an outside system verifies the other side's certificate, and no code and no setting turns that off. A call to an address that came from a setting (an outgoing webhook, a provider's settings, a calendar publisher) goes through the one function that makes the checks of SEC-65 at the time of each call. No provider makes such a call around it.
- **Signing in is one part, and a token is checked in one place** (`docs/design.md` SSO-13, SSO-14). Only the sign-in part reads a password, a second factor, a sign-in session or a token; every operation asks it who the caller is. It serves its own pages, and they are the only place a password or a second factor is typed: no operation accepts either, and nothing under `referenceFrontend/` has a field for one (API-13). A client, the reference frontend included, gets a person's token by sending the person to those pages and exchanging the one-time code that comes back (API-14). A person's token is a long random value from the system's random source, kept on the server only as a fingerprint, short-lived and revocable (API-15).
- **No security protocol is written here.** The second factor is built on an established library, one for codes from an authenticator app and one for passkeys and security keys (`docs/design.md` OPS-18). Sign-on for other tools is a future feature (section 5.6). When it comes, its protocol code comes from an established library or server too.
- **An import writes no hooks.** A record brought in by an import is stored without announcing it, and code that acts on a derived state (a no-show, attendance due, a come-back message) checks the area's starting point first, so history is never acted on (`docs/design.md` MIG-22, MIG-23).
- **Hooks are announced after the change is committed,** through the outbox written in the same transaction. A listener is idempotent, runs in a worker and can fail without failing the operation that announced the hook.
- **A rule** (an extension point inside a decision, such as `accessRule`) answers with a typed verdict and never writes. A rule that throws is treated as a denial with its own reason code. For a `priceRule` or a `taxRule` a denial stops the charge; the rule is never skipped (`docs/design.md` INT-10).

## API
- **Specification first.** An operation exists in `api/openapi.yaml` before its code. Tests check the code's requests and responses against the specification, and the reference frontend's client is generated from it.
- **Every operation declares four things in the specification:** a permission key or `public`, a rate limit class, whether it asks for a fresh proof (none, each time or recent), and which scopes of token include it (`docs/design.md` API-10, SEC-59, API-24). One test fails for an operation that is missing any of the four, for a key or class that is not in the catalogue, and for a scope that the specification does not define.
- **Where a request came from grants nothing.** No operation is limited to the building's network (`docs/design.md` D104, SEC-44). One rule by address takes away and never gives: a reader's key and the card system's key are refused unless the connection itself came straight from an address on the building's list, and not through the tunnel (SEC-60). The API layer makes that check in one place, for those two kinds of key and no other. An empty list refuses them everywhere.
- **The caller's address comes from one function** (`docs/design.md` SEC-54). It believes the front's header only on the connector's own listener. It believes an address that a caller states only from a key that holds that permission, which is a frontend's key (API-17). Otherwise it takes the address of the connection. A range of network addresses is never proof that a request came through the front. The address is used for rate limits, the audit trail and the log, and no other code reads a forwarded-address header or a stated address. The reference frontend works out the address it states in a function of its own, and both functions pass the same test cases, which include the two that SEC-54 names.
- **Nothing relies on the front.** People outside come in through the front (Cloudflare first), over a tunnel that the server opens outward, and by no other route (`docs/design.md` SEC-52, SEC-53). It is the first line and never the only one: the system's own rate limits and challenges are complete, and are tested, with no front at all (SEC-55). Nothing is written for one front's product: its name appears in settings and never in logic, and the name of its address header is a setting.
- **Nothing relies on the API being hidden.** The API is on the internet from the first day (`docs/design.md` D104). Permission, scope, fresh proof, rate limit, input checking and audit are applied by the API layer to every request, before the operation's code runs. None of them is left to the frontend, to the front or to the network, and an operation never checks its own limit and never bypasses the layer. Every request has a size limit and a time limit, and every list, search and report has a limit on what one call can cost.
- **A caller reaches only their own records, and what a relationship on record gives** (`docs/design.md` SEC-10, PRM-15). A record that is not the caller's is answered as not found, exactly as one that does not exist, so nobody can count records by the answers. Every operation that takes an id has a test that calls it with another person's id and expects that answer, with a case for each relationship of PRM-15.
- **Every id that leaves the server is a long random value** from the system's random source, never a counter and never a database key: in a path, an answer, a link or a code (`docs/design.md` SEC-10). A person's is their one stable id (SSO-12).
- **Every field of a person has a visibility class,** declared in the specification. An answer carries only the fields whose class the caller may see, and a list is filtered and sorted only on those (`docs/design.md` SEC-10, API-5). No operation picks fields by checking a role itself.
- **Public answers do not reveal who is on file.** Sign-in, password reset and registration lookups answer the same way, and take the same time, whether or not the email is known (`docs/design.md` SEC-16).
- **Nothing private may be stored along the way** (`docs/design.md` SEC-62). Every answer to a signed-in caller or a key, and every file that is not public, carries `Cache-Control: no-store`. The API layer sets it, the frontend sets it on what it serves to a signed-in person, and a test fails for an answer without it.
- **Input is validated against the specification before any code acts on it.** What the specification does not describe is refused, not ignored.
- **The reference frontend calls only the published API.** It holds no database credentials and shares no code with the server other than the generated client. A capability the frontend needs is added to the API, never reached around it. The operation by which it exchanges a sign-in code for a token is published like any other (`docs/design.md` API-8), and every call it makes carries its own key (API-17).
- Paths are `/api/v1/<pluralName>/<id>`, lowerCamelCase. A primary id travels in the path, never in the query string. A GET never changes state.
- A refusal leaves as the one envelope, `{"error": {"code", "message", "devMessage", "fields"}}`, with the HTTP status that fits (400 malformed, 401 no credential, 403 the caller may not use the operation, 404 not found, a record that is not the caller's included, 409 conflict, 422 refused by a rule). A `devMessage` leaves the server with the refusal, so it is written for a stranger: it never says whether another record exists and never carries a query, a path or a secret (`docs/design.md` API-3). What only the server's own developers should see goes in the log. The access check is the stated exception: every decision is a 200 (`docs/design.md` section 10.4).
- Every POST that moves money, creates a registration or sends a message accepts an `Idempotency-Key` header and answers a repeat with the first result.
- Lists are paged by cursor. Times are UTC in ISO 8601. Money is an integer count of minor units with an ISO currency code. Durations are seconds.
- Within a version, the API only grows. Removing or changing the meaning of a field is a new version.

## Logging
- **One logger, built in one place.** The application has a single PSR-3 logger (Monolog), created where the application is assembled and handed to whatever needs it through its constructor. No class builds its own logger or opens a log file, and nothing writes with `echo`, `print`, `error_log()` or `var_dump()`.
- **Where the log goes is one setting, and the environment decides it.** Sending the log somewhere else is changing an environment variable, never changing code. `MH_LOG_WRITE` takes one of three values:

  | Value | The log goes to | Used for |
  |---|---|---|
  | `stdout` | Standard output | Containers, where the container's own log collects it, and development |
  | `file` | The path in `MH_LOG_FILE` | Test runs, each of which gets a file of its own, and a one-off script that wants its own log |
  | `syslog` | The host's system log | A server run directly on a host. This is the default when nothing is set |

- **Every entry point honors the same setting:** the API front controller, the reference frontend, the worker, the scheduler and the command line tool. An entry point that should also show its log somewhere else (a worker on its console) adds a second destination. It never replaces the configured one.
- **The level is a setting too** (`MH_LOG_LEVEL`). Detail is turned up or down by level, never by leaving context out of an entry: the detail is there for the day the debug log is needed.
- **Context is added once, by processors, not by every caller:** the request id, the person or integration key acting, where the request came from, and the job or hook being worked. Where it came from is three things, as in the audit trail: the address stated, the address of the connection, and what vouched for the first (`docs/design.md` AUD-1). A log call adds only what is particular to it, as named context fields and never pasted into the message:
  `$this->log->info('Renewal charged', ['membershipId' => $membershipId, 'invoiceId' => $invoiceId]);`
- **Every log line carries the request id** it belongs to, and so does every provider call, job and hook that the request leads to. Log the id of a record, not the person's details, wherever the id is enough.
- **Levels mean the same thing everywhere.**

  | Level | Means |
  |---|---|
  | `debug` | What a developer needs to follow one request through |
  | `info` | Something happened that an admin might look for: a charge, a sign-in, a hook delivered |
  | `warning` | Something was refused or retried, and the system carried on |
  | `error` | An operation failed and somebody should look. It raises an alert and reaches the system faults queue |

  A refusal that is an expected answer (a declined card, a missing certification) is `info` or `warning`, never `error`.
- **Never log a secret.** The list is `docs/design.md` LOG-3, and it holds more than passwords, keys and tokens: a link that carries a secret, a pass code, a private feed's address, a second factor's code, a scanned credential, an identity document and the body of an incoming notification are all on it. A card number never reaches the server (**Database and data**). Log the credential's kind and the person it resolved to.
- **The request log records which operation was called,** never the query string and never a secret that travels in an address (`docs/design.md` LOG-1). The web server's own log, set in its site file under `dev/`, keeps the same rule.
- **The log is not the audit trail.** A change is recorded by the audit path. A log line about it is extra, and nothing reads the log to find out what happened to a record.
- **An alert is one more log destination** at `error`: a push message, a chat channel. It is attached only in web and worker processes, and never in a test run.
- **A test run has its own log.** The test bootstrap sets `MH_LOG_WRITE=file` and points `MH_LOG_FILE` inside that run's temp directory. When the run ends the file is copied to `server/tests/testLog`, so the last run's log is always in one known place. A test that asserts on logging is given a logger that records in memory. It never reads a log file from disk.

## Database and data
- The database is PostgreSQL, reached through PDO. Prepared statements everywhere, never a value written into SQL text. Integers and booleans arrive as PHP ints and bools.
- **Database names are snake_case,** lowercase and never quoted, which is the PostgreSQL convention: `paid_through`, not `paidThrough`. A table is named in the plural (`memberships`), its key is `id`, a reference to another table is that table's singular name with `_id` (`person_id`), and the times a row was made and last changed are `created_at` and `updated_at`.
- **The mapping is done once.** The data layer turns a column into its lowerCamelCase property (`paid_through` into `paidThrough`) in one place. No other code, and nothing in the API, sees a snake_case name.
- **Use the database's own types:** `timestamptz` for a moment, `date` for a day, `boolean` for yes or no, `bigint` for ids and for money in minor units, `text` for text, and `jsonb` only for data whose shape belongs to a provider. A new row's id comes back from `INSERT ... RETURNING`.
- **A row's key never leaves the server.** A record that is named outside the server has a random id as well, and that is the only one the API carries (**API**).
- Named locks only through the project's lock wrapper, which turns a name into a PostgreSQL advisory lock. Prefer the kind that is released when the transaction ends.
- The schema changes only through patches (**Database patches**, below).
- Add a column only for a new fact that nothing else records. A value derivable from existing columns is derived (**Answers, failures and guards**), and speed is not a reason to store it.
- No business logic in triggers. No planner hints and no session settings to force a query's plan: a slow query gets `EXPLAIN ANALYZE`, a better index or a restructure.
- Ledger rows are never updated or deleted. A correction is a new row that names the row it corrects.
- **Payment data:** never store, log or pass through a card number, a security code or a bank account number. A stored payment method is the provider's token plus display hints, and the token column is encrypted.
- **Secrets come from the environment** (`docs/design.md` SEC-4). The database credentials and the master encryption key are read from environment variables and from nowhere else. No secret is written in code, in the repository, in a committed file, in a default setting or in a test, and a local environment file is listed in the ignore file. Every other secret (provider keys, signing keys) is stored encrypted under a key derived from the master key, one derived key per purpose. Every encrypted value is stored with the version of the key that encrypted it, so that a key can be replaced (SEC-64). A secret that only needs comparing, such as an integration key, is stored as a hash. Code that reads a secret fails loudly at start when the variable is missing, and never falls back to a built-in value.
- **Identity documents** (a copy of a driver license, a proof of address) are not always kept: whether an image is kept is a setting, and code that records an ID check never assumes one exists (`docs/design.md` MEM-18). Where one is kept, it is read through the one class that owns them, which checks the permission, demands the fresh proof and writes the audit row in the same call, for a member viewing their own as for an admin (SEC-35). No other code opens the stored file, builds a link to it, or includes it in a list, report, export, message or token.
- **Every field declares its audit class** where the field is declared: secret, sensitive or ordinary (`docs/design.md` AUD-9). The audit path writes each entry by that class, and no caller decides what an entry holds.
- **A charge names its biller.** While two systems can bill, the code path that charges a membership checks who bills it and refuses anything not its own. The check is a guard on an unattended path and has no override.
- **Personal data** is kept to what a requirement needs. Every personal field belongs to one class that owns its reads, its export and its deletion.
- Times are stored in UTC and shown in the organization's time zone.
- Destructive data changes (DROP, DELETE, mass UPDATE) are never run unasked.

### Database patches
The patch system is carried over as it stands from the project lead's existing implementation. What follows describes it; where a detail is not written here, the copied code is the authority.

- **A patch is a directory:** `server/setup/patches/{epoch}.{friendlyName}/`. Patches apply in the order of their number, and each applies once, by name.
- **A patch holds up to three kinds of file:**

  | File | When it runs | What it is for |
  |---|---|---|
  | `patch.N.sql`, `patch.N.php` | During the upgrade, in number order, while the upgrade waits. A failure stops the upgrade and leaves the version at the last patch that succeeded | Schema changes, and small data changes that must be in place at once. The `.php` form is for a change that needs logic |
  | `deferred.N.sql`, `deferred.N.php` | Afterwards, in the background, in number order. The upgrade schedules them as a one-off scheduled job, and the next scheduler tick picks it up | Work too slow to hold the upgrade: filling a new column across a large table, rebuilding a table. The `patch` file handles recent rows at once and the `deferred` file does the rest |
  | `cleanup.N.sql` | Only after every deferred file of that patch has succeeded. An error is logged and does not halt | The destructive last step that depends on the backfill being complete: dropping the old column |

- **A deferred file must be safe to run again,** runs outside any transaction, and writes a large table in chunks of a few seconds each, so that each chunk's locks are released as it finishes. It never opens a long transaction of its own.
- **A deferred file says how much free disk it needs:** `@needsFreeBytes 3GB` in a comment anywhere in the file. Units are `B K KB M MB G GB T TB`, and a bare number is bytes. No tag means the standing safety margin is enough, which is right for a file that only writes rows. The largest figure across a patch's deferred files is the requirement, since they run one at a time. A tag that cannot be read refuses the run; it is never ignored.
- **The disk guard fails closed.** Free space is what the database host itself reports, never an estimate worked out from table sizes. When it cannot be read, every deferred file refuses. A refusal shows the patch as failed, and it is run again once there is room.
- **The commands:**

  ```
  mh db create <name> [--load-samples]   Create a database from scratch
  mh db install [--load-samples]         Fresh install into an existing database
  mh db upgrade                          Apply pending patches
  mh db status                           Show the version and the pending patches
  mh db reapply [name]                   Run one patch again
  mh db redefer [name]                   Schedule a patch's deferred files again, for the next tick
  mh db run-deferred [name]              Run a patch's deferred files now, in the foreground, disk guard waived
  mh db release                          Fold the base file and the patches into a new base file
  ```

- **The base file is generated.** `server/setup/*.base.sql` is written by `mh db release`, which is run only when the project lead asks. Never edit it by hand.
- **Never amend an applied patch.** A patch runs once by name, so a change folded into a committed patch never reaches a host that already applied it. Any further change is a new patch directory. Before a production cutover, compare the real columns of every table the change writes against development's; do not trust the version number alone.
- **Abandoning a patch that ran on a development database** means reverting its schema, setting the patch version back to the newest real patch, deleting its rows from the patch log, and confirming with `mh db status`. Otherwise the next patch numbered at or below the stale version is silently skipped.
- **A patch file is safe to run twice** (`IF NOT EXISTS` and the like), carries a comment saying what it changes and why, and names new things in snake_case.
- **Code survives a pending patch.** Anything that reads a new table or column must not crash while its patch has not yet been applied.
- **Adapted for PostgreSQL, and changed in nothing else:** each `patch.N.sql` file runs in one transaction, so it applies whole or not at all. A statement PostgreSQL will not run inside a transaction, such as building an index without locking the table, goes in a deferred file. How the database host's free space is read on PostgreSQL has to be worked out; the rule that it is measured and never estimated stays.

## Scheduled jobs and background work
The scheduled-job system is carried over as it stands from the project lead's existing implementation.

- **One line in the system crontab runs the tick every minute.** The tick fires each schedule when its time comes:

  | Schedule | Fires |
  |---|---|
  | `minutely` | Every minute |
  | `10minutely` | When the minute divides by ten |
  | `once` | For a one-off job whose time has passed. It is removed after it runs |
  | `hourly` | At minute 00 |
  | `daily` | At midnight in the organization's time zone |
  | `midnight` | At 00:00 UTC |
  | `morning` | At 08:00 UTC |
  | `weekly` | On Sunday at 00:00 UTC |

- **Built-in jobs are one list in code,** from schedule to class and method. The tick, the admin page and the command line all read that one list. A new recurring job is added there and nowhere else.
- **Jobs a person schedules are rows,** made on the admin page: a class and method with its parameters, to run once at a given time or on a schedule. A patch's deferred files are scheduled this way. The page offers only a class that declares itself a schedulable job, and checks the parameters against what that job declares (`docs/design.md` OPS-12). The row names who scheduled it, so that the run is audited as the system's doing at that person's request (AUD-4).
- **Every run is logged as a row:** which job, its status, the process id, the host, the start and the end. The admin page shows each job's history and its last successful run. Rows older than a week are purged.
- **The commands:**

  ```
  mh cron tick                       Run the every-minute tick
  mh cron run [schedule]             Force one schedule to run
  mh cron run-job [class] [method]   Run a single built-in job directly
  mh cron list                       Show the built-in schedule
  ```

- **A scheduled job announces and collects; it never decides a derived state.** Standing, expiry and age are right whether or not the job has run.
- **Work that follows a request is not a scheduled job.** Delivering a hook, sending a message and processing an incoming webhook go on the job queue, which worker processes drain.
- **An incoming webhook is verified at the door, stored, answered at once, and processed from the webhook queue.** Only the sources on a fixed list can be reached at all. Workers claim a delivery, process it and mark it finished; the number of workers is the rate at which it drains. A log page lists every delivery and can replay one. A source that can only be proven by asking it back is proven by the worker as its first step (`docs/design.md` PAY-54), and an address fetched to prove a message is fixed in the provider's settings, never read from the message (SEC-26).

## One-off scripts
- They live in `server/oneOffScript/` and are run with `mh oneoff <name>`. They are for manual data fixes, backfills and one-time operations.
- **Every parameter comes through the parameter helper,** never from the raw command line. The helper reads flags when they are given, asks on a terminal when they are not, and takes the defaults silently when there is no terminal.
- **Every script has a `dry-run` confirm that defaults to true,** and says what it would change before it changes anything.
- A script opens with a comment block giving what it does and examples of its use.
- A script changes records through the same audit path as everything else (**Answers, failures and guards**), and names the person the change is made for (**The command line tool**).

## The command line tool
- One tool runs everything a developer or a system admin does from a terminal: the database commands, the tests, the standards check, the scheduler, one-off scripts, and these:

  ```
  mh config generate-key   Generate the master encryption key for the environment
  mh update                Pull the code, apply pending patches and restart the services
  mh admin add <email>     Add a system admin and print their one-time sign-in link (the first one, a new one, or to restore access)
  ```

- Run with no arguments on a terminal, it shows a menu. It can generate its own shell completions.
- **A write from the command line names the person it is made for** (`docs/design.md` OPS-31). A command or a one-off script that changes a record takes that person as a parameter and writes nothing without one. The audit path records the entry as the command line's, with the host and the operating-system account, for that person.
- **The first system admin is made by the tool, on the server, and in no other way** (`docs/design.md` OPS-31). No page that can be opened without signing in sets the system up or makes an admin (OPS-9). The same tool is the only way to restore access when no system admin can sign in (SEC-61).
- Services (the workers, any long-running process) are defined by unit files kept in the repository and linked into place, never copied, so that they update with the code.

## Settings
- Settings live in the database and are read through one class. A process reads them once and keeps that snapshot.
- **A setting that is a secret is stored encrypted,** by saying so when it is set. Once a setting has been encrypted it stays encrypted on every later update.
- **A shared structured setting is changed in place,** through the one method that patches it. Never read it, change it and write it back: a process holding an older snapshot would overwrite every edit made since it started.

## Containers
The arrangement is `docs/design.md` section 17.2 (OPS-19 to OPS-28): which services there are, the two compose files (`compose.yml` and `compose.override.yml`), the shared environment block, the mounts, the restarts and the ports. A fresh checkout becomes a working system with two commands: `docker compose up -d`, then `mh db install --load-samples`. `docker compose logs` shows every service's log in one place. The rules for writing the files:

- **A setting every server process needs goes in the shared environment block** and nowhere else. The frontend's service gets none of it.
- **The frontend is one service with a short environment block of its own:** the API's address, its own key and the key that encrypts its session store, and nothing of the server's (`docs/design.md` OPS-20, OPS-21). One service serves every face, the public pages, the portal and the admin screens, on the frontend's domain name. The API and the server's sign-in pages are served on the back end's (D138).
- **The tunnel's connector reaches the web server on a listener of its own,** which no other service and no published port can reach (`docs/design.md` OPS-28). That listener is the only place the front's address header is believed (**API**). Development and the tests run with no connector.
- **The debugger and other development tools live in the Dockerfile's development stage** and never reach a production image.
- **Entrypoints and service configuration live under `dev/`:** the web server's site file, the crontab, and an entrypoint script for any service that needs more than a single command.
- **Service names are lowercase and begin with the project's short name,** because Docker makes image names from them.
- **Published ports are written down** in `CLAUDE.md`: the web server (HTTP and HTTPS), the database and the debugger.
- **Every service is commented.** Each service in a compose file, each entrypoint and each Dockerfile stage opens with a comment saying why it exists, what it depends on, and what would trip up a newcomer, including what the production equivalent is. The compose file is where a new developer learns how the pieces fit.
- **Sample data comes from the fixture classes.** `--load-samples` gives a developer people, plans, events and devices to click through, built the same way the tests build theirs.

## JavaScript
- Build DOM with DOM APIs (`createElement`, `textContent`, `insertRow`). Static structure may be set once with `innerHTML` carrying `data-field` placeholders that are then filled with `textContent`. Never `innerHTML` with interpolated values.
- Cache-bust every script and stylesheet with the file's modification time, never a hand-bumped version.
- **The offline shell is generic.** The page the service worker caches carries no personal data from the server; the name and last known standing are filled in on the phone from what the portal stored at sign-in, and sign-out clears them. The service worker caches that page and never an answer to a signed-in request, and a browser test asserts it (`docs/design.md` POR-3).
- **A badge key is generated on the phone as non-extractable** and never leaves it. No script reads, exports or uploads a private key. Signing out on the phone discards it (`docs/design.md` ACC-28).
- **The browser never holds a person's token or an integration key.** The reference frontend keeps the token and its renewal value in its session store, on its own server and encrypted, and gives the browser only a cookie that names the entry (`docs/design.md` API-16, SEC-19). No credential goes in a browser store that a script can read, `localStorage` and `sessionStorage` included (SEC-18). The badge key is the one key a browser keeps, and no script can read it. A script calls the API itself only for public operations, with no credential. Everything a signed-in person does goes through the frontend.
- **A browser holds one cookie from the frontend and one from the sign-in pages,** each for its own host (`docs/design.md` D138). Each is set `HttpOnly` and `Secure`, with no `Domain` attribute and under the `__Host-` name prefix, which a browser refuses to let another host overwrite (SEC-18). The cookie that names a session store entry is replaced at sign-in and at each fresh proof (SEC-19). The API never accepts a cookie as a credential.
- **Every request to the frontend that changes state carries the secret tied to that browser's session store entry,** or it is refused (`docs/design.md` SEC-18). The check is made once, in the layer every frontend request passes through. A cookie's `SameSite` rule is not the protection, and a test sends one from a sibling host name and expects the refusal.
- **Every page carries a content security policy** (`docs/design.md` SEC-18). A portal page has no inline script and connects to no host but its own. On a checkout page the payment provider's script is the only one from outside.
- **No page the frontend serves carries markup or script written by anyone but the system,** a public page included (`docs/design.md` SEC-19). The frontend's domain name is one origin (D138), and that origin holds the badge keys. The payment provider's script on a checkout page is the one exception. What people write, text or pictures, is shown as plain text or is served from another host name.

## Pages (reference frontend)
- The first version of the reference frontend is built with Bootstrap and plain designs. These standards fix nothing else about how a page looks.
- Every page works at 360 pixels wide and meets WCAG 2.1 AA.
- Primary ids travel as path parameters (`person/h4Tq9ZsLw2RxK7nVb5McJp`), never query strings. The id is the random one the API gives, never a record number (**API**).
- **The frontend has one domain name and the back end has another** (`docs/design.md` D138). The public pages, the portal and the admin screens are served on the first, and the API and the server's sign-in pages on the second. The back end's address is a setting, and no page builds it from its own host.

## Comments, documentation and voice
- A class header is its implementation document: the contract and the non-obvious invariants, one paragraph where one will do. A private method gets at most one "why" sentence.
- No dates, no names or quotations of people, no bold or capitals for emphasis, no design history in code or in documents. A withdrawn design lives in git, not in a paragraph beside what replaced it.
- One reference document per subsystem under `docs/`, short. `CLAUDE.md` gets a pointer, not the detail. Status and progress belong in the commit message, never in the code.
- A comment explains what the code cannot say (the invariant, the hazard, the unit) in the project's words.

## Hardware and network
- An off-the-shelf device (a scanner module, a door controller) is understood from its vendor manual first. Keep the manual under the device's docs folder with its source and version, and cite sections.
- A reader holds one integration key, limited to a reader's own operations for what it guards, and nothing else. The key's shape is fixed in one place: all that is chosen when one is made is what it guards and which kinds of credential its hardware reads (`docs/design.md` ACC-24). No reader, and no firmware image, ever carries a key that works for another device or for the API at large.
- A reader's key works only from the building's own network, on a connection straight to the server (`docs/design.md` SEC-60). The check is the API layer's (**API**), and nothing gives a reader a way around it.
- A reader checks the server's certificate on every call. It trusts the authority that issues the certificate, not the one certificate, so that a renewal changes nothing at the reader (`docs/design.md` SEC-57).
- A development or test environment never connects to a production reader, door or relay. The refusal is one guard on the connection path, tested with host-matching logic and never with a live socket.
- An irreplaceable input (a Wild Apricot export, a capture from a bench reader) is copied to a unique name and made read-only before any work happens near it.

## Tests

### What every change needs
- Every class has unit tests: its public methods, the edges and each refusal.
- Every API operation has the tests **API** asks for: against the specification, for what it declares, with another person's id, and for an answer that must not be stored.
- Every provider passes its interface's conformance suite.
- Every screen flow has a browser test.
- Tests are written with the change, in the same commit, not afterwards.
- Tests drive production class methods and API operations. Never hand-inserted SQL state, and never a workaround for a production bug: document the bug in the test.
- Fixtures are production-shaped: a full-length badge code, a scan exactly as the scanner module sends it (prefix, suffix and line ending included), an export row as Wild Apricot really writes it.
- No copy of production data is used for development or for a test (`docs/design.md` OPS-33). Fixtures are made to the shape of production and never taken from it.
- No test calls a live payment provider, sends a real message, posts to the real Slack workspace or drives a real door. Provider sandboxes are exercised by a separate suite run on purpose.
- A failure path is driven once, not once per row.
- Tests are not the deliverable. A report leads with what the system now does, then names the tests that pin it.
- Debugging a failure starts by surfacing the real error text on clean state. Theories come after.

### How tests are run
Through the command line tool, never by calling a runner by hand, because the tool sets the run up and takes it down.

```
mh test all                    PHPUnit, then the browser tests. Stops at the first failure
mh test phpunit                Both PHPUnit suites, with a coverage report
mh test phpunit unit           Unit tests only
mh test phpunit integration    Integration tests only
mh test e2e                    Every browser test, with an HTML report
mh test e2e portal             One browser project
mh test sandbox                The provider sandboxes. Run on purpose, never as part of a gate
mh lint standards              The parse check for these standards, on demand
```

- A change runs the tests scaled to it: the classes it touched and what depends on them.
- The full suites run once a night against the main branch as committed, in a tree of their own. A failure there is traced to its first bad commit before it is fixed.

### Unit and integration tests (PHPUnit)
- **Two suites.** `server/tests/unit` tests one class with its collaborators faked. `server/tests/integration` runs real classes together against a real database, with outside systems faked.
- **Every run is a world of its own.** The bootstrap gives each run a uniquely named database, a temp directory of its own (exported as `TMPDIR`) and a log file inside it. All three are removed when the run ends, and what a killed run left behind is cleared by the next run to start. Any number of runs can go at once on one machine and one database server. `MH_TEST_KEEP=1` keeps a run's database to look at afterwards.
- **So nothing is shared by name.** Never a fixed path (nothing named under `/tmp`, nothing under the repository), and never a fixed port (a child server takes a free one).
- **State is built by fixtures, through production code.** `server/tests/fixtures/` holds fixture classes (`personFixture::member()`, `eventFixture::classWithSeats(3)`). `server/tests/support/` holds the fakes: the fake provider for each interface, the logger that records in memory, the clock that stands still.
- **Time is passed in.** Code takes the time from a clock it is given, and tests give it a fixed one, because standing, expiry and age are all derived from dates. No `sleep()`, and no test that depends on today's date.
- **Residue is by design.** There is no cleanup between test classes. A test makes what it needs under names of its own, and neither depends on nor disturbs what another class left.
- **A test that prints fails.** Output during a test is treated as a failure.
- **Names are sentences.** The class is `<className>Test`, and a method says what it proves: `testALapsedMemberIsRefusedAtAReader`.
- **Long tests stay out of the default run.** A soak, a race or a proving run goes in a group the default run leaves out, with the command to run it in the class header.

### Browser tests (Playwright)
- **One command builds the stage and takes it down.** It creates a fresh database with the schema and every patch applied, seeds it through the same fixture classes PHPUnit uses, starts the API and the reference frontend on free ports against that database, runs Playwright, and stops everything. The development database and servers are never touched.
- **Seed data is known, not guessed.** Setup writes the ids it made to `tests/e2e/testData.json`. A spec reads them from there and never hard-codes an id.
- **Projects follow the faces and their screens,** each in its own directory under `tests/e2e/`:

  | Project | Screen | Covers |
  |---|---|---|
  | `public` | Desktop, and a phone at 360 pixels wide | The calendar, registration, checkout, joining |
  | `portal` | A phone, with touch | The member pages, the badge, working offline |
  | `admin` | Desktop | The admin screens and the queues |
  | `tablet` | A tablet | Check-in and hand-over |

- **A flow is proven by doing it.** Real clicks and typing, every dialog answered, then two assertions: the stored rows, read back through the API, and the page as it re-rendered. A screenshot proves layout, not behavior.
- **Every spec watches the console.** One shared helper fails the test on any page error or console error.
- **Find things as a person would:** by role and name, or by `data-testid`. Never by a styling class or by position.
- **Wait for the thing asserted,** the row or the count, never for a fixed time. A control being enabled is not proof that the data arrived.
- **Each spec stands alone.** It makes what it needs through a fixture action, uses values of its own, puts back anything global it changed (a setting, a role) in `afterEach`, and passes when run alone, when repeated, and in any order.
- **Setup goes through production code here too.** A fixture endpoint that exists only in the browser-test environment runs the fixture classes for a spec. It refuses to answer anywhere else.
- **Interception lasts the whole test.** A spec that intercepts requests holds the route from start to finish, and never removes it while a page is loading.
- **Outside systems are faked.** The payment provider's card fields are the fake provider's test fields, and no request leaves the test servers.
- **The portal is tested offline.** Its specs cut the network and assert that the shell still opens and the badge still shows, that a code shown offline is accepted by the access check, and that the service worker cached nothing but the generic shell (**JavaScript**).
- **Every page gets an automated accessibility check,** and is run once at 360 pixels wide.
- **One worker, short timeouts.** The specs share one seeded database, so they run one at a time. A ten-second timeout makes a hang fail fast.
- **Evidence is kept on failure only:** a screenshot and a trace for a failed test, and the HTML report for the run.

## Enforcement and review
- A unit test walks every PHP file with a parser and fails on any violation of the mechanical rules: `strictTypes`, `paramType`, `returnType`, `propertyType`, `phpdoc`, `functionName`, `paramName`, `variableName`, `className`, `constantName`.
- The same check runs on demand (`mh lint standards`) and prints file, function and rule for each finding.
- A standards review of a change runs the parser over the changed functions, then reads them against every section above, and names each finding as file, function and rule.
- Changing a rule in this document is the project lead's call.

## Git
- Commit and push only when told, in that moment. Prefixes `New:`, `Update:`, `Fixed:`, `Dev:` (`CLAUDE.md`, Git).
- Stage explicit file lists. Never `git add -A`, never `git stash` in a tree someone else may be working in.
