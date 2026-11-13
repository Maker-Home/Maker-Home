// The run's setup, before any spec: what every spec may lean on is made here, through the fixture
// address, and its ids are written to the run's testData.json (docs/codingStandards.md, Browser tests).
// A spec that needs something of its own makes it itself, with runFixture().
//
// The shared person is switched on with the hooks part: the people part announces every person it
// makes, and until the hook announcer is built the server refuses the announcement, so no person can be
// made on the stage. Then SHARED gets `person: ['person', 'person']`, and the spec in stage/ that reads it
// loses its fixme.

import { request } from '@playwright/test';
import { runFixture } from './fixtures.js';
import { writeTestData } from './stage.js';

/** What setup makes, by name: each a fixture, its method and its arguments. */
const SHARED = {};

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
        writeTestData(made);
    } finally {
        await context.dispose();
    }
}
