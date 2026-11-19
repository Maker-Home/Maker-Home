// Your pay and the treasurer's Questions tab (docs/design.md INS-7): on a phone at 360 pixels, a sample
// instructor opens Your pay from Teaching, sees the line of the class they taught waiting, and asks about
// it in the modal; the row then says the treasurer will answer, with no page load. On a desktop, the
// treasurer finds the line on the Questions tab, with the badge Question on Waiting, and answers it in the
// modal; the row leaves the tab in place. The instructor's page, read again, shows the answer and offers
// Ask about this again. Each run makes its own class of two instructors whose attendance is submitted with
// an arrangement set, the first of whom signs in with a password (the fixture
// adminScreens.instructorPayClassTaughtBySignIn). Neither press asks the dialog that confirms it is you.

import { checkAccessibility } from '../../helpers/accessibility.js';
import { runFixture } from '../../helpers/fixtures.js';
import { NARROWEST, checkNoSidewaysScroll, openPage } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { PASSWORD, signIn, signInAsAdmin } from '../../admin/adminSession.js';

/** The admin who keeps the money: a role at manage in every area. */
const AS_TREASURER = { fixture: 'adminScreens', method: 'admin', path: '/admin/instructorPay' };

/** A desktop's window, for the treasurer. */
const DESKTOP = { width: 1280, height: 900 };

test('an instructor asks about a line on a phone, the treasurer answers it on a desktop, and the instructor reads the answer', async ({ page, request, newContext }) => {
    const made = await runFixture(request, 'adminScreens', 'instructorPayClassTaughtBySignIn', { password: PASSWORD });
    const title = made.eventTitle;
    const question = `Was the meeting counted in full? ${Date.now().toString(36)}`;
    const answer = `Yes, the whole meeting is in it. ${Date.now().toString(36)}`;

    await page.setViewportSize({ width: NARROWEST, height: 800 });
    await signIn(page, made.instructor, '/portal/teaching');
    await page.getByTestId('yourPay').click();
    await expect(page).toHaveURL(/\/portal\/teaching\/pay$/);
    await expect(page.getByTestId('payFigures')).toBeVisible();
    await checkAccessibility(page);
    await checkNoSidewaysScroll(page);
    const line = page.getByTestId('payEarning').filter({ hasText: title });
    await expect(line.getByTestId('earningStatus')).toHaveText('Waiting');
    await page.evaluate(() => { window.mhNoLoad = true; });

    await line.getByTestId('askAboutLine').click();
    const modal = page.getByTestId('modalDialog');
    await expect(modal.getByRole('heading', { name: 'Ask the treasurer about this line' })).toBeVisible();
    await checkAccessibility(page);
    await modal.getByLabel('Your question').fill(question);
    await modal.getByRole('button', { name: 'Send' }).click();
    await expect(page.getByTestId('notices')).toContainText('Your question is sent to the treasurer.');
    await expect(modal).toBeHidden();
    await expect(line.getByTestId('questionAsked')).toContainText('The treasurer will answer here.');
    await expect(line.getByTestId('askAboutLine')).toHaveCount(0);
    expect(await page.evaluate(() => window.mhNoLoad)).toBe(true);
    await checkNoSidewaysScroll(page);

    const desk = await (await newContext({ viewport: DESKTOP })).newPage();
    await signInAsAdmin(desk, request, AS_TREASURER);
    const waiting = desk.getByTestId('waitingRow').filter({ hasText: made.instructorName });
    await expect(waiting.getByTestId('questionBadge')).toHaveText('Question');
    await openPage(desk, '/admin/instructorPay/questions');
    await checkAccessibility(desk);
    const row = desk.getByTestId('questionRow').filter({ hasText: question });
    await expect(row).toHaveCount(1);
    const rowId = await row.getAttribute('id');
    await desk.evaluate(() => { window.mhNoLoad = true; });
    await row.getByTestId('answer').click();
    const answering = desk.getByTestId('modalDialog');
    await expect(answering.getByRole('heading', { name: `Answer ${made.instructorName}` })).toBeVisible();
    await expect(answering.getByTestId('answerQuestionNote')).toHaveText(question);
    await answering.getByLabel('Answer').fill(answer);
    await answering.getByRole('button', { name: 'Send' }).click();
    await expect(desk.getByTestId('notices')).toContainText(`Your answer to ${made.instructorName} is sent.`);
    await expect(answering).toBeHidden();
    await expect(desk.locator(`#${rowId}`)).toHaveCount(0);
    expect(await desk.evaluate(() => window.mhNoLoad)).toBe(true);

    await page.reload();
    const answered = page.getByTestId('payEarning').filter({ hasText: title });
    await expect(answered.getByTestId('questionAnswered')).toHaveText(`The treasurer answered: ${answer}`);
    await expect(answered.getByTestId('askAboutLine')).toContainText('Ask about this again');
    await checkNoSidewaysScroll(page);
});
