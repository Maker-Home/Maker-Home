// The member's badge on a phone (docs/design.md section 10.3, ACC-5, ACC-26, ACC-28, POR-3, POR-4,
// POR-5): the first signed-in page at a phone's width enrolls the phone once, asking nothing, and the
// badge page draws a code of 49 modules a side; the bench's reader key checks it, allowed and told the
// phone is new, and the same code again is refused as used; 8 seconds on the page draws another code;
// with the network cut the page still draws one; the worker's store holds the two generic pages and their
// files alone; the button shows at a phone's width and not at a desk's, where nothing is enrolled; a
// phone revoked on the security page has its next code refused and is offered to be set up again; and a
// sign-out leaves no key behind and revokes the phone.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAccountMenu, openPortalPage, signInAsPortalMember, waitForTheWorker } from '../shell/portalPages.js';
import { keptBadge, PHONE, placeTheReader, scan, shownCode } from './badgePages.js';

test.describe('on a phone', () => {
    test.use({ viewport: PHONE });

    test('the first page enrolls the phone once, and the badge button opens the badge over the page with a code the reader takes once', async ({ page, request }) => {
        test.setTimeout(30_000);
        await placeTheReader(request);
        const enrolling = [];
        page.on('request', (sent) => {
            if (sent.method() === 'POST' && new URL(sent.url()).pathname === '/portal/badge/enrollments') {
                enrolling.push(sent);
            }
        });
        const member = await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();
        const kept = await keptBadge(page);
        expect(kept.personId).toBe(member.person.publicId);
        expect(kept.hasKey).toBe(true);

        await openPortalPage(page, '/portal/profile');
        await page.getByTestId('badgeButton').click();

        await expect(page.getByTestId('badgeDialog')).toBeVisible();
        await expect(page).toHaveURL(/\/portal\/profile$/);
        await expect(page.getByTestId('badgeName')).toHaveText(member.name);
        await expect(page.getByTestId('badgeTurn')).toHaveText(/^New code in [1-8] seconds?$/);
        await expect(page.locator('.mh-badge__drawing svg')).toHaveAttribute('data-modules', '49');
        expect(enrolling, 'The phone is enrolled once.').toHaveLength(1);
        const code = await shownCode(page);
        expect(code).toHaveLength(168);

        const first = await scan(request, code);
        expect(first).toMatchObject({ allowed: true, line2: 'New phone enrolled' });
        const again = await scan(request, code);
        expect(again).toMatchObject({ allowed: false, reason: 'badgeReplayed', line1: 'Code already used' });

        await page.getByTestId('badgeDialogClose').click();
        await expect(page.getByTestId('badgeDialog')).toBeHidden();
        await expect(page).toHaveURL(/\/portal\/profile$/);
    });

    test('8 seconds on the page draws another code, which the reader takes', async ({ page, request }) => {
        test.setTimeout(30_000);
        await placeTheReader(request);
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();
        await openPage(page, '/portal/badge');
        const first = await shownCode(page);

        await expect.poll(() => shownCode(page), { timeout: 12_000 }).not.toBe(first);

        expect((await scan(request, await shownCode(page))).allowed).toBe(true);
    });

    test('with the network cut the badge page still draws a code', async ({ page, context, request }) => {
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await waitForTheWorker(page);
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();

        await context.setOffline(true);
        await page.goto('/portal/badge');

        await expect(page.locator('.mh-badge__drawing svg')).toHaveAttribute('data-modules', '49');
        await expect(page.getByTestId('badgeTurn')).toHaveText(/^New code in/);
        await context.setOffline(false);
    });

    test('the worker keeps the two generic pages and their files, and nothing of the person', async ({ page, request }) => {
        const member = await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await waitForTheWorker(page);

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

        const pages = kept.filter((entry) => !entry.path.startsWith('/assets/')).map((entry) => entry.path).sort();
        expect(pages).toEqual(['/portal/badge', '/portal/offline']);
        expect(kept.map((entry) => entry.path)).toEqual(expect.arrayContaining(['/assets/portal/badge.js', '/assets/vendor/qrcode-generator/qrcode.js']));
        for (const entry of kept.filter((cached) => !cached.path.startsWith('/assets/'))) {
            expect(entry.body, `${entry.path} holds no forgery secret`).not.toContain('name="_token"');
        }
        for (const entry of kept) {
            expect(entry.body, `${entry.path} holds no name`).not.toContain(member.name);
            expect(entry.body, `${entry.path} holds no id of the person`).not.toContain(member.person.publicId);
        }
    });

    test('the button is in the header of the portal and of the offline page', async ({ page, request }) => {
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await expect(page.getByTestId('badgeButton')).toBeVisible();
        await expect(page.getByTestId('badgeButton')).toHaveAccessibleName('Show my membership QR code');

        await openPortalPage(page, '/portal/offline');
        await expect(page.getByTestId('badgeButton')).toBeVisible();
    });

    test('a phone revoked on the security page has its next code refused and is offered to be set up again', async ({ page, request }) => {
        test.setTimeout(30_000);
        await placeTheReader(request);
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();
        await openPage(page, '/portal/badge');
        const code = await shownCode(page);

        await openPortalPage(page, '/portal/security');
        const phones = page.getByTestId('badgePhones');
        const thisPhone = phones.getByRole('row').filter({ hasText: 'This phone' });
        await expect(thisPhone).toHaveCount(1);
        await thisPhone.getByRole('button', { name: /^Revoke/ }).click();

        await expect(page.getByText('Phone revoked')).toBeVisible();
        expect(await keptBadge(page)).toMatchObject({ revoked: true, hasKey: false });
        expect(await scan(request, code)).toMatchObject({ allowed: false, reason: 'enrollmentRevoked', line1: 'Phone not enrolled' });

        await openPortalPage(page, '/portal');
        await page.goto('/portal/badge');
        await expect(page.getByRole('button', { name: 'Set up this phone again' })).toBeVisible();
        await expect(page.getByTestId('badgeCode')).toBeHidden();
    });

    test('signing out leaves no key on the phone and revokes it', async ({ page, request }) => {
        test.setTimeout(30_000);
        await placeTheReader(request);
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal');
        await expect.poll(() => keptBadge(page).then((kept) => kept?.enrollmentId ?? null)).not.toBeNull();
        await openPage(page, '/portal/badge');
        const code = await shownCode(page);
        await openPortalPage(page, '/portal');

        await (await openAccountMenu(page)).getByRole('button', { name: 'Sign out' }).click();

        await expect(page.getByTestId('signInLink')).toBeVisible();
        expect(await keptBadge(page)).toBeNull();
        expect(await scan(request, code)).toMatchObject({ allowed: false, reason: 'enrollmentRevoked' });
    });
});

test.describe('at a desk', () => {
    test.use({ viewport: { width: 1440, height: 900 } });

    test('the header holds no button, and nothing is enrolled', async ({ page, request }) => {
        await signInAsPortalMember(page, request);
        await page.goto('/portal');

        await expect(page.getByTestId('badgeButton')).toBeHidden();
        await page.waitForLoadState('networkidle');
        expect(await keptBadge(page)).toBeNull();
    });
});
