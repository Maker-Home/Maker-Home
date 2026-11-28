// Onboarding's credential step on a phone (docs/design.md MEM-22, CERT-15, ACC-6, ACC-18). On the bench, whose
// sample orientation requires an access card, an admin opens a sample member in the onboarding tool, presses Assign card,
// types a card's number as a desk's card reader types it and saves in the modal, which closes into the
// steps redrawn in place: the step is done and its line names who assigned the card. The number is never
// drawn on the page again. The spec unassigns the card it assigned, from the member's Access tab. Where the
// server asks the admin to confirm it is them, the dialog is answered.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these pages are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** The sample member in good standing (server/database/fixtures/AccessBenchFixture.php). */
const MEMBER = 'Ansel Sample';

test.use({ viewport: { width: NARROWEST, height: 740 } });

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

test('a sample card assigned from onboarding turns the step done, and its line names who assigned it', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: '/portal/onboarding' });
    const modal = page.getByTestId('modalDialog');
    const number = ownNumber();
    const name = `Fob ${number.slice(-5)}`;

    await openPage(page, '/portal/onboarding');
    await page.getByLabel('Type a name').fill(MEMBER);
    await page.getByTestId('onboardingSearch').click();
    await page.getByTestId('onboardingPerson').filter({ has: page.getByTestId('personName').getByText(MEMBER, { exact: true }) }).first().getByTestId('personOpen').click();
    await expect(page).toHaveURL(/\/portal\/onboarding\/[A-Za-z0-9]{22}$/);
    const address = page.url();
    const step = page.getByTestId('stepCredential');
    await expect(step).toBeVisible();

    await step.getByTestId('stepCredentialCard').click();
    const form = modal.getByTestId('assignAccessCardForm');
    await expect(modal.getByRole('heading', { name: 'Assign card' })).toBeVisible();
    await expect(form.getByLabel('Card number')).toBeFocused();
    await expect(form.getByLabel('Name')).toHaveAttribute('placeholder', 'Card');
    await checkAccessibility(page);
    await form.getByLabel('Card number').fill(number);
    await form.getByLabel('Name').fill(name);
    await saveAndConfirm(page, modal, 'Assign', admin);
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(address);
    await expect(page.getByTestId('notices')).toContainText('Card assigned.');
    await expect(page.getByTestId('stepCredentialMark')).toContainText('Done');
    await expect(page.getByTestId('stepCredentialLine')).toHaveText(/^Card assigned at \d{1,2}:\d{2} by .+$/);
    await expect(step.getByTestId('stepCredentialCard')).toHaveText('Assign another');
    expect(await page.content()).not.toContain(number);
    await checkNoSidewaysScroll(page);

    await openPage(page, `/admin/people/${address.split('/').pop()}#access`);
    const card = page.getByTestId('accessCards').getByTestId('accessCard').filter({ hasText: name });
    await card.getByTestId('unassignAccessCard').locator('summary').click();
    await page.getByTestId('modalDialog').getByRole('button', { name: 'Unassign' }).click();
    await expect(page.getByTestId('accessCards').getByTestId('accessCard').filter({ hasText: name })).toContainText('Unassigned');
});
