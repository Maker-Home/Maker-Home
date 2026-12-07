// The admin face's smoke, on a desktop: the component page in the admin layout, which shows every
// component the admin screens use, and in the kit's own shell for the admin area (docs/design.md D168).
// Then what the kit's parts do on a wide screen: the switch marks the admin side, the account menu opens
// and Escape closes it (assets/menu.js), and the calendar says when it has nothing on.

import { openPage } from '../helpers/pages.js';
import { smokeTest } from '../helpers/smoke.js';
import { expect, test } from '../helpers/watch.js';

smokeTest('the component page in the admin layout passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/admin');

smokeTest('the component page in the kit\'s admin shell passes the accessibility check, fits 360 pixels, carries the policy, sets one cookie and logs nothing', '/components/shell/admin');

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

test('a calendar with nothing on says so, and one filtered to nothing offers everything again', async ({ page }) => {
    await openPage(page, '/components/shell/admin');

    await expect(page.getByTestId('emptyCalendar').getByText('Nothing is on the calendar yet.')).toBeVisible();
    const filtered = page.getByTestId('filteredCalendar');
    await expect(filtered.getByText('No results.')).toBeVisible();
    await expect(filtered.getByRole('link', { name: 'Show everything' })).toBeVisible();
});
