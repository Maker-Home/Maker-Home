// The jobs screens (docs/design.md OPS-12, section 5.5, SEC-59), driven as an admin does: the schedule,
// a job put on it from the modal over the list through the reauthentication and taken off it after its "are
// you sure", a job run once now from the form's own page, the runs and the job queue.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { answerReauthentication, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A schedulable job that takes no parameters and only purges old run rows. */
const JOB = 'scheduling.purgeRuns';

/** That job's name as the pages show it. */
const NAME = 'Purge runs';

test('every page of the jobs screens opens and passes the checks', async ({ page, request }) => {
    await runFixture(request, 'systemScreens', 'scheduledJob');
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/jobs' });

    for (const path of ['/admin/jobs/schedulable', `/admin/jobs/schedulable/${JOB}`, '/admin/jobs/runs', '/admin/jobs/queue', '/admin/jobs']) {
        await openPage(page, path);
    }
    await expect(page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`).first()).toBeVisible();
});

test('a job is scheduled through the reauthentication, listed, and removed after the confirm', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/jobs' });
    const before = await page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`).count();

    await page.goto('/admin/jobs/schedulable');
    await page.locator(`[data-testid="schedulableJob"][data-job="${JOB}"]`).getByRole('link', { name: /Schedule/ }).click();
    const modal = page.getByRole('dialog', { name: `Schedule ${NAME}` });
    await expect(modal).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/jobs\/schedulable$/);
    await modal.getByLabel('Every hour', { exact: true }).check();
    await modal.getByRole('button', { name: 'Schedule it' }).click();
    await expect(modal).toBeHidden();
    await answerReauthentication(page, admin);

    await expect(page.getByTestId('done')).toHaveText(`The job ${JOB} is scheduled.`);
    const rows = page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`);
    await expect(rows).toHaveCount(before + 1);

    const removable = rows.filter({ has: page.locator('details[data-mh-confirm-action]') }).last();
    await removable.locator('details[data-mh-confirm-action] > summary').click();
    const confirm = page.getByRole('dialog', { name: `Take ${NAME} off the schedule?` });
    await confirm.getByRole('button', { name: 'Take it off' }).click();

    await expect(page.getByTestId('done')).toHaveText('The task was taken off the schedule.');
    await expect(page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`)).toHaveCount(before);
});

test('a job run once now is said to run in the background and its runs can be listed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/jobs/schedulable/${JOB}` });

    await page.getByLabel('Once, now').check();
    await page.getByRole('button', { name: 'Schedule it' }).click();
    await answerReauthentication(page, admin);
    await expect(page.getByTestId('done')).toHaveText(`The job ${JOB} will run now, in the background.`);

    await page.goto(`/admin/jobs/runs?job=${JOB}`);
    await expect(page.getByTestId('runs')).toBeVisible();
    await expect(page.getByLabel('Job', { exact: true })).toHaveValue(JOB);
});
