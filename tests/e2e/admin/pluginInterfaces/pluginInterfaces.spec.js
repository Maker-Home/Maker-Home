// The admin's Plugin interfaces page (docs/design.md INT-19, ADM-20): drawn from the server's plugin
// interfaces, it lists the capabilities, and a typed object in a method's signature leads to the object's
// card; a browser nobody is signed in through is sent to sign in.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

test('the page lists the capabilities and a signature leads to its object', async ({ page, request }) => {
    // The page draws every interface and object the server has, and axe reads it whole twice.
    test.setTimeout(30_000);
    await signInAsAdmin(page, request);
    await openPage(page, '/admin/plugin-interfaces');

    await expect(page.getByRole('heading', { level: 1, name: 'Plugin interfaces' })).toBeVisible();
    await expect(page.getByTestId('capabilities')).toContainText('paymentInterface');
    const payment = page.getByTestId('capabilityCard').filter({ has: page.locator('#interface-paymentInterface') });
    await payment.getByRole('link', { name: 'PaymentChargeRequest' }).first().click();
    await expect(page).toHaveURL(/#object-PaymentChargeRequest$/);
    await expect(page.locator('#object-PaymentChargeRequest')).toBeInViewport();
});

test('a browser nobody is signed in through is sent to sign in', async ({ page }) => {
    await page.goto('/admin/plugin-interfaces');
    await expect(page).toHaveURL(/\/sign-in\?returnTo=/);
});
