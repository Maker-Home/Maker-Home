# CLAUDE.md

Project map for the Tampa Hackerspace member system: where things are, the few rules a session breaks unless it is told, and pointers to everything else. It stays short on purpose. A fact about the project lives in the document that owns it. This file points there and does not repeat it.

## Git
- Commit and push only when explicitly told to, in that moment. Approval covers that one action and does not carry forward. After finishing work, stop at the working tree and report.
- Prefix commit messages `New: `, `Update: `, `Fixed: ` or `Dev: `.

## What this is
A member management system for Tampa Hackerspace that replaces Wild Apricot: the member roll, payments, certifications, access to doors and machines, classes and events, and messages. `docs/overview.md` is the plan in brief. Read it first.

## Stage
The status line at the top of `docs/design.md` says what stage the project is at. Until it says the specification is approved, the deliverables are the documents under `docs/`: write no application code, database schema or OpenAPI file. A short illustrative snippet inside a document is fine, and it follows the coding standards.

The one exception is `proofOfConceptsToTestFirst/`: small throwaway tests that answer a question before the design relies on the answer. Its `README.md` says what each is for and the rules they keep. Nothing there is a starting point for the member system's code, and a new test needs a decision in `docs/design.md` section 19.

## Where things are
| Path | What it holds | Open it |
|---|---|---|
| `docs/overview.md` | The plan in brief, for people. Its appendices are the reference lists: every feature, the Wild Apricot checklist, the other systems in use, ideas held for later | First, and whenever explaining the project |
| `docs/design.md` | The specification: how the hackerspace runs today, principles, vocabulary, numbered requirements, decisions, open questions, sources | Before changing or relying on any requirement |
| `docs/workflows.md` | Every workflow step by step, each naming the requirements it needs | To check that a requirement is complete, or to add one |
| `docs/migrationPlan.md` | The move off Wild Apricot: stages, steps, owners, risks, gaps | Before planning or reviewing any step of the move |
| `docs/codingStandards.md` | The one coding standards document: how code is written, named, logged, tested, run and reviewed | Before writing any code, test or code sample |
| `docs/documentStandards.md` | How the specification documents are kept: questions and decisions, permanent ids, which document is the home of which kind of information | Before changing anything under `docs/` |
| `proofOfConceptsToTestFirst/` | The tests to run first, each with a `README.md` | To run one, or to write its result into the design |
| `api/`, `server/`, `referenceFrontend/`, `reader/`, `tests/e2e/`, `dev/` | The code folders, each with a `README.md`. The layout is `docs/codingStandards.md`, Repository layout | Before adding a file to one |
| `.claude/rules/` | Pointers that load when matching files are touched: `specification.md` to the document standards, `code-standards.md` to the coding standards. They hold no rules | They load by themselves |

## Commands and connections
Nothing runs yet, so there are none. When there are, the commands and ports a session needs every time are listed here, and only those. Everything else about running and testing is `docs/codingStandards.md`.

## Rules a session breaks unless told
- **A fact has one home.** Requirements, decisions and open questions are in `docs/design.md`. Steps are in `docs/workflows.md`. The move is in `docs/migrationPlan.md`. How code is written is in `docs/codingStandards.md`, and how the documents are kept is in `docs/documentStandards.md`. Point at the home. Do not copy it into another document, or into this file.
- **Coding conventions are in `docs/codingStandards.md` and nowhere else.** This file never restates one.
- **The principles and the decisions bind every change:** `docs/design.md` section 3 (P1 to P14) and section 19. Only the project lead changes a decision. The principles most often at stake: no card data (P4), one decider for access (P5), derived and never stored (P6), an append-only ledger (P7), the core never names a provider (P3), the hackerspace owns its business (P14), and every operation declares who may call it and how often (P12).
- **The words are the vocabulary** in `docs/design.md` section 4. Check it before using or coining a term.
- **Ask the project lead one question at a time, recommended answer first,** and only what is policy. What the documents already settle is decided and written down, not asked. How questions and decisions are recorded is `docs/documentStandards.md`.
- **No dates** in any document, comment or example: no calendar dates, no "as of", no "recently". The order of the decision log is the record.
- **No names of individual people.** A role is named, never the person who holds it.
- **This project stands alone.** Nothing in its documents or code refers to another private project or codebase. A mechanism borrowed from elsewhere is described in full here, in this project's words, without saying where it comes from.
- **Nothing marked Future is built** or counted in a phase (`docs/design.md` section 22 and section 5.6).
