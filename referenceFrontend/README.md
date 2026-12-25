# referenceFrontend

The reference frontend: the public pages, the member's pages and the admin pages. It is a Laravel app of its own, with Blade templates and the Tabler kit, which is built on Bootstrap (`docs/reference/architecture.md`). It uses the published API and nothing else (P2), and shares no code with the API server (D161). It has no database.

## Running it

It runs in the development containers (`dev/README.md`), at <https://frontend.localhost:8191>. Press Sign in and type `admin` and `admin`, the sample admin.

```
./mh lint                    This folder's own Pint and Larastan, beside the server's
./mh test phpunit            Its two suites, after the server's
./mh test e2e                The browser tests (tests/e2e/README.md)
./mh api generate            Writes the contract and then this app's client from it
```

## How it is put together

- **One shell, three areas.** Every page stands on one shell with one header: the organization's name, the area's menu, and Sign in or the account menu. The member's menu runs along the top, and the admin menu down the side in groups, such as People, Set up, Connections and System.
- **A screen adds its own menu entry,** in its own service provider, and names its group there. Nobody edits a layout or a list. An entry whose permission the person lacks is drawn disabled and says so. An entry for a page that is not the person's at all, such as Family account for a person on none, is left out.
- **It works on a phone and with script switched off.** On a phone the menu is a sheet that a button opens. A form opened from a link marked `data-mh-modal` is shown in a box over the page, and with script off it is a page of its own.
- **A person signs in on the frontend's own form** (D199), and the browser never visits the server. Confirming it is you is one dialog, drawn over the page the person is on (SEC-59).
- **The kit has pages of its own,** on every site, with no sign-in: `/components`, Frontend components, is the reference of every kit component, by group under `/components/{group}`, and every element of the theme, by group under `/components/theme/{group}`, each with its usage and a sample, all in one shell of the reference's own with its menu down the side. The shells, the sketches, the sample form and the larger parts such as the roster have pages of their own in an app's layout. The browser tests hold these pages to the project's needs.

## Where things are

| Path | What it holds |
|---|---|
| `app/ApiClient/` | The API client, generated from `api/openapi.json` by `mh api generate`. Never edited by hand |
| `app/Services/Api/` | The client's transport over Laravel's HTTP client, the caller-address function, the refusal as a page shows it, and the recorder of the calls the bar at the foot of each page lists, with the server's time and statements from each answer's `Server-Timing` |
| `app/Services/SignIn/` | The frontend's half of signing in: passing on what a person typed, exchanging the one-time code for the token, the session store, renewal and sign-out |
| `app/Http/Middleware/` | The layer every request passes through: the request id, the content security policy, the forgery check that sends no cookie, no-store for a signed-in person, the sign-in door, the dialog's answer and the modal's answer |
| `app/Support/Admin/`, `app/Support/Portal/` | The admin menu and the member's menu, which each screen's service provider adds its entry to |
| `routes/web/` | One route file for each part, every file loaded by listing the folder |
| `resources/views/components/` | The kit: the generic parts any page may use, as Blade components, written `<x-button>`. `layouts/` holds the page shell and the layout of each area |
| `resources/views/features/` | Each feature's own parts, a folder for each feature, written `<x-feature::billing.pay-with>` |
| `resources/views/kit/` | The kit's own pages |
| `resources/icons/` | Single icons from the Tabler icon set, copied in as each is first used |
| `public/assets/` | The frontend's own stylesheet and its plain script files, the portal's offline shell under `portal/`, the kit's built files under `vendor/tabler/`, and the API documentation's viewer under `vendor/redoc/` |
| `config/` | Where the app reads its environment, the `MH_*` variables of its own short block in the compose files, and nowhere else. Each file there opens by saying what the values it reads are, and `frontend.php` holds most of them |

## Where to look next

What the frontend is for is `docs/reference/architecture.md`, with `docs/requirements/portal.md` for the member's pages and `docs/requirements/admin.md` for the admin pages. How a page behaves is `docs/reference/frontend.md`, and how a view and a script are written is `docs/codingStandards.md`, Pages (reference frontend) and JavaScript. What the browser tests cover is `tests/e2e/README.md`.
