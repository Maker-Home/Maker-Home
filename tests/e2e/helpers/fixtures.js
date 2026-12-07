// The fixture address: the one way a spec builds what it needs (docs/codingStandards.md, Browser tests).
//
// The server serves POST /stage/fixtures/{fixture}/{method} in the testing environment only, which is
// the stage's. It runs one method of a fixture class under server/database/fixtures/, through production
// code, with the named arguments given, and answers what was made: each record as its type and its
// public id. `person` is PersonFixture, and so on for every fixture a part adds, with nothing to change here.
// It asks for JSON, so a failure is answered in the API's envelope; an answer that is not JSON is shown whole.

import { stage } from './stage.js';

/**
 * Run one fixture method on the stage's server.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {string} fixture The fixture's name, lowerCamelCase: `person` for PersonFixture.
 * @param {string} method The method: `person`, `withSignIn`.
 * @param {Record<string, unknown>} [args] Its arguments, by name: JSON values only.
 * @returns {Promise<unknown>} What it made.
 */
export async function runFixture(request, fixture, method, args = {}) {
    const response = await request.post(`${stage.serverUrl}/stage/fixtures/${fixture}/${method}`, {
        data: { arguments: args },
        headers: { Accept: 'application/json' },
    });
    const text = await response.text();
    let body;
    try {
        body = JSON.parse(text);
    } catch {
        throw new Error(`The fixture ${fixture}.${method} answered ${response.status()} with no JSON: ${text.slice(0, 1000)}`);
    }
    if (!response.ok()) {
        throw new Error(`The fixture ${fixture}.${method} was refused with ${response.status()}: ${JSON.stringify(body)}`);
    }
    return body.made;
}
