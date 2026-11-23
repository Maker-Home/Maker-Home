// An event that recurs, on the admins' screens (docs/design.md EVT-15, EVT-8), on a phone's width and on
// a desktop's: an open night repeated weekly on two days, After 4 occurrences, from the Custom… rule of
// Repeat under its times in its Edit, and its row of weekday buttons; Repeat's choices follow
// the start as it is typed; then the third of its run, whose Repeat shows the rule disabled, opened from All events in this series,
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

        await page.getByRole('link', { name: 'Edit', exact: true }).click();
        const dialog = page.getByTestId('modalDialog');
        const repeat = dialog.getByLabel('Repeat', { exact: true });
        await expect(repeat).toHaveValue('');
        const starts = dialog.getByLabel('Starts').first();
        const drawn = await starts.inputValue();
        // A Saturday the month after: the weekly choice names it, and every weekday is not offered.
        const saturday = new Date(Date.UTC(Number(drawn.slice(0, 4)), Number(drawn.slice(5, 7)), 1));
        saturday.setUTCDate(1 + ((6 - saturday.getUTCDay() + 7) % 7));
        await starts.fill(`${saturday.toISOString().slice(0, 10)}${drawn.slice(10)}`);
        await expect(repeat.locator('option[value="weekly"]')).toHaveText('Weekly on Saturday');
        await expect(repeat.locator('option[value="weekdays"]')).toHaveJSProperty('hidden', true);
        await starts.fill(drawn);
        const own = new Date(`${drawn.slice(0, 10)}T00:00:00Z`).toLocaleDateString('en-US', { weekday: 'long', timeZone: 'UTC' });
        await expect(repeat.locator('option[value="weekly"]')).toHaveText(`Weekly on ${own}`);
        await repeat.selectOption('custom');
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
        await dialog.getByRole('button', { name: 'Save the changes', exact: true }).click();
        await expect(page.getByTestId('notice').filter({ hasText: 'Created 3 events.' })).toBeVisible();
        await expect(page.getByTestId('runRule')).toContainText(', 4 times');

        await page.getByTestId('runEvents').click();
        await expect(page.getByTestId('oneRun')).toContainText('One run');
        const rows = page.getByTestId('eventRow');
        await expect(rows).toHaveCount(4);
        await rows.nth(2).getByTestId('eventLink').click();
        await page.getByRole('link', { name: 'Edit', exact: true }).click();
        const run = page.getByTestId('modalDialog');
        await expect(run.getByLabel('Repeat', { exact: true })).toBeDisabled();
        await expect(run.getByTestId('repeatEndsShown')).toHaveText('Ends after 4 occurrences');
        await expect(run.getByText('Can\'t be changed after it repeats')).toBeVisible();
        await checkNoSidewaysScroll(page);
        await run.getByRole('link', { name: 'Cancel', exact: true }).click();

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
