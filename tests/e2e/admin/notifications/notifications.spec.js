// The notifications screens, driven as an admin does (docs/design.md NTF-1, MSG-2, D201): the catalogue,
// and one notification's long version previewed in place without saving. Every page passes the shared
// checks under the console watch.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

test('the catalogue opens and a notification previews wording that is not saved', async ({ page }) => {
    await openPage(page, '/admin/notifications');
    await page.getByTestId('notification').first().getByRole('link').click();
    await openPage(page, new URL(page.url()).pathname);
    const body = page.getByRole('textbox', { name: 'Message' }).first();
    const saved = await body.inputValue();
    const unsaved = `${saved} A line that is only previewed.`;

    await body.fill(unsaved);
    await page.getByTestId('more').locator(':scope > summary').click();
    await page.getByRole('button', { name: /^Preview the / }).first().click();

    await expect(page.getByTestId('preview')).toContainText('A line that is only previewed.');
    await expect(page.getByRole('textbox', { name: 'Message' }).first()).toHaveValue(unsaved);
    await page.reload();
    await expect(page.getByRole('textbox', { name: 'Message' }).first()).toHaveValue(saved);
});
