// An agreement's version given as a PDF (docs/design.md AGR-1, CNT-7), driven as an admin does: a document
// created on the page that writes it and made one that must be signed; its version 2 published on the
// page that writes its text with Type PDF and a PDF file chosen, which the Versions tab marks PDF; then its
// version 3 published as text after it, each save going back to the document's page.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';
import { writeText } from './documentText.js';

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
    await page.getByLabel('Title').fill(title);
    await writeText(page, 'I load the kiln with care.');
    await page.getByLabel('Everyone', { exact: true }).check();
    await page.getByLabel('Show it in the menu').uncheck();
    await page.getByRole('button', { name: 'Create document' }).click();
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();

    await page.getByRole('link', { name: 'Require signing' }).click();
    await expect(modal).toBeVisible();
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('signing')).toHaveText('Must be signed.');

    await page.getByRole('link', { name: 'Publish version 2' }).click();
    await expect(page.getByTestId('bodyType-text')).toBeChecked();
    await expect(page.getByTestId('pdfFile')).toBeHidden();
    await page.getByTestId('bodyType-pdf').check();
    await expect(page.getByTestId('documentEditor')).toBeHidden();
    await expect(page.getByTestId('preview')).toBeHidden();
    await page.getByTestId('pdfFile').setInputFiles({ name: 'kiln.pdf', mimeType: 'application/pdf', buffer: PDF });
    await checkAccessibility(page);
    await page.getByRole('button', { name: 'Publish version 2' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: `Version 2 of ${title} is published. Everyone who signed an earlier version stays current.` })).toBeVisible();

    await page.getByRole('link', { name: 'Publish version 3' }).click();
    await expect(page.getByTestId('bodyType-pdf')).toBeChecked();
    await page.getByTestId('bodyType-text').check();
    await writeText(page, 'I load the kiln with care.\n\nI let it cool before I open it.');
    await page.getByRole('button', { name: 'Publish version 3' }).click();
    await expect(page.getByTestId('notice').filter({ hasText: `Version 3 of ${title} is published.` })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('I let it cool before I open it.');

    await page.getByRole('link', { name: 'Versions' }).click();
    await expect(page.getByTestId('versionPdf')).toHaveCount(1);
    await expect(page.getByTestId('versionRow').nth(1).getByTestId('versionPdf')).toBeVisible();
});
