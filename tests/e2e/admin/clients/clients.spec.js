// The admin screens for clients, driven as an admin does (docs/design.md API-14, API-17, D185):
// registering a client through a fresh proof with its secret shown once, changing its return addresses,
// and removing it; and this site's own client, whose page and remove dialog say what removing it stops.

import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, openAdminPage, signInAsAdmin } from '../adminSession.js';

test('a client is registered with its secret shown once, changed, and removed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { path: '/admin/clients' });
    const name = `Sample app ${Date.now()}`;

    await openAdminPage(page, '/admin/clients/new');
    await page.getByLabel('Name').fill(name);
    await page.getByLabel('Return addresses').fill('https://app.example.org/signedIn');
    await page.getByRole('button', { name: 'Register the client' }).click();
    await giveFreshProof(page, admin);

    const secret = await page.getByLabel('Client secret').inputValue();
    expect(secret.length).toBeGreaterThan(20);
    await page.getByRole('link', { name: 'Go to the client' }).click();
    expect(await page.content()).not.toContain(secret);

    await page.getByLabel('Return addresses').fill('https://app.example.org/signedIn\nhttps://app.example.org/proofGiven');
    await page.getByRole('button', { name: 'Save the client' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The client was changed.');
    await expect(page.getByLabel('Return addresses')).toHaveValue('https://app.example.org/signedIn\nhttps://app.example.org/proofGiven');

    await page.getByRole('button', { name: 'Remove the client' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Remove' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText('The client was removed.');
    await expect(page.getByTestId('clients')).not.toContainText(name);
});

test('an address the API refuses is shown on the form in its words', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/clients' });

    await openAdminPage(page, '/admin/clients/new');
    await page.getByLabel('Name').fill(`Sample app ${Date.now()}`);
    await page.getByLabel('Return addresses').fill('http://app.example.org/signedIn');
    // The API checks the input before it asks for a fresh proof, so a refused address asks for none.
    await page.getByRole('button', { name: 'Register the client' }).click();

    await expect(page.getByTestId('refusal')).toBeVisible();
    await expect(page.getByLabel('Return addresses')).toHaveClass(/is-invalid/);
});

test('this site\'s own client says on its page and in its remove dialog that removing it stops signing in here', async ({ page, request }) => {
    await signInAsAdmin(page, request, { path: '/admin/clients' });

    await openAdminPage(page, '/admin/clients');
    const own = page.getByTestId('clients').getByRole('link', { name: 'Reference frontend', exact: true });
    for (let pages = 0; pages < 20 && (await own.count()) === 0; pages += 1) {
        await page.getByTestId('nextPage').click();
        await expect(page.getByTestId('clients')).toBeVisible();
    }
    await own.first().click();

    await expect(page.getByTestId('ownClient')).toBeVisible();
    await page.getByRole('button', { name: 'Remove the client' }).click();
    await expect(page.getByRole('dialog').getByTestId('ownClientWarning')).toBeVisible();
    await page.getByRole('dialog').getByRole('button', { name: 'Keep it' }).click();
    await page.reload();
    await expect(page.getByTestId('ownClient')).toBeVisible();
});
