// Pricing levels end to end (docs/design.md EVT-43, EVT-44, EVT-45), on a phone, as the people do it: an
// admin, at a desk in a browser of their own, opens a course's Edit, names its one level Regular, adds VIP,
// dearer and with a number of 1, sets the hours for changing, lists a Store item the Store does not show,
// and saves. A member opens a class of the course, which says "From" the lower price, chooses VIP and
// registers, paying with the saved card the development payment plugin gave them. A second member finds
// VIP drawn disabled and marked Sold out and registers as Regular. The first member changes to Regular on
// My registrations and is told what is given back; the second then changes to VIP, now free again, and
// pays the difference with the saved card. Last, Store items on the registration opens the Store kept to
// the class, which shows the item the whole Store leaves out, and a link kept to the course does the same.
//
// Each step ends with what was stored, read back through the API with the member's own personal token:
// the course's levels, the registration's level, its seat lines and what was given back of them.
//
// It builds on the fixture pricingLevelScreens: `admin`, an admin who manages events and items; `classWithItem`,
// a course of one level at a member's price of 2,000 XXX, the stage's organization having no currency set, which is written XXX with no minor unit, with a class of it three days from now and an item
// the Store does not show, each named with the spec's own word; and `member`, a member in good standing
// with a saved card and a personal token.

import { PASSWORD, makeAdmin, ownWord, signIn } from '../../admin/adminSession.js';
import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { stage } from '../../helpers/stage.js';
import { expect, test } from '../../helpers/watch.js';

/** A desk's screen, for the admin. */
const DESK = { viewport: { width: 1280, height: 900 }, isMobile: false, hasTouch: false };

/**
 * Read an answer of the API as the member, with their personal token.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {{ token: string }} member Who reads.
 * @param {string} path The path under /api/v1, with its query.
 * @returns {Promise<any>} The answer's body.
 */
async function readAs(request, member, path) {
    const answer = await request.get(`${stage.serverUrl}/api/v1${path}`, { headers: { Authorization: `Bearer ${member.token}` } });
    expect(answer.status(), `${path} answered`).toBe(200);
    return answer.json();
}

/**
 * The member's registration standing for the event, as the list of their registrations gives it.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {{ token: string, person: { publicId: string } }} member Whose it is.
 * @param {string} eventId The event.
 * @returns {Promise<any>} The registration, or undefined where none stands.
 */
async function registrationOf(request, member, eventId) {
    const list = await readAs(request, member, `/people/${member.person.publicId}/eventRegistrations?limit=50`);
    return list.items.find((registration) => registration.eventId === eventId && registration.state !== 'canceled');
}

/**
 * The seat lines of a registration on the member's invoices: what each charges and what was given back of it,
 * in minor units, summed.
 *
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {{ token: string, person: { publicId: string } }} member The payer.
 * @param {string} registrationId The registration.
 * @returns {Promise<{ charged: number, refunded: number, paid: number }>} The sums.
 */
async function seatLines(request, member, registrationId) {
    const list = await readAs(request, member, `/people/${member.person.publicId}/invoices?limit=50`);
    const sums = { charged: 0, refunded: 0, paid: 0 };
    for (const row of list.items) {
        const invoice = await readAs(request, member, `/invoices/${row.id}`);
        if (invoice.state === 'void') {
            continue;
        }
        for (const line of invoice.lines.filter((each) => each.type === 'classSeat' && each.forId === registrationId)) {
            sums.charged += line.amount.amount;
            sums.refunded += line.refunded.amount;
            sums.paid += line.paid.amount;
        }
    }
    return sums;
}

/**
 * Press the register button and wait until the registration stands with its charge settled: the press answers
 * once the charge is settled, or says it is taking longer and reads its side again until it is.
 *
 * @param {import('@playwright/test').Page} page The event's page.
 * @param {string} words What the button says.
 */
async function registerAndWait(page, words) {
    await page.getByTestId('eventRegisterMember').getByRole('button', { name: words }).click();
    const registered = page.getByTestId('eventYoursMark');
    await expect(registered.or(page.getByTestId('eventWaiting'))).toBeVisible({ timeout: 9000 });
    await expect(registered).toBeVisible({ timeout: 9000 });
    await expect(async () => {
        await page.reload();
        await expect(page.getByTestId('eventYoursMark')).toBeVisible({ timeout: 1000 });
        await expect(page.getByTestId('eventPaying')).toHaveCount(0, { timeout: 1000 });
    }).toPass({ timeout: 9000 });
}

test('pricing levels: an admin adds VIP to a course, members register at each level, change it, and open the Store kept to the class', async ({ page, request, newContext }) => {
    test.setTimeout(180_000);
    const word = ownWord('Lv');
    const made = await runFixture(request, 'pricingLevelScreens', 'classWithItem', { word });
    const title = `${word} course`;
    const kit = `${word} kit`;
    const eventId = made.event.publicId;
    const first = await runFixture(request, 'pricingLevelScreens', 'member', { password: PASSWORD });
    const second = await runFixture(request, 'pricingLevelScreens', 'member', { password: PASSWORD });
    expect([first.card, second.card], 'the stage reads the development payment plugin').toEqual([true, true]);

    // 1. The admin gives the course two levels, the hours for changing and a Store item, and saves.
    const admin = await makeAdmin(request, 'pricingLevelScreens', 'admin');
    const desk = await (await newContext(DESK)).newPage();
    await signIn(desk, admin, `/admin/courses/${made.course.publicId}`);
    await desk.getByTestId('editCourse').click();
    const modal = desk.getByTestId('modalDialog');
    await expect(modal.getByTestId('courseForm')).toBeVisible();
    const rows = modal.getByTestId('pricingLevelRow');
    await expect(rows).toHaveCount(1);
    await rows.first().getByLabel('Level name').fill('Regular');
    await modal.getByRole('button', { name: '+ Add pricing level' }).click();
    await expect(rows).toHaveCount(2);
    await rows.last().getByLabel('Level name').fill('VIP');
    await rows.last().getByLabel('A member\'s price').fill('4000');
    await rows.last().getByLabel('A nonmember\'s price').fill('5500');
    await rows.last().getByLabel('Most registrations').fill('1');
    // Seats are limited by the event's own number or by its levels' numbers, never both (EVT-43).
    await modal.getByLabel('Seats', { exact: true }).fill('');
    await modal.getByLabel('Change of option, hours before the class').fill('1');
    const choice = modal.getByTestId('itemChoice').filter({ hasText: kit });
    await expect(choice.getByTestId('itemNotShown')).toBeVisible();
    await choice.getByRole('checkbox').check();
    await modal.getByRole('button', { name: 'Save' }).click();

    await expect(modal).toBeHidden();
    await expect(desk.getByTestId('notice').filter({ hasText: 'The course was changed.' })).toBeVisible();
    await expect(desk.getByTestId('pricingLevelName')).toHaveText(['Regular', 'VIP']);
    const course = await readAs(request, first, `/courses/${made.course.publicId}`);
    expect(course.pricingLevels.map((level) => [level.name, level.memberPrice.amount, level.limit])).toEqual([['Regular', 2000, null], ['VIP', 4000, 1]]);
    expect(course.pricingLevelChangeHoursBefore).toBe(1);
    expect(course.itemIds).toEqual([made.item.publicId]);

    // 2. The first member opens the class: "From" the lower price; they choose VIP and pay with the saved card.
    await signIn(page, first, '/portal/registrations');
    await openPage(page, `/events/${eventId}`);
    const side = page.getByTestId('eventRegisterMember');
    await expect(side).toContainText('From 2,000 XXX');
    await expect(side.getByRole('radio', { name: /^Regular/ })).toBeChecked();
    await expect(side.getByRole('radio', { name: /ending 4242$/ })).toBeChecked();
    await side.getByRole('radio', { name: /^VIP/ }).check();
    await side.getByRole('button', { name: /^Register and pay / }).click();
    // The button priced the level chosen when the page was drawn; where it was Regular's, the server refuses
    // the amount and the side is drawn again with VIP kept and priced, to be pressed once more.
    const atVip = page.getByTestId('eventRegisterMember').getByRole('button', { name: 'Register and pay 4,000 XXX' });
    await expect(page.getByTestId('eventYoursMark').or(page.getByTestId('eventWaiting')).or(atVip)).toBeVisible({ timeout: 9000 });
    if (await atVip.isVisible()) {
        await expect(page.getByTestId('eventRegisterMember').getByRole('radio', { name: /^VIP/ })).toBeChecked();
        await registerAndWait(page, 'Register and pay 4,000 XXX');
    } else {
        await expect(page.getByTestId('eventYoursMark')).toBeVisible({ timeout: 9000 });
    }
    await expect.poll(async () => (await registrationOf(request, first, eventId))?.pricingLevel?.name, { timeout: 9000 }).toBe('VIP');
    const firstRegistration = await registrationOf(request, first, eventId);
    expect([firstRegistration.state, firstRegistration.price.amount]).toEqual(['confirmed', 4000]);
    expect(await seatLines(request, first, firstRegistration.id)).toEqual({ charged: 4000, refunded: 0, paid: 4000 });

    // 3. The second member finds VIP sold out and registers as Regular.
    const other = await (await newContext()).newPage();
    await signIn(other, second, '/portal/registrations');
    await openPage(other, `/events/${eventId}`);
    const otherSide = other.getByTestId('eventRegisterMember');
    const vip = otherSide.getByRole('radio', { name: /^VIP/ });
    await expect(vip).toBeDisabled();
    await expect(otherSide.getByTestId('eventLevelChoice')).toContainText('Sold out');
    await expect(otherSide.getByRole('radio', { name: /^Regular/ })).toBeChecked();
    await registerAndWait(other, 'Register and pay 2,000 XXX');
    await expect.poll(async () => (await registrationOf(request, second, eventId))?.state, { timeout: 9000 }).toBe('confirmed');
    const secondRegistration = await registrationOf(request, second, eventId);
    expect([secondRegistration.pricingLevel.name, secondRegistration.price.amount]).toEqual(['Regular', 2000]);
    expect(await seatLines(request, second, secondRegistration.id)).toEqual({ charged: 2000, refunded: 0, paid: 2000 });

    // 4. The first member changes to Regular on My registrations and is told what is given back.
    await openPage(page, '/portal/registrations');
    const row = page.getByTestId('comingRegistration').filter({ hasText: title });
    await expect(row.getByTestId('registrationLevel')).toHaveText('· VIP');
    await row.getByTestId('changeOption').click();
    const box = page.getByTestId('modalDialog');
    await expect(box.getByTestId('changeOptionNow')).toHaveText(`${title}. Now: VIP.`);
    const regular = box.getByRole('radio', { name: /^Regular/ });
    await expect(box.getByTestId('changeOptionChoices')).toContainText('2,000 XXX back');
    await regular.check();
    await box.getByRole('button', { name: 'Edit option' }).click();
    await expect(box).toBeHidden();
    await expect(page.getByTestId('notice').filter({ hasText: 'The option is now Regular.' })).toContainText('2,000 XXX is being refunded to the payment method used.');
    await expect(row.getByTestId('registrationLevel')).toHaveText('· Regular');
    expect((await registrationOf(request, first, eventId)).pricingLevel.name).toBe('Regular');
    await expect.poll(async () => seatLines(request, first, firstRegistration.id), { timeout: 9000 }).toEqual({ charged: 4000, refunded: 2000, paid: 4000 });

    // 5. The second member changes to VIP, free again, and pays the difference with the saved card.
    await openPage(other, '/portal/registrations');
    const otherRow = other.getByTestId('comingRegistration').filter({ hasText: title });
    await expect(otherRow.getByTestId('registrationLevel')).toHaveText('· Regular');
    await otherRow.getByTestId('changeOption').click();
    const otherBox = other.getByTestId('modalDialog');
    await expect(otherBox.getByTestId('changeOptionChoices')).toContainText('2,000 XXX more, paid before it changes');
    await otherBox.getByRole('radio', { name: /^VIP/ }).check();
    await expect(otherBox.getByTestId('changeOptionPayWith').getByRole('radio', { name: /ending 4242/ })).toBeChecked();
    await otherBox.getByRole('button', { name: 'Edit option' }).click();
    await expect(otherBox).toBeHidden();
    await expect(other.getByTestId('notice').filter({ hasText: /^(Paid\. The option is changed\.|The payment is still going through\.)/ })).toBeVisible();
    await expect(async () => {
        await other.reload();
        await expect(other.getByTestId('comingRegistration').filter({ hasText: title }).getByTestId('registrationLevel')).toHaveText('· VIP', { timeout: 1000 });
    }).toPass({ timeout: 9000 });
    expect((await registrationOf(request, second, eventId)).pricingLevel.name).toBe('VIP');
    expect(await seatLines(request, second, secondRegistration.id)).toEqual({ charged: 4000, refunded: 0, paid: 4000 });

    // 6. Store items opens the Store kept to the class, which shows the item the whole Store leaves out.
    await openPage(page, '/portal/registrations');
    await page.getByTestId('comingRegistration').filter({ hasText: title }).getByTestId('storeItems').click();
    await expect(page).toHaveURL(new RegExp(`/portal/store\\?eventId=${eventId}$`));
    await expect(page.getByTestId('storeKeptTo')).toContainText(`These items go with ${title}.`);
    await expect(page.getByTestId('itemTile').filter({ hasText: kit })).toBeVisible();
    await page.getByTestId('storeWhole').click();
    await expect(page.getByTestId('storeKeptTo')).toHaveCount(0);
    await expect(page.getByTestId('itemTile').filter({ hasText: kit })).toHaveCount(0);
    await openPage(page, `/portal/store?courseId=${made.course.publicId}`);
    await expect(page.getByTestId('storeKeptTo')).toContainText(`These items go with ${title}.`);
    await expect(page.getByTestId('itemTile').filter({ hasText: kit })).toBeVisible();
    const keptToClass = await readAs(request, first, `/items?eventId=${eventId}&limit=50`);
    expect(keptToClass.items.map((item) => item.id)).toEqual([made.item.publicId]);
    const whole = await readAs(request, first, '/items?limit=200');
    expect(whole.items.map((item) => item.id)).not.toContain(made.item.publicId);
});
