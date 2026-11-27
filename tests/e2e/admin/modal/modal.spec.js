// Adding and editing in a modal (public/assets/modal.js, <x-modal-page>, <x-confirm-action>), on a
// desktop and at 360 pixels: a form's own page shown over the page it was opened from, its address kept;
// refused there in the server's words with what was typed kept; saved, with the page under it drawn again
// with the sentence; Back, Cancel and Escape; an "are you sure" box shown as a modal; and with script off
// each is the page or the box in place that it always was. Then on a real form, assigning a membership
// from the person's page: a double press sends once, the reauthentication the API asks closes the modal so
// that the one dialog that confirms it is you takes over, and its answer lands on the new membership.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('a form opens in a modal over its page, is refused there in the server\'s words with what was typed kept, and is saved back to the page', async ({ page }) => {
    await openPage(page, '/components');
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('openSampleForm').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: 'A sample form' })).toBeVisible();
    await expect(modal.getByLabel('Name')).toBeFocused();
    await expect(page).toHaveURL(/\/components$/);
    await checkAccessibility(page);

    await modal.getByLabel('A note').fill('Kept for the next try.');
    await modal.getByRole('button', { name: 'Save the sample' }).click();
    const refusal = modal.getByTestId('refusal');
    await expect(refusal).toContainText('Some of what was entered needs another look.');
    await expect(refusal).toContainText('Give the sample a name.');
    await expect(modal.getByLabel('A note')).toHaveValue('Kept for the next try.');
    await expect(page).toHaveURL(/\/components$/);

    // Something was typed, so Escape and a press outside keep the modal open; only Cancel closes it.
    await page.keyboard.press('Escape');
    await expect(modal).toBeVisible();
    await page.mouse.click(5, 5);
    await expect(modal).toBeVisible();

    await modal.getByLabel('Name').fill('A sample');
    await modal.getByRole('button', { name: 'Save the sample' }).click();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components$/);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The sample was saved.');
});

test('Back, Cancel and Escape close the modal while nothing is typed, and the page under it stays', async ({ page }) => {
    await openPage(page, '/components');
    const modal = page.getByTestId('modalDialog');
    const opener = page.getByTestId('openSampleForm');

    await opener.click();
    await expect(modal).toBeVisible();
    await page.goBack();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components$/);

    await opener.click();
    await expect(modal).toBeVisible();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await expect(opener).toBeFocused();

    await opener.click();
    await expect(modal).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(/\/components$/);
});

test('an "are you sure" box is shown as a modal, Cancel closes it, and its button sends its form', async ({ page }) => {
    await openPage(page, '/components');
    const modal = page.getByTestId('modalDialog');
    const box = page.getByTestId('sampleConfirm');

    await box.locator('summary').click();
    await expect(modal).toBeVisible();
    await expect(modal.getByRole('heading', { name: 'Remove the sample?' })).toBeVisible();
    await expect(modal.getByRole('link', { name: 'Cancel' })).toBeFocused();
    await modal.getByRole('link', { name: 'Cancel' }).click();
    await expect(modal).toBeHidden();
    await expect(box.getByRole('button', { name: 'Remove it' })).toHaveCount(1);

    await box.locator('summary').click();
    await modal.getByRole('button', { name: 'Remove it' }).click();
    await expect(page).toHaveURL(/\/components$/);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The sample was saved.');
});

test('on a phone the modal fills the screen, with Save and Cancel held at the bottom', async ({ page }) => {
    const height = 740;
    await page.setViewportSize({ width: NARROWEST, height });
    await openPage(page, '/components');
    const modal = page.getByTestId('modalDialog');

    await page.getByTestId('openSampleForm').click();
    await expect(modal).toBeVisible();
    const frame = await modal.boundingBox();
    expect(frame?.width).toBeGreaterThanOrEqual(NARROWEST - 20);
    expect(frame?.height).toBeGreaterThanOrEqual(height - 20);
    const save = await modal.getByRole('button', { name: 'Save the sample' }).boundingBox();
    expect((save?.y ?? 0) + (save?.height ?? 0)).toBeGreaterThan(height - 100);
    expect((save?.y ?? 0) + (save?.height ?? 0)).toBeLessThanOrEqual(height);
    await checkAccessibility(page);
});

test('assigning a membership in a modal: a double press sends once, the reauthentication takes the modal\'s place, and its answer lands on the membership', async ({ page, request }) => {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Modal') });
    const plan = await runFixture(request, 'adminScreens', 'plan');
    const personPath = `/admin/people/${person.publicId}`;
    const admin = await signInAsAdmin(page, request, { ...AS_ADMIN, path: personPath });
    const sendings = [];
    page.on('request', (sent) => {
        if (sent.method() === 'POST' && new URL(sent.url()).pathname === `${personPath}/memberships`) {
            sendings.push(sent.url());
        }
    });

    await page.getByTestId('memberships').getByRole('link', { name: 'Assign a membership' }).click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(new RegExp(`${personPath}$`));
    const form = modal.getByTestId('assignForm');
    await form.getByLabel('Plan').selectOption(plan.publicId);
    await form.getByLabel('Sponsored').check();
    await form.getByLabel('Reason').fill('Runs the open night.');
    await form.getByRole('button', { name: 'Assign', exact: true }).dblclick();

    await expect(page.getByTestId('confirmDialog')).toBeVisible();
    await expect(modal).toBeHidden();
    await expect(page).toHaveURL(new RegExp(`${personPath}$`));
    expect(sendings).toHaveLength(1);

    await answerReauthentication(page, admin);
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The membership was assigned.');
    await expect(page).toHaveURL(/\/admin\/memberships\/[A-Za-z0-9]{22,64}$/);
    const membershipPath = new URL(page.url()).pathname;
    await expect(page.getByTestId('assignmentReason')).toHaveText('Runs the open night.');

    await openPage(page, personPath);
    await expect(page.getByTestId('memberships').locator('a[href*="/admin/memberships/"]')).toHaveCount(1);
    await expect(page.getByTestId('memberships').locator(`a[href$="${membershipPath}"]`)).toHaveCount(1);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the link opens the form\'s own page, refused and saved as a page, and the "are you sure" box opens in place', async ({ page }) => {
        await page.goto('/components');
        await page.getByTestId('openSampleForm').click();
        await expect(page).toHaveURL(/\/components\/modal$/);

        await page.getByRole('button', { name: 'Save the sample' }).click();
        await expect(page).toHaveURL(/\/components\/modal$/);
        await expect(page.getByTestId('refusal')).toContainText('Give the sample a name.');
        await page.getByLabel('Name').fill('A sample');
        await page.getByRole('button', { name: 'Save the sample' }).click();
        await expect(page).toHaveURL(/\/components$/);
        await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The sample was saved.');

        const box = page.getByTestId('sampleConfirm');
        await box.locator('summary').click();
        await expect(box.getByRole('button', { name: 'Remove it' })).toBeVisible();
        await expect(box.getByRole('link', { name: 'Cancel' })).toHaveAttribute('href', '/components');
    });

    test('the person\'s page leads to assigning a membership on a page of its own', async ({ page, request }) => {
        const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('NoScript') });
        const personPath = `/admin/people/${person.publicId}`;
        await signInAsAdmin(page, request, { ...AS_ADMIN, path: personPath });

        await page.getByTestId('memberships').getByRole('link', { name: 'Assign a membership' }).click();
        await expect(page).toHaveURL(new RegExp(`${personPath}/memberships/new$`));
        await expect(page.getByTestId('assignForm')).toBeVisible();
        await page.getByRole('link', { name: 'Cancel' }).click();
        await expect(page).toHaveURL(new RegExp(`${personPath}$`));
    });
});
