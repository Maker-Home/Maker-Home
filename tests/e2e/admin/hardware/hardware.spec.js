// The Hardware page and a piece's page, driven as an admin does (docs/design.md D38, R586, R576, HW-4, ADM-16):
// adding a reader in a modal over the page, which closes for the reauthentication and redraws the list with the
// new row, whose name leads to the piece's page; Set up in its More, an "are you sure" box, whose answer shows
// the key once on a whole page, as text, with the server's address, and as a QR code; the page then naming its
// key with its networks, and Revoke key's box redrawing the page revoked with Set up again; the name and the
// screen saved by the page's Save in place, a mark set on the window surviving it; a viewer drawn every change
// disabled, Unlock among them; the page at 360 pixels with nothing scrolling sideways; a legacy reader added with
// the access card alone, its row carrying the red Plain HTTP; and with script off, the form a page of its own.
//
// The specs share one database, so each names what it adds with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the hardware: a role at manage in access alone, as an area's steward's is. It may not make API keys. */
const AS_KEEPER = { fixture: 'adminHardwareScreens', method: 'admin', path: '/admin/hardware' };

/** The admin who only reads the hardware: a role at view in access alone. */
const AS_VIEWER = { fixture: 'adminHardwareScreens', method: 'viewer', path: '/admin/hardware' };

/** An admin whose role gives every permission, so they may make and revoke API keys too. */
const AS_SYSTEM_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/hardware' };

test('a reader is added in a modal, which closes for the reauthentication, and the list is redrawn with its Set up', async ({ page, request }) => {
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

    await expect(page).toHaveURL(/\/admin\/hardware$/);
    await expect(page.getByText(`${name} was added. Set it up to give it its key.`)).toBeVisible();
    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.getByTestId('hardwareStatus')).toContainText('Not set up');
    await expect(row.getByTestId('hardwareLocation')).toHaveText('None');
    await expect(row.getByTestId('hardwareKey')).toHaveText('None');
    await expect(row.getByTestId('setUpHardware')).toHaveCount(0);
    await row.getByTestId('hardwareName').click();
    const head = page.getByTestId('recordHead');
    await head.getByTestId('more').click();
    await expect(head.getByTestId('setUpHardware')).toBeDisabled();
    await expect(head.getByTestId('setUpHardware')).toHaveAttribute('title', "Your roles don't let you make API keys");
    await expect(head.getByTestId('revokeHardwareKey')).toHaveCount(0);
});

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

test('Set up on a piece\'s page shows the key once with the server\'s address and its QR code, and Revoke key redraws the page revoked', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    const admin = await signInAsAdmin(page, request, AS_SYSTEM_ADMIN);
    const name = ownWord('Ac reader ');
    const modal = page.getByTestId('modalDialog');

    await openAdminPage(page, '/admin/hardware/new');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: 'Add it' }).click();
    await answerReauthentication(page, admin);
    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await row.getByTestId('hardwareName').click();
    const head = page.getByTestId('recordHead');

    await head.getByTestId('more').click();
    await head.getByTestId('setUpHardware').getByText('Set up').first().click();
    await expect(page.getByRole('dialog')).toContainText(`Set up ${name}?`);
    await expect(page.getByRole('dialog')).toContainText('Its key is shown once, as text and as a QR code.');
    await page.getByRole('dialog').getByRole('button', { name: 'Set up' }).click();
    if (await page.getByTestId('confirmDialog').isVisible()) {
        await answerReauthentication(page, admin);
    }

    await expect(page.getByRole('heading', { name: `Set up ${name}`, level: 1 })).toBeVisible();
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    const key = await page.getByTestId('shownKey').inputValue();
    expect(key).toMatch(/^mhk_/);
    expect(await page.getByTestId('serverAddress').inputValue()).toMatch(/^https?:\/\//);
    await expect(page.getByTestId('keyQr')).toBeVisible();
    await expect(page.getByText("Hold this up to the device's scanner, or type the key and the address on the device.")).toBeVisible();
    await expect(page.getByText('It is shown this once and never again.')).toBeVisible();
    await page.getByRole('link', { name: 'Back to the hardware' }).click();

    await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible();
    await expect(page.getByTestId('hardwareKeyName')).toHaveText(name);
    await expect(page.getByTestId('hardwareKeyNetworks')).toHaveText('Building network');
    await expect(head.getByTestId('setUpHardware')).toHaveCount(0);
    expect(await page.content()).not.toContain(key);

    await head.getByTestId('more').click();
    await head.getByTestId('revokeHardwareKey').click();
    await expect(modal).toBeVisible();
    await expect(modal).toContainText(`Revoke ${name}'s key?`);
    await expect(modal).toContainText('It stops working at once.');
    await modal.getByRole('button', { name: 'Revoke' }).click();
    if (await page.getByTestId('confirmDialog').isVisible()) {
        await answerReauthentication(page, admin);
    }
    await expect(page.getByTestId('hardwareStatus')).toContainText('Revoked');
    await head.getByTestId('more').click();
    await expect(head.getByTestId('setUpHardware')).toBeVisible();
    await expect(head.getByTestId('revokeHardwareKey')).toHaveCount(0);
});

test('a piece\'s page saves the name and the screen by its Save, in place, with no page load', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, AS_KEEPER);
    const name = ownWord('Ab reader ');
    const renamed = `${name} by the door`;

    await openAdminPage(page, '/admin/hardware/new');
    await page.getByLabel('Name').fill(name);
    await page.getByRole('button', { name: 'Add it' }).click();
    await answerReauthentication(page, admin);
    const row = page.getByTestId('hardwareRow').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await row.getByTestId('hardwareName').click();
    await expect(page).toHaveURL(/\/admin\/hardware\/[A-Za-z0-9]+/);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });

    const form = page.getByTestId('hardwareEditForm');
    await form.getByLabel('Name', { exact: true }).fill(renamed);
    await form.getByLabel('Screen').fill('welcome');
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.locator('[data-mh-notices]')).toContainText(`${renamed} was changed.`);
    await expect(page.getByRole('heading', { name: renamed, level: 1 })).toBeVisible();
    await expect(form.getByLabel('Screen')).toHaveValue('welcome');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);
});

test('a viewer is drawn every change disabled, and at 360 pixels nothing scrolls sideways', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_VIEWER);

    await openAdminPage(page, '/admin/hardware');
    await expect(page.getByTestId('addHardware')).toBeDisabled();
    await page.getByTestId('hardwareName').first().click();
    const head = page.getByTestId('recordHead');
    await expect(head.getByTestId('save')).toBeDisabled();
    await head.getByTestId('more').click();
    await expect(head.getByTestId('retireHardware')).toBeDisabled();
    await expect(head.getByTestId('unlockHardware')).toBeDisabled();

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
