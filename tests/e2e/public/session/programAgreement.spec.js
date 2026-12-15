// A member registers for a class whose program carries an agreement and a handout (docs/design.md
// CNT-7, AGR-5), signs the agreement from the confirmation on the session's panel, on its own page and
// never by a tick, comes back to the panel, which then asks nothing more of it, and opens the handout
// from the class's Documents. At 360 pixels. The class is the memberRegisterScreens fixture's
// `programAgreementClass`: a free class that asks no agreement of its place, of a program carrying "{word} safety rules",
// which must be signed, and "{word} handout", each titled with the spec's own word.
//
// The specs share one database, so each names what it makes with a word of its own.

import { PASSWORD, ownWord, signIn } from '../../admin/adminSession.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

test.use({ viewport: { width: NARROWEST, height: 900 } });

test('a member registers for a class, signs its program\'s agreement from the panel and opens the handout', async ({ page, request }) => {
    const word = ownWord('kiln');
    const made = await runFixture(request, 'memberRegisterScreens', 'programAgreementClass', { word });
    const member = await runFixture(request, 'memberRegisterScreens', 'member', { password: PASSWORD });
    await signIn(page, member, '/portal');
    await openPage(page, `/sessions/${made.event.publicId}`);

    const documents = page.getByTestId('eventDocuments');
    await expect(documents.getByRole('link', { name: `${word} handout` })).toBeVisible();
    await expect(documents.getByRole('link', { name: `${word} safety rules`, exact: true })).toBeVisible();
    await expect(documents.getByTestId('eventDocumentsSign')).toContainText('Sign it before the class');
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);

    const side = page.getByTestId('eventRegisterMember');
    await expect(side.getByTestId('eventToSignOne')).toContainText(`You have not signed ${word} safety rules yet.`);
    await expect(side.getByRole('checkbox'), 'an agreement is never a tick').toHaveCount(0);
    await side.getByRole('button', { name: 'Register', exact: true }).click();
    await expect(page.getByTestId('eventYoursMark')).toBeVisible();
    await expect(page.getByTestId('eventToSignOneReminder')).toContainText(`You still need to sign ${word} safety rules before the class.`);
    await page.getByTestId('eventToSignOneReminder').getByRole('link', { name: 'Sign it now' }).click();

    await expect(page.getByTestId('agreementText')).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
    await page.getByLabel('Full name', { exact: true }).fill('Sample Member');
    await page.getByLabel('I have read this and I agree.').check();
    await page.getByRole('button', { name: 'Sign' }).click();

    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('Agreement signed');
    await expect(page.getByTestId('eventToSignOneReminder'), 'signed, the panel asks nothing more').toHaveCount(0);

    await openPage(page, `/sessions/${made.event.publicId}`);
    await page.getByTestId('eventDocuments').getByRole('link', { name: `${word} handout` }).click();
    await expect(page.getByRole('heading', { name: `${word} handout`, level: 1 })).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
});
