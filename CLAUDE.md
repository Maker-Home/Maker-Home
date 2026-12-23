# CLAUDE.md

Project map for MakerHome, the Tampa Hackerspace member system: where things are, the rules a session breaks unless it is told, and pointers to everything else. It stays short on purpose. A fact about the project lives in the document that owns it. This file points there and does not repeat it.

## Git
- Commit and push only when explicitly told to, in that moment. Approval covers that one action and does not carry forward. After finishing work, stop at the working tree and report.
- Prefix commit messages `New: `, `Update: `, `Fixed: ` or `Dev: `.
- A subject under 72 characters, the rest in the body. A new feature or a major fix carries a `Changelog:` trailer, which the admin home shows (`docs/codingStandards.md`, Git).

## What this is
MakerHome is a member management system for Tampa Hackerspace that replaces Wild Apricot: the member roll, payments, certifications, access to doors and machines, classes and events, and messages. `docs/overview.md` is the explanation, with every feature. Read it first.

## Stage
Progress is read from the Built column of the feature tables in `docs/overview.md`: a row marked built is done, a row marked Part is partly done, and a blank row of a phase being built is what is left (`docs/overview.md`, The order of work). Code is written for the phases being built and for no later one. The documents stay the authority: a change of mind is written in the documents before it is written in code. An operation declares itself in its code, and the API contract, `api/openapi.json`, is generated from the code and never written by hand (API-1).

## Where things are
| Path | What it holds | Open it |
|---|---|---|
| `README.md` | The entry point for people: what the project is, and to read the overview first | When the list of documents or folders changes |
| `LICENSE` | The text of the license the code is under. It is the license's own text and is never edited, so the date and the names in it stay | To read the terms |
| `docs/README.md` | The index of the documents and the map of where each id lives: the requirements by area under `docs/requirements/`, the reference pages under `docs/reference/`, the workflows under `docs/workflows/`, and the lists | To find a document or an id |
| `docs/overview.md` | The explanation, for people: what the hackerspace is, what the system does and why, the scope, the key design choices, every feature with whether it is built, the order of work and the move off Wild Apricot | First, and whenever explaining the project |
| `docs/migrationPlan.md` | The move off Wild Apricot: stages, steps, owners, risks, gaps | Before planning or reviewing any step of the move |
| `docs/codingStandards.md` | The one coding standards document: how code is written, named, logged, tested, run and reviewed | Before writing any code, test or code sample |
| `docs/threatReview.md` | The written threat review: for each part of the system, what is protected, from whom, how, how each protection is checked, and what is left | Before a change to how something is protected, and before a phase puts new data at stake |
| `api/`, `server/`, `referenceFrontend/`, `referenceReader/`, `referenceReaderArduino/`, `referenceWallDisplay/`, `referenceRTSPBarcodeReader/`, `tests/e2e/`, `dev/` | The code folders, each with a `README.md`. `server/` and `referenceFrontend/` are two Laravel apps that share no code (`docs/reference/architecture.md`). The layout is `docs/codingStandards.md`, Repository layout | Before adding a file to one |
| `compose.yml`, `compose.override.yml`, `mh` | The containers, and the command line tool that fronts artisan (`docs/codingStandards.md`, Containers and The command line tool) | Before changing a service or adding a command |
| `production/` | How the system runs on a real host: production's compose file and its written install, `production/README.md`, with the procedures it links beside it (going back, a lost server, replacing the master key, the frontend's key) and the checks for the first real host, `production/firstInstallChecks.md` (OPS-19) | Before installing or updating a real host, or changing what production runs |
| `referenceReader/standards.md` | How the reference reader, a Go program, is written, laid out and tested (ACC-23) | Before writing or changing anything under `referenceReader/` |
| `referenceReaderArduino/standards.md` | How the reference reader for an Arduino, a C++ sketch, is written, laid out and tested. It is a legacy reader: the board cannot speak HTTPS, so it calls the server over plain HTTP, which is not secure, and it is kept only until such boards are replaced (ACC-21, SEC-68) | Before writing or changing anything under `referenceReaderArduino/` |
| `referenceWallDisplay/standards.md` | How the reference wall display, a Go program, is written, laid out and tested. It keeps the reader's standards where they fit (HW-14) | Before writing or changing anything under `referenceWallDisplay/` |
| `referenceRTSPBarcodeReader/standards.md` | How the reference camera barcode reader, a Go program on the server host that reads 2D barcodes from any camera's RTSP stream and acts as a reader, is written, laid out and tested. It keeps the reader's standards where they fit (HW-18) | Before writing or changing anything under `referenceRTSPBarcodeReader/` |
| `.claude/rules/code-standards.md` | A pointer to the coding standards that loads when code is touched. It holds no rules | It loads by itself |

## Commands and connections
The system runs in containers. These are the commands and ports a session needs every time, and only those. Everything else about running and testing is `docs/codingStandards.md`.

```
docker compose up -d                Start the containers
./mh db install --load-samples      Install the database with the sample data, on a fresh checkout
./mh lint                           The formatter, the code checker, the standards test and the check of the dependencies
./mh test rules                     The tests that hold a rule over every operation, list, route or view, one line each; the nightly runs them, so a change runs it only when it adds an operation, a kit component or a permission
./mh test phpunit unit              The unit tests
./mh test phpunit integration       The integration tests
```

| What | Port on the host |
|---|---|
| The web server | 8190 for plain HTTP. 8191 for the reference frontend over HTTPS, as `frontend.localhost`. 8192 for the server over HTTPS, as `server.localhost` (the API and the sign-in pages). 8193 for legacy hardware's three calls over plain HTTP (SEC-68) |
| PostgreSQL | 8432 |
| The debugger | 9103 |

The web server's ports and PostgreSQL's are published on the host's loopback address by default. One Compose variable, `MH_DEV_ADDRESS`, publishes the web server's four on an address of the machine in its place, and a second, `MH_DEV_SECOND_ADDRESS`, on one more beside it (`dev/README.md`). PostgreSQL's stays on loopback whatever they say.

## Rules a session breaks unless told
- **Coding conventions are in `docs/codingStandards.md` and nowhere else.** This file never restates one. The four parts with rules of their own are the three Go programs, the reference reader, `referenceReader/standards.md`, the reference wall display, `referenceWallDisplay/standards.md`, the reference camera barcode reader, `referenceRTSPBarcodeReader/standards.md`, and the sketch for an Arduino, `referenceReaderArduino/standards.md`, which the coding standards point to.
- **Laravel's habits are not all allowed.** MakerHome is built on Laravel (`docs/reference/architecture.md`). The naming, layout and formatting are Laravel's and the rules of substance are the project's. `docs/codingStandards.md` says where the two part, and there the standards stand.
- **The principles bind every change:** `docs/reference/principles.md` (P1 to P14). Only the project lead changes one. The principles most often at stake: no card data (P4), one decider for access (P5), derived and never stored (P6), an append-only ledger (P7), the core never names a plugin (P3), the hackerspace owns its business (P14), and every operation declares who may call it and how often (P12).
- **The words are the vocabulary** in `docs/reference/glossary.md`. Check it before using a term. Where it has no entry, use the name that widely used systems give the thing. A term of the project's own is put to the project lead before it is used.
- **No dates** in any document, comment or example: no calendar dates, no "as of", no "recently". The order of the commits is the record.
- **No names of individual people.** A role is named, never the person who holds it.
- **This project stands alone.** Nothing in its documents or code refers to another private project or codebase. A mechanism borrowed from elsewhere is described in full here, in this project's words, without saying where it comes from.
- **Nothing marked Future is built** or counted in a phase (`docs/futureIdeas.md`). Do check a design choice against what each future feature needs kept open.

## Keeping the documents
- **A fact has one home.** Say it there once and point to it from anywhere else, this file included. What the system must do is `docs/requirements/<area>.md`, one row an id. How a mechanism works and why is `docs/reference/<mechanism>.md`. Facts about how the hackerspace runs today are `docs/reference/hackerspaceToday.md`, open questions `docs/questions.md` and sources `docs/sources.md`. Who does what, step by step, is `docs/workflows/<area>.md`, indexed by `docs/workflows/README.md`, which cites requirement ids and does not restate them. The order of the move, with owners, is `docs/migrationPlan.md`. How code is written is `docs/codingStandards.md`. How each protection is checked, and what is left unprotected, is `docs/threatReview.md`, which cites requirement ids and does not restate them. `docs/overview.md` restates briefly, because explaining is its job. A citation is the bare id; `docs/README.md` says which file holds it.
- **Questions.** Open questions are `docs/questions.md`, each marked by type. Ask the project lead only the type that file says is asked now, one at a time, recommended answer first. What a screen offers, or which choice is the default, is never asked. A question the principles already answer is answered and written down, not asked.
- **Decisions.** What the project lead asks for, or changes, about a feature is written into that feature: its requirement in `docs/requirements/<area>.md` is rewritten to say the whole thing as it now stands, with its row in the overview, and every document the change touches moves in the same change. What waits for his word is a question in `docs/questions.md`, which leaves when he answers.
- **Ids are permanent.** A requirement id, principle, proposal, question number, workflow, migration step or gap number is never renumbered, merged or reused, and the id of a row that was removed is never given to another. A requirement that is withdrawn or replaced is removed as a row is, and one moved to Future keeps its id and says so.
- **The documents move together.** A changed requirement updates the workflows that name it, its row in the overview's feature table, and the migration plan step that relies on it. The overview's feature table is what the people deciding want to see, and a row there says "Asked" only where the project lead asked for it or decided it. Its other sections stay short and plain.
- **No special cases for one product** (HW-2, MSG-1). Before adding an interface or a type of client for one thing, show why the general one cannot carry it.
- **Facts are checked, not remembered.** How the hackerspace runs today comes from its own site and wiki. How an outside system behaves comes from the vendor's own documentation. Cite the source in `docs/sources.md` and mark anything unverified "to confirm".
- **Some parts keep the project lead's own ideas on top of Laravel's** (OPS-11 to OPS-15): database changes, scheduled jobs, incoming webhooks and the command line. Build each as `docs/codingStandards.md` describes it, and do not redesign what it keeps.
- **No survey of other products** in the documents, and no notes about legacy code or arguments against other conventions in the coding standards.
- **Voice.** Short, declarative sentences. A thing is called by the name widely used systems give it (`docs/reference/glossary.md`). Say what a term means the first time a document uses it. A rule is stated once, as it now stands, never as a history of amendments.
