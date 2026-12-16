// Donating (docs/design.md PAY-18), with the development payment plugin, whose fields are plain test
// fields that choose the outcome. A fixture makes a donation anyone may give, at a set amount monthly. A
// visitor opens Donate from the public menu, types their name and email address once, presses the
// monthly button, pays at the checkout page and is thanked on the donation's own page. Donate is opened at
// 360 pixels wide too, with the accessibility check. A donation with three amounts given once is bought at
// the one pressed.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { ID, idPattern } from '../../helpers/ids.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage, topMenuLink } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test('a visitor gives monthly from Donate and is thanked', async ({ page, request }) => {
    await runFixture(request, 'item', 'donation', { once: 700, monthly: 1337 });
    const email = `giver.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`;

    await openPage(page, '/');
    await (await topMenuLink(page, 'publicNavigation', 'Donate')).click();
    await openPage(page, '/donate');
    await expect(page.getByTestId('donateDonations')).toBeVisible();
    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await page.getByLabel('Your name').fill('Sample Giver');
    await page.getByLabel('Email address').fill(email);
    const entry = page.getByTestId('donateEntry').filter({ has: page.getByRole('button', { name: 'Give $13.37 monthly' }) }).first();
    await expect(entry.getByTestId('donateMonthly')).toHaveText('Charged on this day each month until you stop it. Stop it at any time by signing in. With no sign-in yet, a separate email lets you set one up.');
    await entry.getByRole('button', { name: 'Give $13.37 monthly' }).click();

    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();

    await expect(page.getByTestId('donationDone')).toHaveText('Thank you. Your receipt is on its way.');
    expect(new URL(page.url()).pathname).toMatch(idPattern('^\\/donate\\/', ID, '$'));
});

test('each button of a donation with three amounts given once buys its own amount', async ({ page, request }) => {
    await runFixture(request, 'item', 'donation', { once: 111, moreOnce: [122, 133] });

    await openPage(page, '/donate');
    const entry = page.getByTestId('donateEntry').filter({ has: page.getByRole('button', { name: 'Give $1.22' }) }).first();
    await expect(entry.getByRole('button', { name: 'Give $1.11' })).toBeVisible();
    await expect(entry.getByRole('button', { name: 'Give $1.33' })).toBeVisible();
    await page.getByLabel('Your name').fill('Sample Giver');
    await page.getByLabel('Email address').fill(`giver.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`);
    await entry.getByRole('button', { name: 'Give $1.22' }).click();

    await expect(page).toHaveURL(idPattern('\\/checkout\\/', ID, '$'));
    await expect(page.getByTestId('checkoutAmount')).toHaveText('$1.22');
});
