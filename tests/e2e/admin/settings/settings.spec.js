// The settings screens (docs/design.md OPS-9, OPS-16, SEC-59, R133), driven as an admin does: a value the
// API refuses is marked on its field in the API's words; saving a value hidden asks first, and going back
// keeps it visible; a whole number is offered no hidden value; the list's search keeps what matches as it is
// typed; and a list of text is edited as rows.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A whole-number setting a spec may change and put back: when a backup counts as stale. */
const SETTING = 'backupStaleAfterHours';

/** A text setting a spec may save as a hidden value and reset: the address for reports of a security problem. */
const TEXT = 'securityContact';

/** That setting's name as its pages show it. */
const TEXT_NAME = 'Security contact';

/** A structured setting a spec may replace and put back: the hosts a call out may reach on a private address. */
const STRUCTURED = 'outboundHttpPrivateHosts';

test.afterEach(async ({ request }) => {
    await runFixture(request, 'setting', 'set', { name: STRUCTURED, value: [] });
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

test('the list\'s search keeps the settings whose name or key matches as it is typed', async ({ page, request }) => {
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/settings' });

    await page.getByLabel('Search the settings').fill('security contact');

    await expect(page.locator(`tr[data-key="${TEXT}"]`)).toBeVisible();
    await expect(page.locator(`tr[data-key="${SETTING}"]`)).toBeHidden();
    await page.getByLabel('Search the settings').fill('nothing matches this');
    await expect(page.getByText('No setting matches.')).toBeVisible();
});

test('a list of text is edited as rows and saved as the same list', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/settings/${STRUCTURED}` });

    await page.getByRole('button', { name: '+ Add value' }).click();
    await page.getByTestId('settingItemValue').last().fill('hooks.example.org');
    await page.getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await page.goto(`/admin/settings/${STRUCTURED}`);
    await expect(page.getByTestId('settingNow')).toContainText('hooks.example.org');
});
