// The plugins screens, driven as an admin does (docs/design.md ADM-4, INT-2, INT-6, INT-11): a plugin's
// self-test says what it found, and the list filters by status with plain choices that are links. Every
// page passes the shared checks (axe, 360 pixels wide, the policy) under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('a plugin\'s self-test says what it found', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/plugins');
    await page.getByTestId('plugin').first().getByRole('link').click();

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByRole('button', { name: 'Test the connection' }).click();

    // The test is run whatever it finds, so the answer is the API's result, passed or not, and never a
    // refusal of the call, which reads otherwise.
    const answer = page.getByTestId('notice').or(page.getByTestId('refusal'));
    await expect(answer).toHaveCount(1);
    await expect(answer).toHaveText(/^\s*The test (passed|did not pass)\./);
});

test('the list filters by status with plain choices that are links', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/plugins');

    await page.getByRole('navigation', { name: 'Show plugins by status' }).getByRole('link', { name: 'Off', exact: true }).click();

    await expect(page).toHaveURL(/state=off/);
    await expect(page.getByRole('link', { name: 'Off', exact: true })).toHaveAttribute('aria-current', 'true');
    for (const row of await page.getByTestId('plugin').all()) {
        await expect(row).toContainText(/Off|Not used|No dev mode/);
    }
});
