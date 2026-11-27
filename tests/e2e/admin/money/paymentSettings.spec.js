// The Payment settings page (docs/design.md ADM-18, PAY-4, PAY-10), driven as an admin does: the
// development payment plugin given a Yes for single payments by its switch, given Priority 1 in that
// column where it holds more than one Yes (the number saves as it is chosen), and an import source's
// refunds set, each press saved in place through the reauthentication. The matrix
// is put back as the page first drew it, and the source's refunds are put back through the page. The page
// passes the shared checks (axe, 360 pixels wide, the policy) under the console watch.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin this page is for: a system admin, who may change settings. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** The development payment plugin, by the name its row shows. */
const PLUGIN = 'SamplePayments';

/** The matrix as the page first drew it, which afterEach puts back. */
let matrixBefore = null;

test.afterEach(async ({ request }) => {
    if (matrixBefore !== null) {
        await runFixture(request, 'setting', 'set', { name: 'paymentsPluginUses', value: matrixBefore });
        matrixBefore = null;
    }
});

/**
 * Press a control of the page, give the reauthentication, and wait for the notice that it was saved.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} control The control.
 * @param {{ authenticatorSecret: string, recoveryCodes: string[] }} admin Who gives the reauthentication.
 * @param {string|RegExp} saved What the notice says.
 */
async function pressAndConfirm(page, control, admin, saved) {
    await control.click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(saved);
}

test('the development plugin is given a Yes for single payments, Priority 1, and a source\'s refunds are set', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/paymentSettings' });
    await openPage(page, '/admin/paymentSettings');
    await expect(page.getByRole('heading', { name: 'Payment settings', level: 1 })).toBeVisible();
    matrixBefore = JSON.parse(await page.locator('#paymentUses input[name="matrix"]').first().inputValue());

    const row = () => page.getByTestId('paymentPlugin').filter({ hasText: PLUGIN });
    const single = () => row().getByRole('switch', { name: /Single payments/ });
    if ((await single().getAttribute('aria-checked')) === 'true') {
        await pressAndConfirm(page, single(), admin, 'The payment settings are saved.');
        await expect(single()).toHaveAttribute('aria-checked', 'false');
    }
    await pressAndConfirm(page, single(), admin, 'The payment settings are saved.');
    await expect(single()).toHaveAttribute('aria-checked', 'true');

    const priority = () => row().getByRole('combobox', { name: /^Priority, Single payments/ });
    if (await priority().count() > 0 && (await priority().inputValue()) !== '1') {
        await priority().selectOption('1');
        await answerReauthentication(page, admin);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The payment settings are saved.');
        await expect(priority()).toHaveValue('1');
    }

    const source = page.getByTestId('importSource').first();
    await expect(source).toBeVisible();
    const choice = source.getByRole('combobox');
    const chosenBefore = await choice.inputValue();
    await choice.selectOption('');
    await pressAndConfirm(page, source.getByRole('button', { name: /^Save/ }), admin, /payments are not refunded here\.$/);
    await expect(page.getByTestId('importSource').first().getByRole('combobox')).toHaveValue('');

    if (chosenBefore !== '') {
        await page.getByTestId('importSource').first().getByRole('combobox').selectOption(chosenBefore);
        await pressAndConfirm(page, page.getByTestId('importSource').first().getByRole('button', { name: /^Save/ }), admin, /payments are refunded is saved\.$/);
    }
});
