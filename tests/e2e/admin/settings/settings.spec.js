// The settings screens (docs/design.md OPS-9, OPS-16, SEC-59, R133), driven as an admin does: the list,
// one setting, a value changed through the reauthentication, then put back, a setting put back to its default
// behind its confirm that shows the default, its history found in the audit trail by its key, a value
// kept hidden whose empty field keeps it, and a structured value replaced whole.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A whole-number setting a spec may change and put back: when a backup counts as stale. */
const SETTING = 'backupStaleAfterHours';

/** That setting's name as its pages show it. */
const NAME = 'Backup stale after hours';

/** A text setting a spec may save as a hidden value and reset: the address for reports of a security problem. */
const TEXT = 'securityContact';

/** That setting's name as its pages show it. */
const TEXT_NAME = 'Security contact';

/** A structured setting a spec may replace and put back: the hosts a call out may reach on a private address. */
const STRUCTURED = 'outboundHttpPrivateHosts';

test.afterEach(async ({ request }) => {
    await runFixture(request, 'setting', 'set', { name: STRUCTURED, value: [] });
});

/**
 * Set the setting through its page, giving the reauthentication, and wait for the page to say so.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives the reauthentication.
 * @param {string} value The value typed.
 */
async function setThrough(page, admin, value) {
    await page.getByLabel('New value').fill(value);
    await page.getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${SETTING} is saved.`);
}

test('the settings list the organization and every setting, and open one', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/settings' });

    await openPage(page, '/admin/settings');
    await expect(page.getByTestId('organization')).toBeVisible();
    await expect(page.getByRole('link', { name: 'Settings', exact: true })).toBeVisible();
    const row = page.locator(`[data-testid="setting"][data-key="${SETTING}"]`);
    await row.getByRole('link', { name: NAME }).click();

    await expect(page.getByRole('heading', { name: NAME, level: 1 })).toBeVisible();
    await openPage(page, `/admin/settings/${SETTING}`);
});

test('a value is changed through the reauthentication, shown changed, and put back', async ({ page, request }) => {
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
    await page.getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('refusal')).toBeVisible();
    await expect(page.getByLabel('New value')).toHaveValue('-5');
    await page.goto(`/admin/settings/${SETTING}`);
    await expect(page.getByTestId('settingNow')).toContainText(before);
});

test('a setting is put back to its default behind its confirm and through the reauthentication', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingInUse').textContent()).includes('Changed from the default');
    await setThrough(page, admin, String(Number(before) + 1));

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('unsetConfirm').locator('summary').click();
    const confirm = page.getByRole('dialog', { name: `Reset ${NAME} to its default?` });
    await expect(confirm).toContainText('The current value is removed and the setting uses its default.');
    await confirm.getByRole('button', { name: 'Reset to default' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${SETTING} is back to its default.`);
    await expect(page.getByTestId('settingInUse')).toHaveText('No, the default is used');
    await expect(page.getByTestId('unsetConfirm')).toHaveCount(0);
    if (wasSet) {
        await setThrough(page, admin, before);
    }
});

test('saving a value hidden asks first, and going back keeps it visible', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${TEXT}` });

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('secretConfirm').locator('summary').click();
    const confirm = page.getByRole('dialog', { name: `Make ${TEXT_NAME} a secret?` });
    await expect(confirm).toContainText('never shown again');
    await expect(confirm).toContainText('You can\'t undo this.');
    await expect(confirm.getByLabel('Value')).toBeVisible();
    await confirm.getByRole('link', { name: 'Go back' }).click();

    await expect(confirm).toBeHidden();
    await expect(page.getByTestId('settingNow')).not.toContainText('Secret, set');
});

test('a whole number is offered no hidden value', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });

    await expect(page.getByTestId('settingSet')).toBeVisible();
    await expect(page.getByTestId('secretConfirm')).toHaveCount(0);
});

test('a setting shows its default beside its value and in the confirm, and its history is found by its key', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${SETTING}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingInUse').textContent()).includes('Changed from the default');
    const declared = (await page.getByTestId('settingDefault').textContent()).trim();
    const changed = String(Number(before) + 2);
    await setThrough(page, admin, changed);

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('unsetConfirm').locator('summary').click();
    const confirm = page.getByRole('dialog', { name: `Reset ${NAME} to its default?` });
    await expect(confirm.getByTestId('unsetValues')).toContainText(changed);
    await expect(confirm.getByTestId('unsetValues')).toContainText(declared);
    await confirm.getByRole('link', { name: 'Cancel' }).click();
    await expect(confirm).toBeHidden();
    await page.getByTestId('settingHistory').click();

    await expect(page).toHaveURL(new RegExp(`/admin/audit\\?settingKey=${SETTING}$`));
    await expect(page.getByLabel('Setting key')).toHaveValue(SETTING);
    await expect(page.getByTestId('auditEntry').first()).toBeVisible();
    await openPage(page, `/admin/audit?settingKey=${SETTING}`);
    await page.goto(`/admin/settings/${SETTING}`);
    if (wasSet) {
        await setThrough(page, admin, before);
    } else {
        await page.getByTestId('more').locator(':scope > summary').click();
        await page.getByTestId('unsetConfirm').locator('summary').click();
        await page.getByRole('dialog', { name: `Reset ${NAME} to its default?` }).getByRole('button', { name: 'Reset to default' }).click();
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${SETTING} is back to its default.`);
    }
});

test('a value saved hidden is never shown, its field left empty keeps it, and resetting it shows it again', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${TEXT}` });
    const before = await page.getByLabel('New value').inputValue();
    const wasSet = (await page.getByTestId('settingInUse').textContent()).includes('Changed from the default');
    const hiddenValue = `hidden-${Date.now().toString(36)}@example.org`;

    await page.getByLabel('New value').fill(hiddenValue);
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('secretConfirm').locator('summary').click();
    await page.getByRole('dialog', { name: `Make ${TEXT_NAME} a secret?` }).getByRole('button', { name: 'Make secret' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${TEXT} is saved.`);
    await expect(page.getByTestId('settingNow')).toContainText('Secret, set');
    await expect(page.locator('body')).not.toContainText(hiddenValue);
    await expect(page.getByLabel('New value')).toHaveValue('');

    await page.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByTestId('refusal')).toContainText('Nothing was changed. The secret is the same as before.');
    await expect(page.getByTestId('confirmDialog')).toHaveCount(0);
    await expect(page.getByTestId('settingNow')).toContainText('Secret, set');

    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByTestId('unsetConfirm').locator('summary').click();
    await page.getByRole('dialog', { name: `Reset ${TEXT_NAME} to its default?` }).getByRole('button', { name: 'Reset to default' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${TEXT} is back to its default.`);
    await expect(page.getByTestId('settingNow')).not.toContainText('Secret, set');
    if (wasSet) {
        await page.getByLabel('New value').fill(before);
        await page.getByRole('button', { name: 'Save' }).click();
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${TEXT} is saved.`);
    }
});

test('a structured setting is replaced whole through the reauthentication and read back as it was saved', async ({ page, request }) => {
    const host = `settings-${Date.now().toString(36)}.localhost`;
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${STRUCTURED}` });

    await page.getByLabel('The whole value').fill(JSON.stringify([host]));
    await page.getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`The setting ${STRUCTURED} is saved.`);
    await expect(page.getByTestId('settingNow')).toContainText(host);
    await page.goto(`/admin/settings/${STRUCTURED}`);
    await expect(page.getByLabel('The whole value')).toHaveValue(new RegExp(host.replace(/\./g, '\\.')));
    await expect(page.getByTestId('settingPatch')).toHaveCount(0);
});
