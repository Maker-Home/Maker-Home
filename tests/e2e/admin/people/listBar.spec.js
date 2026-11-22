// The bar over the list of people and stepping from a person's page (docs/design.md ADM-1), at 360
// pixels: the filters fold under Filters and open from it, showing the four shown from the start, not
// set; a built-in view opens in two presses and names itself on the Views button; a standing and an
// order picked send nothing until the bar's one Apply, which sends both, with script in one request
// with no redirect, a pick changing the pill's look with its words; a built-in view keeps its name after
// a change and Apply; and a person opened
// from a searched list steps forward and back with the place in the list, Previous drawn disabled at the
// start, and returns by Back, first in the group, to the list as it stood; a person opened another way
// has Back alone, to the list with nothing set, and no other way back on the page. The page never scrolls sideways and passes the accessibility check. The same with script off,
// since every field is in the bar's form and every view and step is a link the server drew. On the
// invoices, a range of days set to Last 30 days sends the preset alone by Apply, in place, and its pill
// reads it. An admin adds Registered for course and applies a course, then adds Did not complete course,
// which stands alone, for the same course, and the bar names both.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/**
 * Make three people whose names share a word of the spec's own, so a search for it lists exactly them.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @returns {Promise<string>} The word.
 */
async function threePeople(request) {
    const word = ownWord('Stepped');
    for (const name of [`${word} Ada`, `${word} Bo`, `${word} Cy`]) {
        await runFixture(request, 'adminScreens', 'personNamed', { name });
    }
    return word;
}

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('the filters fold under Filters, and a built-in view opens in two presses', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);

            await openPage(page, '/admin/people');
            const bar = page.getByTestId('listBar');
            await expect(bar.getByTestId('pill-standing')).toBeHidden();
            await bar.getByRole('link', { name: 'Filters' }).click();
            for (const label of ['Standing', 'Plan', 'Suspended', 'Can sign in']) {
                await expect(bar.locator('summary.mh-pill', { hasText: label }).first()).toBeVisible();
            }
            await checkNoSidewaysScroll(page);

            await bar.getByTestId('views').locator('summary').click();
            await bar.getByTestId('views').getByRole('link', { name: 'Lapsed' }).click();
            await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&view=built-in-lapsed$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Lapsed');
            await expect(page.getByTestId('pill-standing').locator('summary')).toHaveText('Standing: Lapsed');
            await checkNoSidewaysScroll(page);
            await checkAccessibility(page);
        });

        test('a standing and an order picked are sent together by the one Apply', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const mended = [];
            page.on('response', (response) => {
                if (response.status() === 303 && new URL(response.url()).pathname === '/admin/people') {
                    mended.push(response.url());
                }
            });

            await openPage(page, '/admin/people');
            const bar = page.getByTestId('listBar');
            await bar.getByRole('link', { name: 'Filters' }).click();
            const standing = bar.getByTestId('pill-standing');
            await standing.locator('summary').click();
            await standing.getByLabel('Lapsed').check();
            if (javaScriptEnabled) {
                await expect(standing.locator('summary')).toHaveText('Standing: Lapsed');
                await expect(standing.locator('summary')).toHaveClass(/mh-pill--set/);
                await standing.locator('summary').click();
                await standing.getByLabel('Any').check();
                await expect(standing.locator('summary')).toHaveText('Standing');
                await expect(standing.locator('summary')).not.toHaveClass(/mh-pill--set/);
                await standing.locator('summary').click();
                await standing.getByLabel('Lapsed').check();
            } else {
                await standing.locator('summary').click();
            }
            await expect(page).toHaveURL(/\/admin\/people$/);
            const sort = bar.getByTestId('sort');
            await sort.locator('summary').click();
            await sort.getByLabel('Name, A to Z').check();
            await expect(page).toHaveURL(/\/admin\/people$/);
            await bar.getByTestId('apply').click();

            await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&sort=name$/);
            if (javaScriptEnabled) {
                expect(mended, 'With script an Apply sends only what is set, so no redirect mends it.').toEqual([]);
            }
            await expect(page.getByTestId('pill-standing').locator('summary')).toHaveText('Standing: Lapsed');
            await expect(page.getByTestId('sort').locator('summary')).toHaveText('Sort: Name, A to Z');
            await checkNoSidewaysScroll(page);
            await checkAccessibility(page);
        });

        test('a built-in view keeps its name after a change and Apply', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);

            await openPage(page, '/admin/people');
            await page.getByTestId('views').locator('summary').click();
            await page.getByTestId('views').getByRole('link', { name: 'Lapsed' }).click();
            const bar = page.getByTestId('listBar');
            await bar.getByRole('link', { name: 'Filters' }).click();
            await bar.getByTestId('sort').locator('summary').click();
            await bar.getByTestId('sort').getByLabel('Name, A to Z').check();
            await bar.getByTestId('apply').click();

            await expect(page).toHaveURL(/standing=lapsed&sort=name&view=built-in-lapsed$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Lapsed');
        });

        test('a person opened from the list steps forward and back and returns to the list', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const word = await threePeople(request);

            await openPage(page, `/admin/people?search=${word}&sort=name`);
            const list = new URL(page.url());
            await page.getByTestId('people').getByRole('link', { name: `${word} Ada` }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Ada`);
            const stepping = page.getByTestId('stepping');
            await expect(stepping.getByTestId('place')).toHaveText('1 of 3');
            await expect(stepping.locator('.btn').first()).toHaveText('Back');
            await expect(stepping.getByTestId('previous')).toHaveAttribute('aria-disabled', 'true');
            await expect(page.locator('.mh-page-header__back')).toHaveCount(0);
            await checkNoSidewaysScroll(page);

            await stepping.getByRole('link', { name: /^Next/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Bo`);
            await expect(page.getByTestId('stepping').getByTestId('place')).toHaveText('2 of 3');
            await page.getByTestId('stepping').getByRole('link', { name: /^Previous/ }).click();
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(`${word} Ada`);
            await checkAccessibility(page);

            const person = new URL(page.url()).pathname;
            await page.getByTestId('stepping').getByRole('link', { name: 'Back' }).click();
            expect(new URL(page.url()).search).toBe(list.search);
            await expect(page.getByTestId('people').getByRole('link')).toHaveCount(3);

            await openPage(page, person);
            await expect(page.getByTestId('stepping').getByRole('link')).toHaveCount(1);
            await expect(page.getByTestId('stepping').getByTestId('previous')).toHaveCount(0);
            await expect(page.locator('.mh-page-header__back')).toHaveCount(0);
            await checkNoSidewaysScroll(page);
            await page.getByTestId('stepping').getByRole('link', { name: 'Back' }).click();
            expect(new URL(page.url()).search).toBe('');
        });
    });
}

test('a view and Back redraw the list and Export in place, so Export never keeps another entry\'s filters', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/people');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const exported = page.getByTestId('exportForm').locator('input[name="parameters[standing]"]');
    await expect(exported).toHaveCount(0);

    await page.getByTestId('views').locator('summary').click();
    await page.getByTestId('views').getByRole('link', { name: 'Lapsed' }).click();
    await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&view=built-in-lapsed$/);
    await expect(exported).toHaveValue('lapsed');

    await page.goBack();
    await expect(page).toHaveURL(/\/admin\/people$/);
    await expect(exported).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('a range of days set to Last 30 days is sent alone by Apply, in place, and its pill reads it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/invoices');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const pill = page.getByTestId('pill-raisedFrom');

    await pill.locator('summary').click();
    await expect(pill.getByLabel('From')).toBeVisible();
    await pill.getByLabel('Last 30 days').check();
    await expect(pill.getByLabel('From')).toBeHidden();
    await expect(pill.getByTestId('rangeDays')).toHaveText(/^[A-Z][a-z]{2} \d{1,2}(, \d{4})? – [A-Z][a-z]{2} \d{1,2}$/);
    await expect(pill.locator('summary')).toContainText('Created: Last 30 days');
    await expect(page).not.toHaveURL(/raisedPreset=/);
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(/\/admin\/invoices\?raisedPreset=last30Days$/);
    await expect(page.getByTestId('pill-raisedFrom').locator('summary')).toHaveText('Created: Last 30 days');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('an admin filters by who registered for a course, then by who did not complete it, and the bar names both', async ({ page, request }) => {
    const word = ownWord('Bound');
    await runFixture(request, 'adminCourseDocumentsScreens', 'course', { word });
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/people');
    const bar = page.getByTestId('listBar');
    const add = bar.getByTestId('addFilter');

    await add.locator('summary').click();
    await add.getByRole('button', { name: 'Registered for course', exact: true }).click();
    await bar.locator('details[data-field="registeredForCourseId"]').getByLabel(new RegExp(word)).check();
    await bar.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/people\?registeredForCourseId=[A-Za-z0-9]+$/);

    await page.getByTestId('addFilter').locator('summary').click();
    await page.getByTestId('addFilter').getByRole('button', { name: 'Did not complete course', exact: true }).click();
    await page.locator('details[data-field="notCompletedCourseId"]').getByLabel(new RegExp(word)).check();
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(/\/admin\/people\?registeredForCourseId=[A-Za-z0-9]+&notCompletedCourseId=[A-Za-z0-9]+$/);
    await expect(page.getByTestId('pill-registeredForCourseId').locator('summary')).toHaveText(new RegExp(`^Registered for course: .*${word}`));
    await expect(page.getByTestId('pill-notCompletedCourseId').locator('summary')).toHaveText(new RegExp(`^Did not complete course: .*${word}`));
});
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/people');
    const bar = page.getByTestId('listBar');
    const add = bar.getByTestId('addFilter');

    await add.locator('summary').click();
    await expect(add.getByTestId('more-courseCompleted')).toBeDisabled();
    await expect(add.getByTestId('more-courseCompleted')).toHaveAttribute('title', 'Choose a course first.');
    await add.getByRole('button', { name: 'People of a course' }).click();
    const course = bar.locator('details[data-field="course"]');
    await course.getByLabel(new RegExp(word)).check();
    await bar.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/people\?course=[A-Za-z0-9]+$/);

    await page.getByTestId('addFilter').locator('summary').click();
    await page.getByTestId('addFilter').getByRole('button', { name: 'Completed it' }).click();
    await page.locator('details[data-field="courseCompleted"]').getByLabel('No').check();
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(/\/admin\/people\?course=[A-Za-z0-9]+&courseCompleted=no$/);
    await expect(page.getByTestId('pill-course').locator('summary')).toHaveText(new RegExp(`^People of a course: .*${word}`));
    await expect(page.getByTestId('pill-courseCompleted').locator('summary')).toHaveText('Completed it: No');
});
