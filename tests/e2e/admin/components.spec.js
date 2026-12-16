// The smoke of Frontend components, on a desktop: the overview, each group's page of the kit and each page
// of the theme's elements, all in the reference's own shell, which together show every component the
// screens use, and the overview in the kit's own shell for the admin area (docs/design.md D168).
// Then what the kit's parts do on a wide screen: the reference's menu marks the page shown, the switch
// marks the admin side, the account menu opens and Escape closes it (assets/menu.js), and the calendar
// says when it has nothing on.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('Frontend components passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components');

for (const group of ['start', 'pages', 'lists', 'forms', 'cards', 'telling', 'navigation', 'flows', 'calendar']) {
    smokeTest(`the kit's page of the group ${group} passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing`, `/components/${group}`);
}

for (const group of ['base', 'layout', 'components', 'forms']) {
    smokeTest(`the theme's page of the group ${group} passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing`, `/components/theme/${group}`);
}

smokeTest('the component page in the kit\'s admin shell passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/shell/admin');

test('the reference\'s menu stands down the side, marks the page shown and opens its section', async ({ page }) => {
    await openPage(page, '/components/lists');

    const menu = page.getByTestId('referenceNavigation');
    await expect(menu).toBeVisible();
    await expect(menu.getByRole('link', { name: 'Lists', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByRole('link', { name: /^Roster/ })).toBeHidden();

    await menu.locator('summary', { hasText: 'Sample pages' }).click();
    await expect(menu.getByRole('link', { name: /^Roster/ })).toContainText('member layout');
    await menu.locator('summary', { hasText: 'Theme' }).click();
    await menu.getByRole('link', { name: 'Forms', exact: true }).click();
    await expect(page).toHaveURL(/\/components\/theme\/forms$/);
    await expect(page.getByTestId('referenceNavigation')).toBeVisible();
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
    const opener = account.locator(':scope > summary');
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

test('a calendar with nothing on says so, and one filtered to nothing offers everything again', async ({ page }) => {
    await openPage(page, '/components/calendar');

    await expect(page.getByTestId('emptyCalendar').getByText('Nothing is on the calendar yet.')).toBeVisible();
    const filtered = page.getByTestId('filteredCalendar');
    await expect(filtered.getByText('No results.')).toBeVisible();
    await expect(filtered.getByRole('link', { name: 'Show everything' })).toBeVisible();
});
