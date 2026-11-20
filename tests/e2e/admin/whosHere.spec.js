// Who is in the building, on the bench (docs/design.md HW-10, SEC-67): the bench's reader scans the bench
// member in, and their name is on the admin's Who's here page.

import { runFixture } from '../helpers/fixtures.js';
import { stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';
import { openAdminPage, signInAsAdmin } from './adminSession.js';

/** The bench's reader's key, a development value the bench's samples make. */
const READER_KEY = 'mhk_devBenchRead_sampleReaderKeyForDevelopmentUse';

/** The code of the bench's member in good standing, a development value the bench's samples make. */
const MEMBER_CODE = 'mhc_devSampleGoodStandingCodeForDevelopmentOnly';

/** The first name of that member, as the bench's samples name them. */
const MEMBER_NAME = 'Ansel';

test('the admin\'s Who\'s here page shows the member the bench lets in', async ({ page, request }) => {
    await runFixture(request, 'accessBench', 'bench');
    await signInAsAdmin(page, request);

    const scan = await request.post(`${stage.serverUrl}/api/v1/access/check`, {
        headers: { 'MH-Integration-Key': READER_KEY, Accept: 'application/json' },
        data: { credential: MEMBER_CODE, action: 'start' },
    });
    expect(scan.status(), 'The access check answers the bench\'s reader').toBe(200);
    expect((await scan.json()).allowed).toBe(true);

    await openAdminPage(page, '/admin/presences');
    await expect(page.getByRole('heading', { name: 'Who\'s here', level: 1 })).toBeVisible();
    await expect(page.getByTestId('presence').filter({ hasText: MEMBER_NAME })).toHaveCount(1);
});
