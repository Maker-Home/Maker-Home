// The run's setup, before any spec: what every spec may lean on is made here, through the fixture
// address, and its ids are written to the run's testData.json (docs/codingStandards.md, Browser tests).
// A spec that needs something of its own makes it itself, with runFixture().

import { request } from '@playwright/test';
import { runFixture } from './fixtures.js';
import { writeTestData } from './stage.js';

/** What setup makes, by name: each a fixture, its method and its arguments. */
const SHARED = { person: ['person', 'person', { age: 40 }] };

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
