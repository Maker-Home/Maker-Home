// The portal's installable, offline shell, on a phone (docs/design.md POR-1, POR-2, POR-3): the member's
// menu opens as a sheet by its button and holds the bar's entries, the account menu under the person's
// name holds their profile, their sign-in and security and signing out, and a member with no role sees no
// switch to the admin pages; the manifest and the worker are valid and the portal installs; with the
// network cut the shell opens with the stored name and standing and a banner; the worker's store holds no
// answer to a signed-in request; signing out clears the stored name and keeps the mark of the offer to
// install (POR-23); and each shell page passes the checks every page owes at 360 pixels.

import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { KEPT, openAccountMenu, openPortalMenu, openPortalPage, signInAsPortalMember, waitForTheWorker } from './portalPages.js';

test('the menu opens as a sheet on a phone, and the account menu holds the person\'s own pages and signing out', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    await expect(page.getByTestId('portalNavigation')).toBeHidden();
    const menu = await openPortalMenu(page);
    await expect(menu.getByRole('link', { name: 'Home' })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: 'Security', exact: true })).toHaveCount(0);
    await expect(page.getByTestId('areaSwitch')).toHaveCount(0);
    await expect(page.getByTestId('areaSwitchInMenu')).toHaveCount(0);
    await expect(page.getByRole('link', { name: 'Admin' })).toHaveCount(0);

    const account = await openAccountMenu(page);
    await expect(account.getByRole('link', { name: 'Profile' })).toBeVisible();
    await expect(account.getByRole('button', { name: 'Sign out' })).toBeVisible();
    await account.getByRole('link', { name: 'Sign-in and security' }).click();
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/portal/security/signIn`));
    await expect(page.getByTestId('securityTabs').getByRole('link', { name: 'How you sign in' })).toHaveAttribute('aria-current', 'page');
});

test('the portal installs: its manifest names it and its icons, and its worker governs /portal', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');

    const manifestAddress = await page.locator('link[rel="manifest"]').getAttribute('href');
    const manifest = await (await page.request.get(manifestAddress)).json();
    expect(manifest).toMatchObject({ start_url: '/portal', scope: '/portal', display: 'standalone' });
    expect(manifest.name.length).toBeGreaterThan(0);
    for (const icon of manifest.icons) {
        const answer = await page.request.get(icon.src);
        expect(answer.status(), `${icon.src} is served`).toBe(200);
        expect(answer.headers()['content-type']).toBe(icon.type);
    }
    expect(manifest.icons.map((icon) => icon.sizes)).toEqual(expect.arrayContaining(['192x192', '512x512']));
    expect(manifest.shortcuts).toEqual([expect.objectContaining({ name: 'Badge', url: '/portal/badge' })]);

    const scope = await waitForTheWorker(page);
    expect(scope).toBe(`${stage.frontendUrl}/portal`);
});

test('with the network cut the portal opens with the stored name and standing and a banner', async ({ page, context, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');
    await waitForTheWorker(page);
    const name = await page.getByTestId('standing').getAttribute('data-name');
    expect(name).not.toBe('');
    await expect(page.getByTestId('standingWords')).toHaveText('Your membership is in good standing.');

    await context.setOffline(true);
    await page.goto('/portal');

    await expect(page.getByTestId('offlineBanner')).toBeVisible();
    const shell = page.getByTestId('offlineShell');
    await expect(shell.locator('[data-field="name"]')).toHaveText(name);
    await expect(shell.locator('[data-field="standing"]')).toHaveText('Your membership is in good standing.');
    await expect(shell.locator('[data-field="checked"]')).toHaveText(/just now|minute/);
    await expect(page.getByRole('link', { name: 'Profile' })).toHaveCount(0);
    await context.setOffline(false);
});

test('the worker keeps the two generic pages and their files and no answer to a signed-in request', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');
    await waitForTheWorker(page);
    await openPortalPage(page, '/portal/profile');
    const email = (await page.getByTestId('detailsEmail').innerText()).match(/\S+@\S+/)?.[0];
    expect(email, 'the profile shows the member\'s email').toBeDefined();

    const kept = await page.evaluate(async () => {
        const found = [];
        for (const storeName of await caches.keys()) {
            const store = await caches.open(storeName);
            for (const key of await store.keys()) {
                found.push({ path: new URL(key.url).pathname, body: await (await store.match(key)).text() });
            }
        }
        return found;
    });

    expect(kept.length).toBeGreaterThan(1);
    for (const entry of kept) {
        expect(['/portal/offline', '/portal/badge'].includes(entry.path) || entry.path.startsWith('/assets/'), `${entry.path} is a generic page or a static file`).toBe(true);
    }
    expect(kept.map((entry) => entry.path)).toContain('/portal/offline');
    for (const generic of kept.filter((entry) => !entry.path.startsWith('/assets/'))) {
        expect(generic.body).not.toContain('name="_token"');
        expect(generic.body).not.toContain(email);
    }
});

test('signing out clears the name and standing kept on the phone, and keeps the mark of the offer to install', async ({ page, request }) => {
    await signInAsPortalMember(page, request);
    await openPortalPage(page, '/portal');
    await expect.poll(() => page.evaluate((key) => window.localStorage.getItem(key), KEPT)).not.toBeNull();
    await page.evaluate(() => window.localStorage.setItem('mhPortalInstallOffered', '1'));

    await (await openAccountMenu(page)).getByRole('button', { name: 'Sign out' }).click();

    await expect(page.getByTestId('signInLink')).toBeVisible();
    expect(await page.evaluate((key) => window.localStorage.getItem(key), KEPT)).toBeNull();
    expect(await page.evaluate(() => window.localStorage.getItem('mhPortalInstallOffered'))).toBe('1');
});

test('the offline page and the page for an old browser pass the checks every page owes', async ({ page }) => {
    await openPortalPage(page, '/portal/offline');
    await expect(page.getByTestId('offlineShell')).toContainText('Nothing about you is kept on this phone.');

    await openPage(page, '/portal/updateBrowser');
    await expect(page.getByTestId('updateBrowser')).toBeVisible();
});
