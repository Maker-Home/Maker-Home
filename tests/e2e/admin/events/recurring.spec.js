// An event that recurs, on the admins' screens (docs/design.md EVT-15, EVT-8), on a phone's width and on
// a desktop's: an open night repeated weekly on two days, After 4 occurrences, from Repeat's Custom…
// rule and its row of weekday buttons; then the third of its run, opened from All events in this series,
// canceled with This and following events, whose button says how many events; and the run's list, kept
// to the run as "One run", shows the first two as they were and the last two canceled.

import { runFixture } from '../../helpers/fixtures.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

for (const [name, width] of [['a phone', NARROWEST], ['a desktop', 1280]]) {
    test(`on ${name}, an open night repeated weekly on two days is canceled from its third event on`, async ({ page, request }) => {
        const night = await runFixture(request, 'adminEventsScreens', 'openNight');
        const nightPath = `/admin/events/${night.event.publicId}`;
        await signInAsAdmin(page, request, { ...AS_ADMIN, path: nightPath });
        await page.setViewportSize({ width, height: 800 });
        await openAdminPage(page, nightPath);

        await page.getByRole('link', { name: 'Repeat' }).click();
        const dialog = page.getByTestId('modalDialog');
        await dialog.getByLabel('Repeat', { exact: true }).selectOption('custom');
        const repeatOn = dialog.getByTestId('repeatOn');
        await expect(repeatOn.locator('input:disabled:checked')).toHaveCount(1);
        // The weekday after the event's own, so two events fall in each week.
        const days = await repeatOn.locator('input[type="checkbox"]').evaluateAll((boxes) => boxes.map((box) => box.disabled));
        const next = (days.indexOf(true) + 1) % days.length;
        await repeatOn.locator('label').nth(next).click();
        await expect(repeatOn.locator('input[type="checkbox"]').nth(next)).toBeChecked();
        await dialog.getByLabel('After').check();
        await dialog.getByLabel('Occurrences').fill('4');
        await checkNoSidewaysScroll(page);
        await dialog.getByRole('button', { name: 'Save', exact: true }).click();
        await expect(page.getByTestId('notice').filter({ hasText: 'Created 3 events.' })).toBeVisible();
        await expect(page.getByTestId('runRule')).toContainText(', 4 times');

        await page.getByTestId('runEvents').click();
        await expect(page.getByTestId('oneRun')).toContainText('One run');
        const rows = page.getByTestId('eventRow');
        await expect(rows).toHaveCount(4);
        await rows.nth(2).getByTestId('eventLink').click();

        await page.getByTestId('cancelBox').locator('summary').click();
        const box = page.getByTestId('modalDialog');
        await expect(box.getByTestId('rangeChoice')).toHaveText(/This event\s*This and following events\s*All events/);
        await expect(box.getByRole('button', { name: 'Cancel event' })).toBeVisible();
        await box.getByLabel('This and following events').check();
        await box.getByLabel('Reason').fill('The shop is closed for the season.');
        await checkNoSidewaysScroll(page);
        await box.getByRole('button', { name: 'Cancel 2 events' }).click();
        await expect(page.getByTestId('notice').filter({ hasText: 'The events were canceled.' })).toBeVisible();

        await page.getByTestId('runEvents').click();
        await expect(rows).toHaveCount(4);
        await expect(rows.nth(0)).not.toContainText('Canceled');
        await expect(rows.nth(1)).not.toContainText('Canceled');
        await expect(rows.nth(2)).toContainText('Canceled');
        await expect(rows.nth(3)).toContainText('Canceled');
        await page.getByTestId('removeRun').click();
        await expect(page.getByTestId('oneRun')).toHaveCount(0);
        await checkNoSidewaysScroll(page);
    });
}
