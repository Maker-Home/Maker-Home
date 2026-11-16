// The link in a message asking a member to save a card (docs/design.md PAY-49, SEC-32, D130, D227), on a
// request the saveLinkScreens fixture makes with its link: opening the link changes nothing and leaves an
// address with no secret; the page names nobody and says what saving a card agrees to; one press saves
// the card in the development plugin's fields and charges nothing; and the Payments page, which reads the
// server, shows the card saved. A link that does not work says so plainly.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

test('opening the link changes nothing, and the press saves the card and charges nothing', async ({ page, request }) => {
    const made = await runFixture(request, 'saveLinkScreens', 'saveLink', { password: PASSWORD });
    const link = new URL(made.saveLink, stage.frontendUrl);

    const answer = await page.goto(link.toString());
    expect(answer?.status()).toBe(200);
    expect(page.url()).not.toContain(link.searchParams.get('link'));
    await expect(page.getByTestId('saveLinkAgrees')).toContainText('charges it for the dues of the member this link was sent to');
    await expect(page.getByTestId('saveLink')).not.toContainText(made.person.name);
    await openPage(page, new URL(page.url()).pathname);

    await page.getByTestId('saveLinkSave').click();
    await expect(page.getByLabel('Test outcome')).toBeVisible();
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();
    await expect(page.getByTestId('checkoutSucceeded')).toContainText('Your card is saved. Nothing was charged.');

    await signIn(page, made, '/portal/payments');
    await expect(page.getByTestId('paymentsMethodHints')).toBeVisible();
});

test('a link that does not work says so plainly', async ({ page }) => {
    await page.goto('/saveCard?link=aSecretThatNamesNoLinkAtAllOfAnyKnownLength0123456');

    await expect(page.getByTestId('saveLinkNotWorking')).toBeVisible();
    expect(new URL(page.url()).pathname).toBe('/saveCard/notWorking');
});
