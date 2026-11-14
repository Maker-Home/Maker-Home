// The notifications screens, driven as an admin does (docs/design.md NTF-1, MSG-2): the catalogue, one
// notification's wording previewed without saving, wording saved through the fresh proof and read back,
// and a test asked for. Every page passes the shared
// checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin' };

test('the catalogue opens and a notification previews wording that is not saved', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    await openPage(page, new URL(page.url()).pathname);
    const body = page.getByRole('textbox', { name: 'Body' }).first();
    const saved = await body.inputValue();
    const unsaved = `${saved} A line that is only previewed.`;

    await body.fill(unsaved);
    await page.getByRole('button', { name: /^Preview the / }).first().click();

    await expect(page.getByTestId('preview')).toContainText('A line that is only previewed.');
    await expect(page.getByRole('textbox', { name: 'Body' }).first()).toHaveValue(unsaved);
    await page.reload();
    await expect(page.getByRole('textbox', { name: 'Body' }).first()).toHaveValue(saved);
});

test('wording saved through the fresh proof is read back, and put back as it was', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    const notificationPage = new URL(page.url()).pathname;
    const body = page.getByRole('textbox', { name: 'Body' }).first();
    const saved = await body.inputValue();
    const changed = `${saved} A line a spec saved ${Date.now().toString(36)}.`;

    await body.fill(changed);
    await page.getByRole('button', { name: 'Save the wording' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('notice')).toHaveText('The notification was saved.');
    await openPage(page, notificationPage);
    await expect(body).toHaveValue(changed);

    await body.fill(saved);
    await page.getByRole('button', { name: 'Save the wording' }).click();
    await expect(page.getByTestId('giveProof').or(page.getByTestId('notice'))).toBeVisible();
    if (await page.getByTestId('giveProof').isVisible()) {
        await giveFreshProof(page, admin);
    }
    await expect(page.getByTestId('notice')).toHaveText('The notification was saved.');
    await page.goto(notificationPage);
    await expect(body).toHaveValue(saved);
});

test('a test asked for is answered as sent or as the API\'s refusal, never both', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();

    await page.getByRole('button', { name: /^Send a test by / }).first().click();

    const answer = page.getByTestId('notice').or(page.getByTestId('refusal'));
    await expect(answer).toHaveCount(1);
});
