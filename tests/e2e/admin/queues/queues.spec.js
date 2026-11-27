// A queue's items (docs/design.md QUE-2), on a desktop: taking an item, taking it again to keep it,
// adding a note and letting it go, each read back from the items as they were redrawn in place and from
// the API's answer behind it, with a notice; a mark set on the window survives every press, so the page
// was not loaded again (docs/codingStandards.md, Pages; public/assets/parts.js); and a queue's settings
// (QUE-3, QUE-4) changed and put back.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an item is taken, given a note and let go', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Young');
    await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name });

    const notice = (words) => page.getByTestId('notice').filter({ hasText: words });
    const notLoaded = () => page.evaluate(() => window.mhNotLoaded === true);
    await openPage(page, '/admin/queues/guardianMissing?taken=no');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    let item = page.getByTestId('queueItem').filter({ hasText: name });
    await item.getByRole('button', { name: 'Take it' }).click();
    await expect(notice('The item is yours.')).toBeVisible();
    expect(await notLoaded(), 'no load of the page').toBe(true);

    await openPage(page, '/admin/queues/guardianMissing?taken=yes');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    item = page.getByTestId('queueItem').filter({ hasText: name });
    await expect(item.getByTestId('takenBy')).not.toHaveText('Nobody');
    await item.getByRole('button', { name: 'Keep it' }).click();
    await expect(notice('The item is yours.')).toBeVisible();
    item = page.getByTestId('queueItem').filter({ hasText: name });
    await expect(item.getByTestId('takeLapses')).toBeVisible();
    await item.getByLabel('Add a note').fill('Called the family.');
    await item.getByRole('button', { name: 'Add the note' }).click();
    await expect(notice('The note was added.')).toBeVisible();
    item = page.getByTestId('queueItem').filter({ hasText: name });
    await expect(item.getByTestId('notes')).toContainText('Called the family.');

    await item.getByRole('button', { name: 'Let it go' }).click();
    await expect(notice('You let go of the item.')).toBeVisible();
    expect(await notLoaded(), 'no load of the page').toBe(true);
    await openPage(page, '/admin/queues/guardianMissing?taken=no');
    await expect(page.getByTestId('queueItem').filter({ hasText: name }).getByTestId('takenBy')).toHaveText('Nobody');
});

test('a queue\'s settings are changed from the list of queues and put back', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/queues');
    await page.getByTestId('queueSettings-goneQuiet').getByRole('link', { name: 'Gone quiet' }).click();
    await expect(page.getByRole('dialog', { name: 'Gone quiet: settings' })).toBeVisible();
    // The form's own page, as it is with script off, passes the checks and is the one changed here.
    await openPage(page, '/admin/queues/goneQuiet/settings');
    const form = page.getByTestId('queueSettingsForm');
    const before = await form.getByRole('radio', { checked: true }).getAttribute('value');
    try {
        await form.getByLabel('A daily summary').check();
        await form.getByRole('button', { name: 'Save the settings' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(before === 'dailySummary' ? 'Nothing was changed.' : 'The queue\'s settings were saved.');
        // Each page passed its checks above; it is opened again only to read what was saved.
        await page.goto('/admin/queues/goneQuiet/settings');
        await expect(page.getByTestId('queueSettingsForm').getByLabel('A daily summary')).toBeChecked();
        await page.goto('/admin/queues');
        await expect(page.getByTestId('queueSettings-goneQuiet')).toContainText('Sends a daily summary to chat');
    } finally {
        await page.goto('/admin/queues/goneQuiet/settings');
        await page.getByTestId('queueSettingsForm').locator(`input[name="mode"][value="${before}"]`).check();
        await page.getByTestId('queueSettingsForm').getByRole('button', { name: 'Save the settings' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();
    }
});
