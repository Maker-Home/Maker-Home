// Links, on a phone (docs/design.md EVT-11, POR-12): an instructor of a sample class opens Links from the
// card's foot, the form opens in the modal, they add a link with Add link, a title and a web address, and
// press Save; the card's head then names the link after the course's documents, opening in a new tab, with
// no load of the page. An address without http:// or https:// is refused at its row in the server's words.
// The page does not scroll sideways at 360 pixels. Nothing fetches the address.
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

test('an instructor adds a link to the class from the card and the card names it', async ({ page, request }) => {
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
    await page.getByTestId('classLinks').click();

    const form = page.getByTestId('classLinksForm');
    await expect(form).toContainText(`${night.event.title}. Only the people registered see them`);
    await checkNoSidewaysScroll(page);
    const row = form.getByTestId('classLinkRow').last();
    await row.getByTestId('classLinkTitleField').fill('Slides');
    await row.getByTestId('classLinkAddressField').fill('slides.example.org/night');
    await form.getByRole('button', { name: 'Save' }).click();
    await expect(form.locator('.invalid-feedback[id$="-address-error"]')).toHaveText('Enter a web address that starts with http:// or https://.');

    await form.getByTestId('classLinkAddressField').last().fill('https://slides.example.org/night');
    await form.getByRole('button', { name: 'Save' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The links were saved.');
    await expect(page.getByTestId('classLinksForm')).toHaveCount(0);
    const link = page.getByTestId('classDocumentsClassLink');
    await expect(link).toHaveText('Slides');
    await expect(link).toHaveAttribute('href', 'https://slides.example.org/night');
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await checkNoSidewaysScroll(page);
});
