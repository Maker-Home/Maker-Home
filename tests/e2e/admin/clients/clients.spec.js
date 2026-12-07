// The admin screens for clients, driven as an admin does (docs/design.md API-14, API-17, D185): this
// site's own client, whose page and remove box say what removing it stops; and with script off, Register a
// client is a page of its own.

import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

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
    await expect(page.getByTestId('ownClientAddresses')).toBeVisible();
    await page.getByTestId('more').click();
    await page.getByTestId('removeClient').click();
    await expect(modal.getByTestId('ownClientWarning')).toBeVisible();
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
