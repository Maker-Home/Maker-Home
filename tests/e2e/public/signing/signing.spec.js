// The pages that sign a document on a person's own phone (docs/design.md AGR-6, SEC-32), for a person not
// signed in, with script off: a code or a link whose secret does not work lands on the page that says it
// no longer works, whose address holds no secret; and a request's page opened with nothing kept for it
// leads there too and draws no button.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ javaScriptEnabled: false });

test('a code that does not work says so and leaves no secret in the address', async ({ page }) => {
    await page.goto('/sign?request=aaaaaaaaaaaaaaaaaaaaaa&secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    await expect(page).toHaveURL(/\/sign\/notWorking$/);
    await expect(page.getByRole('heading', { name: 'This no longer works' })).toBeVisible();
    await expect(page.getByTestId('signingNotWorking')).toHaveText('Ask your instructor for a new code.');
    await openPage(page, '/sign/notWorking');
});

test('a link that does not work leads to the same page', async ({ page }) => {
    await page.goto('/sign/open?secret=aSecretThatWasNeverIssuedOrHasRunOut0123456789');

    await expect(page).toHaveURL(/\/sign\/notWorking$/);
});

test('a request\'s page opened with nothing kept for it leads to the same page and draws no button', async ({ page }) => {
    await page.goto('/sign/aaaaaaaaaaaaaaaaaaaaaa');

    await expect(page).toHaveURL(/\/sign\/notWorking$/);
    await expect(page.getByRole('button', { name: 'Sign' })).toHaveCount(0);
});
