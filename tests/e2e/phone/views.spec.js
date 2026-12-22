// The view sweep (docs/codingStandards.md, Browser tests): every view the frontend can show, opened on a
// phone 360 pixels wide, one test for each row of views.js. Each view passes openPage()'s checks, the
// policy header, axe and no sideways scrolling, and draws its face's shell as a phone draws it. A row that
// says its view holds a table sees the table stack its rows, each cell under its heading; a row that names
// the control opening a modal sees the modal fill the screen, with Save and Cancel held at the bottom
// where it has them. A row that says two parts stack sees the second under the first.
//
// A row whose view has a fault of the page's own names it, and its test is expected to fail until the
// page is mended: Playwright then reports the mended page, so the row's note is taken away.
//
// The rows are opened in one browser context for each `as`: the visitor's holds nothing, the member's and
// the admin's start from the state the setup project kept, so nobody signs in here. A row's state is made
// through the fixture it names, once a run for the same fixture, method and arguments.
//
// The guard: the front writes the frontend's GET routes to the run's routes.json (BrowserStage.php). A test
// here fails, naming each one, for every route that no row opens and notViews.js does not list with its
// reason, so a new page without a row fails the run.

import fs from 'node:fs';
import { runFixture } from '../helpers/fixtures.js';
import { checkPolicyHeader, checkNoSidewaysScroll } from '../helpers/pages.js';
import { checkAccessibility } from '../helpers/accessibility.js';
import { NO_STATE, readSignedIn, readTestData, stage } from '../helpers/stage.js';
import { expect, expectErrorStatus, test, watchContext } from '../helpers/watch.js';
import { NOT_VIEWS, WAITING_FOR_A_FIXTURE } from './notViews.js';
import { VIEWS } from './views.js';

// A view of a list the specs before this project filled, or one that makes its state first, may take a
// phone longer than ten seconds to draw and check.
test.describe.configure({ timeout: 30_000 });

/** The browser state each `as` starts from. */
const STATES = { visitor: NO_STATE, member: stage.memberState, admin: stage.adminState };

/** What each fixture call made, by its fixture, method and arguments, so a state is made once a run. */
const made = new Map();

/**
 * What a row's state fixture made, made the first time it is asked for.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @param {{ fixture: string, method: string, args?: Record<string, unknown> }} state The state.
 * @returns {Promise<unknown>} What it made.
 */
async function stateOf(request, state) {
    const key = JSON.stringify([state.fixture, state.method, state.args ?? {}]);
    if (!made.has(key)) {
        made.set(key, await runFixture(request, state.fixture, state.method, state.args ?? {}));
    }
    return made.get(key);
}

/**
 * A row's path with each placeholder filled: `{state.twoPriceClass}` from what its state made,
 * `{data.person}` from testData.json, and `{signedIn.member.membership}` from who the setup project signed
 * in. A record is filled with its public id.
 *
 * @param {string} path The row's path.
 * @param {Record<string, unknown>} values Where the placeholders are read.
 * @returns {string} The path.
 */
function fill(path, values) {
    return path.replace(/\{([^}]+)\}/g, (whole, name) => {
        let value = values;
        for (const part of name.split('.')) {
            value = value?.[part];
        }
        if (value !== null && typeof value === 'object' && 'publicId' in value) {
            value = value.publicId;
        }
        expect(typeof value === 'string' || typeof value === 'number', `${whole} names something in what was made`).toBe(true);
        return encodeURIComponent(String(value));
    });
}

/**
 * Assert the face's shell as a phone draws it: the menu is a sheet behind the menu button, not along the top.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} face The face: public, portal, admin, or kit for the reference shell.
 */
async function expectPhoneShell(page, face) {
    const menu = page.getByTestId({ public: 'publicNavigation', portal: 'portalNavigation', admin: 'adminNavigation', kit: 'referenceNavigation' }[face]);
    await expect(menu, `the ${face} menu is in the page`).toHaveCount(1);
    await expect(menu, `the ${face} menu is not along the top`).toBeHidden();
    await expect(page.getByRole('link', { name: 'Show the menu' }), 'the menu button stands in the header').toBeVisible();
    if (face === 'portal' || face === 'admin') {
        await expect(page.getByTestId('accountMenu'), 'the account menu is in the header').toHaveCount(1);
    }
}

/**
 * Assert that the view's first table stacks its rows: a cell is a line of its row, and says its heading.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectStackedTable(page) {
    // The first cell of a row is its head, drawn without its heading; the cells after it say theirs.
    const cell = page.getByRole('main').locator('td[data-label]:not(:first-child)').filter({ visible: true }).first();
    await expect(cell, 'the table has a cell that names its heading').toBeVisible();
    expect(await cell.evaluate((element) => getComputedStyle(element).display), 'the cell is a line of its row').toBe('block');
    const label = await cell.getAttribute('data-label');
    expect(await cell.evaluate((element) => getComputedStyle(element, '::before').content), 'the line says its heading').toBe(`"${label}: "`);
}

/**
 * Open the modal the row names and assert it fills the screen, with Save and Cancel at the bottom where it
 * has them.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} control What the control that opens it says.
 */
async function expectFullScreenModal(page, control) {
    const size = page.viewportSize();
    await page.getByRole('main').getByRole('link', { name: control, exact: true })
        .or(page.getByRole('main').getByRole('button', { name: control, exact: true })).first().click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    const frame = await modal.boundingBox();
    expect(frame.width, 'the modal is the screen\'s width').toBeGreaterThanOrEqual(size.width - 20);
    expect(frame.height, 'the modal is the screen\'s height').toBeGreaterThanOrEqual(size.height - 20);
    for (const name of ['Save', 'Cancel']) {
        const held = modal.getByRole('button', { name, exact: true }).or(modal.getByRole('link', { name, exact: true })).filter({ visible: true });
        if (await held.count() > 0) {
            const box = await held.first().boundingBox();
            expect(box.y + box.height, `${name} is held at the bottom`).toBeGreaterThan(size.height - 100);
            expect(box.y + box.height, `${name} is on the screen`).toBeLessThanOrEqual(size.height);
        }
    }
    await checkAccessibility(page);
}

/**
 * Assert that the second of two parts stands under the first.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {[string, string]} parts The two parts' test ids, the upper first.
 */
async function expectStacked(page, [upper, lower]) {
    const first = await page.getByTestId(upper).boundingBox();
    const second = await page.getByTestId(lower).boundingBox();
    expect(second.y, `${lower} stands under ${upper}`).toBeGreaterThanOrEqual(first.y + first.height);
}

for (const as of Object.keys(STATES)) {
    const rows = VIEWS.filter((row) => row.as === as);
    if (rows.length === 0) {
        continue;
    }

    test.describe(`as ${as === 'visitor' ? 'a visitor' : `the ${as}`}`, () => {
        /** @type {import('@playwright/test').BrowserContext} */
        let context;
        const problems = [];

        test.beforeAll(async ({ browser, contextOptions, baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch }) => {
            context = await browser.newContext({
                ...contextOptions, baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch, storageState: STATES[as],
            });
            await watchContext(context, problems);
        });

        test.afterAll(async () => {
            await context?.close();
        });

        for (const row of rows) {
            test(`${row.face}: ${row.name}`, async ({ request }) => {
                test.fail(row.knownFault !== undefined, row.knownFault);
                const seen = problems.length;
                const values = { data: readTestData(), signedIn: readSignedIn() };
                if (row.state !== undefined) {
                    values.state = await stateOf(request, row.state);
                }
                const path = fill(row.path, values);
                let status = row.status ?? 200;
                const page = await context.newPage();
                try {
                    if (status !== 200 || row.reauthentication === true) {
                        expectErrorStatus(page, path, row.status ?? 403);
                    }
                    const response = await page.goto(path);
                    expect(response, `${path} answered`).not.toBeNull();
                    if (row.reauthentication === true && response.status() === 403) {
                        // No reauthentication stands in the browser yet, so the view is drawn behind the dialog.
                        status = 403;
                        await expect(page.getByTestId('confirmDialog')).toBeVisible();
                    }
                    const refusal = response.status() === status ? null : await page.getByTestId('refusal').first().getAttribute('data-code', { timeout: 1000 }).catch(() => null);
                    expect(response.status(), `${path} answered with the view${refusal === null ? '' : `, not the refusal ${refusal}`}`).toBe(status);
                    if (row.policy !== false) {
                        checkPolicyHeader(response, row.scriptHosts === undefined ? {} : { scriptHosts: row.scriptHosts });
                    }
                    await checkAccessibility(page);
                    await checkNoSidewaysScroll(page);
                    if (row.shell !== false) {
                        await expectPhoneShell(page, row.face);
                    }
                    if (row.table === true) {
                        await expectStackedTable(page);
                    }
                    if (row.stacks !== undefined) {
                        await expectStacked(page, row.stacks);
                    }
                    if (row.modal !== undefined) {
                        await expectFullScreenModal(page, row.modal);
                    }
                } finally {
                    await page.close();
                }
                expect(problems.slice(seen), 'A page logged an error, broke its content security policy or reached another host').toEqual([]);
            });
        }
    });
}

/**
 * A route's address as a pattern: each `{name}` one part of a path, each `{name?}` one part or none.
 *
 * @param {string} uri The route's address, as route:list gives it.
 * @returns {RegExp} The pattern.
 */
function routePattern(uri) {
    const path = uri === '/' ? '' : uri;
    const source = path.split('/').map((part) => {
        if (/^\{[^}]+\?\}$/.test(part)) {
            return '(?:/[^/]+)?';
        }
        if (/^\{[^}]+\}$/.test(part)) {
            return '/[^/]+';
        }
        return `/${part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}`;
    }).join('');
    return new RegExp(`^${source === '' ? '/' : source}$`);
}

/**
 * How general a route is: how many parts of its address are placeholders.
 *
 * @param {string} uri The route's address.
 * @returns {number} The count.
 */
function placeholders(uri) {
    return (uri.match(/\{/g) ?? []).length;
}

test('every GET route of the frontend is a view of the table or is listed with its reason', () => {
    expect(fs.existsSync(stage.routesFile), 'the front wrote the frontend\'s routes to the run\'s routes.json').toBe(true);
    const routes = JSON.parse(fs.readFileSync(stage.routesFile, 'utf8')).map((route) => route.uri.replace(/^\//, '') || '/');
    const listed = new Set([...Object.keys(NOT_VIEWS), ...Object.keys(WAITING_FOR_A_FIXTURE)]);
    const covered = new Set();
    for (const row of VIEWS) {
        const path = row.path.replace(/\{[^}]+\}/g, 'x').split('?')[0];
        const matching = routes.filter((uri) => routePattern(uri).test(path));
        const least = Math.min(...matching.map(placeholders));
        for (const uri of matching.filter((one) => placeholders(one) === least)) {
            covered.add(uri);
        }
    }
    const uncovered = routes.filter((uri) => !covered.has(uri) && !listed.has(uri));
    expect(uncovered, 'routes no row of views.js opens and notViews.js does not list').toEqual([]);
    const gone = [...listed].filter((uri) => !routes.includes(uri));
    expect(gone, 'routes notViews.js lists that the frontend no longer has').toEqual([]);
});
