// The admin screens of broadcasts (docs/design.md MSG-4, MSG-5), driven as an admin does, so that nothing is
// sent anywhere: a draft made on New broadcast's page, whose Create goes on to its page, which is its form;
// its Preview in More, drawn after the form in place; and the window that sends it, opened from More, opened to read how many each channel
// reaches, from the server's counts, with When and its presses, and closed with Cancel. The spec never
// presses Send now, Schedule or a test, so no message leaves the stage, nor any site it is run on.
//
// The specs share one database, so the draft is named with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin', path: '/admin/broadcasts' };

test('a draft is previewed and its send window says how many it reaches and closes with nothing sent', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = `Open house ${ownWord('bl')}`;
    const modal = page.getByTestId('modalDialog');
    const sends = [];
    page.on('request', (sent) => {
        if (sent.method() !== 'GET' && /\/admin\/broadcasts\/[^/]+\/(send|tests)$/.test(new URL(sent.url()).pathname)) {
            sends.push(sent.url());
        }
    });

    await page.getByRole('link', { name: 'New broadcast' }).click();
    const form = page.getByTestId('broadcastForm');
    await expect(form).toBeVisible();
    await form.getByLabel('Name', { exact: true }).fill(name);
    await form.getByLabel('Email', { exact: true }).check();
    await form.getByLabel('Subject').fill('Come see the shop');
    await form.getByLabel('Body', { exact: true }).fill('Doors open at six.');
    await checkAccessibility(page);
    await page.getByTestId('save').click();
    await expect(page.getByRole('heading', { level: 1, name })).toBeVisible();
    await expect(page.getByTestId('status')).toHaveText('Draft');
    await expect(page.getByTestId('broadcastForm').getByLabel('Name', { exact: true })).toHaveValue(name);

    await page.getByTestId('more').click();
    await page.getByTestId('previewBroadcast').click();
    await expect(page.getByTestId('preview')).toContainText('Come see the shop');
    await expect(page.getByTestId('previewGoesTo')).toHaveText(/^Goes to \d+ now$/);

    await page.getByTestId('more').click();
    await page.getByTestId('sendBroadcast').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByTestId('reach')).toHaveText(/^(This broadcast goes to (nobody|\d[\d,]* (person|people)) by email\.|How many people this broadcast goes to could not be counted\.)$/);
    await expect(modal.getByTestId('reachAgain')).toHaveText('Who it goes to is worked out again when the send starts.');
    await expect(modal.getByLabel('Now', { exact: true })).toBeChecked();
    await expect(modal.getByRole('button', { name: 'Send now' })).toBeVisible();
    await expect(modal.getByRole('button', { name: 'Schedule' })).toBeHidden();
    await modal.getByLabel('At a set time').check();
    await expect(modal.getByLabel('Date and time')).toBeVisible();
    await expect(modal.getByRole('button', { name: 'Schedule' })).toBeVisible();
    await expect(modal.getByRole('button', { name: 'Send now' })).toBeHidden();
    await checkAccessibility(page);
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();

    await expect(page.getByTestId('status')).toHaveText('Draft');
    expect(sends).toEqual([]);
});
