// Suspending a person and lifting it (docs/design.md W-13, W-14, SEC-59), on a desktop: each asks a
// fresh proof on the server's sign-in pages, given with the admin's second factor, and the kept form is
// sent once the browser is back and Finish is pressed. Read back from the page as it re-rendered.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a person is suspended through a fresh proof, and the suspension is lifted the same way', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Suspended');
    await runFixture(request, 'adminScreens', 'personNamed', { name });
    await openPage(page, '/admin/people');
    await page.getByLabel('Name or email').fill(name);
    await page.getByRole('button', { name: 'Find' }).click();
    await page.getByTestId('people').getByRole('link', { name }).click();
    const personPage = new URL(page.url()).pathname;

    const suspension = page.getByTestId('suspensionForm');
    await suspension.getByLabel('Why').fill('Left the door propped open.');
    await suspension.getByRole('button', { name: 'Suspend' }).click();
    await giveFreshProof(page, admin);

    await expect(page).toHaveURL(new RegExp(`${personPage}$`));
    await expect(page.getByTestId('done')).toContainText('The person is suspended.');
    await expect(page.getByTestId('suspendedBadge')).toBeVisible();
    await expect(page.getByTestId('suspended')).toHaveText('Yes');
    await openPage(page, personPage);

    await page.getByTestId('suspensionForm').getByRole('button', { name: 'Lift the suspension' }).click();
    await giveFreshProof(page, admin);

    await expect(page).toHaveURL(new RegExp(`${personPage}$`));
    await expect(page.getByTestId('suspendedBadge')).toHaveCount(0);
    await expect(page.getByTestId('suspended')).toHaveText('No');
});
