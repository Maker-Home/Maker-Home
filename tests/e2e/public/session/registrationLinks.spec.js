// The two pages a registration's confirmation leads to (docs/design.md EVT-4, EVT-7, SEC-32), on a
// registration that a nonmember made, which the nonmemberRegisterScreens fixture makes with the two links
// its confirmation carries. The link that manages it lands on an address with no secret, shows that one
// registration and cancels it behind a box that says first what is refunded. The button that confirms the
// address opens a page that names nobody, and its press says the address is confirmed and how to sign in.
// Each page passes the accessibility check and fits 360 pixels.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/**
 * A registration a nonmember made, with the paths of its confirmation's two links.
 *
 * @param {import('@playwright/test').APIRequestContext} request The fixture's request context.
 * @returns {Promise<{ registrationId: string, manage: string, confirm: string }>} What was made.
 */
async function makeRegistration(request) {
    return runFixture(request, 'nonmemberRegisterScreens', 'confirmationLinks');
}

test('the link that manages a registration shows it and cancels it', async ({ page, request }) => {
    const made = await makeRegistration(request);

    await page.goto(made.manage);
    await expect(page).toHaveURL(new RegExp(`/registrations/${made.registrationId}$`));
    await openPage(page, `/registrations/${made.registrationId}`);
    await expect(page.getByTestId('manageState')).toHaveText('You are registered.');
    await expect(page.getByTestId('manageNameLater')).toBeVisible();
    await expect(page.getByTestId('manageRegistration')).not.toContainText('Sample');

    await page.getByTestId('manageCancel').locator('summary', { hasText: 'Cancel my registration' }).click();
    const box = page.getByTestId('modalDialog');
    await expect(box.getByTestId('manageGivenBack')).toBeVisible();
    await box.getByRole('button', { name: 'Cancel my registration' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice').or(page.getByTestId('done'))).toContainText('Registration canceled');
    await expect(page.getByTestId('manageState')).toHaveText('This registration is canceled.');
});

test('the button that confirms the address names nobody, and its press says how to sign in', async ({ page, request }) => {
    const made = await makeRegistration(request);

    await page.goto(made.confirm);
    await expect(page).toHaveURL(new RegExp(`/registrations/${made.registrationId}/address-confirmation$`));
    await openPage(page, `/registrations/${made.registrationId}/address-confirmation`);
    await expect(page.getByTestId('confirmAddress')).not.toContainText('Sample');

    await page.getByTestId('confirmAddressButton').click();

    await expect(page.getByTestId('confirmAddressGave')).toContainText('You can now sign in with a link sent to this address.');
    await expect(page.getByTestId('confirmAddressSignIn')).toBeVisible();
});
