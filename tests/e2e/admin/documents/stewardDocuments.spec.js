// A steward writes their own (docs/design.md CNT-7, PRM-5), driven as an area's steward does: from their
// certification's page, New document opens the page that writes a document, starting at the holders of
// the certification, and its save goes on to the new document's page; there Delete is drawn disabled, and
// the steward edits its text on the page that writes it, whose menu's tick is drawn disabled, since their
// roles do not manage documents, and whose save goes back to the document's page; and back on the
// certification's page its card Documents lists the new one.
//
// The steward is made by the fixture's method `steward`: an admin whose role manages certifications in one
// area alone, with a certification of that area named with the spec's own word.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { makeAdmin, ownWord, signIn } from '../adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { writeText } from './documentText.js';

test('a steward makes a procedure from their certification\'s page and edits it', async ({ page, request }) => {
    const word = ownWord('saw');
    const steward = await makeAdmin(request, 'adminCertificationDocumentsScreens', 'steward');
    const made = await runFixture(request, 'adminCertificationDocumentsScreens', 'certification', { areaId: steward.area.publicId, name: `Table saw ${word}` });
    const certificationPage = `/admin/certifications/${made.certification.publicId}`;
    await signIn(page, steward, certificationPage);
    const title = `Table saw procedure ${word}`;

    await page.getByTestId('certificationDocuments').getByRole('link', { name: 'New document' }).click();
    await expect(page.getByLabel('Holders of one certification')).toBeChecked();
    await expect(page.getByLabel('Show it in the menu')).toHaveCount(0);
    await checkAccessibility(page);
    await page.getByLabel('Title').fill(title);
    await writeText(page, '# Before you start\nKeep the guard on.');
    await page.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was created.' })).toBeVisible();
    await expect(page.getByTestId('audience')).toHaveText(`Holders of the certification Table saw ${word}`);
    await expect(page.getByTestId('carriedBy')).toContainText(`Table saw ${word}`);
    await expect(page.getByTestId('retirePage')).toBeDisabled();
    await checkAccessibility(page);

    await page.getByTestId('editPage').click();
    await expect(page.getByTestId('documentInMenu')).toBeDisabled();
    await writeText(page, '# Before you start\nKeep the guard on. Use the push stick.');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was saved as version 2.' })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('Use the push stick.');

    await page.getByTestId('carriedBy').getByRole('link', { name: `Table saw ${word}` }).click();
    await expect(page.getByTestId('certificationDocuments')).toContainText(title);
});
