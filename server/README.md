# server

The API server, a Laravel app: the core, the interfaces that plugins implement, the plugins, the migrations, the artisan commands, the server's own sign-in pages and the server's tests. The reference frontend is another app, `referenceFrontend/`, and shares no code with this one.

## Running it

It runs in the development containers (`dev/README.md`), at <https://server.localhost:8192>. Every command goes through `mh`, from the repository's root: `mh a b` is `artisan mh:a:b`.

```
./mh db install --load-samples      Install the database with the sample data, on a fresh checkout
./mh api generate                   Write the contract, api/openapi.json, from the code
./mh lint                           The formatter, the code checker, the standards test and the check of the dependencies
./mh test phpunit unit              The unit tests
./mh test phpunit integration       The integration tests
```

## Where things are

| Path | What it holds |
|---|---|
| `app/` | Laravel's type folders, each with a sub-folder per part: `Models/`, `Services/`, `Jobs/`, `Listeners/`, `Console/Commands/<Group>/`, `Http/`, `Enums/`, `Contracts/`, `Support/`. `Console/Front/` is `mh` itself, which runs without booting Laravel |
| `app/Providers/` | One service provider per part; `bootstrap/providers.php` lists the folder, so a part adds its service provider by adding the file |
| `config/` | Where the application reads the environment, from `MH_*` variables: `env()` is called nowhere else, and only the entry points read the environment besides. There is no `.env` |
| `routes/` | `api/`, the operations, one file for each part. `signIn/`, the server's own sign-in pages. `stage/`, the fixture address of the browser tests' stage |
| `resources/views/` | The server's own pages: its sign-in pages, and the contract as a page to read |
| `database/` | `migrations/` and `fixtures/` |
| `plugins/` | The plugins, one folder each |
| `tests/` | `Unit/` and `Feature/` (the command word is `integration`), `Support/` for the fakes, and `TestRun.php`, which gives each run its own database, temp directory, storage and log |

## Where to look next

What the server must do is the requirements under `docs/requirements/`, each found by its id through `docs/README.md`. How its code is laid out, written, tested and run is `docs/codingStandards.md`. The contract it writes, and how to try it, is `api/README.md`. How it runs on a real host is `production/README.md`.
