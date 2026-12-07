// A task list's tasks (docs/design.md QUE-2), on a desktop, as one table: an item is assigned to the admin,
// given a note in the modal and unassigned, each read back from the rows as they were redrawn in place;
// a mark set on the window survives every press, so the page was not loaded again (docs/codingStandards.md,
// Pages; public/assets/parts.js); and a task list's settings (QUE-3, QUE-4) changed and put back.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('an item is assigned, given a note and unassigned', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Young');
    await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name });

    const notLoaded = () => page.evaluate(() => window.mhNotLoaded === true);
    const row = () => page.getByTestId('task').filter({ hasText: name });
    await openPage(page, '/admin/taskLists/guardianMissing?sort=-since');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await row().getByText('More').click();
    await row().getByTestId('assignToMe').click();
    await expect(row().getByTestId('assignee')).not.toContainText('Unassigned');
    expect(await notLoaded(), 'no load of the page').toBe(true);

    await row().getByTestId('notesLink').click();
    const dialog = page.getByRole('dialog', { name: 'Notes' });
    await dialog.getByLabel('Add a note').fill('Called the family.');
    await dialog.getByRole('button', { name: 'Add' }).click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Note added');
    await expect(row().getByTestId('notesLink')).toHaveText('1 note');

    await row().getByText('More').click();
    await row().getByTestId('unassign').click();
    await expect(row().getByTestId('assignee')).toContainText('Unassigned');
    expect(await notLoaded(), 'no load of the page').toBe(true);
});

test('a task list\'s settings are changed from the page of task lists and put back', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin/taskLists');
    await page.getByTestId('taskListSettings-goneQuiet').getByRole('link', { name: 'Gone quiet' }).click();
    await expect(page.getByRole('dialog', { name: 'Gone quiet: settings' })).toBeVisible();
    // The form's own page, as it is with script off, passes the checks and is the one changed here.
    await openPage(page, '/admin/taskLists/goneQuiet/settings');
    const form = page.getByTestId('taskListSettingsForm');
    const before = await form.getByRole('radio', { checked: true }).getAttribute('value');
    try {
        await form.getByLabel('A daily summary').check();
        await form.getByRole('button', { name: 'Save' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(before === 'dailySummary' ? 'Nothing changed' : 'Settings saved');
        // Each page passed its checks above; it is opened again only to read what was saved.
        await page.goto('/admin/taskLists/goneQuiet/settings');
        await expect(page.getByTestId('taskListSettingsForm').getByLabel('A daily summary')).toBeChecked();
        await page.goto('/admin/taskLists');
        await expect(page.getByTestId('taskListSettings-goneQuiet')).toContainText('Sends a daily summary to chat');
    } finally {
        await page.goto('/admin/taskLists/goneQuiet/settings');
        await page.getByTestId('taskListSettingsForm').locator(`input[name="mode"][value="${before}"]`).check();
        await page.getByTestId('taskListSettingsForm').getByRole('button', { name: 'Save' }).click();
        await expect(page.getByTestId('notices').getByTestId('notice')).toBeVisible();
    }
});
