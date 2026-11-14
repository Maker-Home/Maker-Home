// The admin home (docs/design.md QUE-1), on a desktop: the queues given to a role the admin holds, each
// with its count, and the menu, which offers what the API says the admin may do.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('the home lists the admin\'s queues with a count, and a young person without a guardian is counted', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin');
    const before = Number(await page.getByTestId('queue-guardianMissing').getByTestId('count').innerText().then((text) => text.replace(/\D/g, '')));

    await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name: ownWord('Young') });
    await openPage(page, '/admin');

    await expect(page.getByTestId('queue-guardianMissing').getByTestId('count')).toContainText(String(before + 1));
    const menu = page.getByTestId('adminNavigation');
    await expect(menu.getByRole('link', { name: 'People' })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Plans' })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Memberships' })).toBeVisible();
});
