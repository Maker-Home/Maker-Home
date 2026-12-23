// The member's badge on a phone (`docs/reference/accessDecision.md`, ACC-5, ACC-26, ACC-28, POR-3, POR-4,
// POR-5): the first signed-in page at a phone's width enrolls the phone once, asking nothing, and the
// badge page draws a code of 41 modules a side; the bench's reader key checks it, allowed and told the
// phone is new, and the same code again is refused as used; 8 seconds on the page draws another code;
// the button shows at a phone's width and not at a desk's, where nothing is enrolled; a phone revoked on
// the security page has its next code refused and is offered to be set up again; and a sign-out leaves no
// key behind and revokes the phone. What the portal keeps with the network cut is portal/shell/. Each test
// signs a member of its own in, since enrolling, revoking and signing out each change what the browser
// and the member hold.

import { openPage } from '../../helpers/pages.js';
import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { openAccountMenu, openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';
import { keptBadge, PHONE, placeTheReader, scan, shownCode } from './badgePages.js';

test.use({ storageState: NO_STATE });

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
        await expect(page.getByTestId('badgeButton')).toHaveAccessibleName('Show my membership QR code');
        await page.getByTestId('badgeButton').click();

        await expect(page.getByTestId('badgeDialog')).toBeVisible();
        await expect(page).toHaveURL(/\/portal\/profile$/);
        await expect(page.getByTestId('badgeName')).toHaveText(member.name);
        await expect(page.getByTestId('badgeTurn')).toHaveText(/^New code in [1-8] seconds?$/);
        await expect(page.locator('.mh-badge__drawing svg')).toHaveAttribute('data-modules', '41');
        expect(enrolling, 'The phone is enrolled once.').toHaveLength(1);
        const code = await shownCode(page);
        expect(code).toHaveLength(131);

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
        const enrolling = [];
        page.on('request', (sent) => {
            if (sent.method() === 'POST' && new URL(sent.url()).pathname === '/portal/badge/enrollments') {
                enrolling.push(sent);
            }
        });
        await signInAsPortalMember(page, request);
        await page.goto('/portal', { waitUntil: 'load' });

        await expect(page.getByTestId('badgeButton')).toBeHidden();
        expect(enrolling, 'nothing asked to enroll the browser').toEqual([]);
        expect(await keptBadge(page)).toBeNull();
    });
});
