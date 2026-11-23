// The kit's picture field (referenceFrontend/public/assets/camera.js, App\Enums\PictureField), on the
// Photo group of a person's Edit, which the person's page opens in the modal: a picture longer than the kit draws
// one (4000 pixels, 3 MB), or larger in bytes than the field takes, is put back into the field smaller, as
// a JPEG, drawn upright as the phone recorded it; a picture within both (1200 pixels, 300 KB) is left as it
// was chosen, and so is a file that is no picture; and a
// document's file field, which is no picture field, is never touched. A request the web server refuses
// whole as too large is drawn beside the field with the sentence the form carries, and the form can be
// sent again.

import { runFixture } from '../../helpers/fixtures.js';
import { heldIn, makePicture } from '../../helpers/pictures.js';
import { expect, expectErrorStatus, test } from '../../helpers/watch.js';
import { openAdminPage, ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin who keeps the documents: a role at manage in every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin', path: '/admin/documents' };

/** The kit's longest side for a picture made smaller, as camera.js sets it. */
const LONGEST_SIDE = 1600;

/**
 * Open a new person's page and their Edit in the modal, and give back the field of its Photo group.
 *
 * @param {import('@playwright/test').Page} page The page, signed in.
 * @param {import('@playwright/test').APIRequestContext} request The stage's requests.
 * @returns {Promise<import('@playwright/test').Locator>} The photo's field.
 */
async function openPhotoForm(page, request) {
    const person = await runFixture(request, 'adminScreens', 'personNamed', { name: ownWord('Pictured') });
    await openAdminPage(page, `/admin/people/${person.publicId}`);
    await page.getByTestId('details').getByRole('link', { name: 'Edit' }).click();
    const form = page.getByTestId('modalDialog').getByTestId('detailsForm');
    await expect(form).toBeVisible();
    return form.getByTestId('photoGroup').getByLabel('Picture');
}

/**
 * Press a form's button and give back the body the browser sent: the press waits for any picture being
 * made smaller, so the body is what the form sends.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').Locator} button The button.
 * @returns {Promise<Buffer>} The body sent.
 */
async function sent(page, button) {
    const [sending] = await Promise.all([
        page.waitForRequest((one) => one.method() === 'POST' && (one.headers()['content-type'] || '').startsWith('multipart/form-data')),
        button.click(),
    ]);
    return sending.postDataBuffer();
}

/** The save of the person's Edit in the modal. */
const SAVE = 'Save';

test('a picture longer than the kit draws one is sent smaller, as a JPEG, upright', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const field = await openPhotoForm(page, request);
    // A phone's photo of 4000 by 3000 and 3 MB, stored lying on its side and recorded as turned a quarter to the right.
    const picture = await makePicture(page, { name: 'camera.jpg', type: 'image/jpeg', width: 4000, height: 3000, orientation: 6, bytes: 3_000_000 });

    await field.setInputFiles(picture);
    await expect.poll(async () => (await heldIn(field))?.type).toBe('image/jpeg');
    await expect.poll(async () => (await heldIn(field))?.size).toBeLessThan(picture.buffer.length);
    const held = await heldIn(field);
    const body = await sent(page, page.getByTestId('modalDialog').getByRole('button', { name: SAVE, exact: true }));

    expect(held.type).toBe('image/jpeg');
    expect(held.name).toBe('camera.jpg');
    expect(held.height, 'drawn upright, as the phone recorded it').toBe(LONGEST_SIDE);
    expect(held.width).toBe(1200);
    expect(body.includes(picture.buffer), 'the original is not sent').toBe(false);
    expect(body.length).toBeLessThan(picture.buffer.length);
    expect(body.toString('latin1')).toMatch(/filename="camera\.jpg"\r\nContent-Type: image\/jpeg/);
    await expect(page.getByTestId('notice').filter({ hasText: 'The photo was saved.' })).toBeVisible();
});

test('a picture within the kit\'s side and the field\'s bytes, and a file that is no picture, are sent as they were chosen', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    let field = await openPhotoForm(page, request);
    const save = () => page.getByTestId('modalDialog').getByRole('button', { name: SAVE, exact: true });
    const within = await makePicture(page, { name: 'within.jpg', type: 'image/jpeg', width: 1200, height: 900, bytes: 300_000 });

    await field.setInputFiles(within);
    const body = await sent(page, save());
    expect(body.includes(within.buffer), 'the picture is sent byte for byte').toBe(true);
    expect(body.toString('latin1')).toContain('filename="within.jpg"');
    await expect(page.getByTestId('notice').filter({ hasText: 'The photo was saved.' })).toBeVisible();

    field = await openPhotoForm(page, request);
    const notes = { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from('Not a picture.') };
    await field.setInputFiles(notes);
    const refused = await sent(page, save());
    expect(refused.includes(notes.buffer)).toBe(true);
    expect(refused.toString('latin1')).toContain('filename="notes.txt"');
});

test('a picture within the kit\'s side but over the field\'s bytes is sent smaller', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const field = await openPhotoForm(page, request);
    const most = Number(await field.getAttribute('data-mh-picture-bytes'));
    const heavy = await makePicture(page, { name: 'heavy.jpg', type: 'image/jpeg', width: 1200, height: 900, bytes: most + 100_000 });

    await field.setInputFiles(heavy);
    await expect.poll(async () => (await heldIn(field))?.size).toBeLessThan(most);
    expect(await heldIn(field)).toMatchObject({ name: 'heavy.jpg', type: 'image/jpeg', width: 1200, height: 900 });
    const body = await sent(page, page.getByTestId('modalDialog').getByRole('button', { name: SAVE, exact: true }));

    expect(body.length, 'what is sent is within the field\'s bytes').toBeLessThan(most);
    await expect(page.getByTestId('notice').filter({ hasText: 'The photo was saved.' })).toBeVisible();
});

test('a document\'s file field is never touched, whatever picture is chosen in it', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const modal = page.getByTestId('modalDialog');
    await page.getByRole('link', { name: 'Create document' }).click();
    await modal.getByLabel('Title').fill(`Shop sign ${ownWord('doc')}`);
    await modal.getByLabel('Body').fill('The sign.');
    await modal.getByRole('button', { name: 'Create document' }).click();
    await page.getByTestId('addFile').click();
    const field = modal.getByLabel('File');
    await expect(field).toBeVisible();
    const large = await makePicture(page, { name: 'sign.jpg', type: 'image/jpeg', width: 9000, height: 300, orientation: 6 });

    await field.setInputFiles(large);
    const body = await sent(page, modal.locator('form').filter({ has: field }).locator('button[type="submit"]').last());

    expect(body.includes(large.buffer), 'the file is sent byte for byte').toBe(true);
    expect(body.toString('latin1')).toContain('filename="sign.jpg"');
});

test('a request the web server refuses as too large says beside the field that the file did not arrive, and can be sent again', async ({ page, request }) => {
    await signInAsAdmin(page, request);
    const field = await openPhotoForm(page, request);
    const sending = page.getByTestId('modalDialog').locator('form').filter({ has: field });
    const words = await sending.getAttribute('data-mh-file-not-arrived');
    expect(words).toMatch(/^That file didn't arrive\. Files up to \d+ MB can be sent; try again, or choose a smaller one\.$/);
    const action = await sending.getAttribute('action');
    expectErrorStatus(page, action, 413);
    await page.route(action, (route) => (route.request().method() === 'POST'
        ? route.fulfill({ status: 413, contentType: 'text/html', body: '<html><head><title>413 Request Entity Too Large</title></head><body></body></html>' })
        : route.continue()));

    await field.setInputFiles(await makePicture(page, { name: 'photo.png', type: 'image/png', width: 40, height: 30 }));
    const save = page.getByTestId('modalDialog').getByRole('button', { name: SAVE, exact: true });
    await save.click();

    await expect(page.getByTestId('modalDialog').getByText(words, { exact: true })).toBeVisible();
    await expect(field).toHaveAttribute('aria-invalid', 'true');
    await expect(save).toBeEnabled();
});
