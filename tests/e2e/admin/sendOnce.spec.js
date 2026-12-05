// Every form sent with POST is sent once (docs/design.md R128, API-4), on a desktop: the page shell's
// script switches a form's buttons off as it is sent and holds back any further press, so a second press
// before the first is answered sends nothing. Each case holds the first sending at the browser until it
// has pressed again, so the second press lands while the first is still under way, as a double press
// does; then it lets the sending go, and reads the record back through the pages that read the API.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';
import { fillSecondFactor, ownWord, signInAsAdmin } from './adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/**
 * Hold every POST the page sends to one address until the spec lets them go, and count them. The route
 * is held for the whole test.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {RegExp} address The address, as a pattern of the whole URL.
 * @returns {Promise<{ sent: () => number, release: () => void }>} How many were sent, and the release.
 */
async function holdSendings(page, address) {
    let count = 0;
    let release = () => {};
    let held = new Promise((resolve) => {
        release = resolve;
    });
    await page.route(address, async (route) => {
        if (route.request().method() === 'POST') {
            count += 1;
            await held;
        }
        await route.continue();
    });
    return {
        sent: () => count,
        release: () => {
            release();
            held = Promise.resolve();
        },
    };
}

/**
 * Press a form's button, see it switched off, and press again as a second press would: the form is sent
 * again by the browser, which only the page's script can hold back.
 *
 * @param {import('@playwright/test').Locator} form The form.
 * @param {import('@playwright/test').Locator} button Its button.
 */
async function pressTwice(form, button) {
    await button.click();
    await expect(button).toBeDisabled();
    await form.evaluate((element) => element.requestSubmit());
}

test('a new person pressed twice is sent once and made once', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Twice');
    await openPage(page, '/admin/people/new');
    const hold = await holdSendings(page, /\/admin\/people$/);
    const form = page.getByTestId('personForm');
    await form.locator('input[name="legalName"]').fill(name);

    await pressTwice(form, page.getByTestId('recordHead').getByTestId('save'));
    hold.release();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`Created. ${name} is on the roll.`);
    expect(hold.sent()).toBe(1);
    await openPage(page, '/admin/people');
    await page.getByLabel('Name or email').fill(name);
    await page.getByRole('button', { name: 'Find' }).click();
    await expect(page.getByTestId('people').getByRole('link', { name })).toHaveCount(1);
});

test('an assignment pressed twice, and its reauthentication confirmed twice, assigns one membership', async ({ page, request }) => {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Assigned') });
    const plan = await runFixture(request, 'adminScreens', 'plan');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, `/admin/people/${person.publicId}/memberships/new`);
    const hold = await holdSendings(page, new RegExp(`/admin/people/${person.publicId}/memberships$`));
    const form = page.getByTestId('assignForm');
    await form.getByLabel('Plan').selectOption(plan.publicId);
    await form.getByLabel('Sponsored').check();
    await form.getByLabel('Reason').fill('Runs the open night.');

    await pressTwice(form, form.getByRole('button', { name: 'Assign', exact: true }));
    hold.release();
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    expect(hold.sent()).toBe(1);

    const again = await holdSendings(page, new RegExp(`/admin/people/${person.publicId}/memberships$`));
    const region = await fillSecondFactor(dialog, admin);
    await pressTwice(region.locator('form'), region.getByRole('button', { name: 'Confirm' }));
    again.release();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The membership was assigned.');
    expect(again.sent()).toBe(1);
    const membershipPath = new URL(page.url()).pathname;
    await openPage(page, `/admin/people/${person.publicId}`);
    await expect(page.getByTestId('memberships').locator('a[href*="/admin/memberships/"]')).toHaveCount(1);
    await expect(page.getByTestId('memberships').locator(`a[href$="${membershipPath}"]`)).toHaveCount(1);
});
