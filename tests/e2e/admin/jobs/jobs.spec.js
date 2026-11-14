// The jobs screens (docs/design.md OPS-12, section 5.5, SEC-59), driven as an admin does: the schedule,
// a job put on it through the fresh proof and taken off it after the confirm, a job run once now, the
// runs and the job queue.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { giveFreshProof, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: a system admin, as mh admin add makes one. */
const AS_SYSTEM_ADMIN = { fixture: 'systemScreens', method: 'admin' };

/** A schedulable job that takes no parameters and only purges old run rows. */
const JOB = 'scheduling.purgeRuns';

test('every page of the jobs screens opens and passes the checks', async ({ page, request }) => {
    await runFixture(request, 'systemScreens', 'scheduledJob');
    await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/jobs' });

    for (const path of ['/admin/jobs', '/admin/jobs/schedulable', `/admin/jobs/schedulable/${JOB}`, '/admin/jobs/runs', '/admin/jobs/queue']) {
        await openPage(page, path);
    }
    await openPage(page, '/admin/jobs');
    await expect(page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`).first()).toBeVisible();
});

test('a job is scheduled through the fresh proof, listed, and removed after the confirm', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: '/admin/jobs' });
    const before = await page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`).count();

    await page.goto('/admin/jobs/schedulable');
    await page.locator(`[data-testid="schedulableJob"][data-job="${JOB}"]`).getByRole('link').click();
    await page.getByLabel('When it runs').selectOption('morning');
    await page.getByRole('button', { name: 'Put it on the schedule' }).click();
    await giveFreshProof(page, admin);

    await expect(page.getByTestId('done')).toHaveText(`The job ${JOB} is scheduled.`);
    const rows = page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`);
    await expect(rows).toHaveCount(before + 1);

    const removable = rows.filter({ has: page.getByRole('button', { name: /Remove/ }) }).last();
    await removable.getByRole('button', { name: /Remove/ }).click();
    const confirm = page.getByRole('dialog', { name: `Take ${JOB} off the schedule?` });
    await confirm.getByRole('button', { name: 'Remove' }).click();

    await expect(page.getByTestId('done')).toHaveText('The job is taken off the schedule.');
    await expect(page.locator(`[data-testid="scheduledJob"][data-job="${JOB}"]`)).toHaveCount(before);
});

test('a job run once now is said to run in the background and its runs can be listed', async ({ page, request }) => {
    const admin = await signInAsAdmin(page, request, { ...AS_SYSTEM_ADMIN, path: `/admin/jobs/schedulable/${JOB}` });

    await page.getByRole('button', { name: 'Run it once now' }).click();
    await giveFreshProof(page, admin);
    await expect(page.getByTestId('done')).toHaveText(`The job ${JOB} will run now, in the background.`);

    await page.goto(`/admin/jobs/runs?job=${JOB}`);
    await expect(page.getByTestId('runs')).toBeVisible();
    await expect(page.getByLabel('Job', { exact: true })).toHaveValue(JOB);
});
