// The search box in the admin's header (docs/design.md D212), driven as an admin does. The stage has no
// search engine, so where a spec needs groups the results page, as the box's script fetches it, is
// answered by a page of three groups that carries the results template's marks; every other request
// reaches the stage. Groups show under the box after the pause, and nothing from one character. The
// focus stays in the box: Down and Up move the choice, wrap, and pass from one group to the next; Enter
// opens the chosen line, or the results page with none chosen; Escape closes the list, and a second
// empties the box; "/" puts the focus in it. With script off the box is a plain form that opens the
// results page. At 360 pixels the header holds the magnifier in place of the box, and typing on the
// results page draws its results in place.

import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The results page as the template draws it, with three groups: two lines, one line and See all, one line. */
const THREE_GROUPS = `<!doctype html><html lang="en"><head><title>Search</title></head><body>
<div id="searchResults" class="d-flex flex-column gap-3" data-mh-combobox-rows="" data-testid="searchResults">
<section class="card mh-card" aria-labelledby="searchGroup-people" data-testid="searchGroup" data-mh-combobox-group>
<div class="card-header"><h2 class="card-title" id="searchGroup-people">People</h2></div>
<div class="list-group list-group-flush">
<a class="list-group-item list-group-item-action mh-search__line" href="/admin" data-mh-combobox-option data-testid="searchResult"><span class="mh-search__head"><span class="mh-search__title"><mark>Sam</mark>ple Person</span></span><span class="mh-search__detail">Sample plan · In good standing</span></a>
<a class="list-group-item list-group-item-action mh-search__line" href="/admin/eventCategories" data-mh-combobox-option data-testid="searchResult"><span class="mh-search__head"><span class="mh-search__title"><mark>Sam</mark>ple Other</span></span><span class="mh-search__detail">No plan</span></a>
</div></section>
<section class="card mh-card" aria-labelledby="searchGroup-plans" data-testid="searchGroup" data-mh-combobox-group>
<div class="card-header"><h2 class="card-title" id="searchGroup-plans">Plans</h2></div>
<div class="list-group list-group-flush">
<a class="list-group-item list-group-item-action mh-search__line" href="/admin/plans" data-mh-combobox-option data-testid="searchResult"><span class="mh-search__head"><span class="mh-search__title"><mark>Sam</mark>ple plan</span></span></a>
<a class="list-group-item list-group-item-action mh-search__line mh-search__see-all" href="/admin/search/plans?search=sample" data-mh-combobox-option data-testid="searchSeeAll"><span class="mh-search__title">See all plans</span></a>
</div></section>
<section class="card mh-card" aria-labelledby="searchGroup-goTo" data-testid="searchGoTo" data-mh-combobox-group>
<div class="card-header"><h2 class="card-title" id="searchGroup-goTo">Go to</h2></div>
<div class="list-group list-group-flush">
<a class="list-group-item list-group-item-action mh-search__line" href="/admin/eventCategories" data-mh-combobox-option data-testid="goToLine"><span class="mh-search__title">Events › Event categories</span></a>
</div></section>
</div></body></html>`;

/**
 * Answer the results page with the three groups wherever a script fetches it, for the whole test, and
 * let a page the browser opens reach the stage. The script asks by POST, with the words in the body and
 * none in the address, which a fetch that breaks it fails.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string[]>} The words of each fetch answered, as they come.
 */
async function answerThreeGroups(page) {
    const asked = [];
    await page.route(/\/admin\/search(\?|$)/, async (route) => {
        if (route.request().resourceType() !== 'fetch') {
            await route.fallback();
            return;
        }
        const request = route.request();
        const body = new URLSearchParams(request.postData() || '');
        const inAddress = new URL(request.url()).searchParams.get('search');
        asked.push(request.method() === 'POST' && inAddress === null ? body.get('search') : `not by a body: ${request.method()} ${inAddress}`);
        await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: THREE_GROUPS });
    });
    return asked;
}

/**
 * The words of the line the box names as chosen, or null where none is.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} field The box's field.
 * @returns {Promise<string|null>}
 */
async function chosenLine(page, field) {
    const id = await field.getAttribute('aria-activedescendant');
    return id === null ? null : await page.locator(`[id="${id}"]`).textContent();
}

test('groups show under the box after the pause, and one character shows nothing', async ({ page, request }) => {
    const asked = await answerThreeGroups(page);
    await signInAsAdmin(page, request, { path: '/admin' });
    await openPage(page, '/admin');
    const box = page.getByTestId('searchBox');
    const field = box.getByRole('combobox', { name: 'Search' });

    await field.pressSequentially('s');
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await expect(box.getByTestId('searchGroup')).toHaveCount(0);

    await field.pressSequentially('am');
    const list = box.getByRole('listbox');
    await expect(list.getByRole('group')).toHaveCount(3);
    await expect(list.getByRole('group', { name: 'People' }).getByRole('option')).toHaveCount(2);
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await expect(box.getByText('↑ ↓ to move · Enter to open')).toBeVisible();
    expect(asked).toEqual(['sam']);
    await checkAccessibility(page);
});

test('Down and Up keep the focus in the box, pass between groups and wrap, and Enter opens the chosen line', async ({ page, request }) => {
    await answerThreeGroups(page);
    await signInAsAdmin(page, request, { path: '/admin' });
    await openPage(page, '/admin');
    const box = page.getByTestId('searchBox');
    const field = box.getByRole('combobox', { name: 'Search' });
    const lines = box.getByRole('listbox').locator('[data-mh-combobox-option]');

    await field.fill('sample');
    await expect(lines).toHaveCount(5);

    await field.press('ArrowDown');
    await expect(field).toBeFocused();
    expect(await chosenLine(page, field)).toContain('Sample Person');
    await expect(lines.nth(0)).toHaveAttribute('aria-selected', 'true');
    await field.press('ArrowDown');
    await field.press('ArrowDown');
    expect(await chosenLine(page, field)).toContain('Sample plan');
    await field.press('ArrowDown');
    await field.press('ArrowDown');
    expect(await chosenLine(page, field)).toContain('Events › Event categories');
    await field.press('ArrowDown');
    expect(await chosenLine(page, field)).toContain('Sample Person');
    await field.press('ArrowUp');
    expect(await chosenLine(page, field)).toContain('Events › Event categories');
    await field.press('ArrowUp');
    expect(await chosenLine(page, field)).toContain('See all plans');
    await expect(field).toBeFocused();

    await field.press('Enter');
    await expect(page).toHaveURL(/\/admin\/search\/plans\?search=sample$/);
});

test('Enter with no line chosen opens the results page, Escape closes the list and then empties the box, and / puts the focus in it', async ({ page, request }) => {
    await answerThreeGroups(page);
    await signInAsAdmin(page, request, { path: '/admin' });
    await openPage(page, '/admin');
    const box = page.getByTestId('searchBox');
    const field = box.getByRole('combobox', { name: 'Search' });

    await page.locator('body').press('/');
    await expect(field).toBeFocused();

    await field.fill('sample');
    await expect(box.getByTestId('searchGroup')).toHaveCount(2);
    await field.press('Escape');
    await expect(box.getByRole('listbox')).toBeHidden();
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await expect(field).toHaveValue('sample');
    await field.press('Escape');
    await expect(box.getByTestId('searchGroup')).toHaveCount(0);
    await expect(field).toHaveValue('');
    await expect(field).toBeFocused();

    await field.fill('home');
    await expect(box.getByTestId('searchGroup')).toHaveCount(2);
    await field.press('Enter');
    await expect(page).toHaveURL(/\/admin\/search\?search=home$/);
    await expect(page.getByRole('heading', { name: 'Search', level: 1 })).toBeVisible();
    await expect(page.getByTestId('searchPageBox').getByRole('searchbox', { name: 'Search', exact: true })).toHaveValue('home');
    await expect(page.getByTestId('searchResults').getByTestId('goToLine').filter({ hasText: 'Home' })).toHaveCount(1);
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});

test('at 360 pixels the magnifier opens the results page, and typing there draws the results in place', async ({ page, request }) => {
    const asked = await answerThreeGroups(page);
    await page.setViewportSize({ width: NARROWEST, height: 740 });
    await signInAsAdmin(page, request, { path: '/admin' });

    await expect(page.getByTestId('searchBox')).toBeHidden();
    await page.getByTestId('searchLink').click();
    await expect(page).toHaveURL(/\/admin\/search$/);
    const field = page.getByTestId('searchPageBox').getByRole('searchbox', { name: 'Search', exact: true });
    await expect(field).toBeFocused();

    await field.pressSequentially('sample');
    const results = page.getByTestId('searchResults');
    await expect(results.getByTestId('searchGroup')).toHaveCount(2);
    await expect(results.getByTestId('searchSeeAll')).toHaveText('See all plans');
    await expect(page).toHaveURL(/\/admin\/search\?search=sample$/);
    expect(asked.at(-1)).toBe('sample');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the box is a plain form whose Enter opens the results page', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: '/admin/search' });
        const field = page.getByTestId('searchBox').getByRole('combobox', { name: 'Search' });

        await field.fill('home');
        await field.press('Enter');

        await expect(page).toHaveURL(/\/admin\/search\?search=home$/);
        await expect(page.getByTestId('searchResults').getByTestId('goToLine').filter({ hasText: 'Home' })).toHaveCount(1);
        await expect(page.getByTestId('searchBox').getByTestId('goToLine')).toHaveCount(0);
    });
});
