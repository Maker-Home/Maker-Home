// The admin's Reports screens (docs/design.md REP-1 to REP-9, ADM-1), on a desktop and at 360 pixels: the
// people report found in the catalogue and run for today, its rows and definitions read back; a view of it
// saved in the modal and opened again with its filters; its run exported as a file once the admin has
// confirmed it is them, since it holds personal data; and a schedule made for it, to a role, after the same
// confirmation, then deleted from behind the box that asks first.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { fillSecondFactor, menuLink, ownWord, signInAsAdmin } from '../adminSession.js';

test('a report is run, saved as a view, exported and scheduled', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request);
    const viewName = ownWord('View');

    await (await menuLink(page, 'Reports')).click();
    await expect(page).toHaveURL(/\/admin\/reports$/);
    await page.getByRole('link', { name: 'People', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('People');
    await expect(page.getByTestId('definitions')).toBeVisible();

    await page.getByLabel('Standing').selectOption({ index: 1 });
    await page.getByTestId('runReport').click();
    await expect(page).toHaveURL(/\/admin\/reports\/peopleList\/runs\/[A-Za-z0-9]+$/);
    await expect(page.getByTestId('reportResult')).toBeVisible();
    await expect(page.getByTestId('rowCount')).toHaveText(/rows?$/);

    await page.getByTestId('saveView').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(modal.getByTestId('viewKeeps')).toContainText('Standing');
    await modal.getByLabel('Name', { exact: true }).fill(viewName);
    await modal.getByRole('button', { name: 'Save the view' }).click();
    await expect(modal).toBeHidden();
    await expect(page.getByTestId('done')).toHaveText('The view was saved.');
    await expect(page.getByTestId('viewOpen')).toContainText(viewName);
    const chosen = await page.getByLabel('Standing').inputValue();
    expect(chosen).not.toBe('');

    await page.getByTestId('runReport').click();
    await expect(page).toHaveURL(/\/savedViews\/[A-Za-z0-9]+\/runs\/[A-Za-z0-9]+$/);
    await page.getByTestId('exportForm').getByRole('button', { name: 'Export' }).click();
    const dialog = page.getByTestId('confirmDialog');
    await expect(dialog).toBeVisible();
    const region = await fillSecondFactor(dialog, admin);
    const download = page.waitForEvent('download');
    await region.getByRole('button', { name: 'Confirm' }).click();
    expect((await download).suggestedFilename()).not.toBe('');

    await openPage(page, '/admin/reportSchedules');
    await page.getByTestId('newSchedule').click();
    await expect(modal).toBeVisible();
    await modal.getByLabel('Report', { exact: true }).selectOption('peopleList');
    await modal.getByLabel('Saved view').selectOption({ label: `People: ${viewName}` });
    await modal.getByText('Weekly', { exact: true }).click();
    await modal.getByLabel('Role', { exact: true }).selectOption({ index: 1 });
    await modal.getByRole('button', { name: 'Create the schedule' }).click();
    const confirm = page.getByTestId('confirmDialog');
    await expect(confirm).toBeVisible();
    const confirmRegion = await fillSecondFactor(confirm, admin);
    await confirmRegion.getByRole('button', { name: 'Confirm' }).click();
    await expect(page.getByTestId('done')).toHaveText('The schedule was created.');
    const row = page.getByTestId('schedule').filter({ hasText: viewName });
    await expect(row).toContainText('Weekly');
    await expect(row).toContainText('You');

    await row.getByTestId('removeSchedule').getByText('Delete', { exact: true }).click();
    await page.getByRole('button', { name: 'Delete it' }).click();
    await expect(page.getByTestId('done')).toHaveText('The schedule was deleted.');
    await expect(page.getByTestId('schedule').filter({ hasText: viewName })).toHaveCount(0);
});
