// A discount code on the join page (docs/design.md PAY-17, R622), at 360 pixels wide. The joiningScreens
// fixture makes a plan the public can buy, and the sample set holds the code for an amount, which takes
// five dollars off any line. A visitor starts joining, signs the agreement, types the sample code and
// presses Apply: the total drops to what the server priced, the line shows its discount, and the Pay
// button's amount follows, with no page load. Remove takes it off, and the total rises again. A code
// that cannot be used is drawn under the field in the server's words, with what was typed kept.

import { checkAccessibility } from '../helpers/accessibility.js';
import { runFixture } from '../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

/** The sample set's code for an amount, which any line takes. */
const SAMPLE_CODE = 'TOOLDAY5';

/**
 * A date of birth this many years ago, as a date field takes it.
 *
 * @param {number} years How many years ago.
 * @returns {string} The day.
 */
function yearsAgo(years) {
    const day = new Date();
    day.setUTCFullYear(day.getUTCFullYear() - years);
    return day.toISOString().slice(0, 10);
}

test('a visitor joins with the sample code, sees the total drop, removes it and sees it rise', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const email = `code.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`;
    await page.setViewportSize({ width: NARROWEST, height: 800 });

    await openPage(page, '/join');
    await page.getByRole('link', { name: `Choose ${made.planName}` }).click();
    await page.getByLabel('Your full name').fill('Sample Visitor');
    await page.getByLabel('Email', { exact: true }).fill(email);
    await page.getByLabel('Confirm email', { exact: true }).fill(email);
    await page.getByLabel('Date of birth').fill(yearsAgo(34));
    await page.getByTestId('joinContinue').click();
    await page.getByLabel('Your name, as you sign it').fill('Sample Visitor');
    await page.getByTestId('agreementSignButton').click();
    await expect(page.getByTestId('joinPayButton')).toBeVisible();
    const purchasePage = page.url();
    const fullTotal = (await page.getByTestId('joinTotal').textContent()).trim();
    await expect(page.getByTestId('joinPayButton')).toHaveText(`Pay ${fullTotal}`);

    await page.getByLabel('Discount code').fill('NOT-A-SAMPLE-CODE');
    await page.getByRole('button', { name: 'Apply' }).click();
    await expect(page.getByTestId('discountCodeRefused')).toBeVisible();
    await expect(page.getByLabel('Discount code')).toHaveValue('NOT-A-SAMPLE-CODE');
    expect(page.url()).toBe(purchasePage);

    await page.getByLabel('Discount code').fill(SAMPLE_CODE);
    await page.getByRole('button', { name: 'Apply' }).click();
    await expect(page.getByTestId('discountCodeApplied')).toHaveText('Discount code applied');
    await expect(page.getByTestId('priceAdjustment').first()).toContainText('-$5.00');
    await expect(page.getByTestId('joinTotal')).not.toHaveText(fullTotal);
    const discounted = (await page.getByTestId('joinTotal').textContent()).trim();
    await expect(page.getByTestId('joinPayButton')).toHaveText(`Pay ${discounted}`);
    await expect(page.getByTestId('notices')).toContainText('The discount code was applied.');
    expect(page.url()).toBe(purchasePage);
    expect(await page.content()).not.toContain(SAMPLE_CODE);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await page.getByRole('button', { name: 'Remove' }).click();
    await expect(page.getByLabel('Discount code')).toHaveValue('');
    await expect(page.getByTestId('joinTotal')).toHaveText(fullTotal);
    await expect(page.getByTestId('joinPayButton')).toHaveText(`Pay ${fullTotal}`);
    await expect(page.getByTestId('priceAdjustment')).toHaveCount(0);
    expect(page.url()).toBe(purchasePage);
});
