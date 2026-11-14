// The settings screens (docs/design.md OPS-9, OPS-16, SEC-59, R133), driven as an admin does: the list,
// one setting, a value changed through the fresh proof, then put back, a setting put back to its default
// behind its confirm that shows the default, its history found in the audit trail by its key, a value
// kept a secret whose empty field keeps it, and a structured value replaced whole.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A whole-number setting a spec may change and put back: when a backup counts as stale. */
const SETTING = 'backupStaleAfterHours';

/** A structured setting a spec may replace and put back: the hosts a call out may reach on a private address. */
const STRUCTURED = 'outboundHttpPrivateHosts';

test.afterEach(async ({ request }) => {
    await runFixture(request, 'setting', 'set', { name: STRUCTURED, value: [] });
});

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

test('a setting shows its default beside its value and in the confirm, and its history is found by its key', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingNow').textContent()).includes('No, the declared default is used') === false;
    const declared = (await page.getByTestId('settingDefault').textContent()).trim();
    const changed = String(Number(before) + 2);
    await setThrough(page, admin, changed);

    await page.getByRole('button', { name: 'Put it back to its default' }).click();
    const confirm = page.getByRole('dialog', { name: `Put ${SETTING} back to its default?` });
    await expect(confirm.getByTestId('unsetValues')).toContainText(changed);
    await expect(confirm.getByTestId('unsetValues')).toContainText(declared);
    await confirm.getByRole('button', { name: 'Keep the value' }).click();
    await expect(confirm).toBeHidden();
    await page.getByRole('link', { name: 'Every change in the audit trail' }).click();

    await expect(page).toHaveURL(new RegExp(`/admin/audit\\?settingKey=${SETTING}$`));
    await expect(page.getByLabel('Setting key')).toHaveValue(SETTING);
    await expect(page.getByTestId('auditEntry').first()).toBeVisible();
    await openPage(page, `/admin/audit?settingKey=${SETTING}`);
    await page.goto(`/admin/settings/${SETTING}`);
    if (wasSet) {
        await setThrough(page, admin, before);
    } else {
        await page.getByRole('button', { name: 'Put it back to its default' }).click();
        await page.getByRole('dialog', { name: `Put ${SETTING} back to its default?` }).getByRole('button', { name: 'Put it back to its default' }).click();
        await giveFreshProof(page, admin);
        await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is back to its default.`);
    }
});

test('a value saved as a secret is never shown, its field left empty keeps it, and its default makes it plain', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingNow').textContent()).includes('No, the declared default is used') === false;
    const secretValue = String(Number(before) + 3);

    await page.getByLabel('New value').fill(secretValue);
    await page.getByRole('button', { name: 'Save it as a secret' }).click();
    await page.getByRole('dialog', { name: `Keep ${SETTING} a secret?` }).getByRole('button', { name: 'Save it as a secret' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is saved.`);
    await expect(page.getByTestId('settingNow')).toContainText('Yes, stored encrypted and never shown');
    // The number as a value of its own, not as digits of the time the setting was last changed.
    await expect(page.getByTestId('settingNow')).not.toContainText(new RegExp(`(^|[^0-9:])${secretValue}([^0-9:]|$)`));
    await expect(page.getByLabel('New value')).toHaveValue('');

    await page.getByRole('button', { name: 'Save the value' }).click();
    await expect(page.getByTestId('refusal')).toContainText('Nothing was changed: the secret keeps its value.');
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page.getByTestId('settingNow')).toContainText('Secret, set');

    await page.getByRole('button', { name: 'Put it back to its default' }).click();
    await page.getByRole('dialog', { name: `Put ${SETTING} back to its default?` }).getByRole('button', { name: 'Put it back to its default' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText(`The setting ${SETTING} is back to its default.`);
    await expect(page.getByTestId('settingNow')).not.toContainText('Yes, stored encrypted');
    if (wasSet) {
        await setThrough(page, admin, before);
    }
});

test('a structured setting is replaced whole through the fresh proof and read back as it was saved', async ({ page, request }) => {
    const host = `settings-${Date.now().toString(36)}.localhost`;
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${STRUCTURED}` });

    await page.getByLabel('The whole value').fill(JSON.stringify([host]));
    await page.getByRole('button', { name: 'Save the value' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText(`The setting ${STRUCTURED} is saved.`);
    await expect(page.getByTestId('settingNow')).toContainText(host);
    await page.goto(`/admin/settings/${STRUCTURED}`);
    await expect(page.getByLabel('The whole value')).toHaveValue(new RegExp(host.replace(/\./g, '\\.')));
    await expect(page.getByTestId('settingPatch')).toHaveCount(0);
});
