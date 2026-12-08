// Joining online (docs/design.md MEM-4, MEM-5, D224, D243), with the development payment plugin, whose
// fields are plain test fields that choose the outcome. The joiningScreens fixture makes a plan the public
// can buy and the agreement that holds memberships. A visitor goes from the public home to Join, chooses
// the plan, gives their details, signs the agreement on its own page by typing their name, pays at the
// checkout page and is told they are a member; the record is read back through the server. An address on
// file stops the form before any payment and offers to sign in. A decline offers another try. Choosing
// another plan lets the joining go and goes back to the plans. A visitor types the address twice, and two
// that differ are refused on the form. Before paying, the visitor is shown the address the confirmation
// goes to, and may press "Edit" and correct it on the form. Once paid, "Done" forgets the joining in this browser. A person signed in joins as themselves
// from the warning at the top of their home, which a good standing then no longer draws. Each page is opened at 360 pixels wide too, with the
// accessibility check.

import { PASSWORD, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage, topMenuLink } from '../../helpers/pages.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';

// A flow here opens several pages, each checked at two widths: more than ten seconds hold on the stage.
test.describe.configure({ timeout: 30_000 });

/**
 * A unique address for one run of one spec.
 *
 * @param {string} word What the address is for.
 * @returns {string} The address.
 */
function freshAddress(word) {
    return `${word}.${Date.now()}.${Math.floor(Math.random() * 1e6)}@example.org`;
}

/**
 * A date of birth this many years ago, as a date field takes it.
 *
 * @param {number} years How many years ago.
 * @returns {string} The day.
 */
function yearsAgo(years) {
    const day = new Date();
    day.setUTCFullYear(day.getUTCFullYear() - years);
    return day.toISOString().slice(0, 10);
}

/**
 * Choose the fixture's plan from the public home, and give a visitor's details.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ planName: string }} made What the fixture made.
 * @param {string} email The address typed.
 * @param {number} age How old the visitor is.
 * @param {string} confirmation The address typed a second time.
 */
async function startAsVisitor(page, made, email, age = 34, confirmation = email) {
    await openPage(page, '/');
    await (await topMenuLink(page, 'publicNavigation', 'Join')).click();
    await expect(page.getByTestId('plans')).toBeVisible();
    await page.getByRole('link', { name: `Choose ${made.planName}` }).click();
    await openPage(page, new URL(page.url()).pathname);
    await page.getByLabel('Legal name').fill('Sample Visitor');
    await page.getByLabel('Email', { exact: true }).fill(email);
    await page.getByLabel('Confirm email', { exact: true }).fill(confirmation);
    await page.getByLabel('Date of birth').fill(yearsAgo(age));
    await page.getByTestId('joinContinue').click();
}

/**
 * Sign the agreement on its own page, then go on to pay.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function signAndGoToPay(page) {
    await expect(page.getByTestId('joinAgreementPage')).toBeVisible();
    await openPage(page, new URL(page.url()).pathname);
    await page.getByLabel('Full name', { exact: true }).fill('Sample Visitor');
    await page.getByLabel('I have read this and I agree.').check();
    await page.getByTestId('agreementSignButton').click();
    await expect(page.getByTestId('joinPayButton')).toBeVisible();
    await openPage(page, new URL(page.url()).pathname);
    await page.getByTestId('joinPayButton').click();
    await expect(page.getByLabel('Test outcome')).toBeVisible();
}

test('two addresses that differ are refused on the form', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const email = freshAddress('twice');

    await startAsVisitor(page, made, email, 34, `x${email}`);

    await expect(page.getByTestId('refusal')).toContainText('The two email addresses do not match.');
    await expect(page.getByTestId('joinForm')).toBeVisible();
    await expect(page.getByLabel('Email', { exact: true })).toHaveValue(email);
    await expect(page.getByTestId('joinAgreementPage')).toHaveCount(0);
});

test('the address is shown back before paying, and Edit puts it back on the form', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const mistyped = freshAddress('mistyped');

    await startAsVisitor(page, made, mistyped);
    await page.getByLabel('Full name', { exact: true }).fill('Sample Visitor');
    await page.getByLabel('I have read this and I agree.').check();
    await page.getByTestId('agreementSignButton').click();
    await expect(page.getByTestId('joinAddressShown')).toContainText(`We will send your confirmation to ${mistyped}.`);
    await expect(page.getByRole('checkbox')).toHaveCount(0);

    await page.getByTestId('joinChangeAddress').click();
    await expect(page.getByTestId('joinForm')).toBeVisible();
    await expect(page.getByLabel('Email', { exact: true })).toHaveValue(mistyped);
});

test('a visitor joins from the public home and is told they are a member', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const email = freshAddress('joiner');

    await startAsVisitor(page, made, email);
    await signAndGoToPay(page);
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();

    await expect(page.getByTestId('joinDone')).toContainText('Your membership has started');
    await expect(page.getByTestId('joinSetUpLink')).toContainText(`Open the email we sent to ${email}`);
    expect(new URL(page.url()).pathname).toMatch(/^\/join\/purchases\/[A-Za-z0-9]{22}$/);
    await openPage(page, new URL(page.url()).pathname);
    const member = await runFixture(request, 'joiningScreens', 'standingOf', { email });
    expect(member.standing).toBe('good');
    const donePage = new URL(page.url()).pathname;
    await page.getByTestId('joinDoneButton').click();
    await expect(page.getByTestId('plans')).toBeVisible();
    // Done forgot the joining in this browser, so its page is no longer found here.
    expectErrorStatus(page, donePage, 404);
    await page.goto(donePage);
    await expect(page.getByTestId('joinDone')).toHaveCount(0);
});

test('an address on file stops the form before any payment and offers to sign in', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const taken = await runFixture(request, 'joiningScreens', 'personWithSignIn', { password: PASSWORD });

    await startAsVisitor(page, made, taken.address);

    await expect(page.getByTestId('refusal')).toContainText('An account with this email address exists already');
    await expect(page.getByTestId('joinSignIn')).toBeVisible();
    await expect(page.getByTestId('joinAgreementPage')).toHaveCount(0);
});

test('a visitor under 18 is told to come with a guardian', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');

    await startAsVisitor(page, made, freshAddress('young'), 12);

    await expect(page.getByTestId('refusal')).toContainText('guardian');
    await expect(page.getByTestId('joinForm')).toBeVisible();
});

test('a decline says why and offers another try, and the visitor is not a member', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const email = freshAddress('declined');

    await startAsVisitor(page, made, email);
    await signAndGoToPay(page);
    await page.getByLabel('Test outcome').selectOption('neverWorks');
    await page.getByTestId('checkoutPay').click();

    await expect(page.getByTestId('checkoutFailed')).toContainText('will not work for this payment');
    await expect(page.getByTestId('checkoutRetry')).toBeVisible();
    const member = await runFixture(request, 'joiningScreens', 'standingOf', { email });
    expect(member.standing).toBeNull();
});

test('a person signed in with no membership joins as themselves from their home', async ({ page, request }) => {
    await runFixture(request, 'joiningScreens', 'plan');
    const person = await runFixture(request, 'joiningScreens', 'personWithSignIn', { password: PASSWORD });
    await signIn(page, person, '/portal');

    await expect(page.getByTestId('standing'), 'the home warns at the top').toBeVisible();
    await expect(page.getByTestId('standingJoin')).toHaveText('Become a member');
    await page.getByTestId('standingJoin').click();
    await page.getByTestId('planChoose').first().click();
    await expect(page.getByTestId('joinAsYourself')).toBeVisible();
    await expect(page.getByLabel('Email', { exact: true })).toHaveCount(0);
    await expect(page.getByLabel('Confirm email', { exact: true })).toHaveCount(0);
    await page.getByTestId('joinContinue').click();
    await page.getByLabel('Full name', { exact: true }).fill('Sample Person');
    await page.getByLabel('I have read this and I agree.').check();
    await page.getByTestId('agreementSignButton').click();
    await page.getByTestId('joinPayButton').click();
    await page.getByLabel('Test outcome').selectOption('succeeded');
    await page.getByTestId('checkoutPay').click();

    await expect(page.getByTestId('joinDone')).toBeVisible();
    await expect(page.getByTestId('joinYourHome')).toBeVisible();
    await page.getByTestId('joinYourHome').click();
    await expect(page.locator('[data-mh-keep][data-standing]'), 'the home keeps the good standing for the phone').toHaveAttribute('data-standing', /good standing/);
    await expect(page.getByTestId('standing'), 'and a good standing draws no warning').toHaveCount(0);
});

test('choosing another plan lets the joining go and goes back to the plans', async ({ page, request }) => {
    const made = await runFixture(request, 'joiningScreens', 'plan');
    const email = freshAddress('another');

    await startAsVisitor(page, made, email);
    await expect(page.getByTestId('joinAgreementPage')).toBeVisible();
    await page.getByLabel('Full name', { exact: true }).fill('Sample Visitor');
    await page.getByLabel('I have read this and I agree.').check();
    await page.getByTestId('agreementSignButton').click();
    await page.getByTestId('joinChooseAnother').click();

    await expect(page).toHaveURL(/\/join$/);
    await expect(page.getByTestId('plans')).toBeVisible();
    const member = await runFixture(request, 'joiningScreens', 'standingOf', { email });
    expect(member.standing).toBeNull();
});
