// The admin home (docs/design.md QUE-1), on a desktop: the menu, which offers what the API says the admin
// may do, in its groups, with the switch to the member's pages and the account menu in the header.

import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { menuLink, menuOffers, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('the menu is in groups, each closed on the home, the page\'s group open elsewhere, and the switch and the account menu are in the header', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    await openPage(page, '/admin');
    const menu = page.getByTestId('adminNavigation');

    await expect(menu.getByRole('link', { name: 'Home', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(menu.getByTestId('menuGroup-money')).not.toHaveAttribute('open');
    await expect(menu.getByTestId('menuGroup-setUp')).not.toHaveAttribute('open');
    await expect(menu.getByRole('link', { name: 'Plans', exact: true })).toBeHidden();
    expect(await menuOffers(page, 'Plans')).toBe(1);
    expect(await menuOffers(page, 'Sign-in sessions')).toBe(0);

    await (await menuLink(page, 'Roles')).click();
    await expect(page).toHaveURL(/\/admin\/roles$/);
    await expect(page.getByTestId('adminNavigation').getByTestId('menuGroup-setUp')).toHaveAttribute('open', '');
    await expect(page.getByTestId('adminNavigation').getByTestId('menuGroup-money')).not.toHaveAttribute('open');

    const areaSwitch = page.getByTestId('areaSwitch');
    await expect(areaSwitch.getByRole('link', { name: 'Admin' })).toHaveAttribute('aria-current', 'true');
    const account = page.getByTestId('accountMenu');
    await account.locator(':scope > summary').click();
    await expect(account.getByRole('link', { name: 'Profile' })).toBeVisible();
    await expect(account.getByRole('button', { name: 'Sign out' })).toBeVisible();
    await account.getByTestId('signInAndSecurity').click();
    await expect(page).toHaveURL(/\/portal\/security\/sign-in$/);

    await openPage(page, '/admin');
    await page.getByTestId('areaSwitch').getByRole('link', { name: 'Public' }).click();
    await expect(page).toHaveURL(/\/portal$/);
});

test.describe('on a phone, with script off', () => {
    test.use({ viewport: { width: 360, height: 740 }, javaScriptEnabled: false });

    test('the menu opens from the header, with the switch first', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);
        const menu = page.getByTestId('adminNavigation');

        await expect(menu).toBeHidden();
        await page.getByRole('link', { name: 'Show the menu' }).click();
        await expect(menu).toBeVisible();
        await expect(menu.getByTestId('areaSwitchInMenu')).toBeVisible();
        await expect(page.getByTestId('areaSwitch')).toBeHidden();
        await (await menuLink(page, 'Jobs')).click();
        await expect(page).toHaveURL(/\/admin\/jobs$/);
    });
});
