// The group Documents of a program's page, which is its form (docs/design.md CNT-7): with script off the
// positions show and the buttons to move them do not.
//
// The admin and the program are made by the fixture `adminProgramDocumentsScreens`: its method `admin`, an
// admin whose role manages programs and reads documents, and its method `program`, a program carrying two
// documents, in order, each titled with the spec's own word.

import { runFixture } from '../../helpers/fixtures.js';
import { expect, test } from '../../helpers/watch.js';
import { makeAdmin, ownWord, signIn } from '../adminSession.js';

test('with script off, the program\'s page shows each document\'s position and no buttons to move it', async ({ browser, request }) => {
    const word = ownWord('order');
    const admin = await makeAdmin(request, 'adminProgramDocumentsScreens', 'admin');
    const made = await runFixture(request, 'adminProgramDocumentsScreens', 'program', { word });
    const context = await browser.newContext({ javaScriptEnabled: false });
    const page = await context.newPage();
    await signIn(page, admin, `/admin/programs/${made.program.publicId}`);

    await expect(page.getByTestId('documentPosition').first()).toBeVisible();
    await expect(page.getByLabel(`Position of ${made.titles[0]}`)).toHaveValue('1');
    await expect(page.getByLabel(`Position of ${made.titles[1]}`)).toHaveValue('2');
    await expect(page.getByRole('button', { name: /^Move up/ })).toHaveCount(0);
    await context.close();
});
