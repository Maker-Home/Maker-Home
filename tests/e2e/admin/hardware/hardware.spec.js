// The Hardware page, driven as an admin does (docs/design.md D38, R586, R576, HW-4, ADM-16): a legacy
// reader added with the access card alone, its row carrying the red Plain HTTP; and with script off, Add
// hardware is a page of its own.
//
// The specs share one database, so each names what it adds with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the hardware: a role at manage in access alone, as an area's steward's is. It may not make API keys. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/hardware' };

test('a legacy reader is added with the access card alone and its row carries the red Plain HTTP', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_KEEPER);
    const name = ownWord('Aa legacy ');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/hardware');
    await page.getByTestId('addHardware').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Name').fill(name);
    await modal.getByRole('radio', { name: 'Legacy reader' }).check();
    await expect(modal.getByLabel('Badge')).toBeDisabled();
    await expect(modal.getByLabel('Access card')).toBeEnabled();
    await expect(modal.getByText('A legacy reader reads access cards only.').first()).toBeVisible();
    await modal.getByRole('button', { name: 'Add it' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);

    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('hardwareReads')).toHaveText('Access card');
    await expect(row.getByTestId('hardwarePlainHttp')).toContainText('Plain HTTP');
    await checkAccessibility(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('Add hardware opens its form as a page of its own', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_KEEPER);

        await page.goto('/admin/hardware');
        await page.getByTestId('addHardware').click();
        await expect(page).toHaveURL(/\/admin\/hardware\/new$/);
        await expect(page.getByRole('button', { name: 'Add it' })).toBeVisible();
    });
});
