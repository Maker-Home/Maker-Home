// Recording an agreement signed on paper (docs/design.md AGR-7, D317), on a desktop: the person's Agreements
// card leads by a plain link to the page Record a paper signature, an act's page under the record head with
// Back alone to the person and Record where Save stands; a form without its version comes back to the page
// with the field marked and what was typed kept; with the scan chosen, Record goes to the person's page,
// which says it was recorded and offers the scan to download. Then at 360 pixels the page does not scroll
// sideways. It needs an agreement that must be signed: where the database holds none, the case is skipped.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** A PDF's first bytes, and some more. */
const SCAN = { name: 'paper.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.7\nscan') };

/**
 * Yesterday, as a date field takes it.
 *
 * @returns {string} The day, year-month-day.
 */
function yesterday() {
    const day = new Date();
    day.setDate(day.getDate() - 1);
    return day.toISOString().slice(0, 10);
}

test('a paper signature is recorded on its own page, opened from the person\'s Agreements card', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Papered');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    await page.getByTestId('agreements').getByTestId('recordPaper').click();
    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}/paperSignatures/new`));
    await expect(page.getByTestId('modalDialog')).toBeHidden();
    const head = page.getByTestId('recordHead');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Record a paper signature');
    await expect(head.getByTestId('save')).toHaveText('Record');
    await expect(head.getByTestId('save')).toBeEnabled();
    await expect(head.getByTestId('back')).toHaveAttribute('title', `Back to ${name}`);
    await expect(head.getByTestId('more')).toHaveCount(0);

    const form = page.getByTestId('paperSignatureForm');
    const agreements = await form.locator('select[name="documentId"] option:not([value=""])').count();
    test.skip(agreements === 0, 'No agreement that must be signed is on record.');
    const first = await form.locator('select[name="documentId"] option:not([value=""])').first().getAttribute('value');
    await form.locator('select[name="documentId"]').selectOption(first ?? '');
    await form.locator('input[name="versionNumber"]').fill('');
    await form.locator('input[name="signedOn"]').fill(yesterday());
    await form.locator('input[name="nameAsSigned"]').fill(name);
    await form.locator('input[name="scan"]').setInputFiles(SCAN);
    // The browser holds back a required field left empty; the page's own check is the server's, so the
    // version is sent as a word the page refuses.
    await form.locator('input[name="versionNumber"]').evaluate((input) => {
        input.removeAttribute('required');
        input.setAttribute('type', 'text');
        input.value = 'two';
    });
    await head.getByTestId('save').click();
    await expect(page.getByTestId('paperSignatureRefused')).toBeVisible();
    await expect(form.locator('input[name="versionNumber"]')).toHaveAttribute('aria-invalid', 'true');
    await expect(form.locator('input[name="nameAsSigned"]')).toHaveValue(name);

    await form.locator('input[name="versionNumber"]').fill('1');
    await form.locator('input[name="scan"]').setInputFiles(SCAN);
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The paper signature was recorded with its scan.' })).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`/admin/people/${person.publicId}$`));
    await expect(page.getByTestId('agreements').getByTestId('downloadScan').first()).toBeVisible();

    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await openAdminPage(page, `/admin/people/${person.publicId}/paperSignatures/new`);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
});
