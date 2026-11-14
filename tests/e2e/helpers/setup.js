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
 * The settings the run holds for every spec. Every spec's browser comes from the stage's one address,
 * and the sign-in pages count what is sent to them by address, the sign-ins and every page opened, so
 * the specs together pass the limits one person's browser has in a minute: the run gives that address
 * room for them all, and a spec stays free of what the specs before it sent.
 */
const RUN_SETTINGS = { rateLimitSignInPerMinute: 1000, rateLimitPublicReadingPerMinute: 1000 };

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
        writeTestData(made);
    } finally {
        await context.dispose();
    }
}
