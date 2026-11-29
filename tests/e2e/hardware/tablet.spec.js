// A check-in tablet at the door (docs/design.md HW-11, HW-13, HW-4, EVT-9): the bench's sample tablet is
// given its key on the Hardware page, by Set up, or by Replace key where an earlier run set it up, and the
// key is pasted with the server's address, as its QR code holds them, on the set-up page of a second
// browser with nobody signed in; it shows "Sign an agreement", with the scan. An admin who teaches an
// open night, with a person registered, points it from the class's teaching card, and the tablet, by its
// own reading again, shows the class. Three letters of the person's name typed there draw their name as
// a button, which checks them in; the tablet says so and clears the field. The class's "Sign an
// agreement" has Back to the class. Released from the card, the tablet goes back to "Sign an agreement"
// by itself. The tablet's browser holds no key, and nothing it can read carries the name typed.
//
// The specs share one database, so each names what it adds with a word of its own.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { answerReauthentication, openAdminPage, signInAsAdmin } from '../admin/adminSession.js';

/** The bench's sample tablet, as the bench's samples name it. */
const TABLET_NAME = 'Sample check-in tablet';

test('a tablet set up in a second browser is pointed from the teaching card, checks a person in by name, and shows Sign an agreement once released', async ({ page, request, browser }) => {
    test.setTimeout(180_000);
    await runFixture(request, 'accessBench', 'bench');
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    const admin = await signInAsAdmin(page, request, { fixture: 'adminScreens', method: 'admin', path: nightPath });

    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Instructor added.');
    await openAdminPage(page, nightPath);
    await page.getByTestId('addRegistrant').click();
    await page.getByLabel('Name or email address').fill(admin.address);
    await page.getByRole('button', { name: 'Find' }).click();
    await page.getByTestId('personFound').first().click();
    await page.getByRole('button', { name: 'Register them' }).click();
    const registered = (await page.getByTestId('registrant').first().getByRole('link').first().textContent() || '').trim();
    expect(registered.length, 'The person registered has a name').toBeGreaterThan(2);

    await openAdminPage(page, '/admin/hardware');
    await page.getByTestId('hardwareRow').filter({ hasText: TABLET_NAME }).getByTestId('hardwareName').click();
    const head = page.getByTestId('recordHead');
    await head.getByTestId('more').click();
    const press = (await head.getByTestId('setUpHardware').count()) > 0 ? 'Set up' : 'Replace key';
    await head.getByTestId(press === 'Set up' ? 'setUpHardware' : 'replaceHardwareKey').getByText(press).first().click();
    await page.getByRole('dialog').getByRole('button', { name: press }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('shownOnce')).toBeVisible();
    const key = await page.getByTestId('shownKey').inputValue();
    const address = await page.getByTestId('serverAddress').inputValue();
    expect(key).toMatch(/^mhk_/);

    const tabletBrowser = await browser.newContext();
    const tablet = await tabletBrowser.newPage();
    await openPage(tablet, '/hardware/setUp');
    await tablet.getByLabel('The key').fill(`${key} ${address}`);
    await tablet.getByRole('button', { name: 'Set up' }).click();
    await expect(tablet).toHaveURL(/\/hardware\/tablet$/);
    await expect(tablet.getByRole('heading', { name: 'Sign an agreement', level: 1 })).toBeVisible();
    await expect(tablet.getByLabel('Badge or pass')).toHaveValue('');
    await expect(tablet.getByText('No badge or pass? Ask an admin.')).toBeVisible();
    await expect(tablet.locator('main a[href], header a[href]')).toHaveCount(0);

    await openPage(page, `/portal/teaching/${night.event.publicId}`);
    const card = page.getByTestId('checkInTablets');
    await card.getByTestId('checkInTablet').filter({ hasText: TABLET_NAME }).getByRole('button', { name: 'Point here' }).click();
    await expect(card.getByTestId('checkInTablet').filter({ hasText: TABLET_NAME }).getByTestId('checkInTabletPointedHere')).toBeVisible();

    await expect(tablet).toHaveURL(/\/hardware\/tablet\/[A-Za-z0-9]+$/, { timeout: 60_000 });
    await expect(tablet.getByTestId('tabletTitle')).toBeVisible();
    await expect(tablet.getByText('Scan your badge or pass')).toBeVisible();
    await tablet.getByLabel('Or type your name').pressSequentially(registered.slice(0, 3), { delay: 50 });
    const match = tablet.getByTestId('tabletMatch').filter({ hasText: registered });
    await expect(match).toHaveCount(1);
    await match.getByRole('button').click();
    await expect(tablet.getByTestId('tabletAnswer')).toContainText(`Welcome, ${registered}.`);
    await expect(tablet.getByLabel('Or type your name')).toHaveValue('');
    await expect(tablet.getByTestId('tabletMatch')).toHaveCount(0);
    await expect(tablet.getByTestId('tabletAnswer')).toHaveText('', { timeout: 10_000 });
    const held = await tablet.evaluate(() => [document.location.href, document.cookie, JSON.stringify(window.localStorage), JSON.stringify(window.sessionStorage)].join('\n'));
    expect(held).not.toContain('mhk_');
    expect(held).not.toContain(registered.slice(0, 3));

    await tablet.getByTestId('tabletAgreements').click();
    await expect(tablet).toHaveURL(/\/hardware\/tablet\/[A-Za-z0-9]+\/agreements$/);
    await expect(tablet.getByRole('heading', { name: 'Sign an agreement', level: 1 })).toBeVisible();
    await tablet.getByTestId('tabletBack').getByRole('button').click();
    await expect(tablet).toHaveURL(/\/hardware\/tablet\/[A-Za-z0-9]+$/);

    const pointed = card.getByTestId('checkInTablet').filter({ hasText: TABLET_NAME });
    await pointed.getByTestId('releaseTablet').getByText('Release').first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Release' }).click();
    await expect(card.getByTestId('checkInTablet').filter({ hasText: TABLET_NAME }).getByRole('button', { name: 'Point here' })).toBeVisible();

    await expect(tablet).toHaveURL(/\/hardware\/tablet$/, { timeout: 60_000 });
    await expect(tablet.getByRole('heading', { name: 'Sign an agreement', level: 1 })).toBeVisible();
    await tabletBrowser.close();
});
