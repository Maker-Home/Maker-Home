// The setup project (docs/codingStandards.md, Browser tests): it signs the admin and the member in once
// each, through the frontend's own sign-in form, and keeps each browser's state in the run's folder, as
// Playwright's documentation recommends for a sign-in many specs share. The admin project's browser starts
// from the admin's state, the portal project's from the member's, and the phone project picks one for each
// view. Who was signed in is written to the run's signedIn.json, for a spec that needs their ids, their
// address or the admin's second factor.
//
// The admin is the adminScreens fixture's: a role of All permissions, with the guardian missing task list.
// The member is the portalGroundScreens fixture's: a member in good standing. The admin's browser has the
// guided tour of a list's bar kept as taken.

import { PASSWORD, BAR_TOUR, makeAdmin, signIn } from '../admin/adminSession.js';
import { runFixture } from './fixtures.js';
import { stage, writeSignedIn } from './stage.js';
import { test } from './watch.js';

test('the admin and the member sign in once, and each browser\'s state is kept', async ({ browser, request }) => {
    test.setTimeout(30_000);
    const admin = await makeAdmin(request, 'adminScreens', 'admin');
    const member = await runFixture(request, 'portalGroundScreens', 'member', { password: PASSWORD });

    const adminContext = await browser.newContext();
    try {
        const page = await adminContext.newPage();
        await page.addInitScript(({ key, version }) => window.localStorage.setItem(key, version), BAR_TOUR);
        await signIn(page, admin, '/admin');
        await adminContext.storageState({ path: stage.adminState });
    } finally {
        await adminContext.close();
    }

    const memberContext = await browser.newContext();
    try {
        const page = await memberContext.newPage();
        await signIn(page, member, '/portal/profile');
        await memberContext.storageState({ path: stage.memberState });
    } finally {
        await memberContext.close();
    }

    writeSignedIn({ admin, member });
});
