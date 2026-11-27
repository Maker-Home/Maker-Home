// The admin screens for clients, driven as an admin does (docs/design.md API-14, API-17, D185):
// registering a client in a modal over the list, which closes for the reauthentication, with its secret shown
// once on a whole page; changing its return addresses in a modal over its page; removing it from an "are
// you sure" box; a refused address drawn again in the modal; this site's own client, whose page and
// remove box say what removing it stops; the list and the form to register an app saying that an app acts
// as each person who signs in through it, at 360 pixels; and with script off, each form a page of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, signInAsAdmin } from '../adminSession.js';

test('a client is registered in a modal with its secret shown once, changed in a modal, and removed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/clients' });
    const name = `Sample app ${Date.now()}`;
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/clients');
    await page.getByTestId('newClient').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Name').fill(name);
    await modal.getByLabel('Redirect URIs').fill('https://app.example.org/signedIn');
    await modal.getByRole('button', { name: 'Register the app' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);

    const secret = await page.getByLabel('App secret (client secret)').inputValue();
    expect(secret.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'Go to the app' }).click();
    expect(await page.content()).not.toContain(secret);

    await page.getByTestId('changeClient').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Redirect URIs').fill('https://app.example.org/signedIn\nhttps://app.example.org/reauthenticated');
    await modal.getByRole('button', { name: 'Save the app' }).click();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The app was saved.');
    await expect(page.getByTestId('clientAddresses')).toContainText('https://app.example.org/reauthenticated');

    await page.getByTestId('removeClient').locator('summary').click();
    await modal.getByRole('button', { name: 'Remove' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The app was removed.');
    await expect(page.getByTestId('clients')).not.toContainText(name);
});

test('an address the API refuses is drawn again in the modal in its words', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/clients' });
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/clients');
    await page.getByTestId('newClient').click();
    await modal.getByLabel('Name').fill(`Sample app ${Date.now()}`);
    await modal.getByLabel('Redirect URIs').fill('http://app.example.org/signedIn');
    // The API checks the input before it asks for a reauthentication, so a refused address asks for none.
    await modal.getByRole('button', { name: 'Register the app' }).click();

    await expect(modal.getByTestId('refusal')).toBeVisible();
    await expect(modal.getByLabel('Redirect URIs')).toHaveClass(/is-invalid/);
    await expect(modal.getByLabel('Redirect URIs')).toHaveValue('http://app.example.org/signedIn');
    await expect(page).toHaveURL(/\/admin\/clients$/);
    await checkAccessibility(page);
});

test('the list and the form to register an app say that an app acts as the person, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/clients' });
    const modal = page.getByTestId('modalDialog');
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, '/admin/clients');
    await expect(page.getByText('Frontends of this system. An app registered here acts as each person who signs in through it.')).toBeVisible();
    await page.getByTestId('newClient').click();
    const note = modal.getByTestId('appActsAsPerson');
    await expect(note.getByRole('heading', { name: 'An app acts as the person' })).toBeVisible();
    await expect(note).toContainText('Register only a frontend of this system. Signing in to another service, such as a wiki, is not available.');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(NARROWEST);
    await checkAccessibility(page);
});

test('this site\'s own client says on its page and in its remove box that removing it stops signing in here', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/clients' });
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/clients');
    const own = page.getByTestId('clients').getByRole('link', { name: 'Reference frontend', exact: true });
    for (let pages = 0; pages < 20 && (await own.count()) === 0; pages += 1) {
        await page.getByTestId('nextPage').click();
        await expect(page.getByTestId('clients')).toBeVisible();
    }
    await own.first().click();

    await expect(page.getByTestId('ownClient')).toBeVisible();
    await page.getByTestId('removeClient').locator('summary').click();
    await expect(modal.getByTestId('ownClientWarning')).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await page.getByTestId('changeClient').click();
    await expect(modal.getByTestId('ownClientAddresses')).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await page.reload();
    await expect(page.getByTestId('ownClient')).toBeVisible();
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('Register a client opens the form as a page of its own', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: '/admin/clients' });

        await page.goto('/admin/clients');
        await page.getByTestId('newClient').click();
        await expect(page).toHaveURL(/\/admin\/clients\/new$/);
        await expect(page.getByRole('button', { name: 'Register the app' })).toBeVisible();
        await expect(page.getByRole('link', { name: 'Cancel' })).toHaveAttribute('href', /\/admin\/clients$/);
    });
});
