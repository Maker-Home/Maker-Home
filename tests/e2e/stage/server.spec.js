// The server's smoke, and the fixture address the specs build their data through (docs/codingStandards.md,
// API and Browser tests). These calls go to the server as any client's would, with no browser page.

import { runFixture } from '../helpers/fixtures.js';
import { ID, idPattern } from '../helpers/ids.js';
import { readTestData, stage } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';

/** A public id: `ID_LENGTH` letters and digits (docs/design.md SEC-10). */
const PUBLIC_ID = idPattern('^', ID, '$');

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
    await expectRefusal(await request.get(`${stage.serverUrl}/api/v1/noSuchThing`), 404, 'notFound');
});

test('setup recorded the person it made, by public id', async () => {
    const { person } = readTestData();

    expect(person).toMatchObject({ type: 'Person' });
    expect(person.publicId).toMatch(PUBLIC_ID);
});

test('the fixture address builds a person through the people part and answers its public id', async ({ request }) => {
    const first = await runFixture(request, 'person', 'person', { age: 40 });
    const second = await runFixture(request, 'person', 'person', { age: 40 });

    expect(first).toMatchObject({ type: 'Person' });
    expect(first.publicId).toMatch(PUBLIC_ID);
    expect(second.publicId).not.toBe(first.publicId);
});

test('the fixture address reaches the people fixture and refuses an argument of the wrong type', async ({ request }) => {
    const response = await request.post(`${stage.serverUrl}/stage/fixtures/person/person`, { data: { arguments: { age: 'forty' } } });

    await expectRefusal(response, 400, 'invalidArgument');
});

test('the fixture address refuses a fixture that does not exist with the refusal envelope', async ({ request }) => {
    const response = await request.post(`${stage.serverUrl}/stage/fixtures/noSuchThing/person`, { data: { arguments: {} } });

    await expectRefusal(response, 404, 'notFound');
});
