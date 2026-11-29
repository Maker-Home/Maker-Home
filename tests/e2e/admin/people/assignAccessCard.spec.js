// Assigning and replacing an access card, and what a reader reads, on a phone (docs/design.md ACC-6, ACC-18,
// ACC-24). An admin opens a sample member's Access tab, assigns a new card in the modal, which closes into the
// redrawn Access cards card, then replaces it with another, and the first is unassigned. The number is typed as a
// desk's card reader types it and is never drawn on the page again. Then the admin sets the sample reader to
// read access cards on the reader's page, saved by its Save, and the Hardware page says so. Each card is
// numbered with a word of the spec's own, and the spec unassigns the card it left assigned and puts the reader's
// list back as it found it. Where the server asks the admin to confirm it is them, the dialog is answered.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The sample member in good standing (server/database/fixtures/AccessBenchFixture.php). */
const MEMBER = 'Ansel Sample';

/** The sample reader, which the bench sets up (server/database/fixtures/AccessBenchFixture.php). */
const READER = 'Sample reader';

test.use({ viewport: { width: 390, height: 844 } });

/**
 * A card's number of the spec's own: letters and digits only, as a card reader types one.
 *
 * @returns {string}
 */
function ownNumber() {
    return `9${Date.now()}${Math.floor(Math.random() * 1000)}`;
}

/**
 * Press a modal's save, and answer the dialog that confirms it is you where the server asks for it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} modal The modal.
 * @param {string} save The save's words.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who proves.
 */
async function saveAndConfirm(page, modal, save, admin) {
    await modal.getByRole('button', { name: save }).click();
    const dialog = page.getByTestId('confirmDialog');
    await Promise.race([modal.waitFor({ state: 'hidden' }), dialog.waitFor({ state: 'visible' })]);
    if (await dialog.isVisible()) {
        await answerReauthentication(page, admin);
    }
}

/**
 * Hold that the browser offers no saved value in the card number's field: the field opens empty, a press
 * of the arrow that opens the browser's suggestions fills nothing, and the browser marks nothing autofilled, though a
 * number was typed into it and sent before. A browser that reads the field as a payment card's could
 * otherwise ignore autocomplete="off".
 *
 * @param {import('@playwright/test').Locator} field The card number's field.
 */
async function expectNoSavedNumber(field) {
    await expect(field).toHaveValue('');
    await field.focus();
    await field.press('ArrowDown');
    await expect(field).toHaveValue('');
    expect(await field.evaluate((element) => element.matches(':autofill') || element.matches(':-webkit-autofill'))).toBe(false);
}

test('an admin assigns a card to a sample member and replaces it, each in a modal that redraws the card in place', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');
    const first = ownNumber();
    const second = ownNumber();
    const firstName = `Fob ${first.slice(-5)}`;
    const secondName = `Fob ${second.slice(-5)}`;

    await openPage(page, `/admin/people?search=${encodeURIComponent(MEMBER)}`);
    await page.getByRole('link', { name: MEMBER }).first().click();
    await page.getByRole('navigation', { name: 'Sections of this page' }).getByRole('link', { name: 'Access' }).click();
    await expect(page).toHaveURL(/\/admin\/people\/[^/#]+#access$/);
    const address = page.url();
    const cards = page.getByTestId('accessCards');

    await cards.getByTestId('assignAccessCard').click();
    await expect(modal.getByRole('heading', { name: 'Assign card' })).toBeVisible();
    await expect(modal.getByLabel('Card number')).toBeFocused();
    await checkAccessibility(page);
    await modal.getByLabel('Card number').fill(first);
    await modal.getByLabel('Name').fill(firstName);
    await saveAndConfirm(page, modal, 'Assign', admin);
    const assigned = cards.getByTestId('accessCard').filter({ hasText: firstName });
    await expect(assigned).toContainText('Current');
    await expect(page).toHaveURL(address);

    await assigned.getByTestId('replaceAccessCard').click();
    await expect(modal.getByRole('heading', { name: `Replace ${firstName}` })).toBeVisible();
    await expect(modal).toContainText('The card it replaces stops working now.');
    await expectNoSavedNumber(modal.getByLabel('Card number'));
    await modal.getByLabel('Card number').fill(second);
    await modal.getByLabel('Name').fill(secondName);
    await saveAndConfirm(page, modal, 'Assign', admin);
    const replacement = cards.getByTestId('accessCard').filter({ hasText: secondName });
    await expect(replacement).toContainText('Current');
    await expect(cards.getByTestId('accessCard').filter({ hasText: firstName })).toContainText('Unassigned');
    expect(await page.content()).not.toContain(first);
    expect(await page.content()).not.toContain(second);

    await replacement.getByTestId('unassignAccessCard').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Unassign' }).click();
    await expect(cards.getByTestId('accessCard').filter({ hasText: secondName })).toContainText('Unassigned');
});

test('an admin sets the sample reader to read access cards on its page, and the list says so', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    const admin = await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/hardware');
    const row = page.getByTestId('hardwareRow').filter({ hasText: READER }).first();
    const before = await row.getByTestId('hardwareReads').innerText();

    await row.getByTestId('hardwareName').click();
    await expect(page.getByRole('heading', { name: READER, level: 1 })).toBeVisible();
    await checkAccessibility(page);
    const form = page.getByTestId('hardwareEditForm');
    const save = page.getByTestId('recordHead').getByTestId('save');
    const ticks = ['Badge', 'Class pass', 'Access card'];
    const was = {};
    for (const tick of ticks) {
        was[tick] = await form.getByLabel(tick).isChecked();
    }
    await form.getByLabel('Access card').check();
    await save.click();
    if (await page.getByTestId('confirmDialog').isVisible()) {
        await answerReauthentication(page, admin);
    }
    await expect(form.getByLabel('Access card')).toBeChecked();

    for (const tick of ticks) {
        await form.getByLabel(tick).setChecked(was[tick]);
    }
    await save.click();
    if (await page.getByTestId('confirmDialog').isVisible()) {
        await answerReauthentication(page, admin);
    }
    await openPage(page, '/admin/hardware');
    await expect(row.getByTestId('hardwareReads')).toHaveText(before);
});
