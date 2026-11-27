// The portal's profile, on a phone (docs/design.md POR-9, D186, W-87): a page to read, whose Edit opens
// the form in a modal over it; a member keeps their own contact details, a child sees their guardians
// with how to reach each, and a guardian changes a child's phone number from the guardian's own sign-in.
// Saving from the modal closes it into the cards redrawn in place: a mark set on the window before it
// survives, so the page was not loaded again. With script off the same form is a page of its own.

import { signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member changes their own phone number in the modal and the page shows it', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
    const phone = `+1555${String(Date.now()).slice(-7)}`;

    await openPortalPage(page, '/portal/profile');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByRole('link', { name: 'Edit your details' }).click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/portal\/profile$/);
    await modal.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await modal.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'Your details were saved.' })).toBeVisible();
    await expect(page.getByTestId('modalDialog')).not.toBeVisible();
    await expect(page.getByTestId('detailsPhone')).toHaveText(phone);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('a refused change is drawn again in the modal with the server\'s words', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');

    await openPortalPage(page, '/portal/profile');
    await page.getByRole('link', { name: 'Edit your details' }).click();
    const modal = page.getByTestId('modalDialog');
    const tooLong = '5'.repeat(41);
    await modal.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(tooLong);
    await modal.getByRole('button', { name: 'Save the details' }).click();

    await expect(modal.getByTestId('refusal')).toBeVisible();
    await expect(modal.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(tooLong);
    await expect(page).toHaveURL(/\/portal\/profile$/);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the form is a page of its own', async ({ page, request }) => {
        await signInAsPortalMember(page, request, '/portal/profile');
        const phone = `+1555${String(Date.now()).slice(-7)}`;

        await openPortalPage(page, '/portal/profile');
        await page.getByRole('link', { name: 'Edit your details' }).click();
        await expect(page).toHaveURL(/\/portal\/profile\/edit$/);
        await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
        await page.getByRole('button', { name: 'Save the details' }).click();

        await expect(page).toHaveURL(/\/portal\/profile$/);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Your details were saved.');
        await expect(page.getByTestId('detailsPhone')).toHaveText(phone);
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
    await page.getByRole('link', { name: 'Edit their details' }).click();
    const modal = page.getByTestId('modalDialog');
    await modal.getByTestId('childDetailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await modal.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Their details were saved.');
    await expect(page.getByTestId('detailsPhone')).toHaveText(phone);
});
