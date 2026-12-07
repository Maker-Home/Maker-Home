// A visitor joins a mailing list from the visitor's home (docs/design.md MSG-3, SEC-16). A fixture makes a
// list open to the public. On two phones' widths the visitor types an address at example.test into the
// card beside the calendar, chooses the list where several are open, presses Subscribe and sees the card
// redrawn in place as "Check your email." The address is the development mail folder's alone: the
// development email plugin writes there, and nothing reaches a real address.

import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// The home is opened and checked at two widths, each about five seconds on the stage: more than ten hold.
test.describe.configure({ timeout: 30_000 });

/** The two phones' widths the card is used at. */
const WIDTHS = [NARROWEST, 412];

for (const width of WIDTHS) {
    test(`a visitor subscribes from the home's card at ${width} pixels wide and is told to check their email`, async ({ page, request }) => {
        const made = await runFixture(request, 'mailingList', 'subscribed', { openToPublic: true });
        const address = `visitor.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.test`;
        await page.setViewportSize({ width, height: 800 });

        await openPage(page, '/');
        await checkNoSidewaysScroll(page);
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
}
