// The portal's page of where a person is signed in, on a phone (docs/design.md POR-16, SEC-21, API-18):
// this browser listed among the others by a short name, and signing out everywhere through an "are you
// sure" box, with script and without. Making and revoking a personal token through the dialog that confirms
// it is you is signIn/frontendDialog.spec.js. Signing out everywhere ends the sign-in, so those tests sign a
// member of their own in.

import { NO_STATE } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';
import { openPortalPage, signInAsPortalMember } from '../shell/portalPages.js';

test('this browser is listed by a short name', async ({ page }) => {
    await openPortalPage(page, '/portal/security');

    await expect(page.getByRole('heading', { level: 1, name: 'Where you are signed in' })).toBeVisible();
    await expect(page.getByTestId('signInSessions')).toContainText('This browser');
    await expect(page.getByTestId('signInSessions')).not.toContainText('Mozilla/5.0');
});

test.describe('signed in by itself', () => {
    test.use({ storageState: NO_STATE });

    test('signing out everywhere signs this browser out', async ({ page, request }) => {
        await signInAsPortalMember(page, request);
        await openPortalPage(page, '/portal/security');
        await page.getByTestId('endAll').locator('summary').click();
        await page.getByRole('dialog').getByRole('button', { name: 'Sign out everywhere' }).click();

        await expect(page.getByTestId('signInLink')).toBeVisible();
        await page.goto('/portal/security');
        await expect(page.locator('form[action$="/sign-in/password"]')).toBeVisible();
    });

    test.describe('with script off', () => {
        test.use({ javaScriptEnabled: false });

        test('signing out everywhere opens in place and asks once', async ({ page, request }) => {
            await signInAsPortalMember(page, request, '/portal/security');

            await openPortalPage(page, '/portal/security');
            const box = page.getByTestId('endAll');
            await box.locator('summary').click();
            await expect(box.getByRole('link', { name: 'Stay signed in' })).toBeVisible();
            await box.getByRole('button', { name: 'Sign out everywhere' }).click();

            await expect(page.getByTestId('signInLink')).toBeVisible();
        });
    });
});
