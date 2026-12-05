// The people screens (docs/design.md ADM-1, ADM-2, MEM-14, AGE-8), on a desktop: finding a person on
// the list, changing their name and phone in the Details section of their page, which is its form, saved by the head's Save, making a new
// person on its own page, the person's Details section empty, with Create in the head and the Guardian group shown for a person under 18, adding a guardian found on Add guardian, and merging two lookalikes
// found on Merge records; and on a phone, the list's rows stacked and its filters drawn in the bar. Suspending asks a reauthentication each time, in the dialog over the page;
// suspension.spec.js gives it.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a person is found on the roll and their details are changed', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Findable');
    await runFixture(request, 'adminScreens', 'personNamed', { name });

    await openPage(page, '/admin/people');
    await page.getByLabel('Name or email').fill(name);
    await page.getByLabel('Name or email').press('Enter');
    await page.getByTestId('people').getByRole('link', { name }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
    await openPage(page, new URL(page.url()).pathname);

    const form = page.getByTestId('personForm');
    const renamed = ownWord('Renamed');
    await form.locator('input[name="displayName"]').fill(renamed);
    await form.locator('input[name="phone"]').fill('+15555550142');
    await page.evaluate(() => {
        window.mhNotLoaded = true;
    });
    await page.getByTestId('recordHead').getByTestId('save').click();

    await expect(page.getByTestId('notice').filter({ hasText: 'The details were saved.' })).toBeVisible();
    expect(await page.evaluate(() => window.mhNotLoaded === true), 'no load of the page').toBe(true);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(renamed);
    await expect(page.getByTestId('personForm').locator('input[name="phone"]')).toHaveValue('+15555550142');
});

test('on a new person the Guardian group stands only while the date of birth makes them under 18', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);

    await openPage(page, '/admin/people/new');
    const guardian = page.getByTestId('guardianGroup');
    await expect(guardian).toBeHidden();
    const birth = page.getByTestId('personForm').locator('input[name="dateOfBirth"]');
    const young = new Date();
    young.setFullYear(young.getFullYear() - 12);
    await birth.fill(young.toISOString().slice(0, 10));
    await expect(guardian).toBeVisible();
    await expect(guardian.getByTestId('guardianLine')).toHaveText('For a person under 18. An existing person; for a new guardian, add them first, then come back.');
    const adult = new Date();
    adult.setFullYear(adult.getFullYear() - 30);
    await birth.fill(adult.toISOString().slice(0, 10));
    await expect(guardian).toBeHidden();
});

test('a new person is made on its page, and a refused address is marked on its field there', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Newcomer');

    await openPage(page, '/admin/people');
    await page.getByTestId('newPerson').click();
    await expect(page).toHaveURL(/\/admin\/people\/new$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('New person');
    const head = page.getByTestId('recordHead');
    await expect(head.getByTestId('save')).toHaveText('Create');
    await expect(head.getByTestId('save')).toBeEnabled();
    await expect(head.getByTestId('more')).toHaveCount(0);
    const form = page.getByTestId('personForm');
    await form.locator('input[name="legalName"]').fill(name);
    // The browser itself holds back what is not an address at all; this one it sends, and the API refuses.
    await form.getByLabel('Email', { exact: true }).fill('two..dots@example.org');
    await head.getByTestId('save').click();
    await expect(page.getByTestId('detailsRefused')).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/people\/new$/);
    const again = page.getByTestId('personForm');
    await expect(again.locator('input[name="legalName"]')).toHaveValue(name);
    await expect(again.getByLabel('Email', { exact: true })).toHaveAttribute('aria-invalid', 'true');

    await again.getByLabel('Email', { exact: true }).fill(`${name.toLowerCase()}@example.org`);
    await page.getByTestId('recordHead').getByTestId('save').click();
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText(`Created. ${name} is on the roll.`);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(name);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('New person is a page of its own, and Back leads back to the list', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);

        await openPage(page, '/admin/people');
        await page.getByTestId('newPerson').click();
        await expect(page).toHaveURL(/\/admin\/people\/new$/);
        await expect(page.getByTestId('personForm')).toBeVisible();
        await page.getByTestId('recordHead').getByTestId('back').click();
        await expect(page).toHaveURL(/\/admin\/people$/);
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 360, height: 740 } });

    test('the list\'s rows stack, the search stays in view and the filters stand in the bar', async ({ page, request }) => {
        await signInAsAdmin(page, request, AS_ADMIN);
        const name = ownWord('Stacked');
        await runFixture(request, 'adminScreens', 'personNamed', { name });

        await openPage(page, `/admin/people?search=${name}`);
        await expect(page.getByLabel('Name or email')).toBeVisible();
        await expect(page.getByTestId('pill-standing')).toBeVisible();
        await expect(page.getByTestId('people').locator('thead')).toBeHidden();
        await expect(page.getByTestId('people').getByRole('link', { name })).toBeVisible();
        const width = await page.evaluate(() => document.documentElement.scrollWidth);
        expect(width).toBeLessThanOrEqual(360);
    });
});

for (const width of [1024, 1280]) {
    test.describe(`at ${width} pixels`, () => {
        test.use({ viewport: { width, height: 800 } });

        test('the list\'s table shrinks to fit its card and nothing scrolls sideways', async ({ page, request }) => {
            await signInAsAdmin(page, request, AS_ADMIN);
            const name = ownWord('Fits');
            await runFixture(request, 'adminScreens', 'personNamed', { name });

            await openPage(page, `/admin/people?search=${name}`);
            await expect(page.getByTestId('people').getByRole('link', { name })).toBeVisible();
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
            const box = page.locator('.mh-table-box');
            expect(await box.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
        });
    });
}

test('an adult found on Add guardian is added as a young person\'s guardian, and the queue lets them go', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const young = ownWord('Young');
    const adult = ownWord('Guardian');
    const minor = await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name: young });
    await runFixture(request, 'adminScreens', 'personNamed', { name: adult });

    await openPage(page, `/admin/people/${minor.publicId}`);
    await page.getByTestId('addGuardian').click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Add guardian');
    await page.getByLabel('Name or email').fill(adult);
    await page.getByRole('button', { name: 'Search' }).click();
    await page.getByTestId('foundPerson').filter({ hasText: adult }).getByRole('button', { name: 'Add' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The guardian was added.');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${minor.publicId}$`));
    await expect(page.getByTestId('guardians')).toContainText(adult);
    await openPage(page, '/admin/queues/guardianMissing');
    await expect(page.getByTestId('queueItem').filter({ hasText: young })).toHaveCount(0);
});

test('two lookalikes are merged from Merge records', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const name = ownWord('Twin');
    const pair = await runFixture(request, 'adminScreens', 'lookalikes', { name });

    await openPage(page, `/admin/people/${pair.kept.publicId}/merges?find=${name}`);
    await page.getByTestId('foundPerson').getByRole('link', { name: 'Review' }).click();
    await expect(page.getByTestId('merged')).toContainText(name);
    await openPage(page, new URL(page.url()).pathname);
    await page.getByTestId('mergeForm').getByRole('button', { name: 'Merge' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The records were merged.');
    await expect(page).toHaveURL(new RegExp(`/admin/people/${pair.kept.publicId}$`));
    await openPage(page, `/admin/people/${pair.kept.publicId}/merges?find=${name}`);
    await expect(page.getByTestId('foundPerson')).toHaveCount(0);
});
