// The server's smoke, and the fixture address the specs build their data through (docs/codingStandards.md,
// API and Browser tests). These calls go to the server as any client's would, with no browser page.

import { runFixture } from '../helpers/fixtures.js';
import { readTestData, stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';

/** A public id: 22 letters and digits (docs/design.md SEC-10). */
const PUBLIC_ID = /^[0-9A-Za-z]{22}$/;

/**
 * Assert that an answer is the refusal envelope with a code, and that it is not to be stored.
 *
 * @param {import('@playwright/test').APIResponse} response The answer.
 * @param {number} status The status it should carry.
 * @param {string} code The refusal's code.
 */
async function expectRefusal(response, status, code) {
    expect(response.status()).toBe(status);
    expect(response.headers()['cache-control']).toContain('no-store');
    const body = await response.json();
    expect(Object.keys(body)).toEqual(['error']);
    expect(body.error).toMatchObject({ code });
    expect(typeof body.error.message).toBe('string');
    expect(typeof body.error.devMessage).toBe('string');
}

test('the server answers an unknown API address with the refusal envelope', async ({ request }) => {
    await expectRefusal(await request.get(`${stage.serverCallUrl}/api/v1/noSuchThing`), 404, 'notFound');
});

/** Why the people fixture cannot run on the stage yet: switch the two tests below on with the hooks part. */
const NO_HOOK_ANNOUNCER = 'The people part announces every person it makes, and the server has no hook announcer until the hooks part is built.';

test('setup recorded the person it made, by public id', async () => {
    test.fixme(true, NO_HOOK_ANNOUNCER);
    const { person } = readTestData();

    expect(person).toMatchObject({ type: 'Person' });
    expect(person.publicId).toMatch(PUBLIC_ID);
});

test('the fixture address builds a person through the people part and answers its public id', async ({ request }) => {
    test.fixme(true, NO_HOOK_ANNOUNCER);
    const first = await runFixture(request, 'person', 'person', { age: 40 });
    const second = await runFixture(request, 'person', 'person', { age: 40 });

    expect(first).toMatchObject({ type: 'Person' });
    expect(first.publicId).toMatch(PUBLIC_ID);
    expect(second.publicId).not.toBe(first.publicId);
});

test('the fixture address reaches the people fixture and refuses an argument of the wrong type', async ({ request }) => {
    const response = await request.post(`${stage.serverCallUrl}/stage/fixtures/person/person`, { data: { arguments: { age: 'forty' } } });

    await expectRefusal(response, 400, 'malformed');
});

test('the fixture address refuses a fixture that does not exist with the refusal envelope', async ({ request }) => {
    const response = await request.post(`${stage.serverCallUrl}/stage/fixtures/noSuchThing/person`, { data: { arguments: {} } });

    await expectRefusal(response, 404, 'notFound');
});
