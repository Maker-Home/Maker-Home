// The providers screens, driven as an admin does (docs/design.md ADM-4, INT-2, INT-6, INT-11): the list
// of installed providers, one provider's id, manifest and settings with no secret drawn back or offered
// to the browser's password store, and its self-test run from its page. Every page passes the shared
// checks (axe, 360 pixels wide, the policy) under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the providers are listed and one opens with its manifest and its settings', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/providers');
    const rows = page.getByTestId('provider');
    await expect(rows.first()).toBeVisible();
    await rows.first().getByRole('link').click();

    await expect(page.getByTestId('manifest')).toBeVisible();
    await openPage(page, new URL(page.url()).pathname);
    await expect(page.getByTestId('providerId')).toBeVisible();
    for (const secret of await page.locator('input[type="password"]').all()) {
        await expect(secret).toHaveValue('');
        await expect(secret).toHaveAttribute('autocomplete', 'new-password');
    }
});

test('a provider\'s self-test says what it found', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/providers');
    await page.getByTestId('provider').first().getByRole('link').click();

    await page.getByRole('button', { name: 'Run its self-test' }).click();

    await expect(page.getByTestId('notice').or(page.getByTestId('refusal'))).toBeVisible();
    await expect(page.getByTestId('notice').or(page.getByTestId('refusal'))).toContainText('The test');
});

test('the list filters by capability as the operation takes it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/providers');

    await page.getByLabel('Capability').selectOption('backupDestination');
    await page.getByRole('button', { name: 'Show' }).click();

    await expect(page).toHaveURL(/capability=backupDestination/);
    for (const row of await page.getByTestId('provider').all()) {
        await expect(row).toContainText('Backup destination');
    }
});
