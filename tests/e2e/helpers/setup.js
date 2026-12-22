// The run's setup, before any spec: what every spec may lean on is made here, through the fixture
// address, and its ids are written to the run's testData.json (docs/codingStandards.md, Browser tests).
// A spec that needs something of its own makes it itself, with runFixture(). The settings every spec runs
// under are set here too.

import { request } from '@playwright/test';
import { runFixture } from './fixtures.js';
import { writeTestData } from './stage.js';

/** What setup makes, by name: each a fixture, its method and its arguments. */
const SHARED = { person: ['person', 'person', { age: 40 }] };

/**
 * The settings the run holds for every spec. Every spec's browser comes from the stage's one address, and
 * the server counts what that address sends: the sign-ins and the steps after the password, those
 * refused among them, the pages opened, the calls of a member and of an admin, the forms a visitor sends and
 * those refused, the memberships begun, the checkouts started and the purchases left unpaid. So the specs
 * together would pass the limits one person's browser has; the run gives that address room for them all,
 * and a spec stays free of what the specs before it sent. Money is counted in US dollars, and the
 * development payment plugin is in use with a yes in every column of the payment settings, as an install
 * sets its currency and its ways to pay before anything is sold, so no spec leans on one run before it.
 */
const RUN_SETTINGS = {
    rateLimitSignInPerMinute: 1000,
    rateLimitSignInFailuresPerMinute: 1000,
    rateLimitSignInStepPerMinute: 1000,
    rateLimitSignInStepFailuresPerMinute: 1000,
    rateLimitPublicReadingPerMinute: 1000,
    rateLimitSignedInMemberPerMinute: 1000,
    rateLimitAdminPerMinute: 1000,
    rateLimitPublicWritingPerMinute: 1000,
    rateLimitPublicWritingFailuresPerMinute: 1000,
    rateLimitCheckoutPerMinute: 1000,
    membershipPurchasesPerMinute: 1000,
    openPurchasesPerAddress: 1000,
    organizationCurrency: 'USD',
};

/**
 * Make the shared data and record its ids.
 */
export default async function setup() {
    const context = await request.newContext();
    try {
        const made = {};
        for (const [name, [fixture, method, args]] of Object.entries(SHARED)) {
            made[name] = await runFixture(context, fixture, method, args);
        }
        for (const [name, value] of Object.entries(RUN_SETTINGS)) {
            await runFixture(context, 'setting', 'set', { name, value });
        }
        await runFixture(context, 'paymentPluginUses', 'development', {});
        writeTestData(made);
    } finally {
        await context.dispose();
    }
}
