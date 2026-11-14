// The providers screens, driven as an admin does (docs/design.md ADM-4, INT-2, INT-6, INT-11): the list
// of installed providers, one provider's id, manifest and settings with no secret drawn back or offered
// to the browser's password store, its settings saved through the fresh proof with a secret cleared by
// its tick, and its self-test run from its page. Every page passes the shared checks (axe, 360 pixels
// wide, the policy) under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

/** The capability of the provider whose settings a spec changes and puts back: the installation's import source. */
const IMPORT_SOURCE = 'Import source';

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

    // The test is run whatever it finds, so the answer is the API's result, passed or not, and never a
    // refusal of the call, which reads otherwise.
    const answer = page.getByTestId('notice').or(page.getByTestId('refusal'));
    await expect(answer).toHaveCount(1);
    await expect(answer).toHaveText(/^\s*The test (passed|did not pass)\./);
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

test('a provider\'s settings are saved through the fresh proof, and a secret is cleared by its own tick', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/providers');
    await page.getByTestId('provider').filter({ hasText: IMPORT_SOURCE }).first().getByRole('link').click();
    const providerPage = new URL(page.url()).pathname;
    const accountId = page.getByLabel('accountId', { exact: true });
    const before = await accountId.inputValue();
    const account = String(Date.now() % 1_000_000_000);

    await accountId.fill(account);
    await page.getByLabel('apiKey', { exact: true }).fill(`a spec secret ${account}`);
    await page.getByRole('button', { name: 'Save the settings' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The settings were saved.');
    await openPage(page, providerPage);
    await expect(accountId).toHaveValue(account);
    await expect(page.getByLabel('apiKey', { exact: true })).toHaveValue('');
    await expect(page.locator('[data-testid="providerSetting"][data-key="apiKey"]')).toContainText('A secret, set.');

    await page.getByLabel('Clear this secret: its value is removed').check();
    await accountId.fill(before);
    await page.getByRole('button', { name: 'Save the settings' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The settings were saved.');
    await page.goto(providerPage);
    await expect(page.locator('[data-testid="providerSetting"][data-key="apiKey"]')).toContainText('A secret, not set yet.');
    await expect(accountId).toHaveValue(before);
});
