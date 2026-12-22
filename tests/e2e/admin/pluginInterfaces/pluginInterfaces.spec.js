// The admin's Plugin interfaces pages (docs/design.md INT-19, ADM-20): the index lists the capabilities,
// each leading to its interface's own page, where a typed object in a method's signature leads to the
// object's card; a browser nobody is signed in through is sent to sign in.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

test('the index leads to an interface, and a signature there leads to its object', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    await openPage(page, '/admin/plugin-interfaces');

    await expect(page.getByRole('heading', { level: 1, name: 'Plugin interfaces' })).toBeVisible();
    await page.getByTestId('capabilities').getByRole('link', { name: 'paymentInterface' }).click();
    await expect(page).toHaveURL(/\/admin\/plugin-interfaces\/paymentInterface$/);
    await expect(page.getByRole('heading', { level: 1, name: 'paymentInterface' })).toBeVisible();
    await page.getByTestId('interfaceCard').getByRole('link', { name: 'PaymentChargeRequest' }).first().click();
    await expect(page).toHaveURL(/#object-PaymentChargeRequest$/);
    await expect(page.locator('#object-PaymentChargeRequest')).toBeInViewport();
});

test('a browser nobody is signed in through is sent to sign in', async ({ page }) => {
    await page.goto('/admin/plugin-interfaces');
    await expect(page).toHaveURL(/\/sign-in\?returnTo=/);
});
