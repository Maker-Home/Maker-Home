// The notifications screens, driven as an admin does (docs/design.md NTF-1, MSG-2, D201): the catalogue,
// one notification's long version previewed without saving, its wording saved through the reauthentication and
// read back, and a test of a version asked for. Every page passes the shared
// checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the catalogue opens and a notification previews wording that is not saved', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    await openPage(page, new URL(page.url()).pathname);
    const body = page.getByRole('textbox', { name: 'Message' }).first();
    const saved = await body.inputValue();
    const unsaved = `${saved} A line that is only previewed.`;

    await body.fill(unsaved);
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByRole('button', { name: /^Preview the / }).first().click();

    await expect(page.getByTestId('preview')).toContainText('A line that is only previewed.');
    await expect(page.getByRole('textbox', { name: 'Message' }).first()).toHaveValue(unsaved);
    await page.reload();
    await expect(page.getByRole('textbox', { name: 'Message' }).first()).toHaveValue(saved);
});

test('wording saved through the reauthentication is read back, and put back as it was', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    const notificationPage = new URL(page.url()).pathname;
    const body = page.getByRole('textbox', { name: 'Message' }).first();
    const saved = await body.inputValue();
    const changed = `${saved} A line a spec saved ${Date.now().toString(36)}.`;

    await body.fill(changed);
    await page.getByTestId('recordHead').getByRole('button', { name: 'Save' }).click();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The notification was saved.');
    await openPage(page, notificationPage);
    await expect(body).toHaveValue(changed);

    await body.fill(saved);
    await page.getByTestId('recordHead').getByRole('button', { name: 'Save' }).click();
    await expect(page.getByTestId('confirmDialog').or(page.getByTestId('notice'))).toBeVisible();
    if (await page.getByTestId('confirmDialog').isVisible()) {
        await answerReauthentication(page, admin);
    }
    await expect(page.getByTestId('notice')).toHaveText('The notification was saved.');
    await page.goto(notificationPage);
    await expect(body).toHaveValue(saved);
});

test('a test asked for where no plugin sends it is refused in the API\'s words', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();

    // The stage has no message transport in use, so the API refuses the test; a sent test is not seeded.
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByRole('button', { name: /^Send a test of the / }).first().click();

    await expect(page.getByTestId('refusal')).toHaveAttribute('data-code', 'noWorkingChannel');
    await expect(page.getByTestId('notice')).toHaveCount(0);
});
