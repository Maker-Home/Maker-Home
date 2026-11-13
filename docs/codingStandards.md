# MakerHome, the Tampa Hackerspace member system: coding standards

**Status: in force.** The one document for how this project's code is written, for the people who write it and the people who review it. The mechanical rules are enforced by a formatter, a code checker and a standards test (see **Enforcement and review**); everything else is what a standards review checks by reading. These rules govern the code and every code sample in the other documents. A throwaway script under `proofOfConceptsToTestFirst/` is one file that runs by itself and belongs to neither app, so the rules for layout, dependencies and the framework do not reach it. It keeps what the standards test checks in every PHP file: strict types, a declared type on every parameter and return, and a doc comment on every function. The rules of its own folder are in that folder's `README.md`.

The system is MakerHome (`docs/design.md` D143). Its command line tool is `mh`, and every environment variable of its own begins with `MH_`.

MakerHome is built on Laravel, the server and the reference frontend alike (`docs/design.md` D161). Naming, folder layout and formatting follow Laravel's conventions (D166). Every rule of substance in this document holds on top of them: where Laravel offers a way that a rule here forbids, the rule here stands.

## Repository layout
One repository, with a folder for each part that is deployed, named for its role and not for its technology (`docs/design.md` D113). Paths in this document are given from the repository root.

| Path | What it holds |
|---|---|
| `docs/` | The specification |
| `api/openapi.json` | The API contract. `mh api generate` writes it from the server's code, and it is never edited by hand (**API**) |
| `server/` | The API server, a Laravel app: `app/`, `bootstrap/`, `config/`, `database/`, `routes/`, `resources/views/`, `providers/`, `public/` (the one entry point for `/api/v1` and for the sign-in pages, `docs/design.md` API-13), `storage/`, `artisan` and `tests/` |
| `referenceFrontend/` | The reference frontend, a second Laravel app: its own `app/`, `bootstrap/`, `config/`, `routes/`, `resources/views/`, `public/`, `artisan` and `tests/` |
| `reader/` | The reference reader (`docs/design.md` section 10.7) |
| `tests/e2e/` | The browser tests, which drive the frontend against a real server |
| `dev/` | The `Dockerfile`, and the entrypoints and service configuration for the containers |
| `compose.yml`, `compose.override.yml` | The containers (**Containers**) |
| `mh` | The command line tool, run from the root |
| `LICENSE` | The text of the GNU Affero General Public License, which the code is under (`docs/design.md` D181). It is the license's own text and is never edited: the date and the names in it are the license's |

- **The server and the frontend are separate Laravel apps and share no code** (**API**). Nothing under `referenceFrontend/` includes anything under `server/`, and the standards test fails a file that does. What joins them is the API contract: the frontend's client is generated from `api/openapi.json`, which is generated from the server's code.
- **Each has its own `composer.json`,** its own `vendor/`, its own configuration, its own tests and its own container. Neither has an environment file: the environment comes from the containers (**Containers**). Neither has a build step for scripts or styles: the built files of the Tabler kit are committed (**Pages**), and a script is a plain file. Laravel's starting skeleton is cut down to what is used: no sample user model, no model factory or seeder, no script build files and no example environment file.
- **The entry points** (`docs/design.md` R43) are the two Laravel gives each app, and `mh`. `public/index.php` takes every request. `artisan` runs everything else: the worker, the scheduler and every command. The tests have one of their own, `tests/bootstrap.php` in each app. No other file is one (**Files**).
- **Namespaces follow folders.** In both apps `app/` is the namespace `App\`, as Laravel has it. In the server a drop-in provider is `Providers\<Name>\`, a fixture is `Database\Fixtures\` and a test is `Tests\`.
- **Laravel's type folders, each with a sub-folder for each part.** A part is one section of the system, such as memberships, permissions or hooks. A class is found by its type and then by its part:

  | Folder under `server/` | What it holds |
  |---|---|
  | `app/Models/<Part>/` | The records, as Eloquent models (**Database and data**) |
  | `app/Models/Concerns/` | The traits that make a model a record (**Database and data**) |
  | `app/Services/<Part>/` | The part's logic, and the only place a model is queried (**Dependencies, providers and hooks**) |
  | `app/Jobs/<Part>/`, `app/Listeners/<Part>/` | Queued work, and what listens for a hook |
  | `app/Http/Controllers/Api/<Tag>/` | The operations, with their form requests in `app/Http/Requests/<Tag>/` and their resource classes in `app/Http/Resources/<Tag>/` (**API**) |
  | `app/Http/Middleware/` | The API layer (**API**) |
  | `routes/api/` | The API's routes, one file for each part (**API**) |
  | `app/Console/Commands/<Group>/` | The artisan commands, a folder for each group of `mh` (**The command line tool**) |
  | `app/Console/Front/` | `mh` itself, which runs without starting Laravel (**The command line tool**) |
  | `app/Enums/`, `app/Contracts/` | The enums, the catalogues among them. The contracts, with the capability contracts in `app/Contracts/Capabilities/` |
  | `app/Support/<Part>/`, `app/Support/` | A part's value objects and the helper classes its services lean on, which query no model. What belongs to no one part is in `app/Support/` itself |
  | `app/Providers/` | One service provider for each part, `<Part>ServiceProvider` |
  | `database/migrations/`, `database/fixtures/` | The migrations (**Database changes**) and the fixture classes (**Tests**) |
  | `providers/<Name>/` | The drop-in providers (**Dependencies, providers and hooks**) |
  | `storage/` | Laravel's storage folder, used where no container gives the service another (**Containers**) |
  | `tests/Unit/`, `tests/Feature/`, `tests/Support/` | The two suites and the fakes (**Tests**) |

- **"Provider" alone is the design's word:** a drop-in implementation of a capability (`docs/design.md` section 6). Laravel's own class, which registers a part with the application, is always written "service provider".
- **A part registers what it adds in its own service provider,** and nowhere else: its listeners, its scheduled jobs, its setting definitions, its notifications and its rate limiters. Laravel's event discovery is switched off, so a listener is registered once, by its part's service provider, and is never found by its folder. A command registers by being under `app/Console/Commands/`. A part's operations are listed in its route file (**API**).
- **An operation's controller is named for the operation.** Its class name is the operation's `operationId` in the contract, in StudlyCase: `makePersonalToken` is `MakePersonalToken`. It is in `server/app/Http/Controllers/Api/<Tag>/`, where `<Tag>` is the operation's tag in the contract (**API**).
- **Another client is another folder beside these,** added when someone builds it. It uses the published API and nothing else.

## PHP

### Files
- `declare(strict_types=1)` in every PHP file.
- One class, interface, enum or trait per file, in a file of the same name, autoloaded by name through Composer. The files that are not a class are the ones Laravel's layout gives a place: the entry points **Repository layout** names, the files under `bootstrap/`, `config/` and `routes/`, a migration, which returns one anonymous class (**Database changes**), and a Blade template. No code runs at file scope anywhere else.
- The PHP version is the most current stable one (`docs/design.md` D174), which is 8.5, and the framework is Laravel 13. Each `composer.json` requires both, and the image fixes the release of PHP that runs (`dev/Dockerfile`). When a newer PHP is stable and the framework and every package support it, the version is raised in one change: both `composer.json` files, the image, and whatever the checks then report.

### Functions
- **Every function is fully declared** (`docs/design.md` D172). Each parameter carries a type declaration and a descriptive camelCase name. Every function and method declares its return type, `: void` included. Only `__construct` and `__destruct` are excepted, because PHP forbids a return type there.
- **The declared type is what the function really returns:** `true|Refusal`, `?int`, `Membership|Refusal`. Read every `return` statement and every caller before writing it. Never a convenient `mixed`. Never widen a type to make a caller fit: a caller passing the wrong type is the bug and gets its cast at the value's source (a value read from a query string is a string). Where an overridden method of the framework declares a parameter with no type, PHP allows only `mixed` there: it is declared, and the doc comment says the real type.
- **A doc comment on every function** says what the types cannot: meaning, units, and what each refusal means. A test method's name is its sentence and needs no doc comment; neither do PHPUnit's lifecycle methods.
- **Every property is typed.** A value object's properties are `readonly`. Where the framework offers an attribute in place of an untyped property to override (`#[Signature]`, `#[Description]`, `#[Table]`, `#[Fillable]`, `#[Guarded]`, `#[Tries]`), the attribute is used. An untyped property is allowed only where the framework declares the property with no type and offers no attribute, and its doc comment gives the type.
- **Every class constant is typed:** `private const string CIPHER = 'aes-256-gcm';`.
- **A method that replaces another carries `#[\Override]`** (`docs/design.md` D173): one that overrides a method of the framework or of a parent class, or implements a method of an interface. If an upgrade renames or removes the method it replaced, PHP stops with an error. A constructor carries none: PHP does not count a parent's constructor as a method to replace, and stops at the marker there.
- **Nothing is left to be inferred.** A parameter, a return, a property or a constant with no declared type is a defect, in production code and in tests alike, and the checks in **Enforcement and review** fail it. The exceptions are the two stated above: the return of a constructor or a destructor, and the untyped property that the framework forces.
- Closures and arrow functions need no doc comment. Each declares the type of every parameter and of its return. A closure that is a deferred step is declared in full (**Database changes**).

### Naming and words
- **Names follow Laravel's conventions** (`docs/design.md` D166). Classes, interfaces, enums, traits, enum cases and namespaces are StudlyCase: `MembershipService`, `RefusalCode::NotFound`. Methods, functions, variables, parameters and properties are camelCase. A test method is the exception: its name is `test_` followed by snake_case words, as Laravel's formatter writes it (**Tests**). Class constants are UPPER_SNAKE_CASE. Database names, and so a model's attributes, are snake_case (**Database and data**). No `$_` throwaways: `foreach (array_keys($plans) as $planId)` says what is meant.
- **The API is lowerCamelCase** (`docs/design.md` D64): JSON fields, URL path segments, hook names (`membership.lapsed`), refusal codes and every other value of a catalogue. Two kinds of class carry a name across, and nothing else maps one. The resource class is the one place a model becomes API fields (`paid_through` becomes `paidThrough`). The form request is the one place input becomes typed values (**API**).
- A fixed list of values is a backed enum or a set of class constants, never free text compared against string literals.
- **Nothing names the organization.** No code, page template, built-in text, default setting or test contains the hackerspace's name, logo, address, plan names, room names or chat channel names. They are settings or data, read where they are needed (`docs/design.md` OPS-9). The documents under `docs/` are the one place the hackerspace is named.
- The project's words are the vocabulary in `docs/design.md` section 4, and they are the same words in code, in the API, on screens and in documents. The ones that are easy to get wrong: a **device** is a machine or tool that access is controlled to. The small controller that scans a credential at a device or door is a **reader**. A member's phone is a **phone**, and its registered badge key is an **enrollment**. Anything on the calendar is an **event**, and a class is an event that teaches a **course**. A named announcement of something that happened is a **hook**, never an "event". The record that a person is signed off on something is a **certification**. An extra a member pays for is a **service**, and the numbered thing it hands out is a **unit**. A person without a membership is a **nonmember**, never a guest. The QR code in a registration's confirmation is a **pass**. American spelling (`color`).

### Answers, failures and guards
- A function that can refuse answers with the one envelope, a `Refusal` object carrying `code` (a stable lowerCamelCase string that the API returns unchanged), `message` (for the person) and `devMessage` (for the developer who called, **API**), and declares it in its return type (`true|Refusal`, `Registration|Refusal`). Never a bare `false` or `null` that says nothing.
- Exceptions are for the unexpected (a bug, the database gone). A refusal is an expected answer and is returned, not thrown.
- **Prevention, not janitors.** An invariant is enforced by construction: one transaction around create-plus-mutate, a guard that throws outside its safe context, read interfaces that cannot write. Never a recurring sweep that repairs what should have been impossible. A one-off script that fixes existing damage is fine; a scheduled job that keeps fixing it is not.
- **A count or a claim that must hold is written outside any transaction.** A count of wrong guesses, and a claim that a code or a challenge was used, are kept on the request's own database connection, so a transaction that rolls back would take them along. The code that writes one throws when a transaction is open, and its contract says so. Its caller checks first and opens its transaction afterwards. A guess is counted before it is checked, and the count is taken back when the guess was right (`docs/design.md` SEC-20, R97).
- **One browser's requests are answered one at a time.** The sign-in pages and the reference frontend each hold a lock on the browser's session for the whole of a request, from before the session is read until after it is written, with Laravel's own session blocking. So what a session keeps for one use is used once, and a value read by one request is the value the next one finds. The lock lasts longer than the longest a request may run, and a configuration test holds it to that. A request that cannot get the lock in that time is answered with a page that says to try again, never an error page (`docs/design.md` SEC-21, R128).
- **Derived, not stored.** A value that follows from recorded facts is computed when asked, and no column, cache or flag records it. Membership standing, a person's age and age band (from the date of birth), whether a certification or a waiver is current, whether a seat is free and whether an item belongs in a queue are never kept up to date by a job, or by a person ticking a box.
- **A notification step checks its reason first.** Any message sent later than the hook that caused it (a reminder, a step in a sequence) asks whether its reason still holds at the moment it sends, so nobody is chased for something already done.
- **Nothing personal goes to a shared channel.** Code that posts to a chat channel or a mailing list takes a list or a channel, never a person's payment state, standing or record.
- **Watchdogs alert and reclaim; they never do the work.** A supervisor may reclaim stuck state, report health and alert. It never runs the watched component's workload as a fallback.
- **A "nothing changed" fast path compares the exact write-set** the writer would produce, built by the same function the writer uses, against what is stored. When equality cannot be proven, treat it as changed.
- **Guards are for automation, not people.** Hard allowlists and environment refusals belong on unattended paths (workers, readers, scripted imports) and name the one hazard they prevent. A person pressing a button behind a confirm that shows the exact change is the gate.
- **One decider per decision; the ledger is the record; everything downstream carries it out.** Two pieces of code answering the same question is a disagreement waiting to happen.
- **Every write to a record goes through the one audit path.** No code changes a stored record by a route that does not write the audit entry in the same transaction: everything `docs/design.md` AUD-1 lists, the request id, and each field before and after as its audit class allows (**Database and data**). A direct `UPDATE` or `DELETE` outside that path is a defect. Audit entries are only ever inserted. The audit path is for records. Working state is what the system keeps in order to run and is not a record: counters, claims, run rows, last-called stamps, the stored log. It lives in working tables, which are a fixed, reviewed list (AUD-1, D154), and is written through a store of its own. Adding a table to that list is a review point: a standards review checks that what the table holds is working state and not a record.
- **One function answers "may this caller do this, to this record?"** from the person's roles, their age band, any exception, their relationship to the record and the scope of the credential they came with (`docs/design.md` PRM-11). Nothing checks a role's name, a person's age, a level, a relationship or a scope by itself. Laravel's gate hands every check to that function, which always answers: `can`, `authorize` and `@can` in a template all reach it. No policy class and no gate definition exists, and a test fails for either. The reference frontend's gate asks the API.

### Dependencies, providers and hooks
- **The framework is Laravel, and a package beyond it needs a reason** (`docs/design.md` D161, OPS-18). The project is built on Laravel and what comes with it, plus a small, written list of packages, each there for a stated reason. A package earns its place when it does one job that would be risky or wasteful to write by hand, such as a security protocol. Adding one is the project lead's call.
- **Dependencies arrive through the constructor, typed by contract.** A class under `app/` takes its collaborators through its constructor, typed by a contract wherever the design names a seam. A queued job and an artisan command take theirs as parameters of `handle()`, because a job's constructor carries its data. A one-off script takes its own through its constructor, because `OneOffCommand` keeps `handle()` (**One-off scripts**). An Eloquent model is made by the framework and not by the container, so it takes none: a record reaches the audit path and the source of its random id only through the database connection it is saved on (**Database and data**). No `global`, no static lookup of a service, no `new` of a collaborator inside a method (value objects are fine).
- **Facades and Laravel's helper functions are for wiring only.** A facade, `app()`, `config()`, `now()`, `auth()` and `request()` are each a static lookup. They are used where the application is assembled and nowhere else: `bootstrap/`, `config/`, `routes/`, service providers, migrations, tests and Blade templates. The container is touched only there.
- **A model's static query methods are called only inside `app/Services/`** (`Membership::where(...)`, `Person::find(...)`). Everything else asks a service. The standards test enforces this rule and the one before it. Of the rule before that, it finds a static lookup, and a review finds a `global` or a collaborator made with `new`.
- **Every outside system is reached through a capability contract** under `server/app/Contracts/Capabilities/`. Each capability interface of `docs/design.md` section 6 is one contract there, named in StudlyCase: `PaymentProvider`, `MessageTransport`, `EventPublisher`, `AccessController`, `ImportSource` and the rest. A contract is for a capability, never for one product: Slack is a `MessageTransport` beside email and text, and a reader at a door is an ordinary API caller with an integration key. Dispatch through the contract, never `method_exists()` or `instanceof` against a concrete provider.
- **The core never names a provider.** No `if ($providerName === 'paypal')`. What a provider can optionally do is a declared ability the core asks about (`docs/design.md` INT-4). The core knows no product's markup either: it hands a message transport plain text, and the transport escapes what its own product would read as markup or as a mention (MSG-1, R82).
- **A provider acts when told and decides nothing.** It carries out one action at a time: take this payment, send this message, publish this event. It holds no schedule, no rule and no status that the system runs on. When a renewal is due, what is owed and who is in good standing are worked out by the core and never read back from a provider, so a provider can be swapped with nothing else changing (`docs/design.md` P14).
- **A provider is a self-contained directory** under `server/providers/`, with a manifest, in its own namespace. It reads and writes core data only through the services handed to it, keeps its own state in the store the core gives it, and declares in its manifest every setting and secret it needs, with the least authority its key needs at the outside system (`docs/design.md` INT-6). It never opens its own database connection to core tables.
- **A provider is accepted when it passes the conformance suite for its contract.** Each contract ships with that suite and with a fake implementation under `server/tests/Support/`.
- **Every provider call that can be repeated carries an idempotency key** made from the row it serves, so a retry never charges twice, sends twice or publishes twice. For a message, whether it was handed over and the outside system's id for it are kept on the message's record and nowhere else. The core holds a lock on the message while it hands it over, and a transport passes the key to an outside system that takes one and keeps no answer of its own (`docs/design.md` MSG-8, R101).
- **A call out checks who it reaches** (`docs/design.md` SEC-65). Every call to an outside system verifies the other side's certificate, and no code and no setting turns that off. A call to an address that came from a setting (an outgoing webhook, a provider's settings, a calendar publisher) goes through the one function that makes the checks of SEC-65 at the time of each call. No provider makes such a call around it.
- **Signing in is one part, and a token is checked in one place** (`docs/design.md` SSO-13, SSO-14). Only the sign-in part reads a password, a second factor, a sign-in session or a token; every operation asks it who the caller is. It serves its own pages, and they are the only place a password or a second factor is typed: no operation accepts either, and nothing under `referenceFrontend/` has a field for one (API-13). A client, the reference frontend included, gets a person's token by the authorization code flow of the OAuth 2 standard, with PKCE: it sends the person's browser to the server and exchanges the one-time code that comes back (API-14). A person's token is a signed value, made and checked by Laravel's OAuth 2 server and never by code written here (D167). It is short-lived and revocable, and it names its sign-in session, never the person (API-15). The sign-in part registers that server's two addresses itself, the authorization address and the token address, behind the project's own middleware. No other route of the library is switched on. Nothing issues the cookie that the library's guard would accept, and a test sends one and expects no caller (API-16). An integration key stays the system's own (API-22).
- **No security protocol is written here.** People's tokens come from Laravel's OAuth 2 server (`docs/design.md` D167). The second factor is checked by Laravel's own packages, one for codes from an authenticator app and one for passkeys and security keys (D170, OPS-18). They are building blocks inside the project's own sign-in pages: their routes and their ready-made pages are switched off, and the pages, the emailed link, the recovery codes and the fresh proof are written here to the rules of `docs/design.md` section 15.3. Sign-on for other tools is a future feature (section 5.6). When it comes, the rest of its protocol code comes from an established library or server too.
- **An import writes no hooks.** A record brought in by an import is stored without announcing it, and code that acts on a derived state (a no-show, attendance due, a come-back message) checks the area's starting point first, so history is never acted on (`docs/design.md` MIG-22, MIG-23).
- **Hooks are announced after the change is committed,** through the outbox written in the same transaction. One announcer does it, and it refuses outside a transaction. A listener is idempotent, runs in a worker as a job of its own and can fail without failing the operation that announced the hook. A hook's payload goes to every listener and every outside subscriber alike, so it carries nothing that only the server's own listeners need: that is kept on the record the hook names, and the listener reads it there (`docs/design.md` R89).
- **A rule** (an extension point inside a decision, such as `AccessRule`) answers with a typed verdict and never writes. A rule that throws is treated as a denial with its own reason code. For a `PriceRule` or a `TaxRule` a denial stops the charge; the rule is never skipped (`docs/design.md` INT-10).

## API
- **Many clients build against the contract, so it is exact** (`docs/design.md` D169, API-1). The reference frontend is the first-party example of a client and not the only one. Nothing in the API is shaped for it alone, and nothing about an operation is true in the code and missing from the contract.
- **Each fact about an operation is declared once, in code** (`docs/design.md` API-1, D153, D171). An operation is a route, a single-action controller, a form request and a resource class. The route gives the method and the path, names the controller and carries the four things below. The form request declares the input. The answer is the declared return type of `__invoke`: a resource class, or `Refusal`. Nothing about an operation is written anywhere else by hand, and tests check each operation's answers against what it declares.
- **Operations are listed in ordinary Laravel route files,** `server/routes/api/<part>.php`, one file for each part. The application loads every file in that folder, so a part adds its operations by adding its file. Each route names its single-action controller and carries its declarations as route middleware.
- **Every operation declares four things:** a permission key or `public`, a rate limit class, whether it asks for a fresh proof (none, each time or recent), and which scopes of token include it (`docs/design.md` API-10, SEC-59, API-24). Each of the four is route middleware on the operation's route, built from an enum case of its catalogue. So the middleware that enforces a declaration is the declaration. One test walks every route under `/api/v1` and fails one that lacks any of the four, or that names a value its catalogue does not hold. Whether an operation takes an idempotency key, and the refusals it can answer with, are declared on its route as well.
- **The contract is declared, never inferred** (`docs/design.md` API-1, D171, R45). `mh api generate` runs the project's own generator. It writes `api/openapi.json` as OpenAPI 3.1 in JSON, from the routes and their middleware, the form requests' rules and the resource classes' typed properties, and then writes the reference frontend's client from that file. Every field and every type in the file is one the code declares. No tool works a schema out by reading a method's body, a model or the database, and the generator stops at a rule it cannot translate. Both files are committed, and neither is edited by hand: a change is made in the code and the command is run again. A test fails when a committed file differs from what the command would write.
- **A change that would break an existing client fails a check** (`docs/design.md` API-2, D171). The check compares the generated contract with the last released one. It fails on an operation or a field removed or renamed, a type changed, an input made required that was not, a value removed from a list of allowed values, and a permission, a scope or a fresh proof made stricter. The last released contract is a committed file of its own, `api/openapi.released.json`. Only `mh api release` writes it, and that command is run only when the project lead asks. Until the first release there is nothing to compare with. A breaking change is made only as a new version of the API.
- **Each catalogue is an enum with one home,** under `server/app/Enums/`: the permission keys, the rate limit classes, the scopes, the visibility classes, the hook names, the queue keys and the refusal codes (`docs/design.md` API-10). Code names a value by its enum case and never by a string literal, so a value that is not in its catalogue cannot be written. The generated contract carries a copy of each catalogue.
- **Where a request came from grants nothing.** No operation is limited to the building's network (`docs/design.md` D104, SEC-44). One rule by address takes away and never gives: a reader's key and the card system's key are refused unless the connection itself came straight from an address on the building's list, and not through the tunnel (SEC-60). The API layer makes that check in one place, for those two kinds of key and no other. An empty list refuses them everywhere.
- **The caller's address comes from one function** (`docs/design.md` SEC-54). It believes the front's header only on the connector's own listener. It believes an address that a caller states only from a key that holds that permission, which is a frontend's key (API-17). Otherwise it takes the address of the connection. A range of network addresses is never proof that a request came through the front. The address is used for rate limits, the audit trail and the log, and no other code reads a forwarded-address header or a stated address: Laravel's middleware that trusts proxies is taken out, and nothing asks the request for its address. The reference frontend works out the address it states in a function of its own, and both functions pass the same test cases, which include the two that SEC-54 names.
- **Nothing relies on the front.** People outside come in through the front (Cloudflare first), over a tunnel that the server opens outward, and by no other route (`docs/design.md` SEC-52, SEC-53). It is the first line and never the only one: the system's own rate limits and challenges are complete, and are tested, with no front at all (SEC-55). Nothing is written for one front's product: its name appears in settings and never in logic, and the name of its address header is a setting.
- **Nothing relies on the API being hidden.** The API is on the internet from the first day (`docs/design.md` D104). Permission, scope, fresh proof, rate limit, input checking and audit are applied by the API layer to every request, before the operation's code runs. None of them is left to the frontend, to the front or to the network, and an operation never checks its own limit and never bypasses the layer. Every request has a size limit and a time limit, and every list, search and report has a limit on what one call can cost.
- **The API layer is middleware, and its order is fixed in one place.** For every request, first: the request id, the time limit, `no-store`, the size limit, and the listener and the address of the connection, where a blocked address is refused. Then, once the operation is known, in this order: who the caller is; the caller's address; the rate limit of the operation's class; scope; permission for the operation; each id in the path resolved to its record, where an unknown id is not found; permission for that record, where a record that is not the caller's is the same not found; input; a repeat that has a kept answer, which is answered with that answer and goes no further (`docs/design.md` API-4, R64); fresh proof; the idempotency key, under which a new answer is kept; one transaction around the operation's code; and the answer, which is filtered by visibility class, given its status and logged. No operation adds, removes or reorders a step.
- **A caller reaches only their own records, and what a relationship on record gives** (`docs/design.md` SEC-10, PRM-15). A record that is not the caller's is answered as not found, exactly as one that does not exist, so nobody can count records by the answers. Every operation that takes an id has a test that calls it with another person's id and expects that answer, with a case for each relationship of PRM-15.
- **Every id that leaves the server is a long random value** from the system's random source, never a counter and never a database key: in a path, an answer, a link or a code (`docs/design.md` SEC-10). A person's is their one stable id (SSO-12).
- **A resource class is a `final readonly` class with typed properties,** one for each field of the answer. It does not extend Laravel's `JsonResource`: its typed properties are the declaration.
- **Every field of a person has a visibility class,** declared by an attribute on the field in the resource class that carries it, and nowhere else. An answer carries only the fields whose class the caller may see, and a list is filtered and sorted only on those (`docs/design.md` SEC-10, API-5). No operation picks fields by checking a role itself.
- **Public answers do not reveal who is on file.** Sign-in, password reset and registration lookups answer the same way, and take the same time, whether or not the email is known (`docs/design.md` SEC-16).
- **Nothing private may be stored along the way** (`docs/design.md` SEC-62). Every answer to a signed-in caller or a key, and every file that is not public, carries `Cache-Control: no-store`. The API layer sets it, the frontend sets it on what it serves to a signed-in person, and a test fails for an answer without it.
- **Input is checked against what the operation's form request declares, before any code acts on it** (`docs/design.md` SEC-17). Its rules are the declaration. A field it does not declare is refused, not ignored, and that is switched on once for every form request. Input is checked as it was sent: Laravel's middleware that trims strings and turns empty strings into nulls is taken out. The operation's code reads the typed values the form request gives and never the raw request.
- **The reference frontend calls only the published API.** It holds no database credentials and shares no code with the server: its client is generated from the contract, as any other client's can be with standard tools. A capability the frontend needs is added to the API, never reached around it. It gets a person's token, and renews it, at the server's two OAuth addresses, which the contract names and which are not operations (`docs/design.md` API-8, API-14). The generated client holds operations only, so that exchange is one class of the frontend's own. Every call it makes to the API carries its own key (API-17).
- Paths are `/api/v1/<pluralName>/<id>`, lowerCamelCase. A primary id travels in the path, never in the query string. A GET never changes state.
- A refusal leaves as the one envelope, `{"error": {"code", "message", "devMessage", "fields"}}`, with the HTTP status that fits (400 malformed, 401 no credential, 403 the caller may not use the operation, 404 not found, a record that is not the caller's included, 409 conflict, 413 a request too large, 422 refused by a rule, 429 over a rate limit, 500 a failure that is not the caller's doing, 503 the server cannot answer now). A `Refusal` renders itself as the envelope. Laravel's own exceptions (a failed validation, not found, too many requests, a request too large, anything unexpected) are turned into the same envelope in one place, so no answer leaves in another shape. A `devMessage` leaves the server with the refusal, so it is written for a stranger: it never says whether another record exists and never carries a query, a path or a secret (`docs/design.md` API-3). What only the server's own developers should see goes in the log. The access check is the stated exception: every decision is a 200 (`docs/design.md` section 10.4).
- Every POST that moves money, creates a registration or sends a message accepts an `Idempotency-Key` header and answers a repeat with the first result.
- Lists are paged by cursor. Times are UTC in ISO 8601. Money is an integer count of minor units with an ISO currency code. Durations are seconds.

## Logging
- **One logger, set up in one place.** The application has a single PSR-3 logger, Laravel's, with Monolog underneath. It is set up in `config/logging.php` and handed to whatever needs it through its constructor, never reached through the `Log` facade (**Dependencies, providers and hooks**). No class builds its own logger or opens a log file, and nothing writes with `echo`, `print`, `error_log()`, `var_dump()`, `dump()` or `dd()`. A command speaks to its terminal through the command's own output methods, and that is not its log.
- **Where the log goes is one setting, and the environment decides it.** Sending the log somewhere else is changing an environment variable, never changing code. `MH_LOG_WRITE` takes one of three values, and `config/logging.php` maps each to one of Laravel's log channels:

  | Value | The log goes to | Used for |
  |---|---|---|
  | `stdout` | Standard output | Containers, where the container's own log collects it, and development |
  | `file` | The path in `MH_LOG_FILE` | Test runs, each of which gets a file of its own, and a one-off script that wants its own log |
  | `syslog` | The host's system log | A server run directly on a host. This is the default when nothing is set |

- **Every process honors the same setting,** in both apps, under the web server and under artisan: the API, the sign-in pages, the reference frontend, the worker, the scheduler and every command. A process that should also show its log somewhere else (a worker on its console) adds a second channel. It never replaces the configured one.
- **The level is a setting too** (`MH_LOG_LEVEL`). Detail is turned up or down by level, never by leaving context out of an entry: the detail is there for the day the debug log is needed.
- **Context is added once, through Laravel's `Context`, not by every caller:** the request id, the person or integration key acting, where the request came from, and the job or hook being worked. `Context` carries it into every queued job the request leads to. Where it came from is three things, as in the audit trail: the address stated, the address of the connection, and what vouched for the first (`docs/design.md` AUD-1). A log call adds only what is particular to it, as named context fields and never pasted into the message:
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
- **An alert is one more log channel** at `error`: a push message, a chat channel. It is attached only in web and worker processes, and never in a test run.
- **The log an admin searches is one more channel too:** a table, the stored log, added beside the configured one and never in its place (`docs/design.md` LOG-4).
- **A test run has its own log.** The test bootstrap sets `MH_LOG_WRITE=file` and points `MH_LOG_FILE` inside that run's temp directory. When the run ends the file is copied to `server/tests/testLog`, so the last run's log is always in one known place. A test that asserts on logging is given a logger that records in memory. It never reads a log file from disk.

## Database and data
- The database is PostgreSQL 17, reached through Eloquent models and, for working tables, Laravel's query builder. The audit trail's own tables are written by the audit path and by nothing else. Values are always bound, never written into SQL text. A raw statement is written only in a migration, a working store, the lock wrapper, the disk probe and the `mh db` commands. A model casts each column to its PHP type, so integers and booleans arrive as PHP ints and bools.
- **Database names are snake_case,** lowercase and never quoted, which is the PostgreSQL convention and Laravel's: `paid_through`, not `paidThrough`. A table is named in the plural (`memberships`), its key is `id`, a reference to another table is that table's singular name with `_id` (`person_id`), and the times a row was made and last changed are `created_at` and `updated_at`.
- **A model's attributes are its columns, in snake_case** (`$membership->paid_through`). The API never sees one: the name is mapped once, in the resource class on the way out and in the form request on the way in (**Naming and words**).
- **Use the database's own types:** `timestamptz` for a moment, `date` for a day, `boolean` for yes or no, `bigint` for ids and for money in minor units, `text` for text, and `jsonb` only for data whose shape belongs to a provider. A new row's key comes back from the insert itself (`INSERT ... RETURNING`), never from a second query.
- **A record is an Eloquent model with two traits.** `HasPublicId` gives it its random id, in `public_id`, and makes that the model's route key. `Audited` is the one audit path (**Answers, failures and guards**): it writes the entries in the transaction that makes the change, and a save outside a transaction, or with nobody known to be acting, throws.
- **No statement reaches a record table around those traits.** An insert, an update or a delete on a record table that the audited trait did not open is refused at the database connection. So a write through the query builder, a mass update or a raw statement against a record fails, and cannot slip past the audit trail.
- **Nothing else reaches a record table around the audit path** (`docs/design.md` R51). A foreign key on a record table never cascades and never sets null, because the database would then change a record with no entry: its action on delete and on update is no action or restrict. A column of a record table has no database default, the key and the public id excepted, because a value the database fills in is missing from the entry: a default lives in the model. A schema statement runs only inside a migration, and the connection refuses one anywhere else. The few places that must run one outside a migration, creating a database among them, are named in the header of the class that guards the connection. No code outside the audit part touches the database driver directly: nothing else asks the connection for its driver's handle, and nothing opens a driver connection beside it. A test fails a break of each (**Enforcement and review**).
- **A row's key never leaves the server.** A record that is named outside the server has a random id as well, and that is the only one the API carries (**API**).
- **A working table has no model.** It is written through its own working store. The working tables are one list in one file (`docs/design.md` D154), and the tables Laravel keeps for its own running, which it writes itself, are on it: its migration record, its queue, its cache and its sessions. So are the tables where Laravel's OAuth 2 server keeps codes, tokens and renewal values, which it writes itself (AUD-1).
- Named locks only through the project's lock wrapper, which turns a name into a PostgreSQL advisory lock. Prefer the kind that is released when the transaction ends.
- The schema changes only through migrations (**Database changes**, below).
- Add a column only for a new fact that nothing else records. A value derivable from existing columns is derived (**Answers, failures and guards**), and speed is not a reason to store it.
- No business logic in triggers. No planner hints and no session settings to force a query's plan: a slow query gets `EXPLAIN ANALYZE`, a better index or a restructure.
- Ledger rows are never updated or deleted. A correction is a new row that names the row it corrects.
- **Payment data:** never store, log or pass through a card number, a security code or a bank account number. A stored payment method is the provider's token plus display hints, and the token column is encrypted.
- **Secrets come from the environment** (`docs/design.md` SEC-4). The database credentials and the master encryption key are read from environment variables and from nowhere else. No secret is written in code, in the repository, in a committed file, in a default setting or in a test, and a local environment file is listed in the ignore file. Every other secret (provider keys, signing keys) is stored encrypted under a key derived from the master key, one derived key per purpose. Every encrypted value is stored with the version of the key that encrypted it, so that a key can be replaced (SEC-64). A secret that only needs comparing, such as an integration key, is stored as a hash. Code that reads a secret fails loudly at start when the variable is missing, and never falls back to a built-in value.
- **Stored data is encrypted through the keyring,** which holds the master key and its derived keys, by the keyring's own cast on the model's column. Laravel's `encrypted` cast and its `Crypt` facade are not used for stored data, because they write no key version. Laravel's own encrypter protects only cookies and session payloads. Its key is derived from the master key when the application starts, so one secret starts the server, and `key:generate` is never run.
- **Identity documents** (a copy of a driver license, a proof of address) are not always kept: whether an image is kept is a setting, and code that records an ID check never assumes one exists (`docs/design.md` MEM-18). Where one is kept, it is read through the one class that owns them, which checks the permission, demands the fresh proof and writes the audit row in the same call, for a member viewing their own as for an admin (SEC-35). No other code opens the stored file, builds a link to it, or includes it in a list, report, export, message or token.
- **Every field declares its audit class** where the field is declared, which is on its model: secret, sensitive or ordinary (`docs/design.md` AUD-9). A test fails for a column with none. The audit path writes each entry by that class, and no caller decides what an entry holds.
- **A charge names its biller.** While two systems can bill, the code path that charges a membership checks who bills it and refuses anything not its own. The check is a guard on an unattended path and has no override.
- **Personal data** is kept to what a requirement needs. Every personal field belongs to one class that owns its reads, its export and its deletion.
- Times are stored in UTC and shown in the organization's time zone.
- Destructive data changes (DROP, DELETE, mass UPDATE) are never run unasked.

### Database changes
A database change is a Laravel migration. Deferred steps, a free-disk guard and a cleanup step are this project's own addition on top (`docs/design.md` D162, OPS-11).

- **A change is one migration** under `server/database/migrations/`, named as Laravel names them: its time prefix, then what it changes, in snake_case. Migrations apply in the order of that prefix, and each applies once, by name.
- **Migrations go forward only.** A migration has `up()` and no `down()`, and Laravel's commands that roll a migration back are not used.
- **A migration holds up to three parts:**

  | Part | When it runs | What it is for |
  |---|---|---|
  | `up()` | During the upgrade, in order, while the upgrade waits. It runs in one transaction, so it applies whole or not at all. A failure stops the upgrade and leaves the database at the last migration that succeeded | Schema changes, and small data changes that must be in place at once |
  | Deferred steps | Afterwards, in the background, in the order the migration lists them. The upgrade records them and schedules them as a one-off scheduled job, and the scheduler picks it up | Work too slow to hold the upgrade: filling a new column across a large table, rebuilding a table. `up()` handles recent rows at once and the deferred steps do the rest |
  | `cleanup()` | Only after every deferred step of that migration has succeeded. An error is logged and does not halt | The destructive last step that depends on the backfill being complete: dropping the old column |

- **A migration with slow work declares its deferred steps** by implementing `HasDeferredSteps`. A step is SQL, or a closure for work that needs logic. The file returns one anonymous class, as Laravel writes a migration, and its methods and each step's closure are fully declared as a function is (**Functions**).
- **A deferred step must be safe to run again,** runs outside any transaction, and writes a large table in chunks of a few seconds each, so that each chunk's locks are released as it finishes. It never opens a long transaction of its own. A statement PostgreSQL will not run inside a transaction, such as building an index without locking the table, is a deferred step.
- **A deferred step says how much free disk it needs,** as its `needsFreeBytes`: `3GB`. Units are `B K KB M MB G GB T TB`, and a bare number is bytes. A step that gives none says the standing safety margin is enough, which is right for a step that only writes rows. The largest figure across a migration's steps is the requirement, since they run one at a time. A figure that cannot be read refuses the run; it is never ignored.
- **The disk guard fails closed.** Free space is what the database host itself reports, never an estimate worked out from table sizes. The host reports it through one function in the database, which a database superuser installs once. When it cannot be read, every deferred step refuses. A refusal shows the migration as failed, and its steps are run again once there is room.
- **The commands,** each an artisan command under `mh:db:` (**The command line tool**):

  ```
  mh db create <name> [--load-samples]   Create a database from scratch
  mh db install [--load-samples]         Fresh install into an existing database
  mh db load-samples                     Add the sample data to a development database: the sample admin (OPS-37) and the development frontend's client and key. Refused in production
  mh db upgrade                          Apply pending migrations, then record and schedule their deferred steps
  mh db status                           Show the migrations applied and pending, and the state of every deferred step
  mh db reapply [name]                   Run one migration again. For development only
  mh db redefer [name]                   Schedule a migration's deferred steps again, for the next tick
  mh db run-deferred [name]              Run a migration's deferred steps now, in the foreground, disk guard waived
  mh db release                          Fold the migrations into a new base file
  ```

- **The base file is generated.** `mh db release` writes it under `server/database/schema/`, with Laravel's `schema:dump --prune`, and is run only when the project lead asks. Never edit it by hand.
- **Never amend an applied migration.** A migration runs once by name, so a change folded into a committed migration never reaches a host that already applied it. Any further change is a new migration. Before a production cutover, compare the real columns of every table the change writes against development's; do not trust the list of applied migrations alone.
- **Abandoning a migration that ran on a development database** means reverting its schema by hand, deleting its row from Laravel's migration record and its rows from the record of deferred steps, and confirming with `mh db status`. Otherwise the database keeps a change that no migration makes, and development no longer matches what a fresh install builds.
- **"Safe to run again" binds every deferred step and the cleanup step** (`IF NOT EXISTS` and the like), because `mh db redefer` and `mh db run-deferred` run them again. It does not bind `up()`, which runs once.
- **A migration carries a comment saying what it changes and why,** and names new things in snake_case.
- **Code survives a pending migration.** Anything that reads a new table or column must not crash while its migration has not yet been applied.

## Scheduled jobs and background work
Scheduled jobs run on Laravel's scheduler, with two additions of this project's own: a row for every run, and jobs that a person schedules (`docs/design.md` D163, OPS-12).

- **The scheduler fires what is due once a minute, and each firing is a tick.** In its container it is one long-running command, `artisan schedule:work`. On a host without containers, one line in the system crontab runs `artisan schedule:run` every minute.
- **Built-in jobs are added to Laravel's schedule by the part that owns them,** in that part's service provider and nowhere else (**Repository layout**). A built-in job may use any frequency Laravel offers. The scheduler, the admin page and the command line all read that one schedule.
- **Jobs a person schedules are rows,** made on the admin page: a job with its parameters, to run once at a given time or on one of the named schedules below. Each tick adds the rows to the schedule. A migration's deferred steps are scheduled this way. The page offers only a class that declares itself a schedulable job, by implementing `SchedulableJob`, and checks the parameters against what that job declares (`docs/design.md` OPS-12). The row names who scheduled it, so that the run is audited as the system's doing at that person's request (AUD-4).

  | Schedule | Fires |
  |---|---|
  | `minutely` | Every minute |
  | `10minutely` | When the minute divides by ten |
  | `once` | For a one-off job whose time has passed. It runs in the background and is removed after it runs |
  | `hourly` | At minute 00 |
  | `daily` | At midnight in the organization's time zone |
  | `midnight` | At 00:00 UTC |
  | `morning` | At 08:00 UTC |
  | `weekly` | On Sunday at 00:00 UTC |

- **Every run is logged as a row:** which job, its status, the process id, the host, the start and the end. The admin page shows each job's history and its last successful run. Rows older than a week are purged.
- **The commands,** which are Laravel's own behind `mh`:

  ```
  mh cron tick       Run every job that is due now (artisan schedule:run)
  mh cron list       Show the schedule (artisan schedule:list)
  mh cron run-job    Run one built-in job now (artisan schedule:test)
  ```

- **A scheduled job announces and collects; it never decides a derived state.** Standing, expiry and age are right whether or not the job has run.
- **Work that follows a request is not a scheduled job.** Delivering a hook, sending a message and processing an incoming webhook go on the job queue, which worker processes drain.
- **The job queue is Laravel's, kept in the database the records are in.** A job pushed inside a transaction is a row written in that transaction, so it commits with the change and is gone when the change is rolled back. No job is held back to be pushed after the commit, and none goes to a queue outside the database. A worker is `artisan queue:work`. It ends itself after a set number of jobs or a set time, and when new code arrives, and its service brings it straight back. A job that has failed for good is a row in Laravel's table of failed jobs. The watch on stuck jobs only reports (**Answers, failures and guards**). A job keeps to the worker's time limit. One whose work cannot be split, such as an import run, declares a longer limit of its own, read from a setting, and is tried once. The time after which the queue hands a claimed job to another worker is above the longest limit any job declares, and a test holds the configuration to that (`docs/design.md` R86).
- **An incoming webhook is proven at the door, stored as a row, answered at once, and processed by a queued job** (`docs/design.md` D164, OPS-13). Only the sources on a fixed list can be reached at all. The operation asks the provider to prove the call, stores the delivery and pushes a job that names the record the delivery is about. The job takes that record's lock and works its waiting deliveries in the order they arrived. It stops at one that fails, which holds the later ones for that record. The order comes from the stored rows, never from the queue. The number of workers is the rate at which deliveries drain. A log page lists every delivery and can replay one, and a replay pushes the same job. A source that can only be proven by asking it back is proven by the job as its first step (PAY-54), and an address fetched to prove a message is fixed in the provider's settings, never read from the message (SEC-26).

## One-off scripts
- A one-off script is an artisan command under `mh:oneoff:` that extends `OneOffCommand`, and is run with `mh oneoff <name>`. They are for manual data fixes, backfills and one-time operations.
- **Every parameter is declared in the script's signature,** and none is read from the raw command line. `OneOffCommand` asks on a terminal for a parameter that was not given. Where there is no terminal, a parameter with a default takes it silently and one without refuses the run.
- **Every script has `--dry-run`, which is on by default,** and says what it would change before it changes anything.
- A script's class opens with a doc comment giving what it does and examples of its use.
- A script changes records through the same audit path as everything else (**Answers, failures and guards**), and names the person the change is made for with `--for` (**The command line tool**).

## The command line tool
- **`mh` is the short front, and artisan is underneath** (`docs/design.md` D165). Every command of MakerHome's own is an artisan command in the server app, named under `mh:`, and `mh a b` runs `artisan mh:a:b`. `mh` runs artisan directly where the host's own PHP can run the server, which takes the PostgreSQL driver, and in the server's container everywhere else. It keeps the menu and the two commands that drive the containers, `mh update` and `mh test`.
- So one tool runs everything a developer or a system admin does from a terminal: the database commands, the tests, the lint, the scheduler, one-off scripts, and these:

  ```
  mh config generate-key       Generate the master encryption key for the environment
  mh api generate              Write api/openapi.json from the code, then the reference frontend's client from it
  mh api release               Make the current contract the released one. Run only when the project lead asks
  mh update                    Pull the code, apply pending migrations and restart the services
  mh admin add <email>         Add a system admin and print their one-time sign-in link (the first one, a new one, or to restore access, which resets a second factor the person has)
  mh admin sign-everyone-out   Sign everyone out and end every personal token. Run on the server after a breach
  mh client add                Register a client and print its id and its secret once (the first client, and the development client)
  mh dev check-sign-in         Walk the sign-in round trip on the development site as the sample admin and say which step fails. Refused outside development
  mh backup run                Make a backup now and send it to the destination
  mh backup restore-test       Restore a backup into a scratch database and check it
  mh backup status             Show the last good backup and the last tested restore
  mh backup restore <name>     Restore a backup into a named empty database, never the live one (proposed, R84)
  mh backup decrypt <name>     Write a backup's decrypted contents to standard output (proposed, R84)
  ```

- **What each maps to.** `mh db`, `mh api`, `mh lint`, `mh config`, `mh admin`, `mh client`, `mh dev`, `mh backup` and `mh oneoff` are artisan commands under `mh:db:`, `mh:api:`, `mh:lint:`, `mh:config:`, `mh:admin:`, `mh:client:`, `mh:dev:`, `mh:backup:` and `mh:oneoff:`. `mh cron` is Laravel's own scheduler commands (**Scheduled jobs and background work**). `mh update` and `mh test` are `mh`'s own.
- Run with no arguments on a terminal, it shows a menu, made from artisan's own list of commands.
- **A write from the command line names the person it is made for** (`docs/design.md` OPS-31). A command or a one-off script that changes a record takes that person as a parameter, `--for`, and writes nothing without one. The audit path records the entry as the command line's, with the host and the operating-system account, for that person.
- **The first system admin is made by the tool, on the server, and in no other way** (`docs/design.md` OPS-31). No page that can be opened without signing in sets the system up or makes an admin (OPS-9). The same tool is the only way to restore access when no system admin can sign in (SEC-61).
- **Signing everyone out is one command, `mh admin sign-everyone-out`, and nothing else** (`docs/design.md` SEC-29, D160). No operation, no page and no permission key is written for it, so nothing on the internet can trigger it. It ends every sign-in session and every personal token (D177).
- Services (the workers, any long-running process) are defined by unit files kept in the repository and linked into place, never copied, so that they update with the code.

## Settings
- Settings live in the database and are read through one class. A process reads them once and keeps that snapshot.
- **Laravel's `config/` is not the settings.** It holds the wiring that comes from the environment and nothing about the organization. `env()` is called there and nowhere else. The only other code that reads the environment runs before the configuration is loaded: the entry points, the tests' own among them (**Repository layout**).
- **A setting that is a secret is stored encrypted,** by saying so when it is set. Once a setting has been encrypted it stays encrypted on every later update.
- **A shared structured setting is changed in place,** through the one method that patches it. Never read it, change it and write it back: a process holding an older snapshot would overwrite every edit made since it started.

## Containers
The arrangement is `docs/design.md` section 17.2 (OPS-19 to OPS-28): which services there are, the two compose files (`compose.yml` and `compose.override.yml`), the shared environment block, the mounts, the restarts and the ports. A fresh checkout becomes a working system with two commands: `docker compose up -d`, then `mh db install --load-samples`. `docker compose logs` shows every service's log in one place. The rules for writing the files:

- **A setting every server process needs goes in the shared environment block** and nowhere else. The frontend's service gets none of it.
- **The frontend is one service with a short environment block of its own:** the API's address, its own key, its client id and client secret, the key that encrypts its session store and its own log settings, and nothing of the server's (`docs/design.md` OPS-20, OPS-21). One service serves every face, the public pages, the portal and the admin screens, on the frontend's domain name. The API and the server's sign-in pages are served on the back end's (D138).
- **The scheduler and the worker run artisan,** in the server's image: `schedule:work` and `queue:work` (**Scheduled jobs and background work**). No cron runs in a container.
- **Each PHP service keeps Laravel's storage folder on a volume of its own,** and never in the mounted checkout, which the account PHP runs as does not own. `LARAVEL_STORAGE_PATH` names it, and Laravel's own variables put its cache files inside it. Those names are Laravel's, so they do not begin with `MH_`. One block in `compose.yml` holds them, and every PHP service takes it, the frontend included.
- **The tunnel's connector reaches the web server on a listener of its own,** which no other service and no published port can reach (`docs/design.md` OPS-28). That listener is the only place the front's address header is believed (**API**). Development and the tests run with no connector.
- **The debugger and other development tools live in the Dockerfile's development stage** and never reach a production image.
- **Entrypoints and service configuration live under `dev/`:** the web server's site file, and an entrypoint script for any service that needs more than a single command.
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
- **Forgery protection is Laravel's own check** (`docs/design.md` SEC-18, D176). It passes a request that changes state when the browser itself marks the request as coming from the same origin. Any other such request must carry the secret tied to that browser's session, or it is refused. The check is made once, in the layer every request to the frontend passes through, and the server's sign-in pages are checked the same way. It is set so that coming from the same site is never enough. It is also set to send no cookie of its own, so each host still sets exactly one cookie (SEC-18), and a test asserts that. A cookie's `SameSite` rule is not the protection, and a browser test sends a request from a sibling host name and expects the refusal. A form still carries the secret, so that a browser which does not mark its requests is not refused.
- **Every page carries a content security policy** (`docs/design.md` SEC-18). No page has an inline script or a `style` attribute (**Pages**). A portal page connects to no host but its own. On a checkout page the payment provider's script is the only one from outside.
- **No page the frontend serves carries markup or script written by anyone but the system,** a public page included (`docs/design.md` SEC-19). The frontend's domain name is one origin (D138), and that origin holds the badge keys. The payment provider's script on a checkout page is the one exception. What people write, text or pictures, is shown as plain text or is served from another host name.

## Pages (reference frontend)
- The first version of the reference frontend is built with Blade templates and the Tabler dashboard kit, which is built on Bootstrap (`docs/design.md` D168, section 5.4). A page shows the kit's dark theme by default (D190), and the accessibility check is passed in the theme a page is shown in. These standards fix nothing else about how a page looks.
- **What is taken from the kit is its built stylesheet and its built script,** committed as they are under `referenceFrontend/public/assets/vendor/tabler/`, with the kit's licence and a file that says which version they are. Bootstrap's script is inside the kit's. An icon is a single SVG file from the kit's icon set, copied in when it is first used and drawn by a Blade component. Nothing else is taken: not the kit's script that keeps a theme choice in browser storage, its other stylesheets, the libraries it bundles, its pictures, its sources or its icon font.
- **The kit is used only while it meets the project's needs, and every page proves that it does** (`docs/design.md` D168). A page built from it must still pass the automated accessibility check, work at 360 pixels wide, and run under the content security policy with no inline script and no `style` attribute. The kit's own examples use `style` attributes, for the width of a progress bar or the picture of an avatar: a page here uses a class or an element instead. Where one of the kit's colors fails the contrast WCAG 2.1 AA asks for, the frontend's own stylesheet sets the kit's color variables to ones that pass. The organization's colors come from settings (OPS-9).
- A Blade template writes a value with `{{ }}`, which escapes it. `{!! !!}` is never given a value that came from a person or from the API.
- Every page works at 360 pixels wide and meets WCAG 2.1 AA.
- Primary ids travel as path parameters (`person/h4Tq9ZsLw2RxK7nVb5McJp`), never query strings. The id is the random one the API gives, never a record number (**API**).
- **Every page shows a link to the source** (`docs/design.md` POR-17). The address it leads to is read from a setting, and no template holds it.
- **The frontend has one domain name and the back end has another** (`docs/design.md` D138). The public pages, the portal and the admin screens are served on the first, and the API and the server's sign-in pages on the second. The back end's address is a setting, and no page builds it from its own host.

## Comments, documentation and voice
- A class header is its implementation document: the contract and the non-obvious invariants, one paragraph where one will do. A private method gets at most one "why" sentence.
- No dates and no names of people, in code as in documents: both rules are stated in `CLAUDE.md`, Rules a session breaks unless told. No quotations of people, no bold or capitals for emphasis and no design history either. A withdrawn design lives in git, not in a paragraph beside what replaced it.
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
- Every API operation has the tests **API** asks for: for its answers against what it declares, for the four things it declares, with another person's id, and for an answer that must not be stored. Three tests cover every operation at once. Every route carries its four declarations. The committed contract and client are what `mh api generate` would write. And the contract breaks no client of the last released one.
- Every provider passes its contract's conformance suite.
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
mh test phpunit                The server's two PHPUnit suites, then the frontend's own tests, with a coverage report
mh test phpunit unit           Unit tests only
mh test phpunit integration    Integration tests only
mh test e2e                    Every browser test, with an HTML report
mh test e2e portal             One browser project
mh test stage                  The test that brings a real browser stage up and takes it down. Left out of the default runs
mh test sandbox                The provider sandboxes. Run on purpose, never as part of a gate
mh lint                        The formatter, the code checker and the standards test, on demand
mh lint --fix                  The same, with the formatter rewriting the files
mh lint pint                   The formatter alone. It takes --fix as well
mh lint larastan               The code checker alone
mh lint standards              The standards test alone
```

- Whatever follows `mh test phpunit`, or its suite word, goes to PHPUnit unchanged: `mh test phpunit unit --filter PublicIdTest`.
- A change runs the tests scaled to it: the classes it touched and what depends on them.
- The full suites run once a night against the main branch as committed, in a tree of their own. A failure there is traced to its first bad commit before it is fixed.

### Unit and integration tests (PHPUnit)
- **Two suites.** `server/tests/Unit` tests one class with its collaborators faked. `server/tests/Feature` runs real classes together against a real database, with outside systems faked. It is the integration suite: the folder has Laravel's name, and the command's word stays `integration`.
- **Every run is a world of its own.** `tests/bootstrap.php` gives each run a name of its own, a temp directory (exported as `TMPDIR`) with Laravel's storage and cache paths inside it, a log file inside it and, for the Feature suite, a database of that name, migrated once. All of it is removed when the run ends, and what a killed run left behind is cleared by the next run to start. Any number of runs can go at once on one machine and one database server. `MH_TEST_KEEP=1` keeps a run's database to look at afterwards.
- **So nothing is shared by name.** Never a fixed path (nothing named under `/tmp`, nothing under the repository), and never a fixed port (a child server takes a free one). Two things are put in a known place for a person to read, and no run reads them back: the last run's log, in `server/tests/testLog` (**Logging**), and the coverage report, in each app's `tests/coverage/`.
- **Laravel's test tools are used on top of that, but for three.** No database-refresh trait: the run's database is migrated once. No model factory and no seeder: state is built by fixtures. No parallel runner: the runs are already apart.
- **State is built by fixtures, through production code.** `server/database/fixtures/` holds fixture classes (`PersonFixture::member()`, `EventFixture::classWithSeats(3)`). A fixture builds state by calling services, as an operation would. `server/tests/Support/` holds the fakes: the fake provider for each contract, the logger that records in memory, the random source that is fixed.
- **Time is passed in.** Code takes the time from a clock it is given, typed `ClockInterface`, because standing, expiry and age are all derived from dates. In a test that clock follows Laravel's test time, so `travelTo()` sets it. No `sleep()`, and no test that depends on today's date.
- **An operation is tested through the whole API layer.** Its test extends `ApiTestCase`, which calls the operation as a caller would, through every step of the layer, and checks each answer against what the operation declares.
- **Residue is by design.** There is no cleanup between test classes. A test makes what it needs under names of its own, and neither depends on nor disturbs what another class left.
- **A test that prints fails.** Output during a test is treated as a failure.
- **Names are sentences.** The class is `<ClassName>Test`, and a method says what it proves: `test_a_lapsed_member_is_refused_at_a_reader`.
- **Long tests stay out of the default run.** A soak, a race or a proving run goes in a group the default run leaves out, with the command to run it in the class header.

### Browser tests (Playwright)
- **One command builds the stage and takes it down.** It creates a fresh database with every migration applied, seeds it through the same fixture classes PHPUnit uses, starts the API and the reference frontend on free ports against that database, runs Playwright, and stops everything. The development database and servers are never touched.
- **The browser reaches the test servers by local host names,** names ending in `.localhost`, on the server container's network, and never by a service name. A browser keeps the frontend's cookie and the sign-in pages' cookie (**JavaScript**) only in a secure context, and a service name over plain HTTP is not one (`docs/design.md` OPS-27, SEC-18). The ports are still free ones, never fixed.
- **Seed data is known, not guessed.** Setup writes the ids it made to a file in the run's own folder, `tests/e2e/runs/<run>/testData.json`, so that two runs at once do not share it. A spec reads them from there and never hard-codes an id.
- **Projects follow the faces and their screens,** each in its own directory under `tests/e2e/`:

  | Project | Screen | Covers |
  |---|---|---|
  | `public` | Desktop, and a phone at 360 pixels wide | The calendar, registration, checkout, joining |
  | `portal` | A phone, with touch | The member pages, the badge, working offline |
  | `admin` | Desktop | The admin screens and the queues |
  | `tablet` | A tablet | Check-in and hand-over |

- **A flow is proven by doing it.** Real clicks and typing, every dialog answered, then two assertions: the stored rows, read back through the API, and the page as it re-rendered. A screenshot proves layout, not behavior.
- **Every spec watches the console.** One shared helper fails the test on any page error or console error, on a breach of the content security policy, and on a request to a host that is not the stage's.
- **Find things as a person would:** by role and name, or by `data-testid`. Never by a styling class or by position.
- **Wait for the thing asserted,** the row or the count, never for a fixed time. A control being enabled is not proof that the data arrived.
- **Each spec stands alone.** It makes what it needs through a fixture action, uses values of its own, puts back anything global it changed (a setting, a role) in `afterEach`, and passes when run alone, when repeated, and in any order.
- **Setup goes through production code here too.** A fixture endpoint that exists only in the browser-test environment runs the fixture classes for a spec. It refuses to answer anywhere else.
- **Interception lasts the whole test.** A spec that intercepts requests holds the route from start to finish, and never removes it while a page is loading.
- **Outside systems are faked.** The payment provider's card fields are the fake provider's test fields, and no request leaves the test servers.
- **The portal is tested offline.** Its specs cut the network and assert that the shell still opens and the badge still shows, that a code shown offline is accepted by the access check, and that the service worker cached nothing but the generic shell (**JavaScript**).
- **The forged request is tested in a browser.** The test that sends a state-changing request from a sibling host name (**JavaScript**) is a spec here, because Laravel leaves its forgery check out under PHPUnit.
- **Every page gets an automated accessibility check,** made with axe (`docs/design.md` OPS-18, D158), and is run once at 360 pixels wide.
- **One worker, short timeouts.** The specs share one seeded database, so they run one at a time. A ten-second timeout makes a hang fail fast.
- **Evidence is kept on failure only:** a screenshot and a trace for a failed test, and the HTML report for the run.

## Enforcement and review
- **`mh lint` runs three checks, and all three are clean before a change is done.**

  | Check | What it is | What it checks |
  |---|---|---|
  | The formatter | Pint, with Laravel's preset and `declare(strict_types=1)` added | Formatting and layout as Laravel's conventions have them, and strict types in every file |
  | The code checker | Larastan at level 8, with no baseline | Types: every parameter, return and property is declared, the declared type is what is really returned, nothing is called on a value that may not be there, and a method that replaces another carries `#[\Override]` |
  | The standards test | A unit test that walks every PHP file with a parser | `declare(strict_types=1)` in every file. A declared type on every parameter, return, property and class constant, with an untyped property only as **Functions** allows, and the real type in the doc comment of a parameter declared `mixed`. A doc comment on every function. Facades and helper functions in wiring only, the environment read only where **Settings** allows, and a model's static query methods only in services. The database driver touched only in the audit part (`docs/design.md` R51). No `encrypted` cast. No policy class. None of the organization's words. Nothing under `referenceFrontend/` reaching `server/` |

- **The other two rules of R51 have checks of their own** (**Database and data**). The census, a test in the integration suite that reads every record table from the database, fails a foreign key that cascades or sets null. The connection refuses a schema statement outside a migration, and a test proves that it does.
- No finding is set aside. The code checker has no baseline, so a finding is fixed and never recorded as accepted.
- The standards test holds the organization's words as hashes, so that the list itself names nothing (**Naming and words**).
- The standards test runs with the unit tests as well as in `mh lint`, and prints file, function and rule for each finding.
- A standards review of a change runs `mh lint`, then reads the changed functions against every section above, and names each finding as file, function and rule.
- Changing a rule in this document is the project lead's call.

## Git
- Commit and push only when told, in that moment. Prefixes `New:`, `Update:`, `Fixed:`, `Dev:` (`CLAUDE.md`, Git).
- Stage explicit file lists. Never `git add -A`, never `git stash` in a tree someone else may be working in.
