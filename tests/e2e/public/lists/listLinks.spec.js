// The pages a mailing list's emails lead to (docs/design.md MSG-5, SEC-32), for a person not signed in: a
// link whose secret does not work, or has run out, lands on the page that says so, which leaves an
// address with no secret and offers to sign in; and the link's pages, opened with no link, say to open
// the link from the email again and draw no button.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test('a confirming link that does not work says so and leaves no secret in the address', async ({ page }) => {
    const answer = await page.goto('/lists/confirm?secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    expect(answer?.status()).toBe(200);
    await expect(page).toHaveURL(/\/lists\/notWorking$/);
    await expect(page.getByTestId('listLinkNotWorking')).toBeVisible();
    await expect(page.getByTestId('listLinkNotWorking').getByRole('link', { name: 'Sign in' })).toBeVisible();
    await openPage(page, '/lists/notWorking');
});

test('a managing link that does not work leads to the same page', async ({ page }) => {
    await page.goto('/lists/manage?secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    await expect(page).toHaveURL(/\/lists\/notWorking$/);
});

test('a link\'s page opened without its link says to open the link again', async ({ page }) => {
    await openPage(page, '/lists/confirmations/aaaaaaaaaaaaaaaaaaaaaa');
    await expect(page.getByTestId('listConfirmOpenAgain')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Confirm my sign-up' })).toHaveCount(0);

    await openPage(page, '/lists/addresses/aaaaaaaaaaaaaaaaaaaaaa');
    await expect(page.getByTestId('addressListsOpenAgain')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Leave every list' })).toHaveCount(0);
});
