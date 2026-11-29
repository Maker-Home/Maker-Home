// The portal's profile, on a phone (docs/design.md POR-9, D186, W-87, D317): a page that is its form,
// under the record head with Back, Save and Discard; a member keeps their own contact details, a child sees
// their guardians with how to reach each, and a guardian changes a child's phone number from the guardian's
// own sign-in, on the child's page, which is the child's form. Save redraws the form in place: a mark set on
// the window before it survives, so the page was not loaded again. With script off Save sends the form as a page.

import { signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member changes their own phone number on the page and Save redraws it in place', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
    const phone = `+1555${String(Date.now()).slice(-7)}`;

    await openPortalPage(page, '/portal/profile');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notice').filter({ hasText: 'Your details were saved.' })).toBeVisible();
    await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('a refused change is drawn again on the page with the server\'s words', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');

    await openPortalPage(page, '/portal/profile');
    const tooLong = '5'.repeat(41);
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(tooLong);
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('detailsForm').getByTestId('refusal')).toBeVisible();
    await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(tooLong);
    await expect(page).toHaveURL(/\/portal\/profile$/);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('Save sends the form as a page', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/profile');
        const phone = `+1555${String(Date.now()).slice(-7)}`;

        await openPortalPage(page, '/portal/profile');
        await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
        await page.getByTestId('recordHead').getByTestId('save').click();

        await expect(page).toHaveURL(/\/portal\/profile$/);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Your details were saved.');
        await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
    });
});

test('a child sees their guardian with how to reach them', async ({ page, request }) => {
    const made = await runFixture(request, 'portalGroundScreens', 'guardianAndChild', { password: PASSWORD });
    await signIn(page, { address: made.childAddress }, '/portal/profile');

    await openPortalPage(page, '/portal/profile');

    const guardians = page.getByTestId('guardians');
    await expect(guardians).toBeVisible();
    await expect(guardians.locator('a[href^="mailto:"]')).toHaveCount(1);
});

test('a guardian changes their child\'s phone number', async ({ page, request }) => {
    const made = await runFixture(request, 'portalGroundScreens', 'guardianAndChild', { password: PASSWORD });
    await signIn(page, { address: made.guardianAddress }, '/portal/profile');
    const phone = `+1555${String(Date.now()).slice(-7)}`;

    await openPortalPage(page, '/portal/profile');
    await page.getByTestId('children').getByRole('link').first().click();
    await expect(page).toHaveURL(new RegExp(`/portal/profile/children/${made.child.publicId}$`));
    await openPortalPage(page, `/portal/profile/children/${made.child.publicId}`);
    await page.getByTestId('childDetailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Their details were saved.');
    await expect(page.getByTestId('childDetailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
});
