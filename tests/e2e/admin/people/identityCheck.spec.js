// A person's ID check on their page (docs/design.md MEM-13, MEM-18), at 360 pixels: the card says the person
// is not checked and offers Check ID, whose form opens in the modal with the legal name on record and the
// document types; saved, the card names the check, says the legal name was accepted, and the form then draws
// the name disabled. The card is redrawn in place, with no load of the page. The page passes the accessibility check and does not scroll sideways.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

test('an ID check is recorded from the card in the modal and locks the legal name, at 360 pixels', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const name = ownWord('Checked');
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name });
    await page.setViewportSize({ width: NARROWEST, height: 740 });

    await openAdminPage(page, `/admin/people/${person.publicId}`);
    const card = page.getByTestId('identityChecks');
    await expect(card.getByTestId('notChecked')).toHaveText('Not checked.');
    await card.getByRole('link', { name: 'Check ID' }).click();

    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByTestId('identityCheckForm')).toBeVisible();
    await expect(modal.getByLabel('Legal name')).toHaveValue(name);
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);
    await modal.getByLabel('Document type').selectOption({ label: 'Passport' });
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await modal.getByRole('button', { name: 'Record' }).click();

    await expect(page.getByTestId('notice').filter({ hasText: 'ID check recorded.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(card.getByTestId('newestCheck')).toContainText('Passport');
    await expect(card.getByTestId('legalNameLocked')).toBeVisible();
    await checkNoSidewaysScroll(page);
    await checkAccessibility(page);

    await card.getByRole('link', { name: 'Check ID' }).click();
    await expect(modal.getByLabel('Legal name')).toBeDisabled();
    await expect(modal.getByText('An earlier ID check accepted this name. An admin who may correct names changes it.')).toBeVisible();
});
