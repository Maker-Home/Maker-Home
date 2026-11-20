# MakerHome

MakerHome is a member management system for Tampa Hackerspace, meant to replace Wild Apricot: the member roll, dues and payments, tool sign-offs, access to doors and machines, classes and events, and messages.

This repository holds its specification and, as it is built, its code. The stage the project is at is stated at the top of `docs/design.md`.

## Start here

Read [`docs/overview.md`](docs/overview.md) first. It is the plan in brief, in plain language, and it leads with the table of every feature and when it is planned. Then come what is left out, the order of work, how the move off Wild Apricot goes, and what is still open. That part takes about ten minutes. The appendices after it are reference.

## The documents

All of them are in the [`docs/`](docs/) folder.

| Document | What it is | Read it when |
|---|---|---|
| [`overview.md`](docs/overview.md) | The plan in brief, with the lists of every feature and of everything Wild Apricot does today | First |
| [`design.md`](docs/design.md) | The full specification: numbered requirements, the decisions made and the questions still open | You want the detail behind something in the overview |
| [`workflows.md`](docs/workflows.md) | Every task step by step, as a person would do it | You want to check that the design covers how something is really done |
| [`migrationPlan.md`](docs/migrationPlan.md) | The move off Wild Apricot, stage by stage | You are planning or reviewing the move |
| [`codingStandards.md`](docs/codingStandards.md) | How the code is to be written, tested and run | Before writing any code |
| [`threatReview.md`](docs/threatReview.md) | The written threat review: what is protected, from whom, how, and what is left | You answer for the members' data, or you are testing the system's security |

## The rest of the repository

- [`proofOfConceptsToTestFirst/`](proofOfConceptsToTestFirst/) holds small tests to run before anything is built on their answers. Its README says what each one is for.
- `api/`, `server/`, `referenceFrontend/`, `referenceReader/`, `referenceWallDisplay/`, `tests/e2e/` and `dev/` are where the code lives. The server and the reference frontend are each built on Laravel. The reference reader is a Go program with rules of its own, `referenceReader/standards.md`. The reference wall display is a Go program with rules of its own, `referenceWallDisplay/standards.md`. Each folder has a short README, and the layout is described in `docs/codingStandards.md`.
- `production/` holds what runs the system on a real host: its own compose file, the web server's site file, templates for the host's settings, and the written install.
- `CLAUDE.md` is the set of instructions for coding assistants working in this repository.

## Contributing

MakerHome is open source, not open contribution, as SQLite is.

- The project takes no code from outside. Bug reports, ideas, forks and plugins are welcome.
- When the project opens to contributions, each one comes in under an agreement that follows the Harmony Agreements, version 1.0.
- The contributor keeps the copyright in their contribution.
- The contributor gives the project a permanent license to use it as part of MakerHome.
- The project may license it under any license, open source or commercial.
- In return, the project also licenses it under the license MakerHome is under on the day it is given: version 3 or later of the GNU Affero General Public License.
- Whoever takes over the project's rights must agree in writing to keep these terms.

## License

The code is open source, under version 3 of the GNU Affero General Public License or any later version. The text of the license is in [`LICENSE`](LICENSE).
