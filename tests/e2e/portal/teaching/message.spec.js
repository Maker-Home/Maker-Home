// Message the class, on a phone (docs/design.md EVT-11, POR-12): an instructor of a sample class opens
// Message the class from the card's foot, the form opens in the modal, they write a subject and a message
// and press Send, and the card's foot says the message is on its way, with no load of the page. The page
// does not scroll sideways at 360 pixels. On a development site the email is written as a text file in
// the developer's own folder, so nothing leaves the machine.
//
// The fixture `openNight` of `adminEventsScreens` makes an open night to come and answers the event; the
// admin is named its instructor first.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../../admin/adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

/** What the browser keeps for the guided tour of the card, kept as taken so it does not start here. */
const CARD_TOUR = { key: 'mhTour.teachingCard', version: '1' };

test.use({ viewport: { width: NARROWEST, height: 740 } });

test('an instructor sends the class a message from the card and reads the notice', async ({ page, request }) => {
    const night = await runFixture(request, 'adminEventsScreens', 'openNight');
    const nightPath = `/admin/events/${night.event.publicId}`;
    await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), CARD_TOUR);
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
    await openPage(page, `${nightPath}/instructors/new?find=${encodeURIComponent(admin.address)}`);
    await page.getByTestId('addThisInstructor').first().click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Instructor added.');

    await openPage(page, `/portal/teaching/${night.event.publicId}`);
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('messageClass').click();

    const form = page.getByTestId('classMessageForm');
    await expect(form).toContainText(`To everyone registered for ${night.event.title}, by email.`);
    await checkNoSidewaysScroll(page);
    await form.getByTestId('messageSubject').fill('Bring safety glasses');
    await form.getByLabel('Message').fill('See you at the start. Wear closed shoes.');
    await form.getByRole('button', { name: 'Send' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Your message is on its way to the people registered.');
    await expect(page.getByTestId('classMessageForm')).toHaveCount(0);
    await expect(page.getByTestId('messageClass')).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await checkNoSidewaysScroll(page);
});
