// The admin home's cards (docs/design.md QUE-1, OPS-4, OPS-12, OPS-36, INT-15, SEC-28, MIG-3), on a
// desktop and at 360 pixels wide: what is waiting for the admin, and what needs a look, each card fed
// by one operation and drawn for an admin the API says may read it. A small role's shorter home is held
// by the frontend's own feature tests, since no fixture makes an admin of one small role.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The cards an admin who may read every part is shown, by test id, in the page's order. */
const CARDS = ['findPerson', 'serverAndBackups', 'pluginFaults', 'failedJobs', 'overLimits', 'quietKeys', 'lastImport', 'membershipsByStanding'];

test('an admin who may read every part sees what waits for them and each card, each with its title', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin');

    const waiting = page.getByTestId('waitingForYou');
    await expect(waiting.getByRole('heading', { name: 'Waiting for you' })).toBeVisible();
    await expect(waiting.getByTestId('queue-guardianMissing').getByTestId('count')).toBeVisible();
    for (const card of CARDS) {
        await expect(page.getByTestId('dashboard').getByTestId(card)).toBeVisible();
    }
    await expect(page.getByTestId('serverAndBackups').getByTestId('serverHealth')).toContainText('The server answers');
});

test('a person is found from the home by the people list', async ({ page, request }) => {
    const name = ownWord('Found');
    await runFixture(request, 'adminScreens', 'personNamed', { name });
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin');

    const find = page.getByTestId('findPerson');
    await find.getByLabel('Name or email address').fill(name);
    await find.getByRole('button', { name: 'Find' }).click();

    await expect(page).toHaveURL(/\/admin\/people\?search=/);
    await expect(page.getByTestId('people').getByRole('link', { name })).toBeVisible();
});

test('the memberships card leads to the list of memberships in grace', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin');

    await page.getByTestId('membershipsByStanding').getByRole('link', { name: 'In grace' }).click();

    await expect(page).toHaveURL(/\/admin\/memberships\?standing=grace$/);
});
