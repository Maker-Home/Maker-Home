# Records

How a record is stored, written, named, encrypted and changed: the one audit path and the guard that makes it the only way a record is written, the public id every record carries, the working tables that stand outside the path, what a request keeps in memory, the locks and the write run again after a deadlock, the keyring, what the trail keeps of each field, stored files, and how the database changes. The rules are the AUD and SEC ids in `requirements/security.md` and OPS-11 in `requirements/operations.md`; this page explains how they fit together and why, and cites them. How code is written against all of it is `codingStandards.md`, Database and data.

## A record and the audit path

A record is an Eloquent model with two traits. `HasPublicId` gives it its random id, in `public_id`, and makes that the model's route key. `Audited` is the one audit path (AUD-1): it writes the entries in the transaction that makes the change, everything AUD-1 lists, the request id, and each field before and after as its audit class allows, and a save outside a transaction, or with nobody known to be acting, throws. Audit entries are only ever inserted. A model is made by the framework and not by the container, so it takes no collaborator: it reaches the audit path and the source of its random id through the database connection it is saved on.

Every entry of one transaction carries the transaction's id, stamped by the connection at level 1 (AUD-1).

Every field declares its audit class where the field is declared, on its model: secret, sensitive, ordinary or excluded (AUD-9). A model's created-at and updated-at are excluded without being declared; a model declares another column excluded only where it is bookkeeping the entry's own time already says, and names why in its doc comment. A test fails for a column with none. The audit path writes each entry by that class, and no caller decides what an entry holds.

Every audited model is named in the trail, in one of the three ways AUD-7 gives: through `Referable`, a namer its part registers with `AuditRecordNames` (`addNamedBy`), or `auditParent()`. The rules test fails for a model with none. A name never holds a sensitive value: the helpers refuse a column that is not ordinary, and a namer's own reader reads none.

## The write guard

No statement reaches a record table around the two traits. An insert, an update or a delete on a record table that the audited trait did not open is refused at the database connection, so a write through the query builder, a mass update or a raw statement against a record fails and cannot slip past the trail. The audit trail's own tables are written by the audit path and by nothing else. The guard is `WriteGuard`, whose header says what passes and what is refused.

Three more rules keep a record table on the path, each with a test that fails a break of it. A foreign key on a record table never cascades and never sets null, because the database would then change a record with no entry: its action on delete and on update is no action or restrict. A column of a record table has no database default, the key and the public id excepted, because a value the database fills in is missing from the entry: a default lives in the model. A schema statement runs only inside a migration, and the connection refuses one anywhere else; the few places that must run one outside a migration, creating a database among them, are named in the header of the class that guards the connection. No code outside the audit part touches the database driver directly: nothing else asks the connection for its driver's handle, and nothing opens a driver connection beside it.

## Public ids

A row's key never leaves the server (`codingStandards.md`, Database and data). A public id is eight characters of letters and digits, drawn from the system's random source by `PublicIdGenerator`, which is the one maker of ids, for every record alike: a person and a program as an audit entry, a log line, a delivery, a queue item and a request id. One constant, `PublicId::LENGTH`, says the length, and every pattern that checks an id reads it: the API's one id pattern (`InputIdNames::ID_PATTERN`, from which the contract's pattern and every request's rule come), the frontend's route patterns through one constant of its own, and the browser tests' through theirs. No other file writes the length as a number. An id never starts with the practice session's prefix (`PublicId::RESERVED_PREFIX`, EVT-48); the generator draws such a draw again.

Nothing checks a drawn id before it is used: the unique index on `public_id`, which every table with the column has, is the one guard, and the rare draw it refuses fails that one write, which is simply made again. Tables that grow without bound, the stored log and the audit trail, are kept short by their retention.

## Working tables

Working state is what the system keeps in order to run and is not a record: counters, claims, run rows, last-called stamps, the stored log. It lives in working tables, which are one fixed, reviewed list in one file (AUD-1), and is written through a store of its own. A working table has no model: it is written through its own working store. The tables Laravel keeps for its own running, which it writes itself, are on the list: its migration record, its queue, its cache and its session store (`laravel_sessions`). So are the tables where Laravel's OAuth 2 server keeps codes, tokens and renewal values, which it writes itself. Adding a table to the list is a review point: a standards review checks that what the table holds is working state and not a record.

## What a request keeps in memory

A fact read twice in one read is kept for that request alone, in the request's memo (`RequestMemo`). The holdings of a caller and of a key's maker, and the blocked addresses, are kept for the request or the job by memos of their own (`GrantsMemo`, `KeyMakerGrantsMemo`, `BlockedRangesMemo`), forgotten by every write that changes them, since the request's memo is emptied by any save. Nothing else is kept.

The memo is kept only while a GET or a HEAD is answered, so nothing a write decides is read from it. It is keyed by every argument that changes the answer: a person and a day, a counter and a session. It is emptied whenever a record is saved or deleted and whenever a transaction is rolled back. A fact is kept only where every write that changes it saves or deletes a model; where a working table holds it, the code that writes the table keeps what it wrote (`put`) as it writes.

## Locks, and the write run again

Named locks are taken only through the project's lock wrapper, `NamedLock`, which turns a name into a PostgreSQL advisory lock. The form released when the transaction ends is preferred.

A write that takes more than one of the money locks takes them in the one order (PAY-5), which `ledger.md` gives and the ledger's class comment holds. A watch in every test that uses the database fails a test whose transaction asks for a ledger lock after one of those rows. It skips the transactions a test opens around a call and the rows the transaction inserted itself. It does not see a lock taken through the database driver directly, the rows of other tables, or the order of the ledger locks among themselves, so a change there is checked by reading it.

Two writes that lock the same records lock them in the same order (API-28). A write that locks more than one row of a table takes them lower key first. A write that locks a record another write also locks takes the two in the order that write does: read the writes of those records before adding one. The version check of a save locks the record its path names before the operation runs, so that record comes first in every write of it. A pair of writes found to take two records in opposite orders is mended where the locks are taken, to one order, and held by a races test of the two at once. Nothing in the code enforces the order: it is a rule, as the database's documentation gives it.

A write the database stops because two writes waited on each other is run again, in one place (API-28). The transaction step of the API layer, `WrapInTransaction`, runs the whole write again, up to three tries with no wait, where the database ended it for a deadlock or a serialization failure. No other code catches those two to try again. A try is run again only while its transaction is known to have been rolled back whole: never after a plugin was called in it, after a record was written that is kept through a rollback, after a sign-out, or once the database has committed. A try run again starts from what the request brought, so an operation keeps nothing of a try outside the transaction: a new piece of state that lives across a try is put back by that step, with a test. What still fails, and a wait for a lock that ran out, is answered `unavailable` with the seconds to wait. A queued job is run again by the queue's own attempts.

## Secrets and the keyring

Secrets come from the environment (SEC-4). The database credentials and the master encryption key are read from environment variables and from nowhere else; a local environment file is listed in the ignore file. Every other secret, a plugin's keys, signing keys, is stored encrypted under a key derived from the master key, one derived key per purpose, and every encrypted value is stored with the version of the key that encrypted it, so that a key can be replaced (SEC-64). A secret that only needs comparing, such as an integration key, is stored as a hash. Code that reads a secret fails loudly at start when the variable is missing, and never falls back to a built-in value.

Stored data is encrypted through the keyring, `Keyring`, which holds the master key and its derived keys, by the keyring's own cast on the model's column. Laravel's `encrypted` cast and its `Crypt` facade are not used for stored data, because they write no key version; Laravel's own encrypter protects only cookies and session payloads. Its key is derived from the master key when the application starts, so one secret starts the server, and `key:generate` is never run.

A column that the keyring encrypts is named `encrypted_` and what follows, as `encrypted_value` is (SEC-64). Three columns are the exceptions: the kept answer of an idempotent call (`body`), what is kept of an incoming call (`kept_body`) and a saved payment method's token (`token`). Each store of encrypted values is registered for re-encryption and says which columns it reaches. A census in the integration suite fills every store through its own service and fails a column that holds an encrypted value and that no store reaches. It reads the schema as well, and fails a column named `encrypted_` that no store reaches, with no value needed in it. So a new column that holds a secret is named with the prefix and reached by a store in the same change.

## Stored files

A stored file is kept, opened, downloaded and removed through the one files part, and never through a disk or a storage plugin directly. The part decides a file's type from its bytes, holds the file to the size of its purpose, and serves it only as a download that a browser will not run (SEC-17).

## Database changes

A database change is a Laravel migration. Deferred steps, a free-disk guard and a cleanup step are this project's own addition on top (OPS-11). Until the project is released a migration is the schema change and nothing more (`codingStandards.md`, Database changes); the rest of this section holds from the release on.

Migrations apply in the order of their time prefix, and each applies once, by name. Laravel's record of the migrations applied keeps, beside each name, the moment it was applied, and a migration applied before that moment was kept has none (ADM-17). Every write of that record goes through one class, `MigrationRecord`, which puts the moment in the same insert. A fresh install applies every migration in the order of the prefixes, and a host that is updated applies only the new ones, after all it has, so a migration whose prefix sorts before one already committed would run in one order on a new database and in another on a host. That is why work built beside other work takes its prefixes when it is joined, after the last one then committed.

A migration holds up to three parts:

| Part | When it runs | What it is for |
|---|---|---|
| `up()` | During the upgrade, in order, while the upgrade waits. It runs in one transaction, so it applies whole or not at all. A failure stops the upgrade and leaves the database at the last migration that succeeded | Schema changes, and small data changes that must be in place at once |
| Deferred steps | Afterwards, in the background, in the order the migration lists them. The upgrade records them and schedules them as a one-off scheduled job, and the scheduler picks it up | Work too slow to hold the upgrade: filling a new column across a large table, rebuilding a table. `up()` handles recent rows at once and the deferred steps do the rest |
| `cleanup()` | Only after every deferred step of that migration has succeeded. An error is logged and does not halt | The destructive last step that depends on the backfill being complete: dropping the old column |

A migration with slow work declares its deferred steps by implementing `HasDeferredSteps`. A step is SQL, or a closure for work that needs logic (`DeferredStep`). A deferred step must be safe to run again, runs outside any transaction, and writes a large table in chunks of a few seconds each, so that each chunk's locks are released as it finishes. It never opens a long transaction of its own. A statement PostgreSQL will not run inside a transaction, such as building an index without locking the table, is a deferred step. "Safe to run again" binds every deferred step and the cleanup step (`IF NOT EXISTS` and the like), because `mh db redefer` and `mh db run-deferred` run them again. It does not bind `up()`, which runs once.

A deferred step says how much free disk it needs, as its `needsFreeBytes`: `3GB`. Units are `B K KB M MB G GB T TB`, and a bare number is bytes. A step that gives none says the standing safety margin is enough, which is right for a step that only writes rows. The largest figure across a migration's steps is the requirement, since they run one at a time. A figure that cannot be read refuses the run; it is never ignored.

The disk guard fails closed. Free space is what the database host itself reports, never an estimate worked out from table sizes. The host reports it through one function in the database, which a database superuser installs once, from the statements that `mh db disk-probe` prints. When it cannot be read, every deferred step refuses. A refusal shows the migration as failed, and its steps are run again once there is room.

The base file is generated. `mh db release` writes it under `server/database/schema/`, with Laravel's `schema:dump --prune`, and is run only when the project lead asks. Nobody edits it by hand.

A migration is never amended once applied. It runs once by name, so a change folded into a committed migration never reaches a host that already applied it, and any further change is a new migration. A name of the code that a committed migration calls is changed in it when the code renames it; what it does to the database never is. Before a production cutover, the real columns of every table the change writes are compared against development's, since the list of applied migrations alone does not show a drift.

Abandoning a migration that ran on a development database means reverting its schema by hand, deleting its row from Laravel's migration record and its rows from the record of deferred steps, and confirming with `mh db status`. Otherwise the database keeps a change that no migration makes, and development no longer matches what a fresh install builds.

## Renames, and what survives a pending migration

Code survives a pending migration: anything that reads a new table or column must not crash while its migration has not yet been applied (`codingStandards.md`, Database changes). Code cannot survive a pending rename. Its migration is applied before the new code serves, and what must write while migrations run asks which name the table has.

A migration that changes a name which is stored as a value, or which a queued job carries, refuses to run while such a job waits, and says how many wait. It renames in place every column, table, index, constraint and sequence that holds the name, rewrites the name wherever it is kept as a value, the facts of a hook not yet sent and a failed job's payload among them, removes the kept idempotency answers of the operations whose answer changed, and empties Laravel's cache. It alters no audit entry: an entry names its table, its record and its operation as they were called when it was written (AUD-1).

A fresh install runs every earlier migration on the code as it is now. So an earlier migration keeps its file name, its columns and its statements, and only a name of the code that it calls is changed in it, and code that an earlier migration writes through asks which name its column has. No database migration reaches what a plugin keeps for itself (P3), so a plugin reads what it kept under either name and writes the new one. A refusal code, a path and an operation's id change in the contract alone, so a client changes with the server. What a change of name costs a site is OPS-11.
