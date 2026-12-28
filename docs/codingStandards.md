# MakerHome, the Tampa Hackerspace member system: coding standards

How this project's code is written. A formatter, a code checker and a standards test enforce the mechanical rules (**Enforcement and review**); a standards review reads for the rest. They govern the code and every code sample in the documents.

The system is MakerHome (`docs/reference/glossary.md`); its command line tool is `mh`, and its environment variables begin with `MH_`.

MakerHome is built on Laravel, server and reference frontend alike. Naming, layout and formatting are Laravel's conventions; every rule of substance here holds on top of them, and where Laravel offers a way a rule forbids, the rule stands.

## Repository layout
One repository, a folder for each part that is deployed, named for its role and not its technology. Paths in this document are from the repository root.

| Path | What it holds |
|---|---|
| `docs/` | The documents |
| `api/openapi.json` | The contract, generated and never edited (**API**) |
| `server/` | The API server, a Laravel app; `public/` is its one entry point (API-13) |
| `referenceFrontend/` | The reference frontend, a second Laravel app |
| `referenceReader/`, `referenceWallDisplay/`, `referenceRTSPBarcodeReader/`, `referenceReaderArduino/` | Three Go programs and a C++ sketch (ACC-23, HW-14, HW-18, ACC-21), each written to its folder's `standards.md`, not this document |
| `tests/e2e/` | The browser tests |
| `dev/`, `compose.yml`, `compose.override.yml`, `production/` | The containers and the real host (**Containers**) |
| `mh` | The command line tool |
| `LICENSE` | The license's own text, never edited |

- **The server and the frontend share no code** (**API**): nothing under `referenceFrontend/` includes anything under `server/`, which the standards test fails. The contract joins them; the frontend's client is generated from it.
- **Each has its own `composer.json`, `vendor/`, configuration, tests and container,** no environment file (**Containers**) and no build step: the kit's built files are committed (**Pages**), a script is a plain file, and Laravel's skeleton is cut to what is used (no sample user model, factory, seeder, script build or example environment file).
- **The entry points** are `public/index.php`, `artisan` and `tests/bootstrap.php` in each app, and `mh`; no other file is one (**Files**).
- **Namespaces follow folders:** `app/` is `App\`; in the server a plugin is `Plugins\<Name>\`, a fixture `Database\Fixtures\`, a test `Tests\`.
- **Laravel's type folders, each with a sub-folder for each part,** a part being one section of the system, such as memberships or hooks:

  | Folder under `server/` | What it holds |
  |---|---|
  | `app/Models/<Part>/`, `app/Models/Concerns/` | Records, and the traits that make a model one (**Database and data**) |
  | `app/Services/<Part>/` | The part's logic, the only place a model is queried |
  | `app/Jobs/<Part>/`, `app/Listeners/<Part>/` | Queued work, and hook listeners |
  | `app/Http/Controllers/Api/<Tag>/`, `app/Http/Requests/<Tag>/`, `app/Http/Resources/<Tag>/`, `app/Http/Middleware/`, `routes/api/` | Operations, form requests, resource classes, the API layer, one route file a part (**API**) |
  | `app/Console/Commands/<Group>/`, `app/Console/Front/` | Artisan commands by `mh` group, and `mh` itself (**The command line tool**) |
  | `app/Enums/`, `app/Contracts/` | Enums and catalogues; contracts, the plugin interfaces under `Capabilities/` |
  | `app/Support/<Part>/`, `app/Support/` | Value objects and helpers that query no model; `Hardware/Types/` holds one class a type of hardware, named by `HardwareType` (HW-2) |
  | `app/Providers/` | One `<Part>ServiceProvider` a part |
  | `database/migrations/`, `database/fixtures/`, `plugins/<Name>/` | Migrations (**Database changes**), fixtures (**Tests**), plugins (**Dependencies, plugins and hooks**) |
  | `storage/`, `tests/Unit/`, `tests/Feature/`, `tests/Support/` | Laravel's storage where no container gives another (**Containers**); the two suites and the fakes (**Tests**) |

- **The catalogue of permissions is generated** by `mh api generate`, never edited (API-1, `docs/reference/permissions.md`).
- **"Provider" names only Laravel's service providers,** in full, its user provider, and a payment company's names of code (`providerReference`): the standards test's rule `oldWord`. Another outside system's thing holds `external`; `plugin` names a plugin alone (`docs/reference/glossary.md`).
- **A part registers what it adds in its own service provider,** and nowhere else: listeners, scheduled jobs, setting definitions, notifications, rate limiters, its source of a person's activity (`ActivitySources`, ADM-2). Event discovery is off. A command registers by being under `app/Console/Commands/`, an operation in its part's route file (**API**).
- **An operation's controller is named for the operation,** its `operationId` in StudlyCase, under `app/Http/Controllers/Api/<Tag>/` (**API**).
- **The frontend's kit and its features' parts are two folders** (**Pages**).
- **Another client is another folder beside these,** using the published API and nothing else.

## PHP

### Files
- `declare(strict_types=1)` in every PHP file.
- One class, PHP interface, enum or trait per file, in a file of the same name, autoloaded by name through Composer. The files that are not a class are the ones Laravel's layout gives a place: the entry points **Repository layout** names, the files under `bootstrap/`, `config/` and `routes/`, a migration, which returns one anonymous class (**Database changes**), and a Blade template. No code runs at file scope anywhere else.
- The PHP version is the most current stable one (OPS-8), 8.5, on Laravel 13; each `composer.json` requires both, and `dev/Dockerfile` fixes the release that runs. A newer PHP is taken in one change: both `composer.json` files, the image, and what the checks then report.

### Functions
- **Every function is fully declared.** Each parameter carries a type and a descriptive camelCase name, and every function and method declares its return type, `: void` included; only `__construct` and `__destruct` are excepted, because PHP forbids a return type there.
- **The declared type is what the function really returns** (`true|Refusal`, `?int`): read every `return` and every caller first. Never a convenient `mixed`, and never a type widened to make a caller fit: the caller's wrong type is the bug, cast at the value's source. A framework method's parameter declared with no type is declared `mixed`, with the real type in the doc comment.
- **A doc comment on every function** (**Comments, documentation and voice**).
- **Every property is typed,** and a value object's are `readonly`. Where the framework offers an attribute in place of an untyped property to override (`#[Signature]`, `#[Table]`, `#[Fillable]` and the like), the attribute is used; an untyped property is allowed only where the framework declares it so and offers no attribute, with its type in the doc comment.
- **Every class constant is typed:** `private const string CIPHER = 'aes-256-gcm';`.
- **A method that replaces another carries `#[\Override]`,** whether it overrides the framework's, a parent's or implements a PHP interface's, so a method an upgrade renames or removes stops PHP. A constructor carries none, since PHP does not count a parent's constructor as replaced.
- **Nothing is left to be inferred.** An undeclared type, in tests as in production code, is a defect that the checks in **Enforcement and review** fail.
- Closures and arrow functions need no doc comment and declare every parameter's type and their return. A closure that is a deferred step is declared in full (**Database changes**).

### Naming and words
- **Names follow Laravel's conventions.** StudlyCase for classes, PHP interfaces, enums, traits, enum cases and namespaces (`RefusalCode::NotFound`); camelCase for methods, functions, variables, parameters and properties; `test_` and snake_case for a test method, as Laravel's formatter writes it (**Tests**); UPPER_SNAKE_CASE for class constants; snake_case for database names, and so a model's attributes (**Database and data**). No `$_` throwaways.
- **A name reads as the widely used libraries read** (PSR-1, Laravel's `Illuminate\Contracts`, Flysystem, Omnipay, Google's API design guide), with no glossary needed.
  - A method is a verb phrase, the verb first. None begins with a preposition (`of`, `by`, `for`, `in`, `at`, `among`, `between`) or a bare participle (`held`, `given…`); the standards test's rule `contractMethodName` holds it for a PHP interface under `server/app/Contracts/`.
  - One verb per act: `create`, `get` (one, by id), `find` (one, or null), `list` (many), `count`, `update`, `delete`, `send`, `publish`, `verify`, `handle`, `write`, `read`, `exists`. A bool is `is…`, `has…` or `can…`; a check that may refuse is `check…(): true|Refusal`. A batch form takes the plural and says what keys it: `getGuardiansByPerson(array $people)`.
  - The universal word over a word of the project's: external, url, provider, webhook, authorization, grant, repository, status, date.
  - An interface is named for what it provides: `<Thing>Repository`, `<Job>Interface`, a plain noun phrase for an optional part, an agent noun only where English has one. A request object is `<Verb><Thing>Request`; a result `<Thing>` or `<Thing>Result`, never `…Answer` or `…Outcome`. A date is `$date` or `<event>Date`; a moment `$at` or `<event>At`.
  - A name that quotes an outside system's own word stays that word, checked against the vendor's documentation before it is changed.
- **The API is lowerCamelCase:** JSON fields, path segments, hook names (`membership.lapsed`), refusal codes and every catalogue value. Two classes carry a name across and nothing else maps one: the resource class, where a model becomes API fields (`paid_through` to `paidThrough`), and the form request, where input becomes typed values (**API**).
- **No boolean begins `is`:** it is named for what it says, as `hasValue`, `secret` or `allowed`. A walk of the contract holds it.
- **No field and no filter is named `status`:** where a record stands in its life is its `state`, and the filter that reads it is `state`. The status of a membership and of a person keeps the glossary's word, with their filters, and so does the health check's, the name a monitor reads. An HTTP status is `httpStatus`. A walk of the contract holds it.
- A fixed list of values is a backed enum or a set of class constants, never free text compared against string literals.
- **Nothing names the organization** (OPS-9): its words are settings or data, in no code, template, built-in text, default or test, and the documents under `docs/` are the one place it is named (the standards test's rule `organizationWord`).
- **The project's words are the vocabulary** in `docs/reference/glossary.md`, the same in code, the API, screens and documents, in American spelling (`color`).
- **The word is type, never kind** (`docs/reference/glossary.md`): what sort of thing a record is, from a fixed list, is its type, in a class's name, a column, a field and a sentence on a screen; the few read under the other word are named by the design (AUD-6, OPS-11) and allowed by the standards test's rule `typeWord`.
- **What needs a person is a task, on a task list** (`docs/reference/glossary.md`); queue alone is no word of this project, and the job queue and the webhook queue are named in full (the standards test's rule `oldWord`).
- **Proving again who you are is reauthentication** (`docs/reference/glossary.md`), in a class, a table, a field and a document; a screen says "confirm it is you". Proof is kept for a proof of something else, each named in the allowlist of the standards test's rule `reauthenticationWord`.

### Answers, failures and guards
- A function that can refuse answers the one envelope, a `Refusal` with `code`, `message` for the person and `devMessage` for the developer (API-3), declared in its return type (`true|Refusal`); never a bare `false` or `null`.
- Exceptions are for the unexpected (a bug, the database gone). A refusal is an expected answer, returned, not thrown.
- **Prevention, not janitors.** An invariant is enforced by construction, a transaction or a guard that throws, never by a recurring sweep that repairs what should have been impossible; a one-off script that fixes damage is fine.
- **A count or a claim that must hold is written outside any transaction,** on the request's own connection, so a rollback cannot take it along: the writer throws when a transaction is open, says so in its contract, and its caller checks first and opens its transaction after (SEC-20).
- **One browser's requests are answered one at a time:** the sign-in pages and the reference frontend each lock the browser's session for the whole request, so what it keeps for one use is used once (SEC-21; `docs/reference/identityAndSignIn.md`, Signing in).
- **Derived, not stored.** A value that follows from recorded facts is computed when asked; no column, cache or flag records it. Standing, age, a certification's currency, a free seat, a purchase's state (PAY-24) and a task's place on a list are never kept up to date by a job or a ticked box.
- **A notification step checks its reason first:** a message sent later than its hook asks whether its reason still holds when it sends.
- **Nothing personal goes to a shared channel:** code that posts to a chat channel or a mailing list takes a list or a channel, never a person's payment state, standing or record.
- **Watchdogs alert and reclaim; they never do the work.** A supervisor may reclaim stuck state, report health and alert. It never runs the watched component's workload as a fallback.
- **A "nothing changed" fast path compares the exact write-set** the writer would produce, built by the writer's own function, against what is stored; equality not proven is a change.
- **Guards are for automation, not people.** Hard allowlists and environment refusals belong on unattended paths (workers, readers, scripted imports) and name the one hazard they prevent; a person's press behind a confirm that shows the exact change is the gate.
- **One decider per decision; the ledger is the record; everything downstream carries it out.** Two pieces of code answering one question is a disagreement waiting to happen.
- **Every write to a record goes through the one audit path,** which writes the entry in the same transaction (AUD-1): a direct `UPDATE` or `DELETE` outside it is a defect, and audit entries are only ever inserted. Working state is not a record and lives in the working tables (**Database and data**).
- **One function answers "may this caller do this, to this record?"** (PRM-11; `docs/reference/permissions.md`). Nothing checks a role's name, an age, a relationship or a scope by itself; Laravel's gate reaches that function, no policy class or gate definition exists (the standards test's rule `policy`), and the reference frontend's gate asks the API.

### Dependencies, plugins and hooks
- **The framework is Laravel, and a package beyond it needs a reason** (OPS-18): a short written list, each for one job risky or wasteful to write by hand, added on the project lead's call.
- **Dependencies arrive through the constructor, typed by contract.** A queued job and an artisan command take theirs as parameters of `handle()`, a one-off script through its constructor (**One-off scripts**), an Eloquent model none (`docs/reference/records.md`). No `global`, no static lookup of a service, no `new` of a collaborator inside a method (value objects are fine).
- **A stateless service is bound once:** a `final readonly` class under `app/Services` or `app/Support` built from services alone is a singleton in its part's service provider; a sign-in flow never is (below). Any other class built anew is named, with its reason, in `SharedServiceCensusTest` (`mh test rules`).
- **Facades and Laravel's helper functions are for wiring only,** `bootstrap/`, `config/`, `routes/`, service providers, migrations, tests and Blade templates, and the container is touched nowhere else (the standards test's rules `facade` and `helper`). **A model's static query methods are called only inside `app/Services/`** (the rule `modelQuery`).
- **A stand-in refuses.** A contract declared before the code that fills it has a stand-in bound meanwhile, carrying one marker, and a stand-in for a guard never allows (SEC-12). `mh stubs waiting` lists each contract still at its stand-in and each registration still missing, as its header says, and fails while anything waits.
- **Every outside system is reached through an interface** under `server/app/Contracts/Capabilities/`, one a capability (`docs/reference/pluginsAndHooks.md`, Capabilities): `<Job>Interface`, its key `paymentInterface`, and `PluginInterface` for every plugin's main class; around it `Guarded<Job>Plugin`, `Fake<Job>Plugin`, `<Job>InterfaceConformance`, `<Job>Ability`, and a plugin's own class ends in `Plugin`. Dispatch through the interface, never `method_exists()` or `instanceof` against a concrete plugin.
- **The core never names a plugin** (P3): what a plugin can optionally do is a declared ability (INT-4), and a transport is handed plain text (MSG-1).
- **A plugin acts when told and decides nothing** (P14): no schedule, rule or status the system runs on.
- **A plugin's page is data of the contract's section types** (INT-6), built from the core's value objects under `Contracts/Capabilities/`, never an array of free shape, and a plugin names a permission by its enum case.
- **A plugin is a self-contained folder** under `server/plugins/`, with a manifest, in its own namespace, reaching the system only through what its manifest names (SEC-25, INT-6; `docs/reference/pluginsAndHooks.md`), never its own connection to core tables.
- **A plugin is accepted when it passes the conformance suite for its interface,** shipped with a fake under `server/tests/Support/` (INT-5).
- **"To confirm" has one meaning for a plugin tried against no real account** (`docs/reference/ledger.md`): built to the company's documentation, proven by a test in the group `sandbox`, and listed in that test's header.
- **Every plugin call that can be repeated carries an idempotency key** made from the row it serves, so a retry never charges, sends or publishes twice. For a message, whether it was handed over and the outside system's id for it are kept on the message's record alone, under a lock the core holds while it hands it over, and a transport passes the key to an outside system that takes one (MSG-8).
- **A call out checks who it reaches** (SEC-65), through the one function that makes its checks at each call; no plugin makes such a call around it.
- **Signing in is one part, and a token is checked in one place** (SSO-13, SSO-14): only the sign-in part reads a password, a factor, a session or a token; a rule lives in a flow, never a controller, and a flow is never a singleton; a token is Laravel's OAuth 2 server's, never code written here (API-15; `docs/reference/identityAndSignIn.md`, Signing in).
- **No security protocol is written here** (OPS-18): Laravel's packages are building blocks inside the project's own sign-in pages, their routes and pages switched off.
- **An import writes no hooks,** and code acting on a derived state checks the area's starting point first (MIG-22, MIG-23).
- **Hooks are announced after the change is committed,** through the outbox in the same transaction, by the one announcer, which refuses outside one; a listener is idempotent and a job of its own (`docs/reference/pluginsAndHooks.md`, Hooks).
- **A rule** (`AccessRule`, `PriceRule`, `TaxRule`) answers a typed verdict and never writes, and a rule that fails is a denial (INT-10; `docs/reference/pluginsAndHooks.md`, Rules).

## API
- **Many clients build against the contract, so it is exact** (API-1). Nothing about an operation is true in the code and missing from the contract, and nothing in the API is shaped for the reference frontend alone.
- **The API follows Google's API design guide,** the API Improvement Proposals at `https://google.aip.dev` (`docs/sources.md`), and a design is checked against it before anything else. Where the project keeps a rule of its own, that rule stands; each is in `docs/reference/api.md` with its reason, and a difference that page does not hold is a mistake.

### Designing an operation
- **An operation exists because a client does something:** it reads a record, lists records or performs an act, and its header says which client calls it and when. None exists because a table, a class or a field does, none is shaped for one screen, none carries several calls, and none reads one fact (API-25). How the API is designed is `docs/reference/api.md`.
- **A record has one read, one list and one shape** (API-25). The read answers each caller what that caller may see, and the list holds, for each caller, the records that caller may see. The read, a row of its list and the answer of a write to it are one type; a row leaves out only a field marked `#[ReadAlone]`. Another record mentioned in an answer is a `Reference`, `Reference::of($record)`, in a field marked `#[References('person')]`, never an id beside a name. `#[ShownWith]` guards only a fact of the record that holds the field. An answer that is part of one person's record carries `personId`.
- **What a read carries is settled by one test** (API-25), asked of each thing a client could want with the record, in this order.
  1. Is it of this record? A form's choices, a setting, a catalogue and another record's facts are not.
  2. It is whole, a field of the record's own answer, when it is one fact or a short list of what is so now, read in a fixed number of statements under the record's own gate, and drawn whenever the record's page opens.
  3. Otherwise it is an include, when it is read from the record alone in a fixed number of statements and a client draws it beside the record: one class implementing `RecordInclude`, one row of `RecordIncludes` added from its part's service provider, given by `IncludeReader` alone.
  4. Otherwise it is a list or a read of its own.
- **An act is an operation of its own,** named for what the person does, with its own input, permission, reauthentication, refusals and audit line. Its method is settled by four questions, in order.
  1. It makes one record of a collection a client reads, and answers it: a POST to the collection.
  2. It takes a record or a link away for good, and sends nothing but the address: a DELETE.
  3. It sets or clears a fact the record keeps, and nothing else happens: a setter, `PUT` and `DELETE` on the part's path in the singular.
  4. Otherwise a custom method: a POST whose path ends in its verb, and whose permission is that verb.
- **A general change carries the ordinary fields,** `change<Record>`, a PATCH on the record. A field is an act instead where changing it asks a permission or a reauthentication of its own, does something beyond the record, needs input of its own, can be refused for a reason of its own, or is looked for in the audit trail.
- **A create takes what its change takes,** by the same names, in its body or by its path. A walk of the contract holds it, with its short list.

### Names, answers and lists
- **A path names things, and a custom method's path ends in its verb.** Paths are `/api/v1/<pluralName>/<id>`, lowerCamelCase; a primary id travels in the path, never in the query string. A word is judged by the address it stands at, its path with each id written `*`: a collection, a list, a part or a verb. A verb is a case of `Verb`, the last word of its path, under POST, and nowhere else; it is an imperative verb in lowerCamelCase with its noun where the verb alone would not say what (`releaseCredit`), holds no preposition as a word of its own, and begins with none of the guide's five words. A record whose id stands alone is read under its own collection, and its list for one parent is under the parent. The standards test's path rule is `PathRule`'s header, what passes only by name is `PathCensus`, and the verbs that keep a preposition are `VerbNames`.
- **An operation's id begins with one of a few verbs.** `read<Record>`; `list<Records>`; `change<Record>` for a PATCH; `set<Thing>` and `clear<Thing>` for a setter; the hackerspace's own verb for making a record where it has one (`raiseInvoice`), and `create<Record>` otherwise; `remove` where a record is gone, `retire` where it stays on record, `revoke` for a credential and `end` for what has a last day, and a DELETE's id begins with one of those five. A custom method's id begins with the first word of its path's verb (`publishSession`). No id begins `get`, `update`, `delete`, `patch`, `put` or `batch`. `RouteWalk` holds each id's first word by its method.
- **The method says how the call may be repeated.** A GET never changes state. A PUT sets or replaces one named thing whole, and a DELETE removes, ends or clears; sending either twice is the same as once. A PATCH changes the fields it carries and leaves the rest: a field left out is unchanged, and null clears a field that may be null. A POST makes a record or is a custom method, and takes an idempotency key where a repeat would do a thing twice.
- **A success has one status,** declared where it is not 200 for an answer with a body or 204 for one with none: 200 the record as it now stands, 201 a POST that made a record or added a row, with that row, 202 work ordered and carried out afterwards, with what was ordered, 204 nothing left to show. Only a file answers two, 206 beside 200. A DELETE takes nothing but its address, and a secret input where one is its credential. `RouteWalk` and a walk of the contract hold these, each with its short list.
- **Left out and null are two answers.** A field a visibility class or `#[ShownWith]` hides is left out, never null, and no field is left out for want of a value. `#[MayBeLeftOut]` marks a field some callers are not given; only a field that may be null carries it, and every other field is required in the contract (**Declaring an operation**).
- **Every list is paged by cursor, by a shared pager of `Support/Api`** (API-5): `CursorPager::page()` for a query, `CursorPager::slice()` for a list held whole, `SectionPager` for sections, `MergedPager` for merged sources. It takes `cursor` and `limit`, 50 by default and at most 200 or the cap the operation declares (`PageRequest::defaultLimit()`), a larger `limit` is brought down to it, and answers `items` and the two cursors. No code outside that folder builds, opens or reads a cursor (`cursor`, `cursorPaginate`). A list inside a record's answer states its cap with `#[AtMost]`; a walk of the contract holds it.
- **Nothing is filtered after a page is read** (API-5): every filter and every cut to the caller is in the list's query, in one of API-5's forms. A filter has an index that ends in the list's order.
- **A list has one stated order,** said in its description: newest first for what happened, by name or oldest first for what is so now. `sort` is an enum of the fields it can be ordered by, with a minus for the other direction (`-name`).
- **A filter is one query field, named for the field it filters,** matching exactly unless its description says otherwise, several values with a comma between. A range of moments is `<field>From` and `<field>Before`, the field without its `At`; a range of days is `from` and `until`, both included; a search word is `search`. Every list of a record that retires takes `retired`, false where left out, by `RetiredFilter`'s rule and a `#[Filter]` on `retiredAt`; `RetiredFilterRuleTest` holds it.
- **Every header of an answer is in the contract:** declared by its response, named by the frame for every answer (`Server-Timing`, `X-Content-Type-Options`), the origin rule's on a public operation's answer, or HTTP's own. A 503 declares `Retry-After`, as a 429 does. The check of a declared answer holds it.
- **A refusal leaves as the one envelope** (API-3), `{"error": {"code", "message", "devMessage", "fields"}}`, with the status that fits:

  | Status | When |
  |---|---|
  | 400 | `invalidArgument` |
  | 401 | No credential |
  | 403 | The caller may not use the operation, or may not be given a record it names, whether or not that record exists |
  | 404 | A record that is not there, to a caller who would be given it |
  | 409 | Conflict |
  | 413 | A request too large |
  | 422 | Refused by a rule |
  | 429 | Over a rate limit |
  | 500 | A failure that is not the caller's doing |
  | 503 | The server cannot answer now |

  A `Refusal` renders itself as the envelope, and Laravel's own exceptions are turned into it in one place. A code is a value of the catalogue, added only where a client would act on it, and an operation declares each code it answers; two refusals a client would handle alike share a code. The access check is the exception: every decision is a 200 (`docs/reference/accessDecision.md`).
- **An operation takes an idempotency key where a repeat would do a thing twice** (API-4), and one refused without a key declares it on its route. A GET, a PUT and a DELETE take none. `RouteWalk` holds it.
- **A write declares `RequireIfMatch`** (API-26): `of('<path parameter>')` where it changes, replaces, clears or removes a record or acts on one a person was shown, or `none()` with one of six reasons, `makesRecord`, `setMember`, `safeToRepeat`, `namesNoRecord`, `ownCredential` or `lastWriteWins`, which `RouteWalk` holds. Every resource with an `id` carries `etag`; a field worked out at each read is `#[Derived]`, a secret shown once `#[\SensitiveParameter]`, and neither is in the tag. A write that takes a tag answers 204 or the record its `readOperationId` gives; a walk of the contract holds it.
- **A field takes the name that widely used systems give the same thing** (R614): `expiresAt`, `endsAt`, `state`, `quantity`, `price`. A page of records is `<record>List`. A picture is the URL of its read.
- **Times are UTC in ISO 8601, money an integer of minor units with an ISO currency code, durations seconds** (API-6). A duration's name ends `Seconds`, or `SecondsBefore` for a time before a moment; no name ends in another unit or holds `Hours` before another word, but the feedback widget's two `durationMs`. A walk of the contract holds it.

### Declaring an operation
- **Each fact about an operation is declared once, in code** (API-1). An operation is a route, a single-action controller, a form request and a resource class. The route, in `server/routes/api/<part>.php`, one file for each part and every file loaded, gives the method and the path, names the controller and carries its declarations as route middleware. The form request declares the input. The answer is the declared return type of `__invoke`: a resource class, or `Refusal`. Nothing about an operation is written anywhere else by hand.
- **Every operation declares four things,** each route middleware built from an enum case of its catalogue, so the middleware that enforces a declaration is the declaration (API-10): a permission or `public`, a rate limit class, its reauthentication, `none`, `recent`, `each` or `recentForOthers`, and the scopes of token that include it (API-24). Declared on the route the same way, where they apply: the idempotency key, and the refusal without one (API-4); a target its limit counts (SEC-7), and `countingMarkedResponses`; the refusals it can answer; `RequireIfMatch` (**Names, answers and lists**); own records; first-party only and keeps its own transactions (API-10); `ChangesCredentials` on an operation of the one closure, and `NoKeyYet` on one that records who did it as a person and does not yet record a key (PRM-14, API-22; `docs/reference/permissions.md`, How a route declares its permission); and each include a read takes (**Designing an operation**). `RouteWalkTest` fails a route that lacks a declaration, names a value its catalogue does not hold or breaks a declaration's rule. A route never takes a step of the layer off with `withoutMiddleware()`: the walk reports it and the generator refuses it. No operation adds, removes or reorders a step; the order is `docs/reference/architecture.md`, A request's path through the API.
- **An operation's permission follows from its route** (PRM-1, API-10): the last resource its path names, its method's action or the verb its path ends in, and the area of its API group. A route writes more only where it departs from that, in one of the forms of `CheckPermission` (`docs/reference/permissions.md`, How a route declares its permission): it never names an enum case, names a resource by its word only where the rule does not, and never writes a verb as a permission. A part of a record is declared `partOf` and is a line of the census `PathCensus::PARTS`. What the standards test fails a route for is `PermissionRuleWalk`'s header. A new verb is a case of `Verb`.
- **An operation given a person by its path names that person** (SEC-10): its permission declaration says so, or its answer is that person's record. `RouteWalk` holds it by a census; the operations that cannot are its list `notNamingPerson()`, each with its reason and a test of its own, and adding one is a review point.
- **A test of a personal token's chosen scope goes through `TokenChoice::admits`** and nowhere else (API-24; the row `scopeTest`). The choice follows from the operation's declaration, so no operation declares one apart (`docs/reference/identityAndSignIn.md`, Tokens, clients and personal tokens).
- **Where a record keeps who did an act, it keeps a key's act as the key** (API-22). Beside the nullable person column stands `<verb>_by_integration_key_id`: nullable, indexed, referencing `integration_keys`, of the audit class Ordinary, with a check that at most one of the two is set. The answer gives `<verb>ByIntegrationKeyId`, shown with the permission that views integration keys. A service takes its actor as an `ActedBy`, a person, a key or nobody, and never reads a missing person as the system.
- **The contract is declared, never inferred** (API-1). `mh api generate` takes no option, and writes `api/openapi.json` and the reference frontend's client or says what is missing and writes nothing. Both are committed and neither is edited by hand: a change is made in the code and the command is run again, and the same code writes the same bytes (**Git**). The test in the default run that compares the committed files with what the command would write is the one comparison there is. What the generator reads, what it writes and where it stops are `ContractGenerator`'s header (`docs/reference/api.md`, The generator).
- **What the contract says in words is read from the code, each by an attribute or a doc comment** (API-1, API-9). An operation's summary is the first sentence of its controller's header and its description the rest; an enum case's meaning is its doc comment; a rule an answer's field keeps is said where the resource class documents the field. On the form request: `#[Describes]` says what the rules cannot, what a field is for, what it is measured against and what leaving it out means, and marks a check made beyond the rules on the field it can fail, where no rule object with a schema and a description of its own can make it; `#[InputDefault]` is the one default, which the code reads too; `#[Example]` the sample, and on a resource class for an answer; `#[SecretInput]` a secret and `#[PresentedCredentialInput]` a scanned credential (LOG-3); `#[NamedInput]` an input object several operations take, written once as a named schema and never the schema of an answer. An `in:` list is an enum rule where an enum holds its values, and otherwise `#[Describes]` names each value in backquotes. On a resource class: `#[MayBeLeftOut]` (**Names, answers and lists**) and, on a person's record, `#[AlwaysPresent]` (SEC-10). Every extension the contract carries, a key that begins `x-`, has a row in `api/README.md`, and a test holds it.
- **A change that would break an existing client fails a check** (API-2), against the last released contract, `api/openapi.released.json`; the cases are `BreakingChanges`' header. A change that is meant is accepted only by releasing, `mh api release --confirm`, on the project lead's word and by nothing else, and a breaking change is a new version of the API.
- **Each catalogue is an enum with one home,** under `server/app/Enums/`: the permission keys and their resources, which are generated, the verbs, the rate limit classes, the scopes, the visibility classes, the hook names, the task list keys and the refusal codes (API-10). Code names a value by its enum case and never by a string literal. The facts of each catalogue are held by tables under `server/tests/Unit/Api/Catalogue/`.
- **The caller's address comes from one function** (SEC-54), and no other code reads a forwarded-address header, a stated address or the request's own: Laravel's middleware that trusts proxies is taken out. The front's product is named in settings and never in logic, the name of its address header among them (`docs/reference/identityAndSignIn.md`, Reaching the system from the internet).
- **An operation never checks its own limit, never bypasses the layer and never asks an include's gate itself** (APP-1): permission, scope, reauthentication, rate limit, input and the caller's reach are the layer's, before its code runs, and `IncludeReader` asks an include's.
- **The one judge of a record is `RecordPermissions`** (SEC-10, PRM-15; `docs/reference/api.md`, The caller's reach). An operation that judges a record of its path in its own code asks it and returns its refusal: `notPermitted()` with the permission or the class it asked, `asMissing()` where it compared the caller with the record's owner. An id the input names is listed in `InputIdNames` or declared on the request (`#[NotARecord]`, `#[IdTypedBy]`, `#[PartOf]`, `#[CatalogueId]`, `#[PersonCheckedByOperation]`, `#[AsksBeforeAnotherPerson]`, `#[JudgedAsPath]`), and is judged by the step `ResolveInputIds`, never by the operation's own code, which takes each record from `InputRecords`, never looks it up again, and refuses an id of none where it takes the record, with `ResolveInputIds::unknown()`. A list keeps to the caller's reach through `RowsAuthorization`, or `LimitedAuthorization` where its route declares `eachRecord`. Every operation that takes an id has a test that calls it with another person's id, with a case for each relationship of PRM-15.
- **Every id that leaves the server is a long random value** from the system's random source, never a counter and never a database key (SEC-10); a person's is their one stable id (SSO-12).
- **A resource class is a `final readonly` class with typed properties,** one for each field of the answer; it does not extend Laravel's `JsonResource`.
- **Every field of a person has a visibility class,** declared by an attribute on the field in the resource class that carries it, and nowhere else (SEC-10, API-5). No operation picks fields by checking a role itself. A field of any other record that only some callers see declares the permission that shows it with `#[ShownWith]` on the field, carried as `x-shownWith`, and a filter that only some callers may use declares it the same way on the form request.
- **Nothing private may be stored along the way** (SEC-62): the server's layer and the frontend's `MarkCacheControl` set `Cache-Control`, and no controller weakens it (`docs/reference/api.md`, Nothing private is stored along the way).
- **Input is checked against what the form request declares, before any code acts on it** (SEC-17). A field it does not declare is refused, not ignored, switched on once for every form request; input is checked as it was sent, Laravel's middleware that trims strings and turns empty strings into nulls taken out; and the operation's code reads the typed values the form request gives, never the raw request.
- **The reference frontend calls only the published API** (API-8). It holds no database credentials and shares no code with the server; its client is generated from the contract and holds operations only, so the token exchange is one class of its own; a capability it needs is added to the API, never reached around it; every call carries its own key (API-17) and keeps the one deadline (API-15; `docs/reference/api.md`, The frontend's deadline).

### The checklist
A coder applies these to every new or changed operation, and a reviewer reads the change against them: each bold lead of **Designing an operation**, **Names, answers and lists** and **Declaring an operation** is a line of it, and these besides.

1. Its header says which client calls it and when, and no existing read, list or act already does this.
2. Its tests and the generated contract are in the same commit.
3. A test that proves a pipeline step, an actor's recording, a merge or the migration window on one endpoint is a finding, named with the rule test that already holds it.

## Logging
- **One logger, handed in by the constructor.** Laravel's, set up in `config/logging.php`; a class takes it through its constructor, never the `Log` facade (**Dependencies, plugins and hooks**). Nothing builds its own logger, opens a log file, or writes with `echo`, `print`, `error_log()`, `var_dump()`, `dump()` or `dd()`. A command's output methods are its terminal, not its log.
- **Where the log goes, and its level, are two environment settings,** `MH_LOG_WRITE` and `MH_LOG_LEVEL`, never code (LOG-7); their values are the header of `config/logging.php`. Every process honors them, in both apps, under the web server and artisan. A process that also shows its log elsewhere, as a worker on its console, adds a channel, never replacing the configured one. The level is in the line, not a journal's priority.
- **Detail is turned down by level, never by leaving context out.** The request id, who acts, where the request came from (AUD-1) and the job or hook in hand are added once through Laravel's `Context`, which carries them into every queued job (LOG-2). A call adds only what is its own, as named context fields, never pasted into the message: `$this->log->info('Renewal charged', ['membershipId' => $membershipId]);`. Log a record's id, not the person's details, where the id is enough.
- **Levels mean the same thing everywhere.**

  | Level | Means |
  |---|---|
  | `debug` | What a developer needs to follow one request through |
  | `info` | Something an admin might look for: a charge, a sign-in, a hook delivered |
  | `warning` | Something was refused or retried, and the system carried on |
  | `error` | An operation failed and somebody should look; it alerts and reaches the system faults list (LOG-5) |

  An expected refusal, a declined card, is `info` or `warning`, never `error`.
- **Never log a secret** (LOG-3), and the list is longer than passwords, keys and tokens; log the credential's type and the person it resolved to. The request log records the operation, never the query string or a secret in an address (LOG-1), and the web server's log, in its site file under `dev/`, keeps the rule.
- **The log is not the audit trail** (**Database and data**): a log line about a change is extra, and nothing reads the log to learn what happened to a record.
- **The alert and the stored log are two more channels,** beside the configured one, never in its place (LOG-4, LOG-5); the alert is attached in web, worker and scheduler processes, never in a test run.
- **A test run logs to a file of its own,** and a test that asserts on logging is given a logger that records in memory, never reading a log file (**Tests**).

## Database and data
- The database is PostgreSQL 17, reached through Eloquent models and, for working tables, Laravel's query builder. Values are always bound, never written into SQL text; a raw statement is written only in a migration, a working store, the lock wrapper, the disk probe and the `mh db` commands. A model casts each column to its PHP type. How a record is stored, written, named, encrypted and changed is `docs/reference/records.md`.
- **A class keeps no database connection.** It takes `Illuminate\Database\ConnectionResolverInterface` in its constructor and asks it for the connection at each use; one passed as a method's argument is used for that call alone (the standards test's rule `keptConnection`).
- **Database names are snake_case,** lowercase and never quoted: `paid_through`. A table is plural (`memberships`), its key `id`, a reference to another table its singular name with `_id` (`person_id`), its times `created_at` and `updated_at`.
- **A model's attributes are its columns, in snake_case,** and the API never sees one: the resource class and the form request map the name (**Naming and words**).
- **Use the database's own types:** `timestamptz` for a moment, `date` for a day, `boolean`, `bigint` for ids and for money in minor units, `text`, and `jsonb` only for data whose shape belongs to a plugin. A new row's key comes back from the insert itself.
- **A record is an Eloquent model with two traits,** `HasPublicId` and `Audited`, the one audit path (**Answers, failures and guards**); a save outside a transaction, or with nobody known to be acting, throws.
- **Nothing reaches a record table around those traits** (AUD-1): a write they did not open is refused at the connection, a foreign key never cascades or sets null, a column has no database default but the key and the public id, a schema statement runs only inside a migration, and only the audit part touches the database driver (the standards test's rule `databaseDriver`). A test fails a break of each (**Enforcement and review**).
- **A row's key never leaves the server.** A record named outside it has a random public id as well, the only one the API carries (**API**).
- **A working table has no model** and is written through its own working store; the working tables are one list in one file (AUD-1).
- **Named locks only through the project's lock wrapper,** preferring the type released when the transaction ends.
- **A write that takes more than one of the money locks takes them in the one order** (PAY-5), and **two writes that lock the same records lock them in the same order** (API-28), lower key first; a write the database stops for a deadlock is run again by the API layer's transaction step alone.
- The schema changes only through migrations (**Database changes**, below).
- **Derived, not stored.** A column is added only for a new fact nothing else records (**Answers, failures and guards**), and speed is not a reason to store one.
- No business logic in triggers. No planner hints and no connection settings to force a query's plan: a slow query gets `EXPLAIN ANALYZE`, a better index or a restructure.
- **Ledger rows are never updated or deleted.** A correction is a new row that names the row it corrects.
- **An amount is `Money`,** a whole count of its currency's minor units and the ISO 4217 code, its decimals from `Currencies::decimals()` alone; **arithmetic on money is `Money`'s,** and no float touches money (the standards test's rule `moneyArithmetic`).
- **A division states its rounding,** one of three: `HalfUp` for a rate of an amount, `Floor` and `Ceiling` only where a requirement gives a direction, each in one named function; dividing an amount among parts is `Allocation::of` (`docs/reference/ledger.md`, Money).
- **No code names a currency to fall back on.** The organization's currency is the setting `organizationCurrency`, and a page or a call that cannot read it is refused.
- **An amount a person reads is written by one formatter** in each app, `LedgerAmounts::words` and `MoneyAmount::shown`; a plugin writes its company's form from `Currencies::decimals()`, a sum of rows is their integer columns added into one `Money`, and the frontend subtracts by `MoneyAmount::less`.
- **No card data** (PAY-1, PAY-3, INT-9): never store, log or pass through a card number, a security code or a bank account number.
- **Stored files** go through the one files part, never a disk or a storage plugin directly (SEC-17).
- **Secrets come from the environment** (SEC-4): never in code, the repository, a committed file, a default setting or a test, and never a built-in fallback.
- **Stored data is encrypted through the keyring,** never Laravel's `encrypted` cast or `Crypt` (the standards test's rule `encryptedCast`); a column it encrypts is named `encrypted_` and what follows (SEC-64) and is reached by a store registered for re-encryption in the same change (`docs/reference/records.md`).
- **Every field declares its audit class** on its model: secret, sensitive, ordinary or excluded (AUD-9); a test fails a column with none.
- **Every audited model is named in the trail,** in one of AUD-7's three ways; the rules test fails a model with none.
- **A charge names its biller:** while two systems can bill, the path that charges a membership refuses one it does not bill, a guard with no override.
- **Personal data** is kept to what a requirement needs; every personal field belongs to one class that owns its reads, export and deletion.
- Times are stored in UTC and shown in the organization's time zone.
- Destructive data changes (DROP, DELETE, mass UPDATE) are never run unasked.

### Database changes
A database change is a Laravel migration, with deferred steps, a free-disk guard and a cleanup step on top (OPS-11); how one runs is `docs/reference/records.md`, Database changes. Until the project is released a migration is the schema change and nothing more: no conversion or backfill of rows, which are deleted where they block it, no deferred step, comparison, cleanup or test, no guard for code that runs before it is applied, and a kept answer it makes wrong is forgotten, not rewritten.

- **A change is one migration** under `server/database/migrations/`, named as Laravel names them: its time prefix, then what it changes, in snake_case. The file returns one anonymous class, declared in full (**Functions**).
- **A change's migrations sort after every migration already committed:** work built beside other work takes its prefixes when it is joined, and a review checks the order.
- **Migrations go forward only:** `up()` and no `down()`, and Laravel's commands that roll a migration back are not used.
- **Never amend an applied migration.** Any further change is a new migration; only a name of the code a committed migration calls is changed in it, when the code renames it.
- **A migration carries a comment saying what it changes and why,** and names new things in snake_case.
- **Code survives a pending migration.** Anything that reads a new table or column must not crash while its migration has not yet been applied. Code cannot survive a pending rename: its migration is applied before the new code serves (`docs/reference/records.md`).

## Scheduled jobs and background work
Laravel's scheduler, with a row for every run and jobs a person schedules (OPS-12). The schedules, the runs, the workers and the webhook queue are `docs/reference/architecture.md`, Background work, and `docs/reference/pluginsAndHooks.md`, Incoming webhooks.

- **The scheduler fires what is due once a minute,** a tick, as the one long-running command `artisan schedule:work` (**Containers**). No cron fires it.
- **A part adds its built-in jobs in its own service provider** (**Repository layout**), at any frequency Laravel offers.
- **A job a person may schedule implements `SchedulableJob`** and declares its parameters (OPS-12); its row names who scheduled it (AUD-4). A migration's deferred steps are scheduled so.
- **A scheduled job announces and collects; it never decides a derived state.** Standing, expiry and age are right whether or not it has run.
- **A run that calls an outside system inside the tick holds a claim,** released when the run ends or dies; a second run cannot take it and ends at once (QUE-4, SLK-2).
- **Work that follows a request goes on the job queue,** never the schedule: a hook's delivery, a message, an incoming webhook.
- **A job pushed inside a transaction commits with the change,** a row in the records' database, gone when the change rolls back; none is held back until after the commit, and none goes to a queue outside the database.
- **A job keeps to the worker's time limit.** One whose work cannot be split declares a longer limit, from a setting, and goes on the long connection; a test holds each connection's hand-over time above the longest limit any job on it declares (MIG-3, OPS-20).
- **An incoming webhook is proven at the door, stored as a row, answered at once and processed by a queued job that names its record** (OPS-13). Only sources on a fixed list are reachable; what is stored is what the plugin says is kept (**Database and data**); an address a plugin fetches to prove a call is fixed in its settings, never read from the call (SEC-26).

## One-off scripts
- A one-off script is an artisan command under `mh:oneoff:` extending `OneOffCommand`, run as `mh oneoff <name>`: manual data fixes, backfills, one-time operations.
- **Every parameter is declared in the script's signature,** none read from the raw command line. `OneOffCommand` asks on a terminal for one not given; off a terminal, a default is taken silently and a parameter without one refuses the run.
- **Every script has `--dry-run`, on by default,** and says what it would change before changing anything.
- A script's class opens with a doc comment: what it does, and examples of its use.
- A script changes records through the one audit path (**Answers, failures and guards**), for the person named with `--for` (**The command line tool**), found before the run, dry or not: an id that names nobody on file, a record merged into another, and a person the script itself refuses are refused, so no entry names a person not on file (OPS-15).
- **A script that runs as a migration's work acts for nobody:** it writes no record through the audit path, so it takes no `--for` (`OneOffCommand::actsForNobody()`).

## The command line tool
- **`mh` is the short front, and artisan is underneath** (OPS-14). Every command of MakerHome's own is an artisan command in the server app, under `mh:`, and `mh a b` runs `artisan mh:a:b`. What each word maps to, where artisan runs and how `mh` runs on a production host are the header of `server/app/Console/Front/Front.php`; what `mh update` does is OPS-5 and `production/README.md`.
- **A command says what it does in its `#[Description]`,** and `mh` with no arguments on a terminal shows a menu made from artisan's own list.
- **A write from the command line names the person it is made for** (OPS-31). A command or a one-off script that changes a record takes that person as `--for` and writes nothing without one; the audit path records the entry as the command line's, with the host and the operating-system account, for that person.
- **A command that acts for nobody takes no `--for`, and the menu never asks for a person for it:** `mh update`, `mh backup run`, `mh backup restore-test`, the status commands, and `mh test` with its browser stage. Its record or log line names the operating-system account and the host instead (OPS-31).
- **The first system admin is made by the tool, on the server, and in no other way** (OPS-31). No page that opens without signing in sets the system up or makes an admin (OPS-9), and the tool is the only way back in when no system admin can sign in (SEC-61).
- **Signing everyone out is one command, `mh admin sign-everyone-out`, and nothing else** (SEC-29): no operation, page or permission key, so nothing on the internet can trigger it. It ends every sign-in session and personal token.
- **Services (the workers, the scheduler, any long-running process) are containers,** in production as in development, defined in the compose files so they update with the code; no unit file is written for them (**Containers**, OPS-19).

## Settings
- Settings live in the database, read through one class. A process reads them once and keeps that snapshot; a worker reads them afresh as each job begins, so no job sees a change part way and no worker is restarted for a setting (OPS-16).
- **Laravel's `config/` is not the settings.** It holds the wiring from the environment and nothing about the organization. `env()` is called there and nowhere else; the only other code that reads the environment runs before the configuration loads, the entry points, the tests' own among them (**Repository layout**).
- **A setting that is a secret is stored encrypted,** by saying so when it is set, and stays encrypted on every update.
- **A shared structured setting is changed in place,** through the one method that patches it, never read, changed and written back: an older snapshot would overwrite every edit since it was read.

## Containers
The arrangement, the services, the two compose files, the shared environment block, the mounts, the restarts and the ports, is OPS-19 to OPS-28; how a real host is installed, updated and taken back is `production/README.md`. The rules for writing the files:

- **A setting every server process needs goes in the shared environment block** and nowhere else; the frontend's service gets none of it. A new variable is added to the host's template, `production/environment/makerhome.env.template`, with a line on what it is, and to the services that read it (OPS-21).
- **The frontend is one service with a short environment block of its own,** nothing of the server's in it (OPS-20, OPS-21, API-17).
- **The scheduler and the worker run artisan,** `schedule:work` and `queue:work`, in the server's image (**Scheduled jobs and background work**). No cron runs in a container.
- **Each PHP service keeps Laravel's storage folder on a volume of its own,** never in the mounted checkout. `LARAVEL_STORAGE_PATH` names it and Laravel's own variables put its cache files inside it; those names are Laravel's, so not `MH_`, and one block in `compose.yml` holds them for every PHP service, the frontend included.
- **The debugger and other development tools live in the Dockerfile's development stage** and never reach a production image. Composer has a stage of its own, which in production runs only to install packages and is in no service that runs.
- **Entrypoints and service configuration live under `dev/`,** the site file and an entrypoint script for a service that needs more than one command; production's own under `production/`.
- **Service names are lowercase and begin with the project's short name,** because Docker makes image names from them.
- **Published ports are written down** in `CLAUDE.md` and `dev/README.md` (OPS-24).
- **Every service is commented** (OPS-25): each service, entrypoint and Dockerfile stage opens with why it exists, what it depends on, what would trip up a newcomer and what the production equivalent is. The compose file is where a new developer learns how the pieces fit.
- **Sample data comes from the fixture classes.** `--load-samples` gives a developer people, plans, programs, sessions and tools to click through, built as the tests build theirs.

## JavaScript
- Build DOM with DOM APIs (`createElement`, `textContent`, `insertRow`). Static structure may be set once with `innerHTML` carrying `data-field` placeholders that are then filled with `textContent`. Never `innerHTML` with interpolated values.
- Cache-bust every script and stylesheet with the file's modification time, never a hand-bumped version.
- **A script of the frontend is a plain file that the page works without, but for a passkey** (SEC-18, SEC-59). Each is a file under `public/assets/`, loaded with `defer` from the frontend's own origin; it loads nothing more, talks to no address but the frontend's own and keeps nothing of what passes through it. What a script does and which pages load it is the comment at the top of its own file, and not here. With script off a form is sent as a plain form, a field that a script would hide shows, and the badge page shows no code and says so (ACC-26, POR-4). Every POST form is sent once, by the one script that the page shell loads for it: no form carries a mark for it, and no other script switches a button off, but `parts.js` for a press that it sends in place (**Pages**, API-4). Two exceptions, each said in its header: `portal/scan.js` loads the committed decoder `vendor/jsqr/jsQR.js` (POR-12), and a payment plugin's own script, served from the frontend's address on the checkout page alone, talks to its payment company (SEC-19, PAY-2).
- **The browser never holds a person's token or an integration key** (API-16, SEC-19). The frontend keeps the token in its session store and gives the browser only a cookie that names the entry; no credential goes in a browser store that a script can read, `localStorage` and `sessionStorage` included (SEC-18); a script calls the API itself only for public operations, with no credential, and everything a signed-in person does goes through the frontend. The cookies a browser holds are `docs/reference/frontend.md`, Cookies and the content security policy.
- **A badge key is generated on the phone as non-extractable** and never leaves it: it is kept in the browser's own database, where no script can read it, no script reads, exports or uploads a private key, and signing out discards it (ACC-28). It is the one key a browser keeps.
- **A request that is not a read and that failed after it may have reached the server** is answered by a page that says it may have gone through, and never says to try again (API-4).
- **Forgery protection is Laravel's own check** (SEC-18), made once, in the layer every request to the frontend passes through, and the same on the server's sign-in pages. It is set so that coming from the same site is never enough, and to send no cookie of its own, which a test asserts; a form still carries the secret, so a browser that does not mark its requests is not refused, and a browser test sends a request from a sibling host name and expects the refusal.
- **Every page carries a content security policy** (SEC-18). No page has an inline script or a `style` attribute (**Pages**), and a portal page connects to no host but its own. The two pages with a policy of their own, the checkout and the admin's page of the API documentation, are `docs/reference/frontend.md`, Cookies and the content security policy.
- **No page the frontend serves carries markup or script written by anyone but the system,** a public page included (SEC-19): the frontend's domain name is one origin, and that origin holds the badge keys. The payment company's script on a checkout page is the one exception. What people write, text or pictures, is shown as plain text or is served from another host name.

## Pages (reference frontend)
- The reference frontend is Blade templates and the Tabler kit, which is built on Bootstrap. How its pages behave, the shell, the head, a record's page, how a write is answered, the kit's components, the modal, acting in place, the way back, the words a person reads, addresses, search engines, pooled reads and the cookies and the content security policy, is `docs/reference/frontend.md`; this section says how a view, a component and a script are written, and fixes nothing else about how a page looks.
- A Blade template writes a value with `{{ }}`, which escapes it. `{!! !!}` is never given a value that came from a person or from the API.
- Every page works at 360 pixels wide and meets WCAG 2.1 AA, in the light theme and the dark: a page's own styles work in both, and the accessibility check is passed in both.
- **A package's built files are committed unedited under `public/assets/vendor/<package>/`,** with its licence and a note of its version, its source and its integrity value, and nothing else of it is taken (OPS-18; `docs/reference/frontend.md`, The kit and the vendored files). The kit's own examples use `style` attributes: a page here uses a class or an element instead. A script may set a style through the object model, an element's `style` properties and `cssText`; a `style` attribute written in markup or by `setAttribute` is forbidden (SEC-18).
- **A control a person lacks the permission for is drawn disabled, never left out** (`docs/reference/permissions.md`). A form's own page draws its Save by the permission of the call it makes: `<x-modal-page>` takes the call's `operation`, or the server's own answer as its `when`, and `DisabledControlsTest` fails an admin screen's form that names neither. A test of a page draws it for a person without the permission and finds the control disabled.
- **A write is answered through `FormOutcome`,** by its controller or by a service its constructor takes: `shown()` for a result in view, `done()` for a notice, `refused()`, `refusedShown()` for a refusal the frontend makes itself, `partlyDone()` for a save of several calls, `untagged()` and `rowsChanged()`. Only `FormOutcome` and `<x-notices>` name `AdminFeedback`, and the reauthentication dialog, which `FormOutcome` hands off to, writes its own notice. No controller builds a redirect, calls `abort()` or flashes to the browser's session itself. A write that answers with a page, or to a script, says why with the attribute `#[RespondsWith]` and a case of `PageReason`. `WriteAnswersTest` walks every route that is not a read and holds each write to one outcome.
- **A field is as wide as what goes in it, by one word:** `<x-field>` takes `width`, a case of `FieldWidth`. Fields that belong together stand in one `<x-field-row>`, and nothing else puts two fields on a row. `FieldWidthsTest` walks every view and fails a field of a known length that names no width.
- **A field whose setting has a default shows it as the placeholder.** A saved secret is drawn empty with a masked placeholder (`••••••••`) and a hint that leaving it keeps the value.
- **A page says its width with one word, and never a measurement,** a case of `PageWidth`, `full` or `reading`. The page gives the word to its layout, the layout writes the class, and the stylesheet holds the measurements. `KitEnumsTest` holds the two words.
- **The kit draws a button, a field, a status and an alert,** `<x-button>`, `<x-field>`, `<x-status>` and `<x-alert>`, and a moment, a number, an empty state, a table, a list's pages, a box's head, a picture, a dropdown, a popover and a row of chips (`docs/reference/frontend.md`, The kit's components). A view writes the component, never its markup. `KitMarkupTest` walks every view.
- **A plugin's section is drawn by its type with the kit's components** (INT-6), a text by the documents' renderer, and the frontend passes over a type it does not know.
- **The kit and the features' parts are two folders.**
  - A component is the kit's when a page of any feature could use it for its own content and its name says nothing of one feature. It is in `resources/views/components/` and written `<x-button>`.
  - A component is a feature's part when it draws one feature's records, pages or rules, or only that feature's pages and the shell draw it. It is in `resources/views/features/<feature>/` and written `<x-feature::billing.pay-with>`.
  - A feature's part may use the kit. The kit never uses a feature's part, and the component pages list the kit alone. `KitFoldersTest` holds the folders and `KitGroupsTest` the pages.
- **A control the kit lacks is added to the kit, and used from there.** A page draws a control of its own only where it is truly needed and belongs on no other page, and its view's header comment says why.
- **A message that goes on the channels a person chose is never said to be emailed** (`docs/reference/glossary.md`, channel). `MessageChannelWordsTest` reads every string a page shows and holds it.
- **A button's word is the table's, or the act's own verb** (`docs/reference/frontend.md`, Button words). `ButtonWordsTest` reads the first word of every button and of every form's `save`, refuses the words the table replaces wherever they stand first, and holds a reserved word to its one meaning where it can tell.
- **A press acts in place** (`docs/reference/frontend.md`, Acting in place). One script that the shell loads on every page, `public/assets/parts.js`, draws again the parts a press names, and no controller knows that it exists: a press's controller answers as every write does, through `FormOutcome`, and the page's own controller draws the page it fetches. A page names the parts a press draws again once, as a constant of its controller. A view declares it with these marks; `InPlaceDeclaredTest` and `ReadAgainMarkedTest` walk every view for them, and each screen's test sends its press with the header `MH-Target` as well as without.

  | Mark | Means |
  |---|---|
  | `data-mh-part` | An element with an id that a press may draw again |
  | `data-mh-target` | On a form, a `data-mh-modal` link or `<x-confirm-action>`: the ids of the parts its answer draws again |
  | `data-mh-page` | A form whose answer is a page, sent as an ordinary form |
  | `data-mh-shown-once` | A form whose answer shows a secret once, in place of `data-mh-page` |
  | `data-mh-device-secret` | A password field that holds a secret of a piece of hardware, sent in place (HW-17) |
  | `data-mh-sign-out` | Every sign-out form: the badge is discarded as it is sent (**JavaScript**) |
  | `data-mh-modal` | A link or a button that opens its page in the shell's dialog |
  | `data-mh-modal-stays`, `data-mh-step` | A page whose own answers stay in the dialog; a form that draws the modal again |
  | `data-mh-tab` | A tab of a record, drawn in place |
  | `data-mh-read-again`, `data-mh-read-again-for` | A part that reads itself again, with its seconds and the thing it waits for |
  | `data-mh-reveal` | A part the answer opens for the person, scrolled into view and focused |
  | `data-mh-shows-only` | `<x-button shows-only>`: a press that writes nothing, sent without the form's idempotency key |
  | `data-mh-notice` | `<x-notices>`: the sentence the script puts in the shell's notice |
- **A form of five fields or fewer is drawn with `<x-modal-page>`,** a page of its own that a `data-mh-modal` link opens in the dialog (`docs/reference/frontend.md`, The modal); its box says its width as a page does, `<x-modal-page width="full">`. No page that takes a sign-in secret is drawn with it, and a test walks every view and fails one that is. An "are you sure" is `<x-confirm-action>`. A part of a form that stands only while a choice of that form fits is `<x-fits>`; no view writes the script's mark, and `FitsDrawnTest` walks every view. Rows a person adds are `<x-repeater>`, answered through `FormOutcome::rowsChanged()`, and a form never draws a fixed number of empty rows.
- **The words a person reads are the usual words of software** (`docs/reference/glossary.md`; `docs/reference/frontend.md`, The words a person reads). None holds a requirement id, a class name, a value of code or a raw key, and a refusal shows the server's sentence, never the developer's message (API-3). No test holds this rule: a review reads the words.
- **A path is lowercase words with hyphens** (POR-24); a route's name stays lowerCamelCase with dots, `signIn.start`, and a view or a controller links by the route's name, never by a written path. The words of a title in an address are `App\Support\Addresses\Words::of()`, declared last and optional, `{words?}`, and a link to such a page is made by `App\Support\Addresses\Addresses`, never by `route()` with the id alone. `RouteNamesTest` holds it over every route.
- **The server names a page of the frontend in one place,** `App\Support\FrontendPaths`, and builds a link from the frontend's address setting and that constant. `FrontendPathsTest` holds it.
- **A page asks, when it opens, only for what it draws when it opens** (API-25): it reads a record once, naming the includes it draws, asks a list only for a later page, and draws its frame from the read of who is calling and the read of the organization (**API**). Reads that do not depend on each other go together, in one round of `ApiPool` (`docs/reference/frontend.md`, Pooled reads). A controller's test, with the client faked, holds the operations a page calls when it opens, and `ReadsSentTogetherWalkTest` fails a page that sends two reads alone in turn.

## Comments, documentation and voice
- A doc comment is the contract. An inline comment is the reason.
- A class header says what the class guarantees to its callers: one summary sentence, then at most one paragraph for what a reader cannot see in the code, the invariants, the lock order, the one writer, what it announces, with the ids of the requirements it holds. It never names its callers, its methods or what it used to do.
- A test class's header is one sentence, the rule or scenario the file holds, with its ids. A header that narrates the steps is deleted, not shortened; a paragraph follows only for what a reader cannot see in the test, such as a timing it depends on.
- A method's doc comment says what the signature cannot: the meaning where a name leaves doubt, units, what null means, what each refusal means, the edges. A method whose name and types say it all gets the summary sentence alone. A test method and PHPUnit's lifecycle methods get none, apart from a type tag the code checker needs.
- An inline comment says why this code is here or why it is written this way: a rule of the business, a hazard, a vendor workaround with its source linked. Never what the next lines do.
- A comment that would restate a requirement cites the id instead, where the id helps; the requirement holds the words once. A citation is the bare id (`ACC-8`), never a path.
- Code copied or adapted from elsewhere links its source.
- A comment changes with the code it describes, in the same commit.
- Nothing in a comment says what was: no "no longer", "used to", "where it was", "was once", "previously", "formerly", "until now", "not yet", "as built", "is built", "is not built", "proposed", and no `@since`.
- A comment that cannot be made clear is a finding about the code, not a longer comment.
- No dates and no names of people, in code as in documents (`CLAUDE.md`, Rules a session breaks unless told). No quotations of people, no bold or capitals for emphasis.
- The project's words are the vocabulary's (**Naming and words**).
- The standards test holds the history words and the citation form (**Enforcement and review**).

## Hardware and network
- The reference reader, wall display and camera barcode reader are Go programs, whose rules are `referenceReader/standards.md`, `referenceWallDisplay/standards.md` and `referenceRTSPBarcodeReader/standards.md`; this section holds for the three, with **Comments, documentation and voice** and **Git**. The reference reader for an Arduino is a C++ sketch, whose rules are `referenceReaderArduino/standards.md`.
- An off-the-shelf part is understood from its vendor manual first, kept under the part's docs folder with its source and version, and cited by section.
- A piece of hardware holds one integration key, a regular key made with its type's preset, which names the building's network as its allowed network (HW-2, HW-4, SEC-60; `docs/reference/hardware.md`, Set-up and the key). No hardware or firmware image carries a key that works for another piece or the API at large. A test calling with such a key first puts its own address on the building's list, through the one helper, `Tests\Support\Hardware\BuildingNetwork`.
- Hardware reaches the server by ordinary operations alone, holds no connection open, and reads what the server wants of it in the answer to its own call (HW-7); nothing depends on how that state reached it, so a second way can be added later (`docs/futureIdeas.md`).
- A reader checks the server's certificate on every call (SEC-57). Legacy hardware alone calls over plain HTTP, for three calls (SEC-68); nothing new is written that way.
- A development or test environment never connects to a production reader, door or relay: one guard on the connection path, tested with host matching and never a live socket.
- An irreplaceable input (a Wild Apricot export, a bench reader's capture) is copied to a unique name and made read-only before any work near it.

## Tests

### What every change needs
- **Tests are scaled to what a mistake costs.** Four areas are critical: sign-in (sessions, tokens, keys and the second factor), payments (the ledger, charges, refunds, billing and recovery), access (the decision, credentials and readers) and permissions (who may call an operation, whose record it reaches and which fields an answer shows).
- **In a critical area** every class has unit tests of its public methods, edges and refusals, and each protection has a test that fails when the protection is removed.
- **Everywhere else** a change has one test for each behavior it adds or changes, driven as a caller drives it: through the API for the server, through the page for a screen. A refusal has a test only where it guards a limit, a state that must not be left or another person's data. No unit test repeats what such a test reaches; a unit test is for logic with many cases or hard to reach from outside: a calculation, a parser, a rule of dates.
- **Every API operation has tests** for its answers against what it declares, for its four declarations, with another person's id (**API**) and for an answer that must not be stored. Three rule tests cover every operation at once: the routes' declarations and the person a path names, the contract and client as `mh api generate` writes them, and no break of the last released contract. A read that takes `include` has a test for each include, given with its permission, left out and not named includable without it, and held back as waiting until the caller confirms it is them; a whole field has a test that a caller who may not see it gets the record without it.
- **After a change to an operation, a resource or a test,** before the last lint: `mh api generate`, `mh dev tag-test-responses`, then `mh dev tag-test-responses --check`, which must say "Every record the tests script or read carries its tag."; a record it cannot reach, as one built with `fromArray`, gets its `etag` by hand. A field whose value moves with the clock is marked `#[Derived]`, or the clock walk fails (`RecordTagClockWalkTest`). A whole compare of an answer goes through `withoutTags()`, which drops `etag` and `photoUrl`; that either is absent is proven on the raw body.
- Tests are written with the change, in the same commit.
- Tests drive production class methods and API operations: never hand-inserted SQL state, and never a workaround for a production bug, which the test documents.
- **A test proves what this system does,** never that the database, the framework or a library behaves as documented: a lock holds, a transaction rolls back, a constraint refuses; a comment says where the code leans on it.
- **A test that cannot fail is a defect.** A test that proves something absent first shows it looked where the thing would be, by a value it put there or by asserting the place is the real one; it never searches for an empty text, and searches in the form the value would be stored in.
- **A test never asserts that a name, an element, a wording or an address of an earlier design is absent.** An absence is tested only where the system as it stands could show the thing: a secret, another person's data, a part drawn in another state.
- **A test that searches a table asks the database,** through the one helper, `Tests\Support\TableText`, and never reads the table into memory: the run's database keeps every test's residue. It may search for the secret it made, its fingerprint where even that must not be kept, and a marker it wrote.
- Fixtures are production-shaped (a full-length badge code, a scan as the scanner sends it, an export row as Wild Apricot writes it), and never a copy of production data (OPS-33).
- No test calls a live payment company, sends a real message, posts to the real Slack workspace or drives a real door. The outside systems' sandboxes are the group `sandbox`, run on purpose and never as a gate.
- A failure path is driven once, not once per row.
- Tests are not the deliverable: a report leads with what the system now does, then names the tests that pin it.
- Debugging a failure starts with the real error text on clean state. Theories come after.

### How tests are run
Through the command line tool, never by calling a runner by hand, because the tool sets each run up and takes it down. What each command does is the header of `server/app/Console/Front/TestCommand.php`, and `mh test` alone lists them.

```
mh test phpunit [server|frontend] [unit|integration] [PHPUnit arguments]
mh test rules | mh test go | mh test e2e [project] | mh test all
mh lint [pint|larastan|standards|dependencies] [--fix]
```

- **During development a change runs what it touches:** `mh lint`, the unit tests, the frontend's suites and the integration test files it touched or that script what it changed, by folder or `--filter`. Nothing wider gates a landing. `mh test rules` is for a change that adds an operation, a kit component or a permission.
- **The whole set runs each night** (`dev/nightlyTests.sh`), and a failure it finds is the first work of the next day.
- **A push to `master` follows a pass of the whole set but the browser tests:** `mh lint`, `mh test phpunit`, the groups `slow` and `races`, `mh test rules` and `mh test go`.
  - A pass before the work landed counts, where nothing has landed after it without one.
  - A set that has passed on the commit pushed is not run a second time.
- **A push to any other branch needs no run first.** Its pull request runs the checks (`.github/workflows/checks.yml`), and it is merged once they pass.
- **The rule tests are the group `rules`.** A rule test holds one rule over the whole contract or the whole code; a test of one feature is not one, though it reads the contract. One that takes more than two seconds is in `slow` as well.
- **The integration suite runs as several runs beside each other,** each a world of its own, so no test depends on another class having run before it. How the classes are dealt out, timed and logged is the headers of `FeatureRuns.php`, `TestDealer.php` and `TestTimings.php` beside the command.

### Unit and integration tests (PHPUnit)
- **Two suites.** `server/tests/Unit` tests one class with its collaborators faked. `server/tests/Feature` runs real classes against a real database, with outside systems faked: it is the integration suite, the folder has Laravel's name, and the command's word is `integration`.
- **Every run is a world of its own:** a name, a temp folder, a log and, for the Feature suite, a database, made by `tests/bootstrap.php` and removed as the run ends (`server/tests/TestRun.php`), so any number of runs go at once.
- **So nothing is shared by name.** Never a fixed path, never a fixed port. Two things are left for a person to read, and no run reads them back: the last run's log, `server/tests/testLog` (**Logging**), and the coverage report, `tests/coverage/` in each app.
- **Laravel's test tools are used on top of that, but for three:** no database-refresh trait, no model factory or seeder, no parallel runner.
- **State is built by fixtures, through production code.** `server/database/fixtures/` holds the fixture classes (`PersonFixture::member()`), which call services as an operation would. `server/tests/Support/` holds the fakes (a fake plugin for each interface, a logger that records in memory, a fixed random source) and the plugins made for development, read by a developer's machine and the browser stage after `server/plugins/`, never by a test run or production (OPS-6).
- **Time is passed in.** Code takes the time from the `ClockInterface` it is given, because standing, expiry and age are derived from dates; in a test it follows Laravel's test time, so `travelTo()` sets it. No `sleep()`, and no test that depends on today's date.
- **A test never returns to the machine's own time** (`stoppedClock`). `travelBack()` returns to the moment the test began, with the clock stopped there. A base case that stops the clock at a moment of its own does so before `parent::setUp()`, or overrides `travelBack()` to return there. A test that needs the machine's time travels to it by name.
- **An operation is tested through the whole API layer.** Its test extends `ApiTestCase`, which calls the operation as a caller would and checks each answer against what it declares.
- **A test's request names the listener `direct`** unless the test names another; the base class does it in one place, as does a helper that sends a request by hand.
- **Residue is by design.** No cleanup between test classes: a test makes what it needs under names of its own, neither depends on nor disturbs what another left, and counts the rows it made, never the whole table. The settings and the tax class of each type of line are the exception: the base test case puts them back as each test ends.
- **A test that prints fails.**
- **No test reaches a network or waits on one.** Each app's base test case refuses an outbound request no test faked (`preventStrayRequests()`), and the server's swaps the import's wait for one that waits for nothing. A test that must send a real request sends it to its own loopback listener and lifts the refusal in its set-up, saying so. A test of an outside service is skipped, never failed, where the service is unreachable.
- **Names are sentences:** `<ClassName>Test`, and a method says what it proves, `test_a_lapsed_member_is_refused_at_a_reader`.
- **Long tests stay out of the default run,** in a group named with its command in the class header: two requests sent at once are `races`, each request its own process, all released from one gate; minutes at real data's size is `longRun`; over two seconds is `slow`. The nightly runs the three. A test's size is fixed in the test, never read from the machine or the database.

### Browser tests (Playwright)
- **A browser test is required for these flows only:** signing in, by password, by link and with a second factor; joining and paying, the billing switch included; buying in the Store; registering for a class; the badge. The kit's component pages keep their specs. Every other screen is held by its feature tests: a spec of it is kept while it passes, mended where the fault is a helper or a word, and deleted otherwise. A required spec that fails is mended where the fault is, never weakened to pass.
- **`mh test e2e` builds the stage and takes it down;** the development database and servers are never touched. The stage, the projects, what each covers and the helpers a spec is written with are `tests/e2e/README.md`.
- **A flow is proven by doing it:** real clicks and typing, every dialog answered, then the stored rows read back through the API and the page as it re-rendered. A screenshot proves layout, not behavior.
- **Find things as a person would,** by role and name or by `data-testid`, never by a styling class or by position. **Wait for the thing asserted,** never for a fixed time; a control being enabled is not proof that the data arrived.
- **Each spec stands alone.** It builds what it needs through the fixture address, reads the ids setup made from the run's `testData.json` and never hard-codes one, uses values of its own, puts back anything global it changed in `afterEach`, and passes alone, repeated and in any order. A spec that changes a person's sign-in signs a person of its own in, with no stored state. A spec that intercepts requests holds the route from start to finish.
- **A new page needs a row** in `phone/views.js`, or a line with its reason in `phone/notViews.js`.
- **Outside systems are faked,** and no request leaves the stage: a spec fails on a request to another host, a page or console error, or a breach of the content security policy.
- **Two things are proven only here** (**JavaScript**): the portal offline, where the shell still opens, the badge still shows, a code shown offline is accepted by the access check and the service worker cached nothing but the generic shell; and the forged request from a sibling host name, since Laravel leaves its forgery check out under PHPUnit.

## Enforcement and review
- **`mh lint` runs four checks, and all four are clean before a change is done** (SEC-27).

  | Check | What it is | What it checks |
  |---|---|---|
  | The formatter | Pint, Laravel's preset with `declare(strict_types=1)` added | Formatting and layout as Laravel's conventions have them |
  | The code checker | Larastan at level 8, with no baseline | Types: every parameter, return and property declared, the declared type what is really returned, nothing called on a value that may not be there, `#[\Override]` on a method that replaces another |
  | The standards test | A unit test that parses every PHP file, run by `mh lint` and not with the unit tests | The rules of the table below, each finding as file, function and rule; the organization's and the products' words are held as hashes, so the list names nothing |
  | The dependency check | Composer's audit of each app's committed lock file and npm's of the browser tests' | Known vulnerabilities. Each advisory fails the check unless accepted in the one list in the code, for one package with its reason; an acceptance matching nothing is reported; a check that could not look fails. `mh lint dependencies` alone always asks |

- **The standards test's rules,** by the code each finding carries. What each reads and allows is the header of `server/tests/Support/Standards/StandardsChecker.php`.

  | Code | Rule |
  |---|---|
  | `strictTypes` | `declare(strict_types=1)` first in every PHP file |
  | `phpdoc` | A doc comment on every function and method |
  | `paramType`, `returnType` | A type on every parameter and every return |
  | `mixedType` | A `mixed` parameter's `@param` gives its real type |
  | `constantType` | Every class constant declares its type |
  | `override` | A trait's method that replaces one carries `#[\Override]` |
  | `propertyType` | Every property typed, or the attribute Laravel offers |
  | `facade`, `helper` | Facades and helper functions in wiring only |
  | `environment` | `env()` only in `config/`; `getenv()` and `$_ENV` there, the bootstrap and the entry points |
  | `modelQuery` | A model's static query methods only under `app/Services/` |
  | `encryptedCast` | No `encrypted` cast, `Crypt` or encrypt helper: the keyring |
  | `policy` | No policy class and no `Gate` definition: one permission function |
  | `organizationWord` | None of the organization's own words |
  | `productName` | No product's name outside its plugin, settings, tests and documents |
  | `catalogueEntry` | Only a catalogue enum implements `CatalogueEntryInPath` |
  | `frontendReachesServer` | Nothing under `referenceFrontend/` reaches `server/` |
  | `oldWord` | Plugin and task, never the old words, except as the framework's |
  | `typeWord` | Type, never the old word for it |
  | `commentHistory` | No comment says what was |
  | `citationForm` | A citation is the bare id, never a document's path |
  | `waiverWord` | Nothing is named for one agreement |
  | `reauthenticationWord` | Proving again who one is is a reauthentication |
  | `databaseDriver` | Only the audit path's services reach the database driver |
  | `rosterTypeKey` | No code compares a roster type's key with a literal |
  | `scopeTest` | Only the scope step and `TokenChoice` ask `CheckScope::admits()` |
  | `keptConnection` | No class keeps a connection; it keeps the resolver |
  | `cursorPaginate` | Only the two shared pagers call `cursorPaginate()` |
  | `cursor` | Only the shared pagers build, open or read a cursor |
  | `listCursors` | A list's two cursors are read from one page |
  | `verbName` | Every verb of the catalogue keeps a verb's name rule |
  | `contractMethodName` | A contract's method never begins with a preposition or participle |
  | `moneyArithmetic` | Arithmetic on money is `Money`'s |
  | `stoppedClock` | A test never returns to the machine's own time |

- **The other checks of the audit path** are tests of their own: the census of every record table, which fails a foreign key that cascades or sets null, and the proof that the connection refuses a schema statement outside a migration (`docs/reference/records.md`).
- **No finding is set aside.** The code checker has no baseline, so a finding is fixed and never recorded as accepted. The one list of accepted findings is the dependency check's, for a vulnerability in a package the project cannot yet move off, and adding to it is a review point, as adding a package is (**Dependencies, plugins and hooks**).
- **A standards review of a change** runs `mh lint`, then reads the changed functions against every section above, and names each finding as file, function and rule. The API's rules of design have checks that read the declarations or the generated contract and need no call; the two on includes are `RouteWalkTest`'s, the rest a review's. Its review points of the API (**API**): an operation not shaped for one screen, no field of the general change given an operation without one of the five reasons, each thing put through the test of whole, include or its own.
- Changing a rule in this document is the project lead's call.

## Git
- Commit and push only when told, in that moment. Prefixes `New:`, `Update:`, `Fixed:`, `Dev:` (`CLAUDE.md`, Git).
- **A commit message is a subject and a body:** the prefix and one line under 72 characters, saying what changed as a person sees it, then the rest.
- **A commit that is news carries a trailer.** A new feature or a major fix ends its body with `Changelog: ` and one or two plain sentences for an admin, which the admin home shows (QUE-1); a rename, a wording fix, a test, a refactor and a `Dev:` commit carry none. A commit already pushed is marked with a git note holding the same line, `git notes add -m 'Changelog: …' <commit>`, pushed as `refs/notes/commits` and read as the trailer is.
- Stage explicit file lists. Never `git add -A`, never `git stash` in a tree someone else may be working in.
- **Every text file is kept at LF,** by `.gitattributes` at the root, so every checkout holds the same bytes and a generated file does not depend on it (**API**).
