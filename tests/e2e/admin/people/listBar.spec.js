// The bar over the list of people (docs/design.md ADM-1), at 360 pixels, with script and without: the four
// filters shown from the start are drawn, not set, and a built-in view opens in two presses and names
// itself on the Views button. On the invoices, a range of days set to Last 30 days sends the preset alone
// by Apply, in place, and its pill reads it. An admin adds Registered for program and applies a program,
// then adds Did not complete program, which stands alone, for the same program, and the bar names both.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('the filters shown from the start are drawn, and a built-in view opens in two presses', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);

            await openPage(page, '/admin/people');
            const bar = page.getByTestId('listBar');
            for (const label of ['Standing', 'Plan', 'Suspended', 'Can sign in']) {
                await expect(bar.locator('summary.mh-pill', { hasText: label }).first()).toBeVisible();
            }
            await checkNoSidewaysScroll(page);

            await bar.getByTestId('views').locator('summary').click();
            await bar.getByTestId('views').getByRole('link', { name: 'Lapsed' }).click();
            await expect(page).toHaveURL(/\/admin\/people\?status=lapsed&view=built-in-lapsed$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText('View: Lapsed');
            await expect(page.getByTestId('pill-status').locator('summary')).toHaveText('Status: Lapsed');
            await checkNoSidewaysScroll(page);
            await checkAccessibility(page);
        });
    });
}

test('a range of days set to Last 30 days is sent alone by Apply, in place, and its pill reads it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/invoices');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    const pill = page.getByTestId('pill-raisedFrom');

    await pill.locator('summary').click();
    await expect(pill.getByLabel('From')).toBeVisible();
    // Last opens at 30 Days.
    await pill.getByLabel('Last', { exact: true }).check();
    await expect(pill.getByLabel('From')).toBeHidden();
    await expect(pill.getByTestId('rangeDays')).toHaveText(/^[A-Z][a-z]{2} \d{1,2}(, \d{4})? – [A-Z][a-z]{2} \d{1,2}$/);
    await expect(pill.locator('summary')).toContainText('Created: Last 30 days');
    await expect(page).not.toHaveURL(/raisedPreset=/);
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(/\/admin\/invoices\?raisedPreset=last30Days$/);
    await expect(page.getByTestId('pill-raisedFrom').locator('summary')).toHaveText('Created: Last 30 days');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('an admin filters by who registered for a program, then by who did not complete it, and the bar names both', async ({ page, request }) => {
    const word = ownWord('Bound');
    await runFixture(request, 'adminProgramDocumentsScreens', 'program', { word });
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/people');
    const bar = page.getByTestId('listBar');
    const add = bar.getByTestId('addFilter');

    await add.locator('summary').click();
    await add.getByRole('button', { name: 'Registered for program', exact: true }).click();
    await bar.locator('details[data-field="registeredForProgramId"]').getByLabel(new RegExp(word)).check();
    await bar.getByTestId('apply').click();
    await expect(page).toHaveURL(/\/admin\/people\?registeredForProgramId=[A-Za-z0-9]+$/);

    await page.getByTestId('addFilter').locator('summary').click();
    await page.getByTestId('addFilter').getByRole('button', { name: 'Did not complete program', exact: true }).click();
    await page.locator('details[data-field="notCompletedProgramId"]').getByLabel(new RegExp(word)).check();
    await page.getByTestId('apply').click();

    await expect(page).toHaveURL(/\/admin\/people\?registeredForProgramId=[A-Za-z0-9]+&notCompletedProgramId=[A-Za-z0-9]+$/);
    await expect(page.getByTestId('pill-registeredForProgramId').locator('summary')).toHaveText(new RegExp(`^Registered for program: .*${word}`));
    await expect(page.getByTestId('pill-notCompletedProgramId').locator('summary')).toHaveText(new RegExp(`^Did not complete program: .*${word}`));
});
