# tests/e2e

The browser tests, which drive the reference frontend against a real server. The rules for everything in this folder are in `docs/codingStandards.md`, Browser tests; the layout of the repository is in its Repository layout.

## Running them

```
mh test e2e              Every project
mh test e2e public       One project: public, portal, admin, tablet or stage
mh test e2e admin --grep "component page"   Anything after the project goes to Playwright
```

Never run Playwright by hand: `mh test e2e` builds the stage the specs need and takes it down afterwards, also when a spec fails or the run is interrupted. Two runs can go at once; they share nothing.

## What one run does

1. It takes a folder of its own, `runs/<run>/`, and holds a lock on it for as long as the run lasts.
2. The server container starts the stage (`artisan mh:test:stage`): a database of its own with every migration applied, made the way a PHPUnit run makes its own; the server and the reference frontend under PHP's built-in web server on free ports of the container's loopback; and a queue worker. The frontend gets its own short environment and nothing of the server's.
3. Playwright runs in a container of its own (`docker compose run --rm mh-playwright`), which shares the server container's network. The browser reaches the two servers as `http://frontend.localhost:<port>` and `http://server.localhost:<port>`: Chromium sends every name ending in `.localhost` to the loopback and counts it a secure context, so the `__Host-` cookies are kept. Node would ask the network's DNS for those names, which gives them to the development web server, so `helpers/loopback.js` sends them to the loopback for Node too: a call from Node (the `request` fixture, `page.request`, `context.request`) uses the same addresses as a page, a relative address goes to the stage's frontend, and a call made with a page's context carries its cookies.
   The stage is up only once the server's health address and the frontend's home page have each answered 200 and the worker is still running. What the holder writes is kept in `runs/<run>/holder.out`; when it ends before saying anything, the front stops waiting and shows its last lines.
4. When Playwright ends, the front lets the run's lock go (`run.lock`). The stage sees that, stops its processes, drops its database and says it has stopped, and why if it had stopped by itself during the run. The report is kept, the run's folder is removed, and only then is the folder's own lock (`front.lock`) let go, which is the one a later run reads to remove a folder whose front is gone. Every process of the stage is tied to the holder, so none outlives it however it ends.

What a run leaves, for a person to read and for no run to read back: the last run's HTML report in `report/` (with a screenshot and a trace for each failed test), and the last run's server and frontend logs in `serverLog` and `frontendLog`. All three are ignored by git, as are `runs/`, `node_modules/` and `node_modules.lock`, which every run holds shared and an install of the packages takes alone, so the packages are never replaced under a run using them.

## The folders

| Folder | Project | Screen |
|---|---|---|
| `public/` | `public` and `publicPhone`, which `mh test e2e public` runs together | A desktop, and a phone 360 pixels wide |
| `portal/` | `portal` | A phone 360 pixels wide, with touch |
| `admin/` | `admin` | A desktop |
| `tablet/` | `tablet` | A tablet, with touch |
| `stage/` | `stage` | The server's own smoke and the fixture address, with no page |
| `signIn/` | `signIn` | A desktop: signing in on the frontend's own pages and its dialog, and the server's own sign-in pages |
| `helpers/` | | What every spec uses |

## Writing a spec

- Import `test` and `expect` from `helpers/watch.js`, never from `@playwright/test`. The watch is on the test's browser context, so it covers every page of it, a page opened with `context.newPage()` and a popup included, and its service workers' requests: it fails the test on any page error, any console error, any breach of the content security policy and any request to a host that is not the stage's. A second context, an admin beside a member, is made with the `newContext` fixture (`const admin = await newContext()`), which is watched the same way and closed at the end.
- Open every page with `openPage(page, path)` from `helpers/pages.js`. It checks the page's content security policy header against an allow-list (`'self'` only, `data:` for images, and what the frontend sends for `object-src`, `base-uri`, `form-action` and `frame-ancestors`; a page that loads script from an outside system names its host with `openPage(page, path, { scriptHosts: [...] })`), runs axe (`helpers/accessibility.js`) and checks that the page does not scroll sideways, at the project's width and again at 360 pixels wide.
- Build what the spec needs with `runFixture(request, fixture, method, args)` from `helpers/fixtures.js`. It calls `POST /stage/fixtures/{fixture}/{method}` on the server, which exists in the testing environment only and runs that method of the fixture class under `server/database/fixtures/` (`person` is `PersonFixture`) with the named arguments. It answers what was made, each record as its type and its public id. A fixture a part adds is callable at once.
- What setup makes for every spec is listed in `helpers/setup.js`; its ids are written to the run's `testData.json`, read with `readTestData()` from `helpers/stage.js`. A spec never writes an id of its own.
- The release of `@playwright/test` is the release of the Playwright image in `compose.yml`, and a PHPUnit test fails when they differ. `package.json` holds that package and `@axe-core/playwright`, and nothing else.
