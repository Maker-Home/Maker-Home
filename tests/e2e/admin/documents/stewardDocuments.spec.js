// A steward writes their own (docs/design.md CNT-7, PRM-5), driven as an area's steward does: from their
// certification's page, New document opens the document form in a modal, starting at the holders of the
// certification, and its save goes on to the new document's page; there the steward edits its text in a
// modal that closes into the page redrawn in place, while Delete and the menu's button are drawn disabled,
// since their roles do not manage documents; and back on the certification's page its card Documents
// lists the new one.
//
// The steward is made by the fixture's method `steward`: an admin whose role manages certifications in one
// area alone, with a certification of that area named with the spec's own word.
//
// The specs share one database, so each names what it makes with a word of its own.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { makeAdmin, ownWord, signIn } from '../adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';

test('a steward makes a procedure from their certification\'s page and edits it', async ({ page, request }) => {
    const word = ownWord('saw');
    const steward = await makeAdmin(request, 'adminCertificationDocumentsScreens', 'steward');
    const made = await runFixture(request, 'adminCertificationDocumentsScreens', 'certification', { areaId: steward.area.publicId, name: `Table saw ${word}` });
    const certificationPage = `/admin/certifications/${made.certification.publicId}`;
    await signIn(page, steward, certificationPage);
    const modal = page.getByTestId('modalDialog');
    const title = `Table saw procedure ${word}`;

    await page.getByTestId('certificationDocuments').getByRole('link', { name: 'New document' }).click();
    await expect(modal).toBeVisible();
    await expect(modal.getByLabel('Holders of one certification')).toBeChecked();
    await expect(modal.getByLabel('Show it in the menu')).toHaveCount(0);
    await checkAccessibility(page);
    await modal.getByLabel('Title').fill(title);
    await modal.getByLabel('Body').fill('# Before you start\nKeep the guard on.');
    await modal.getByRole('button', { name: 'Create document' }).click();

    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was created.' })).toBeVisible();
    await expect(page.getByTestId('audience')).toHaveText(`Holders of the certification Table saw ${word}`);
    await expect(page.getByTestId('carriedBy')).toContainText(`Table saw ${word}`);
    await expect(page.getByTestId('changeMenu')).toBeDisabled();
    await expect(page.getByTestId('retirePage')).toBeDisabled();
    await checkAccessibility(page);

    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('editPage').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Body').fill('# Before you start\nKeep the guard on. Use the push stick.');
    await modal.getByRole('button', { name: 'Save' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'The document was saved as version 2.' })).toBeVisible();
    await expect(page.getByTestId('pageBody')).toContainText('Use the push stick.');
    expect(await page.evaluate(() => window.mhNotLoaded === true)).toBe(true);

    await page.getByTestId('carriedBy').getByRole('link', { name: `Table saw ${word}` }).click();
    await expect(page.getByTestId('certificationDocuments')).toContainText(title);
});
