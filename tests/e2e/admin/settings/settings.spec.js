// The settings screens (docs/design.md OPS-9, OPS-16, SEC-59), driven as an admin does: the list, one
// setting, a value changed through the fresh proof, then put back, a setting put back to its default
// behind its confirm, and the confirm before a value is kept a secret.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A whole-number setting a spec may change and put back: when a backup counts as stale. */
const SETTING = 'backupStaleAfterHours';

/**
 * Set the setting through its page, giving the fresh proof, and wait for the page to say so.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives the proof.
 * @param {string} value The value typed.
 */
async function setThrough(page, admin, value) {
    await page.getByLabel('New value').fill(value);
    await page.getByRole('button', { name: 'Save the value' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is saved.`);
}

test('the settings list the organization and every setting, and open one', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/settings' });

    await openPage(page, '/admin/settings');
    await expect(page.getByTestId('organization')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Settings', exact: true })).toBeVisible();
    const row = page.locator(`[data-testid="setting"][data-key="${SETTING}"]`);
    await row.getByRole('link', { name: SETTING }).click();

    await expect(page.getByRole('heading', { name: `Setting ${SETTING}` })).toBeVisible();
    await openPage(page, `/admin/settings/${SETTING}`);
});

test('a value is changed through the fresh proof, shown changed, and put back', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const changed = String(Number(before) + 1);

    await setThrough(page, admin, changed);
    await expect(page.getByTestId('settingNow')).toContainText(changed);
    await page.goto(`/admin/settings/${SETTING}`);
    await expect(page.getByLabel('New value')).toHaveValue(changed);

    await setThrough(page, admin, before);
    await expect(page.getByLabel('New value')).toHaveValue(before);
});

test('a value the API refuses is marked on its field in the API\'s words', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();

    await page.getByLabel('New value').fill('-5');
    await page.getByRole('button', { name: 'Save the value' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('refusal')).toBeVisible();
    await expect(page.getByLabel('New value')).toHaveValue('-5');
    await page.goto(`/admin/settings/${SETTING}`);
    await expect(page.getByTestId('settingNow')).toContainText(before);
});

test('a setting is put back to its default behind its confirm and through the fresh proof', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingNow').textContent()).includes('No, the declared default is used') === false;
    await setThrough(page, admin, String(Number(before) + 1));

    await page.getByRole('button', { name: 'Put it back to its default' }).click();
    const confirm = page.getByRole('dialog', { name: `Put ${SETTING} back to its default?` });
    await expect(confirm).toContainText('reads the default its part declares');
    await confirm.getByRole('button', { name: 'Put it back to its default' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is back to its default.`);
    await expect(page.getByTestId('settingNow')).toContainText('No, the declared default is used');
    await expect(page.getByRole('button', { name: 'Put it back to its default' })).toHaveCount(0);
    if (wasSet) {
        await setThrough(page, admin, before);
    }
});

test('keeping a value a secret asks first, and going back keeps it plain', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });

    await page.getByRole('button', { name: 'Save it as a secret' }).click();
    const confirm = page.getByRole('dialog', { name: `Keep ${SETTING} a secret?` });
    await expect(confirm).toContainText('never shown again');
    await expect(confirm).toContainText('Only putting the setting back to its default makes it plain again.');
    await confirm.getByRole('button', { name: 'Go back' }).click();

    await expect(confirm).toBeHidden();
    await expect(page.getByTestId('settingNow')).not.toContainText('Yes, stored encrypted');
});
