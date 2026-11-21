// An agreement's version given as a PDF (docs/design.md AGR-1, CNT-7), driven as an admin does: a document
// created through the modal over the list and made one that must be signed; its version 2 published from
// its Text card with Type PDF and a PDF file chosen, which the Versions tab marks PDF; then its version 3
// published as text after it. Each press acts in place (public/assets/parts.js), so a mark set on the
// window before it survives.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the documents and the agreements: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/documents' };

/** A small PDF, whole: one empty page. */
const PDF = Buffer.from(
    '%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n'
    + '3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n',
);

test('an admin publishes a version of an agreement as a PDF, then a text version after it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const title = `Kiln form ${ownWord('pdf')}`;
    const modal = page.getByTestId('modalDialog');

    await page.getByRole('link', { name: 'Create document' }).click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Title').fill(title);
    await modal.getByLabel('Body').fill('I load the kiln with care.');
    await modal.getByLabel('Everyone', { exact: true }).check();
    await modal.getByLabel('Show it in the menu').uncheck();
    await modal.getByRole('button', { name: 'Create document' }).click();
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();

    await page.getByRole('link', { name: 'Require signing' }).click();
    await expect(modal).toBeVisible();
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('signing')).toHaveText('Must be signed.');

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByRole('link', { name: 'Publish version 2' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Text', { exact: true })).toBeChecked();
    await expect(modal.getByTestId('pdfFile')).toBeHidden();
    await modal.getByLabel('PDF', { exact: true }).check();
    await expect(modal.getByLabel('Body')).toBeHidden();
    await expect(modal.getByTestId('preview')).toBeHidden();
    await modal.getByTestId('pdfFile').setInputFiles({ name: 'kiln.pdf', mimeType: 'application/pdf', buffer: PDF });
    await checkAccessibility(page);
    await modal.getByRole('button', { name: 'Publish version 2' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: `Version 2 of ${title} is published. Everyone who signed an earlier version stays current.` })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await page.getByRole('link', { name: 'Publish version 3' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('PDF', { exact: true })).toBeChecked();
    await modal.getByLabel('Text', { exact: true }).check();
    await modal.getByLabel('Body').fill('I load the kiln with care.\nI let it cool before I open it.');
    await modal.getByRole('button', { name: 'Publish version 3' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: `Version 3 of ${title} is published.` })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('I let it cool before I open it.');

    await page.getByRole('link', { name: 'Versions' }).click();
    await expect(page.getByTestId('versionPdf')).toHaveCount(1);
    await expect(page.getByTestId('versionRow').nth(1).getByTestId('versionPdf')).toBeVisible();
});
