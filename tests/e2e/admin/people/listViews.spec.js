// A person's own view of the list of people (docs/design.md ADM-1, REP-3), at 360 pixels: the list
// filtered and ordered, saved from the Views menu by Save as new view…, in the modal with script and on
// a page of its own with script off; the list then drawn at the same address with the Views button
// naming the view; the view opened again from the menu, from the list with no filter, by its address;
// and Unshare pressed on its row. The page never scrolls sideways and passes the accessibility check.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

for (const javaScriptEnabled of [true, false]) {
    test.describe(javaScriptEnabled ? 'with script' : 'with script off', () => {
        test.use({ javaScriptEnabled, viewport: { width: NARROWEST, height: 740 } });

        test('a view saved from the list names itself and opens again from the Views menu', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const name = ownWord('Lapsed by name');

            await openPage(page, '/admin/people?standing=lapsed&sort=-name');
            const views = page.getByTestId('views');
            await views.locator('summary').click();
            await views.getByRole('link', { name: 'Save as new view…' }).click();
            const form = javaScriptEnabled ? page.getByTestId('modalDialog') : page.getByTestId('saveListViewForm');
            await expect(form.getByLabel('Name')).toBeVisible();
            await expect(form.getByLabel('Share with everyone who can open this list')).toBeChecked();
            await checkNoSidewaysScroll(page);
            await form.getByLabel('Name').fill(name);
            await form.getByRole('button', { name: 'Save' }).click();

            await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&sort=-name&view=[A-Za-z0-9]+$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText(`View: ${name}`);
            await checkNoSidewaysScroll(page);
            await checkAccessibility(page);

            await openPage(page, '/admin/people');
            await expect(page.getByTestId('views').locator('summary')).toHaveText('Views');
            await page.getByTestId('views').locator('summary').click();
            await page.getByTestId('views').getByRole('link', { name }).click();
            await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&sort=-name&view=[A-Za-z0-9]+$/);
            await expect(page.getByTestId('views').locator('summary')).toHaveText(`View: ${name}`);
            await expect(page.getByTestId('pill-standing').locator('summary')).toHaveText('Standing: Lapsed');
            await checkNoSidewaysScroll(page);

            await page.getByTestId('views').locator('summary').click();
            const row = page.getByTestId('views').locator('.mh-bar__view', { hasText: name });
            await row.getByRole('button', { name: 'Unshare' }).click();
            await page.getByTestId('views').locator('summary').click();
            await expect(page.getByTestId('views').locator('.mh-bar__view', { hasText: name }).getByRole('button', { name: 'Share' })).toBeVisible();
        });
    });
}

test.describe('with script', () => {
    test.use({ viewport: { width: NARROWEST, height: 740 } });

    test('a filter removed is offered again, and a view saves what the bar holds before Apply', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);
        const name = ownWord('Not applied');

        await openPage(page, '/admin/people?hasChatAccount=yes');
        const bar = page.getByTestId('listBar');
        await bar.getByRole('link', { name: /Filters/ }).click();
        const chat = bar.getByTestId('pill-hasChatAccount');
        await chat.locator('summary').click();
        await chat.getByText('Remove filter').click();
        await expect(bar.getByTestId('pill-hasChatAccount')).toHaveCount(0);
        await expect(page).toHaveURL(/hasChatAccount=yes$/);
        await bar.getByTestId('addFilter').locator('summary').click();
        await bar.getByTestId('addFilter').getByRole('button', { name: 'Has a chat account' }).click();
        await expect(bar.locator('details[data-field="hasChatAccount"]')).toHaveAttribute('open', '');

        const standing = bar.getByTestId('pill-standing');
        await standing.locator('summary').click();
        await standing.getByLabel('Lapsed').check();
        await page.getByTestId('views').locator('summary').click();
        await page.getByTestId('views').getByRole('link', { name: 'Save as new view…' }).click();
        const modal = page.getByTestId('modalDialog');
        await modal.getByLabel('Name').fill(name);
        await modal.getByRole('button', { name: 'Save' }).click();

        await expect(page).toHaveURL(/\/admin\/people\?standing=lapsed&view=[A-Za-z0-9]+$/);
        await expect(page.getByTestId('views').locator('summary')).toHaveText(`View: ${name}`);
    });
});
