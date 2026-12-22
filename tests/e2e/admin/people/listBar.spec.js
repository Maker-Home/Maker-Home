// The bar over the list of people (docs/design.md ADM-1), at 360 pixels, with script and without: the four
// filters shown from the start are drawn, not set, and a built-in view opens in two presses and names
// itself on the Views button. On the invoices, a range of days set to Last 30 days sends the preset alone
// by Apply, in place, and its pill reads it.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('the filters shown from the start are drawn, and a built-in view opens in two presses', async ({ page }) => {
            await openPage(page, '/admin/people');
            const bar = page.getByTestId('listBar');
            for (const label of ['Status', 'Plan', 'Suspended', 'Can sign in']) {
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

test('a range of days set to Last 30 days is sent alone by Apply, in place, and its pill reads it', async ({ page }) => {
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
