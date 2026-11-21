// A signature request for an agreement given as a PDF, opened on a phone 360 pixels wide (docs/design.md
// AGR-1, AGR-2, AGR-6, SEC-17): the request's page draws the version's title, "PDF" and its size, and the
// link that opens the file, directly above the form, with no sideways scroll and never the PDF inside the
// page. The file is an attachment that the phone's own viewer opens, and the page stays where it is; the
// person then ticks, types their name and signs.
//
// The spec needs the fixture `agreementPdfScreens`, whose `signatureRequest` makes a signature request of
// an agreement whose current version is a PDF and answers the address of its link and the agreement's title.

import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test.use({ viewport: { width: NARROWEST, height: 780 } });

test('a person opens a signature request\'s link on a phone, opens the PDF and signs', async ({ page, request }) => {
    const made = await runFixture(request, 'agreementPdfScreens', 'signatureRequest');
    await page.goto(made.path);
    await expect(page).toHaveURL(/\/sign\/[A-Za-z0-9]+$/);
    await checkNoSidewaysScroll(page);

    const block = page.getByTestId('versionPdf');
    await expect(block).toContainText(made.title);
    await expect(block).toContainText(/PDF, [0-9.]+ (KB|MB|bytes)/);
    await expect(page.locator('iframe, embed, object')).toHaveCount(0);
    const link = block.getByTestId('openVersionPdf');
    await expect(link).toHaveText('Open the agreement (PDF)');
    const here = page.url();
    const opened = page.waitForEvent('download');
    await link.click();
    expect((await opened).suggestedFilename()).toMatch(/\.pdf$/);
    expect(page.url()).toBe(here);

    await page.getByLabel(/I have read this agreement and I agree to it/).check();
    await page.getByLabel(/Your full legal name/).fill(made.name);
    await page.getByTestId('signingButton').click();

    await expect(page.getByTestId('signingDone')).toBeVisible();
});
