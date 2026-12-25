// A visitor joins a mailing list from the visitor's home, on a phone: an address typed into the card beside
// the calendar, the list chosen where several are open, and Subscribe redrawing the card in place as "Check
// your email." (MSG-3, SEC-16).
//
// The address is the development mail folder's alone: the development email plugin writes there, and
// nothing reaches a real address.

import { runFixture } from '../helpers/fixtures.js';
import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

test('a visitor subscribes from the home\'s card and is told to check their email', async ({ page, request }) => {
    const made = await runFixture(request, 'mailingList', 'subscribed', { openToPublic: true });
    const address = `visitor.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.test`;

    await openPage(page, '/');
    const card = page.getByTestId('listJoinCard');
    await expect(card).toBeVisible();
    const choice = card.locator(`input[type="radio"][value="${made.publicId}"]`);
    if (await choice.count() > 0) {
        await choice.check();
    }
    await card.getByLabel('Email address').fill(address);
    await card.getByRole('button', { name: 'Subscribe' }).click();

    await expect(page.getByTestId('listJoinSent')).toHaveText('Check your email. Open the link in it to confirm.');
    await expect(page).toHaveURL(/\/$/);
    await expect(card.getByRole('button', { name: 'Subscribe' })).toHaveCount(0);
});
