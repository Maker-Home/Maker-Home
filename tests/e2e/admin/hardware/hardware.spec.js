// The Hardware page, driven as an admin does (docs/design.md D38, R586, R576): adding a reader in a modal
// over the page, which closes for the reauthentication, with its set-up code shown once on a whole page, as text and as a QR picture; the
// reader on the list, not set up, with Set up offered; Edit screen and Move each saved in the modal and
// the list redrawn in place, a mark set on the window surviving both; a viewer offered nothing that
// changes a piece; the page at 360 pixels with nothing scrolling sideways; and with script off, the form a page of its own.
//
// The specs share one database, so each names what it adds with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the hardware: a role at manage in access alone, as an area's steward's is. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/hardware' };

/** The admin who only reads the hardware: a role at view in access alone. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/hardware' };

test('a reader is added in a modal, which closes for the reauthentication, and its set-up code is shown once', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_KEEPER);
    const name = ownWord('Aa reader ');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/hardware');
    await expect(page.getByRole('heading', { name: 'Hardware', level: 1 })).toBeVisible();
    await page.getByTestId('addHardware').click();
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/hardware$/);
    await checkAccessibility(page);
    await modal.getByLabel('Name').fill(name);
    await expect(modal.getByRole('radio', { name: 'Reader' })).toBeChecked();
    await modal.getByRole('button', { name: 'Add it' }).click();
    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('shownOnce')).toBeVisible();
    const code = await page.getByTestId('setUpCode').inputValue();
    expect(code).toMatch(/^mhs_[2-9A-HJKMNP-TV-Z]{12}$/);
    await expect(page.getByTestId('setUpQr')).toBeVisible();
    await expect(page.getByText('Hold this picture up to the reader.')).toBeVisible();
    await page.getByRole('link', { name: 'Back to the hardware' }).click();
    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('hardwareStatus')).toContainText('Not set up');
    await expect(row.getByTestId('hardwareLocation')).toHaveText('None');
    await expect(row.getByTestId('setUpHardware')).toBeVisible();
    await expect(row.getByTestId('revokeHardware')).toHaveCount(0);
    expect(await page.content()).not.toContain(code);
});

test('Edit screen and Move each save in the modal and redraw the list in place, with no page load', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_KEEPER);
    const name = ownWord('Ab reader ');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/hardware/new');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: 'Add it' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    await page.getByRole('link', { name: 'Back to the hardware' }).click();
    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    await row.getByTestId('editScreen').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Screen').fill('welcome');
    await modal.getByRole('button', { name: 'Save screen' }).click();
    await expect(modal).toBeHidden();
    await expect(row.getByTestId('hardwareScreen')).toHaveText('welcome');
    await expect(page.locator('[data-mh-notices]')).toContainText(`${name} shows the screen welcome now.`);

    await row.getByTestId('moveHardware').click();
    await expect(modal).toBeVisible();
    await modal.getByRole('button', { name: 'Move it' }).click();
    await expect(modal).toBeHidden();
    await expect(row.getByTestId('hardwareLocation')).toHaveText('None');
    await expect(page).toHaveURL(/\/admin\/hardware$/);
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('a viewer is offered nothing that changes a piece, and at 360 pixels nothing scrolls sideways', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    await openAdminPage(page, '/admin/hardware');
    await expect(page.getByTestId('addHardware')).toHaveCount(0);
    await expect(page.getByTestId('setUpHardware')).toHaveCount(0);
    await expect(page.getByTestId('retireHardware')).toHaveCount(0);

    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await openAdminPage(page, '/admin/hardware');
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(NARROWEST);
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
