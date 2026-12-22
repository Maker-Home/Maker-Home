// The fixture address the specs build their data through, and the ids setup recorded
// (docs/codingStandards.md, Browser tests). These calls go to the server as any client's would, with no
// browser page.

import { runFixture } from '../helpers/fixtures.js';
import { ID, idPattern } from '../helpers/ids.js';
import { readTestData } from '../helpers/stage.js';
import { expect, test } from '../helpers/watch.js';

/** A public id: `ID_LENGTH` letters and digits (docs/design.md SEC-10). */
const PUBLIC_ID = idPattern('^', ID, '$');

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
