# tests/e2e

The browser tests. Playwright drives the reference frontend in Chromium, against a real server, on a stage that is built for the run. The rules for a spec are in `docs/codingStandards.md`, Browser tests.

## Running them

```
./mh test e2e              Every project
./mh test e2e admin        One project: public, phone, portal, admin, tablet, signIn or stage
./mh test e2e admin --grep "component page"   Anything after the project goes to Playwright
```

Never run Playwright by hand. `mh test e2e` builds the stage the specs need and takes it down afterwards, also when a spec fails or the run is interrupted. Two runs can go at once. They share nothing.

The stage is a database of its own with every migration applied, seeded through the fixture classes PHPUnit uses, and the server, the frontend and a queue worker on free ports inside the server's container. Playwright runs in a container of its own on the same network. The stage's frontend draws no development bar (`MH_DEV_BAR=off`), since the bar covers what stands at the foot of a page; the bar's own spec turns it on.

The browser reaches the two apps by names ending in `.localhost`, which it counts as a secure context, so the `__Host-` cookies are kept. `helpers/loopback.js` sends those names to the loopback for Node too, so a call a spec makes from Node reaches the stage and not the development site. How a run is held and taken down is in `server/app/Console/Front/E2e/BrowserStage.php`.

On GitHub the specs are a run of their own, started by hand from the Actions tab (`.github/workflows/browserTests.yml`).

A run leaves three things for a person to read, and no run reads them back: the HTML report in `report/`, with a screenshot and a trace for each failed test, and the stage's two logs, `serverLog` and `frontendLog`. Git ignores all three, with `runs/` and `node_modules/`.

## What they cover

A browser test is required for signing in, joining and paying, buying in the Store, registering for a class and the badge, and the kit's component pages keep theirs; every other screen is held by its feature tests (`docs/codingStandards.md`, Browser tests).

| Folder | Project | Screen | What it covers |
|---|---|---|---|
| `public/` | `public` | A desktop | Joining and paying, registering for a class, the checkout, the visitor's home and the public menu along the top, with script on and off |
| `phone/` | `phone` | A phone 360 pixels wide | Every view the frontend can show, one row each in `views.js`, and the guard that fails on a page with no row; the public menu as a sheet, the calendar's chips behind More, the modal filling the screen and the subscribe card |
| `portal/` | `portal` | A phone 360 pixels wide, with touch | The badge, buying in the Store, the member's home, the member's menu and the account menu, and the installable shell with the network cut |
| `admin/` | `admin` | A desktop | Frontend components, the Billing switch, and the admin screens that keep a spec; every other admin screen is held by its feature tests |
| `tablet/` | `tablet` | A tablet, with touch | The kit's pages at a tablet's size |
| `signIn/` | `signIn` | A desktop | Signing in on the frontend's own form, by password, by link and with a second factor; the dialog that confirms it is you; the person's own security pages; and the server's own sign-in pages, as a client that is not first-party uses them |
| `stage/` | `stage` | No page | The server's smoke, the fixture address, and the helpers' own checks |
| `helpers/` | `setup` | A desktop | What every spec uses, and the sign-in of the admin and the member, once a run, that the `admin`, `portal` and `phone` projects start from |

Three projects also open the kit's own pages, each in a `components.spec.js`: the admin project Frontend components, its overview `/components`, each group's page `/components/{group}` and each theme page `/components/theme/{group}`, and the admin, portal and tablet projects the kit's shells, `/components/shell/...` (`referenceFrontend/README.md`). That is how the kit and the shell are held to the accessibility check and to the content security policy before a screen is built on them; the phone project opens each at 360 pixels.

## Writing a spec

- Import `test` and `expect` from `helpers/watch.js`, never from `@playwright/test`. The watch covers every page of the browser context, a popup included. It fails the test on any page error, any console error, any breach of the content security policy and any request to a host that is not the stage's.
- A second context, an admin beside a member, is made with the `newContext` fixture, which is watched the same way and closed at the end.
- Open every page with `openPage(page, path)` from `helpers/pages.js`. It checks the page's content security policy header against an allow-list, runs axe, and checks that the page does not scroll sideways, at the width the page is drawn at. A page that loads script from an outside system names its host: `openPage(page, path, { scriptHosts: [...] })`.
- A new page gets a row in `phone/views.js`, or a line with its reason in `phone/notViews.js`; the phone project fails until it has one. A view whose state no fixture can make yet is listed there too, saying what it needs.
- The admin and portal projects start signed in, as the admin and the member the setup project signed in; `signedInAdmin()` and `signedInMember()` answer who they are. A spec that changes the person's sign-in, or what is kept for them, uses `test.use({ storageState: NO_STATE })` and signs a person of its own in; the `signIn` project starts from no state.
- Build what the spec needs with `runFixture(request, fixture, method, args)` from `helpers/fixtures.js`. It calls `POST /stage/fixtures/{fixture}/{method}` on the server, in the testing environment only, which runs that method of the fixture class under `server/database/fixtures/`. It answers each record it made, as its type and its public id.
- What setup makes for every spec is listed in `helpers/setup.js`. Its ids are written to the run's `testData.json` and read with `readTestData()` from `helpers/stage.js`. A spec never writes an id of its own.
- The specs run one at a time on the one seeded database, and a test times out at ten seconds (`playwright.config.js`). A long flow sets a longer one with `test.setTimeout`, or `test.describe.configure` for a file of them. The browser asks for less motion, so the kit's smooth scrolling does not move a control as it is pressed.
- The release of `@playwright/test` is the release of the Playwright image in `compose.yml`, and a PHPUnit test fails when they differ. `package.json` holds that package and `@axe-core/playwright`, and nothing else.
