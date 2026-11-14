// The portal's profile, on a phone (docs/design.md POR-9, D186, W-87): a member keeps their own contact
// details, a child sees their guardians with how to reach each, and a guardian changes a child's phone
// number from the guardian's own sign-in.

import { signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('a member changes their own phone number and the page shows it again', async ({ page, request }) => {
    await signInAsPortalMember(page, request, '/portal/profile');
    const phone = `+1555${String(Date.now()).slice(-7)}`;

    await openPortalPage(page, '/portal/profile');
    await page.getByTestId('detailsForm').getByLabel('Phone', { exact: true }).fill(phone);
    await page.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('done')).toHaveText('Your details were saved.');
    await page.reload();
    await expect(page.getByTestId('detailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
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
    await page.getByRole('button', { name: 'Save the details' }).click();

    await expect(page.getByTestId('done')).toHaveText('Their details were saved.');
    await page.reload();
    await expect(page.getByTestId('childDetailsForm').getByLabel('Phone', { exact: true })).toHaveValue(phone);
});
