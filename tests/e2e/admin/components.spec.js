// The admin face's smoke, on a desktop: the component page in the admin layout, which shows every
// component the admin screens use, and in the kit's own shell for the admin area (docs/design.md D168).
// Then what the kit's parts do on a wide screen: the menu down the side opens a group in place, the
// switch marks the admin side, the account menu opens and Escape closes it (assets/menu.js), a group of
// the menu along the top drops down and a press elsewhere closes it, and the calendar's chips and views
// are links.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the component page in the admin layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/admin');

smokeTest('the component page in the kit\'s admin shell passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/shell/admin');

test('the admin menu stands down the side with the group of the page open, and a closed group opens in place', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    const menu = page.getByTestId('adminNavigation');
    await expect(menu).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Home' })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: 'Memberships' })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Jobs' })).toBeHidden();

    await menu.locator('summary', { hasText: 'System' }).click();
    await expect(menu.getByRole('link', { name: 'Jobs' })).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Memberships' })).toBeVisible();
});

test('the switch in the header marks the admin side and leads to the member side', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    const switcher = page.getByTestId('areaSwitch');
    await expect(switcher).toBeVisible();
    await expect(page.getByTestId('areaSwitchInMenu')).toBeHidden();
    await expect(switcher.getByRole('link', { name: 'Admin' })).toHaveAttribute('aria-current', 'true');

    await switcher.getByRole('link', { name: 'Public' }).click();
    await expect(page).toHaveURL(/\/components\/shell\/member$/);
    await expect(page.getByTestId('areaSwitch').getByRole('link', { name: 'Public' })).toHaveAttribute('aria-current', 'true');
});

test('the account menu opens under the name and closes on Escape and on a press elsewhere', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    const account = page.getByTestId('accountMenu');
    const opener = account.locator('summary');
    const security = account.getByRole('link', { name: 'Sign-in and security' });
    await expect(security).toBeHidden();

    await opener.click();
    await expect(security).toBeVisible();
    await expect(account.getByText('someone@example.org')).toBeVisible();
    await expect(account.getByRole('button', { name: 'Sign out' })).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(security).toBeHidden();

    await opener.click();
    await expect(security).toBeVisible();
    await page.getByRole('heading', { name: 'Components', level: 1 }).click();
    await expect(security).toBeHidden();
});

test('a group of the menu along the top drops down and closes when another part of the page is pressed', async ({ page }) => {
    await openPage(page, '/components/shell/member');

    const menu = page.getByTestId('portalNavigation');
    const account = menu.getByRole('link', { name: 'Account' });
    await expect(account).toBeHidden();

    await menu.locator('summary', { hasText: 'Membership' }).click();
    await expect(account).toBeVisible();

    await page.getByRole('heading', { name: 'Components', level: 1 }).click();
    await expect(account).toBeHidden();
});

test('the calendar is filtered by chips that are links and shown by views that are links', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    const calendar = page.getByTestId('sampleCalendar');
    await expect(calendar.getByRole('link', { name: /Open night/ })).toBeVisible();

    await calendar.getByRole('link', { name: 'Classes', exact: true }).click();
    await expect(page).toHaveURL(/show=classes/);
    const filtered = page.getByTestId('sampleCalendar');
    await expect(filtered.getByRole('link', { name: 'Classes', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(filtered.getByRole('link', { name: /Introduction to welding/ })).toBeVisible();
    await expect(filtered.getByRole('link', { name: /Open night/ })).toHaveCount(0);

    await filtered.getByRole('link', { name: 'Month', exact: true }).click();
    await expect(page).toHaveURL(/view=month/);
    await expect(page.getByTestId('sampleCalendar').getByRole('link', { name: 'Month', exact: true })).toHaveAttribute('aria-current', 'true');
    await expect(page.getByTestId('sampleCalendar').getByRole('table')).toBeVisible();
});

test('a calendar with nothing on says so, and one filtered to nothing offers everything again', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    await expect(page.getByTestId('emptyCalendar').getByText('Nothing is on the calendar yet.')).toBeVisible();
    const filtered = page.getByTestId('filteredCalendar');
    await expect(filtered.getByText('Nothing matches.')).toBeVisible();
    await expect(filtered.getByRole('link', { name: 'Show everything' })).toBeVisible();
});
