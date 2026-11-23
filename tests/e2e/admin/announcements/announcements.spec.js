// The admin screens of announcements (docs/design.md MSG-12), driven as an admin does, on a phone's width
// and on a desktop's: a new announcement made through the modal over the list, with Starts left as now,
// Ends a week on and Everyone on the website, and no channel, shared place or persistent place ticked; the
// form fits with no sideways scroll; Post, the confirm and Post again post it, and its page shows it
// Current with Starts and Ends; Edit opens with Starts disabled, since it has started, and is closed; and
// Retire ends it, so the page reads Retired with Edit disabled. Nothing is ticked, so no message leaves the
// stage, nor any site it is run on, and the spec asserts that no broadcast's send is asked.
//
// The specs share one database, so each announcement is titled with a word of its own.

import { checkNoSidewaysScroll } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin. */
const AS_ADMIN = { fixture: 'integrationScreens', method: 'admin', path: '/admin/announcements' };

/** A phone's width, in pixels. */
const PHONE = 390;

/**
 * A moment a week from now, as a date-and-time field takes it.
 *
 * @returns {string} The moment, to the minute.
 */
function aWeekOn() {
    const moment = new Date(Date.now() + 7 * 24 * 60 * 60 * 1000);
    const two = (number) => String(number).padStart(2, '0');
    return `${moment.getFullYear()}-${two(moment.getMonth() + 1)}-${two(moment.getDate())}T${two(moment.getHours())}:${two(moment.getMinutes())}`;
}

for (const [name, width] of [['a phone', PHONE], ['a desktop', 1280]]) {
    test(`on ${name}, an announcement shown to everyone is posted with nothing ticked, opened to edit and retired`, async ({ page, request }) => {
        const admin = await signInAsAdmin(page, request, AS_ADMIN);
        await page.setViewportSize({ width, height: 800 });
        const title = `Open house ${ownWord('an')}`;
        const modal = page.getByTestId('modalDialog');
        const sends = [];
        page.on('request', (sent) => {
            if (sent.method() !== 'GET' && /\/broadcasts\/[^/]+\/(send|tests)$/.test(new URL(sent.url()).pathname)) {
                sends.push(sent.url());
            }
        });

        await page.getByRole('link', { name: 'New announcement' }).click();
        await expect(modal).toBeVisible();
        await modal.getByLabel('Title').fill(title);
        await modal.getByLabel('Body', { exact: true }).fill('Doors open at six.');
        await expect(modal.getByLabel('Starts')).not.toHaveValue('');
        await modal.getByLabel('Ends').fill(aWeekOn());
        await expect(modal.getByLabel('Signed in only')).toBeChecked();
        await modal.getByLabel('Everyone').check();
        await expect(modal.locator('input[type="checkbox"]:checked')).toHaveCount(0);
        await checkNoSidewaysScroll(page);
        await modal.getByRole('button', { name: 'Post' }).click();

        await expect(modal.getByTestId('reviewTitle')).toHaveText(title);
        await expect(modal.getByTestId('reviewLines')).toContainText('It is shown on the website to everyone, visitors included.');
        await checkNoSidewaysScroll(page);
        await modal.getByRole('button', { name: 'Post' }).click();
        await answerReauthentication(page, admin);

        await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
        await expect(page.getByTestId('status')).toHaveText('Current');
        await expect(page.getByTestId('whereStarts')).not.toBeEmpty();
        await expect(page.getByTestId('whereEnds')).not.toBeEmpty();
        await expect(page.getByTestId('whereWebsite')).toHaveText('Everyone');
        await checkNoSidewaysScroll(page);

        await page.getByRole('link', { name: 'Edit' }).click();
        await expect(modal).toBeVisible();
        await expect(modal.getByLabel('Starts')).toBeDisabled();
        await expect(modal.getByText('It has started.')).toBeVisible();
        await checkNoSidewaysScroll(page);
        await modal.getByRole('link', { name: 'Cancel' }).click();
        await expect(modal).toBeHidden();

        await page.getByRole('button', { name: 'Retire' }).click();
        await page.getByRole('button', { name: 'Retire it' }).click();
        await expect(page.getByTestId('status')).toHaveText('Ended');
        await expect(page.getByTestId('retiredAt')).toContainText('Retired');
        await expect(page.getByTestId('editAnnouncement')).toBeDisabled();

        expect(sends).toEqual([]);
    });
}
