# referenceFrontend

The reference frontend: the public pages, the member portal and the admin screens. It is a Laravel app of its own, with Blade templates and the Tabler kit, which is built on Bootstrap (`docs/design.md` D168). It uses the published API and nothing else, and shares no code with `server/` (`docs/design.md` section 5.4). It has no database.

The layout of the repository and the rules for everything in this folder are in `docs/codingStandards.md`.

| Path | What it holds |
|---|---|
| `app/ApiClient/` | The API client, generated from `api/openapi.json` by `mh api generate`. Never edited by hand |
| `app/Services/Api/` | The client's transport over Laravel's HTTP client, the caller-address function, and the refusal as a page shows it |
| `app/Services/SignIn/` | The frontend's half of signing in: the authorization code flow with PKCE at the server's two OAuth addresses, the session store, renewal and sign-out |
| `app/Http/Middleware/` | The layer every request passes through: the request id, the content security policy, the forgery check that sends no cookie, no-store for a signed-in person, the sign-in door |
| `app/Support/Admin/` | The admin menu, which each admin screen's service provider adds its entry to |
| `routes/web/` | One route file for each part, every file loaded by listing the folder |
| `resources/views/components/layouts/` | The layouts of the three faces, over one page shell with the link to the source |
| `resources/icons/` | Single icons from the Tabler icon set, copied in as each is first used |
| `public/assets/` | The frontend's own stylesheet, and the kit's built files under `vendor/tabler/` |

The environment comes from the frontend's own block in the compose files, and is read in `config/` only: `MH_API_URL`, `MH_SIGN_IN_URL`, `MH_FRONTEND_KEY`, `MH_CLIENT_ID`, `MH_CLIENT_SECRET`, `MH_SESSION_STORE_KEY`, `MH_SOURCE_URL`, `MH_FRONT_ADDRESS_HEADER`, `MH_LOG_WRITE`, `MH_LOG_LEVEL` and `MH_ENVIRONMENT`.

In development the frontend is <https://frontend.localhost:8191>. In the local and testing environments `/components` shows each part of the kit the pages use, in each face's layout; it is the page the browser tests hold to the project's needs. `mh lint` checks this folder with its own Pint and Larastan, and `mh test phpunit` runs its two suites after the server's.
