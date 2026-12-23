# MakerHome

[![Checks](https://github.com/Maker-Home/Maker-Home/actions/workflows/checks.yml/badge.svg)](https://github.com/Maker-Home/Maker-Home/actions/workflows/checks.yml) [![Coverage](https://img.shields.io/endpoint?url=https://raw.githubusercontent.com/Maker-Home/Maker-Home/badges/coverage.json)](https://github.com/Maker-Home/Maker-Home/actions/workflows/checks.yml) [![License: AGPL-3.0](https://img.shields.io/badge/license-AGPL--3.0-blue.svg)](LICENSE)

MakerHome is Tampa Hackerspace's member system, built to replace Wild Apricot. It keeps the member roll, takes dues and class fees, runs the calendar, knows who is signed off on which tool, and opens doors and machines for the people allowed to use them.

It is an API server and a reference web frontend, both Laravel apps, with three small Go programs for hardware: a card reader for doors and machines, a wall display, and a camera barcode reader that reads a badge shown to a camera at a door. Whether each feature is built is the Built column of the feature table in [`docs/overview.md`](docs/overview.md).

![The public calendar](.github/readme/calendar.png)

## What it does

- **Members and plans.** The member roll, membership plans, family plans and joining online.
- **Payments.** Dues billed on schedule, a card kept on file at the payment company and never here, refunds, and a ledger that is only added to.
- **Classes and events.** A public calendar, registering and paying, waitlists, check-in and completion.
- **Agreements.** The liability waiver and other agreements, signed online.
- **Access and hardware.** Certifications on tools, and one decision for every door and machine, which the card readers ask for. Wall displays show who is in and what is coming up.
- **Messages.** Email notices, mailing lists, broadcasts and chat channels.
- **The API.** Every screen is built on the published API, so anything a screen does, a script can do.

Every feature, and whether it is built, is in the table at the top of [`docs/overview.md`](docs/overview.md).

## What is in the repository

| Folder | What it holds |
|---|---|
| [`api/`](api/README.md) | The API contract, one OpenAPI document generated from the server's code |
| [`server/`](server/README.md) | The API server, a Laravel app: the core, the plugins, the migrations and the command line |
| [`referenceFrontend/`](referenceFrontend/README.md) | The reference web frontend, a Laravel app of its own: the public, member and admin pages |
| [`referenceReader/`](referenceReader/README.md) | The reference reader: a Go program on a Raspberry Pi that scans a badge or a card at a door or a machine and switches a relay |
| [`referenceReaderArduino/`](referenceReaderArduino/README.md) | A legacy door reader on an Arduino board, kept until such boards are replaced |
| [`referenceWallDisplay/`](referenceWallDisplay/README.md) | The reference wall display: a Go program that shows who is in the building or the sessions coming up on a TV |
| [`referenceRTSPBarcodeReader/`](referenceRTSPBarcodeReader/README.md) | The reference camera barcode reader: a Go program on the server host that reads a badge or a session pass off a phone screen in any camera's video stream, opens the door and answers through the camera's speaker |
| [`tests/e2e/`](tests/e2e/README.md) | The browser tests |
| [`dev/`](dev/README.md) | The development containers |
| [`production/`](production/README.md) | How it runs on a real host |

## Screenshots

All from the sample data.

| | |
|---|---|
| ![A session](.github/readme/event.png) | ![A person's page](.github/readme/person.png) |
| A session, with its registration | A person's page, as an admin sees it |
| ![The Hardware page](.github/readme/hardware.png) | ![The calendar on a phone](.github/readme/calendarPhone.png) |
| The Hardware page: readers and wall displays | The calendar on a phone |

## Running it

You need Docker with Compose, and PHP 8.5 on your machine for the `mh` command. From a fresh checkout:

```
docker compose up -d                  Start the containers
./mh db install --load-samples        Install the database with the sample data
docker compose restart mh-server      Once, so the server reads the signing pair the install made
```

Open <https://frontend.localhost:8191> and sign in with `admin` and `admin`. The browser warns once about the development certificate. [`dev/README.md`](dev/README.md) has the rest: the ports, reaching the site from another machine, and the containers.

```
./mh lint                             The formatter, the code checker, the standards test and the dependencies
./mh test phpunit unit                The unit tests
./mh test phpunit integration         The integration tests
```

GitHub runs these on every push and pull request, with the races, the Go programs' tests and the Arduino reader's tests, and runs the browser tests nightly ([`.github/workflows/`](.github/workflows/)). Every run measures the coverage, and GitHub shows it on each pull request. The coverage badge is the server's and the frontend's lines together, from master.

## Using the API

The contract is [`api/openapi.json`](api/openapi.json), generated from the code. Import it into any API client. A running server also shows it as a page at `/specification`.

To call it as yourself, make a personal token: on the frontend, open Sign-in and security from the menu under your name, then the Personal tokens tab. A token does what you may do. For a program that is not a person, an admin makes an API key under System, API keys.

```sh
curl --cacert dev/certificates/development.crt \
     -H "Authorization: Bearer $TOKEN" \
     https://server.localhost:8192/api/v1/memberships
```

The answer is a page of memberships as JSON, with `items` and `nextCursor`. An API key is sent as `MH-Integration-Key: <key>` instead. [`api/README.md`](api/README.md) has the rest.

## The documents

They are in [`docs/`](docs/). Start with [`overview.md`](docs/overview.md), the plan in brief.

| Document | What it is |
|---|---|
| [`overview.md`](docs/overview.md) | The explanation: what it does and why, the key design choices, and every feature |
| [`requirements/`](docs/requirements/) | What the system must do, one file an area and one row an id |
| [`reference/`](docs/reference/) | How each mechanism works and why: the principles, the glossary, the architecture, the access decision, the ledger and the rest |
| [`workflows/`](docs/workflows/README.md) | Every task, step by step, with an index |
| [`migrationPlan.md`](docs/migrationPlan.md) | The move off Wild Apricot |
| [`codingStandards.md`](docs/codingStandards.md) | How the code is written, tested and run |
| [`threatReview.md`](docs/threatReview.md) | What is protected, from whom, and how |
| [`sources.md`](docs/sources.md), [`futureIdeas.md`](docs/futureIdeas.md), [`questions.md`](docs/questions.md), [`wildApricotFeatures.md`](docs/wildApricotFeatures.md), [`systemsInUse.md`](docs/systemsInUse.md) | The lists: where each fact came from, the ideas held for later, what is still open, and the two lists of the move |

[`docs/README.md`](docs/README.md) is the index, and says which file holds each id.

Each code folder has a short README of its own. [`production/README.md`](production/README.md) installs it on a real host.

## License

Version 3 of the GNU Affero General Public License, or any later version: [`LICENSE`](LICENSE). It is open source, not open contribution: the project takes no code from outside, and bug reports, ideas, forks and plugins are welcome ([`docs/overview.md`](docs/overview.md), Scope).
