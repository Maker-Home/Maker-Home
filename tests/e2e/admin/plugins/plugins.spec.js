// The plugins screens, driven as an admin does (docs/design.md ADM-4, INT-2, INT-6, INT-11): the list
// of installed plugins, one plugin's id, manifest and settings with no secret drawn back or offered
// to the browser's password store, its settings saved through the reauthentication with a secret cleared by
// its tick, and its self-test run from the actions that lead its page. Every page passes the shared checks (axe, 360 pixels
// wide, the policy) under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

/** What the plugin whose settings a spec changes and puts back is used for: the installation's import. */
const IMPORT_SOURCE = 'Import';

test('the plugins are listed and one opens with its manifest and its settings', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/plugins');
    const rows = page.getByTestId('plugin');
    await expect(rows.first()).toBeVisible();
    await rows.first().getByRole('link').click();

    await expect(page.getByTestId('manifest')).toBeVisible();
    await openPage(page, new URL(page.url()).pathname);
    await expect(page.getByTestId('pluginId')).toBeVisible();
    for (const secret of await page.locator('input[type="password"]').all()) {
        await expect(secret).toHaveValue('');
        await expect(secret).toHaveAttribute('autocomplete', 'new-password');
    }
});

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

test('a plugin\'s settings are saved through the reauthentication, and a secret is cleared by its own tick', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/plugins');
    await page.getByTestId('plugin').filter({ hasText: IMPORT_SOURCE }).first().getByRole('link').click();
    const pluginPage = new URL(page.url()).pathname;
    const accountId = page.getByLabel('Account id', { exact: true });
    const before = await accountId.inputValue();
    const account = String(Date.now() % 1_000_000_000);

    await accountId.fill(account);
    await page.getByLabel('Api key', { exact: true }).fill(`a spec secret ${account}`);
    await page.getByTestId('save').click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The settings were saved.');
    await openPage(page, pluginPage);
    await expect(accountId).toHaveValue(account);
    await expect(page.getByLabel('Api key', { exact: true })).toHaveValue('');
    await expect(page.locator('[data-testid="pluginSetting"][data-key="apiKey"]')).toContainText('Saved. It is never shown again.');

    await page.getByLabel('Remove the saved value').check();
    await accountId.fill(before);
    await page.getByTestId('save').click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The settings were saved.');
    await page.goto(pluginPage);
    await expect(page.locator('[data-testid="pluginSetting"][data-key="apiKey"]')).toContainText('Not set yet. Once saved, it is never shown again.');
    await expect(accountId).toHaveValue(before);
});
