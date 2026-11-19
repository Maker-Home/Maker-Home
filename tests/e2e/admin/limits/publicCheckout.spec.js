// The admin's public checkout page, driven as an admin does (docs/design.md SEC-12, SEC-29): pausing
// public checkout with a reason in the modal over the page, a visitor's pay link then saying that payments
// cannot be accepted, and resuming it with one press, after which the visitor can pay again. Pausing
// closes every public checkout on the stage, so the test resumes it whatever happens.

import { PASSWORD, openAdminPage, signInAsAdmin } from '../adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test('public checkout is paused, a visitor is told, and it is resumed', async ({ page, request, newContext }) => {
    await signInAsAdmin(page, request, { path: '/admin/limits/checkout' });
    const made = await runFixture(request, 'memberPaymentsScreens', 'payLink', { password: PASSWORD });
    const visitor = await (await newContext()).newPage();

    await openAdminPage(page, '/admin/limits/checkout');
    await expect(page.getByTestId('checkoutStatus')).toBeVisible();
    try {
        await page.getByTestId('openPauseForm').click();
        const modal = page.getByTestId('modalDialog');
        await expect(modal.getByRole('heading', { name: 'Pause checkout' })).toBeVisible();
        await modal.getByLabel('Reason').fill(`Declines from many addresses ${Date.now()}`);
        await modal.getByRole('button', { name: 'Pause checkout', exact: true }).click();
        await expect(modal).toBeHidden();
        await expect(page.getByTestId('notice')).toContainText('Public checkout is paused.');
        await expect(page.getByTestId('checkoutStatus')).toHaveText('Paused');
        await expect(page.getByTestId('checkoutWhy')).toHaveText('An admin paused it.');

        await visitor.goto(new URL(made.payLink, stage.frontendUrl).toString());
        await expect(visitor.getByTestId('payLinkGuard')).toContainText('Payments cannot be accepted here just now.');
        await expect(visitor.getByTestId('payLinkPay')).toHaveCount(0);
    } finally {
        await openAdminPage(page, '/admin/limits/checkout');
        if (await page.getByTestId('resumeForm').count() > 0) {
            await page.getByTestId('resumeForm').getByRole('button', { name: 'Resume checkout' }).click();
        }
    }

    await expect(page.getByTestId('notice')).toHaveText('Public checkout is resumed.');
    await expect(page.getByTestId('openPauseForm')).toBeVisible();
    await visitor.reload();
    await expect(visitor.getByTestId('payLinkPay')).toBeVisible();
});
