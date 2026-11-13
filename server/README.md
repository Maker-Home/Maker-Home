# server

The API server, a Laravel app: the core, the capability contracts, the drop-in providers, the migrations, the artisan commands, the sign-in pages and the server's tests.

The layout of the repository and the rules for everything in this folder are in `docs/codingStandards.md`.

| Path | What it holds |
|---|---|
| `app/` | Laravel's type folders, each with a sub-folder per part: `Models/`, `Services/`, `Jobs/`, `Listeners/`, `Console/Commands/<Group>/`, `Http/`, `Enums/`, `Contracts/`, `Support/`. `Console/Front/` is `mh` itself, which runs without booting Laravel |
| `app/Providers/` | One service provider per part; `bootstrap/providers.php` lists the folder, so a part adds its provider by adding the file |
| `config/` | Where the application reads the environment, from `MH_*` variables: `env()` is called nowhere else, and only the entry points read the environment besides. There is no `.env` |
| `database/` | `migrations/` and `fixtures/` |
| `providers/` | The drop-in providers, one folder each |
| `tests/` | `Unit/` and `Feature/` (the command word is `integration`), `Support/` for the fakes, and `TestRun.php`, which gives each run its own database, temp directory, storage and log |

The artisan commands run through `mh`: `mh a b` is `artisan mh:a:b`.
