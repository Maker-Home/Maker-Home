// The portal's installable, offline shell, on a phone (docs/design.md POR-1, POR-2, POR-3): the member's
// menu opens as a sheet by its button and holds the bar's entries, the account menu under the person's
// name holds their profile, their sign-in and security and signing out, and a member with no role sees no
// switch to the admin pages; the manifest and the worker are valid and the portal installs; with the
// network cut the portal opens as the badge, with the line that says the phone is offline; the worker's
// store holds the badge page and its files, nothing of the person and no answer to a signed-in request;
// signing out keeps the mark of the offer to install (POR-23); and the page for an old browser passes the
// checks every page owes at 360 pixels. The test of signing out signs a member of its own in.

import { openPage } from '../../helpers/pages.js';
import { NO_STATE, stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { keptBadge, PHONE } from '../badge/badgePages.js';
import { openAccountMenu, openPortalMenu, openPortalPage, signedInMember, signInAsPortalMember, waitForTheWorker } from './portalPages.js';

test('the menu opens as a sheet on a phone, and the account menu holds the person\'s own pages and signing out', async ({ page }) => {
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
    await expect(page).toHaveURL(new RegExp(`^${stage.frontendUrl}/portal/security/sign-in`));
    await expect(page.getByTestId('securityTabs').getByRole('link', { name: 'How you sign in' })).toHaveAttribute('aria-current', 'page');
});

test('the portal installs: its manifest names it and its icons, and its worker governs /portal', async ({ page }) => {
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

test.describe('at a phone\'s width', () => {
    test.use({ viewport: PHONE });

    test('with the network cut the portal opens as the badge, with the line that says the phone is offline', async ({ page, context }) => {
        await openPortalPage(page, '/portal');
        await waitForTheWorker(page);
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();

        await context.setOffline(true);
        await page.goto('/portal/profile');

        await expect(page.locator('.mh-badge__drawing svg')).toHaveAttribute('data-modules', '41');
        await expect(page.locator('[data-mh-badge-network]')).toHaveText('You are offline. Your badge still works.');
        await expect(page.locator('[data-mh-badge-network]')).toBeVisible();
        await context.setOffline(false);
    });
});

test('the worker keeps the badge page and its files, nothing of the person and no answer to a signed-in request', async ({ page }) => {
    const member = await signedInMember(page);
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
        expect(entry.path === '/portal/badge' || entry.path.startsWith('/assets/'), `${entry.path} is the badge page or a static file`).toBe(true);
    }
    expect(kept.map((entry) => entry.path)).toEqual(expect.arrayContaining(['/portal/badge', '/assets/portal/badge.js', '/assets/vendor/qrcode-generator/qrcode.js']));
    for (const generic of kept.filter((entry) => !entry.path.startsWith('/assets/'))) {
        expect(generic.body, `${generic.path} holds no forgery secret`).not.toContain('name="_token"');
        expect(generic.body, `${generic.path} holds no email address of the person`).not.toContain(email);
    }
    for (const entry of kept) {
        expect(entry.body, `${entry.path} holds no name`).not.toContain(member.name);
        expect(entry.body, `${entry.path} holds no id of the person`).not.toContain(member.person.publicId);
    }
});

test.describe('signed in by itself', () => {
    test.use({ storageState: NO_STATE });

    test('signing out keeps the mark of the offer to install', async ({ page, request }) => {
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await page.evaluate(() => window.localStorage.setItem('mhPortalInstallOffered', '1'));

        await (await openAccountMenu(page)).getByRole('button', { name: 'Sign out' }).click();

        await expect(page.getByTestId('signInLink')).toBeVisible();
        expect(await page.evaluate(() => window.localStorage.getItem('mhPortalInstallOffered'))).toBe('1');
    });
});

test('the page for an old browser passes the checks every page owes', async ({ page }) => {
    await openPage(page, '/portal/update-browser');
    await expect(page.getByTestId('updateBrowser')).toBeVisible();
});
