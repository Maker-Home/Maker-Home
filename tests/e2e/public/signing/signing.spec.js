// The pages that sign a document on a person's own phone (docs/design.md AGR-6, SEC-32), for a person not
// signed in, with script off: a code or a link whose secret does not work is answered at its own address
// with the page that says it no longer works; and a request's page opened with nothing kept for it says
// the same and draws no button.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ javaScriptEnabled: false });

test('a code that does not work says so at its own address', async ({ page }) => {
    await page.goto('/sign?request=aaaaaaaaaaaaaaaaaaaaaa&secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    await expect(page).toHaveURL(/\/sign\?request=/);
    await expect(page.getByRole('heading', { name: 'This no longer works' })).toBeVisible();
    await expect(page.getByTestId('signingNotWorking')).toHaveText('Ask your instructor for a new code.');
    await openPage(page, '/sign/open');
});

test('a link that does not work draws the same page', async ({ page }) => {
    await page.goto('/sign/open?secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    await expect(page.getByTestId('signingNotWorking')).toBeVisible();
});

test('a request\'s page opened with nothing kept for it draws the same page and no button', async ({ page }) => {
    await page.goto('/sign/aaaaaaaaaaaaaaaaaaaaaa');

    await expect(page).toHaveURL(/\/sign\/aaaaaaaaaaaaaaaaaaaaaa$/);
    await expect(page.getByTestId('signingNotWorking')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Sign' })).toHaveCount(0);
});
