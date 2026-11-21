// An agreement given as a PDF, signed from the profile on a phone (docs/design.md AGR-1, AGR-2, AGR-5,
// POR-9, SEC-17): the sign page draws the version's title, "PDF" and its size, and the link that opens the
// file, directly above the tick, and never the PDF inside the page. The link gives the file as an
// attachment of type PDF that runs nothing, so the device's own viewer opens it and the page stays where it
// is; the member then ticks, types their name and signs, and the profile says it is signed.
//
// The spec needs the fixture `agreementPdfScreens`, whose `member` makes a member who owes an agreement
// whose current version is a PDF, and answers the member and the agreement.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { signIn } from '../../admin/adminSession.js';
import { PASSWORD, openPortalPage } from '../shell/portalPages.js';

test('a member opens a PDF agreement from the profile, opens the PDF and signs it', async ({ page, request }) => {
    const member = await runFixture(request, 'agreementPdfScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal/profile');
    await openPortalPage(page, '/portal/profile');

    await page.getByRole('link', { name: 'Sign it' }).first().click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    const block = modal.getByTestId('versionPdf');
    await expect(block).toContainText(member.title);
    await expect(block).toContainText(/PDF, [0-9.]+ (KB|MB|bytes)/);
    await expect(modal.locator('iframe, embed, object')).toHaveCount(0);
    const link = block.getByTestId('openVersionPdf');
    await expect(link).toHaveText('Open the agreement (PDF)');
    await expect(link).not.toHaveAttribute('target', /.*/);
    await expect(link).not.toHaveAttribute('download', /.*/);

    const file = await page.request.get(await link.getAttribute('href'));
    expect(file.status()).toBe(200);
    expect(file.headers()['content-type']).toBe('application/pdf');
    expect(file.headers()['content-disposition']).toMatch(/^attachment/);
    expect(file.headers()['content-security-policy']).toBe("default-src 'none'; sandbox");
    expect(file.headers()['x-content-type-options']).toBe('nosniff');
    expect((await file.body()).subarray(0, 5).toString()).toBe('%PDF-');
    const opened = page.waitForEvent('download');
    await link.click();
    expect((await opened).suggestedFilename()).toMatch(/\.pdf$/);
    await expect(page).toHaveURL(/\/portal\/profile$/);
    await expect(modal).toBeVisible();

    await modal.getByLabel('I have read this and I agree.').check();
    await modal.getByLabel('Full name').fill(member.name);
    await modal.getByRole('button', { name: 'Sign' }).click();

    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'Signed. It is kept on your profile.' })).toBeVisible();
});
