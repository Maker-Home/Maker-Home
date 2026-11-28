// The check of the document editor (the committed rich text and Markdown editor, vendor/stacks-editor/,
// drawn by public/assets/documentEditor.js) on the pages that write a document's text: New document, and
// the page of a text document that holds a picture and a file of its own. Under the suite's watch, which
// fails on a breach of the content security policy, a page or console error and a request to another
// host, and with every request after the editor opened held to the page itself, the frontend's own files
// and the document's own files:
//  1. loading, typing, each toolbar control shown, the heading menu, the link box, Insert file for a file
//     and a picture, undo and redo, copy, cut and paste inside the editor, pasting a plain address, pasting
//     a table with an aligned cell as markup, Ctrl+click on a link, which opens nothing, and dropping a
//     picture file inside the editing surface, which opens no upload and sends nothing anywhere;
//  2. the switch between rich text and Markdown by the keyboard alone, with its focus shown, giving back
//     the same text, and Tab and Shift+Tab leaving the editing surface from a paragraph;
//  3. at 360 pixels wide, no sideways scroll of the page, every control shown within reach, and typing;
//  4. with script off, the text area, which Create sends;
//  5. the accessibility check, in the light and the dark theme, in rich text and in Markdown;
//  6. the editor working with the frontend's stylesheets alone, its vendor's design system not loaded;
//  7. each case of the shared Markdown cases that names its round trip coming back as that text, the
//     same again after a second round, and every security case drawn with no link of another scheme and
//     no picture from anywhere but the frontend;
//  8. no control shown that offers what a document does not hold;
//  9. Save sending the editor's Markdown, its break of two spaces kept, and not the editor's switch;
// 10. a text nobody changed, switched to Markdown and back, sent exactly as it was loaded, so Save says
//     nothing was changed and a save of the menu's tick alone publishes no version;
// 11. a picture of the document drawn only from a path the browser reads on the page's own host.
// 12. on a document's page, Preview after text typed, which goes without the form's key and leaves Save
//     working, and Preview then a file added, after which Save still saves.
// The cases are referenceFrontend/tests/Fixtures/markdown.json, which the frontend's Markdown reader
// reads too; the two file ids the cases name are put in place of the ids of the document's own files.

import fs from 'node:fs';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { makePicture } from '../../helpers/pictures.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The page that writes a new document. */
const NEW_PAGE = '/admin/documents/new';

/** The shared Markdown cases. */
const CASES = JSON.parse(fs.readFileSync(new URL('../../../../referenceFrontend/tests/Fixtures/markdown.json', import.meta.url), 'utf8'));

/** What the toolbar's buttons are named, each followed by its shortcut: everything it shows. */
const SHOWN_CONTROLS = ['Heading', 'Bold', 'Italic', 'Link', 'Blockquote', 'Insert file', 'Numbered list', 'Bulleted list', 'Horizontal rule', 'Undo', 'Redo'];

/** Words of a control for what a document does not hold. */
const OFF_CONTROLS = /code|strikethrough|spoiler|table|image|subscript|superscript|keyboard|tag|help|more/i;

/** The names of the document's own files, as the editor's Insert file lists them. */
const PICTURE = 'floor-plan.png';
const FILE = 'shop-rules.txt';

/** A text with some of each part of Markdown a document holds. */
const SAMPLE = '# Using the laser cutter\n\nRead this before your **first cut**. Ask an *instructor* when anything is unclear.\n\n'
    + '1. Check the bed is clear.\n2. Turn on the air assist.\n\n- Never leave a cut running.\n- Keep the lid closed.\n\n'
    + '> A fire can start in seconds.\n\n---\n\nThe full manual is at https://example.org/manual.\n';

/**
 * The editor on the page.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator} It.
 */
function editorOf(page) {
    return page.getByTestId('documentEditor');
}

/**
 * The editing surface, in either view, named by the text area's label.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {import('@playwright/test').Locator} It.
 */
function surfaceOf(page) {
    return editorOf(page).getByRole('textbox', { name: 'Text', exact: true });
}

/**
 * A button of the toolbar, by the start of its name.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} name The start of its name.
 * @returns {import('@playwright/test').Locator} It.
 */
function control(page, name) {
    return editorOf(page).getByRole('button', { name: new RegExp(`^${name}`) });
}

/**
 * Keep every request the page makes from now on that is not the page, one of the frontend's own files or
 * one of the document's own files.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {string[]} The requests found, as they are made.
 */
function strayRequests(page) {
    const opened = new URL(page.url()).pathname;
    const own = `${opened.replace(/\/$/, '')}/files/`;
    const strays = [];
    page.on('request', (request) => {
        const address = new URL(request.url());
        if ((address.protocol === 'http:' || address.protocol === 'https:') && !address.pathname.startsWith('/assets/')
            && address.pathname !== opened && !(own !== opened && address.pathname.startsWith(own))) {
            strays.push(`${request.method()} ${address.pathname}`);
        }
    });
    return strays;
}

/**
 * Turn the editor to a view by its switch, with the pointer.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {'Rich text mode'|'Markdown mode'} view The view.
 */
async function switchTo(page, view) {
    await editorOf(page).getByTitle(view).click();
    await expect(editorOf(page).getByRole('radio', { name: view })).toBeChecked();
    await expect(surfaceOf(page)).toBeVisible();
}

/**
 * Hand an element a paste, as the browser hands a paste to the page.
 *
 * @param {import('@playwright/test').Locator} element The element.
 * @param {Record<string, string>} data Each type pasted, with its text.
 */
async function paste(element, data) {
    await element.evaluate((target, given) => {
        const transfer = new DataTransfer();
        for (const [type, value] of Object.entries(given)) {
            transfer.setData(type, value);
        }
        target.dispatchEvent(new ClipboardEvent('paste', { clipboardData: transfer, bubbles: true, cancelable: true }));
    }, data);
}

/**
 * Put a Markdown text into the editor, in its Markdown view, as a paste over everything in it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} text The text.
 */
async function putMarkdown(page, text) {
    await switchTo(page, 'Markdown mode');
    const surface = surfaceOf(page);
    await surface.click();
    // Select all only where there is something to replace: over an empty text the editor reads the paste
    // as lines of their own and drops the line ends.
    if ((await surface.textContent()) !== '') {
        await page.keyboard.press('ControlOrMeta+A');
    }
    await paste(surface, { 'text/plain': text });
    await expect.poll(() => surface.textContent()).toBe(text);
}

/**
 * The Markdown the editor gives back after switching to rich text and back.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {Promise<string>} The text.
 */
async function roundTrip(page) {
    await switchTo(page, 'Rich text mode');
    await switchTo(page, 'Markdown mode');
    return surfaceOf(page).textContent();
}

/**
 * Add a file to the document whose page is open, through Add file.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {{ name: string, mimeType: string, buffer: Buffer }} file The file.
 */
async function addFile(page, file) {
    const modal = page.getByTestId('modalDialog');
    await page.getByTestId('addFile').click();
    await modal.getByLabel('File').setInputFiles(file);
    await modal.getByRole('button', { name: 'Add file' }).click();
    await expect(page.getByTestId('pageFiles')).toContainText(file.name);
}

/**
 * Sign an admin in and open the page that writes a document, with the editor drawn and the sample text
 * in it: New document, or, with files, the page of a new text document that holds a picture and a file.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 * @param {{ files?: boolean }} options Whether the document holds files.
 * @returns {Promise<Record<string, string>>} The ids of the document's files, by the id the shared cases give each.
 */
async function openEditor(page, request, { files = false } = {}) {
    await signInAsAdmin(page, request, { path: NEW_PAGE });
    await expect(surfaceOf(page)).toBeVisible();
    await expect(page.getByTestId('documentBody')).toBeHidden();
    if (!files) {
        await putMarkdown(page, SAMPLE);
        await switchTo(page, 'Rich text mode');
        return {};
    }
    await page.getByLabel('Title').fill(`Laser cutter ${ownWord('doc')}`);
    // A document is made with a text: an empty one is refused.
    await putMarkdown(page, SAMPLE);
    await page.getByRole('button', { name: 'Create', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was created.' })).toBeVisible();
    await addFile(page, await makePicture(page, { name: PICTURE, type: 'image/png', width: 40, height: 30 }));
    await addFile(page, { name: FILE, mimeType: 'text/plain', buffer: Buffer.from('Keep the lid closed.\n') });
    // The document's page is its form: the editor stands on it, and reads its files from the Files card.
    await expect(surfaceOf(page)).toBeVisible();
    const listed = JSON.parse(await page.locator('#documentFiles').getAttribute('data-mh-document-files'));
    await putMarkdown(page, SAMPLE);
    await switchTo(page, 'Rich text mode');
    return {
        [CASES.files[0]]: listed.find((file) => file.name === PICTURE).id,
        [CASES.files[1]]: listed.find((file) => file.name === FILE).id,
    };
}

/**
 * A text of the shared cases with the ids of the document's own files in place of the ids it names.
 *
 * @param {string} text The text.
 * @param {Record<string, string>} ids The document's files' ids, by the id the cases give each.
 * @returns {string} The text.
 */
function withOwnFiles(text, ids) {
    return Object.entries(ids).reduce((done, [named, own]) => done.replaceAll(`file:${named}`, `file:${own}`), text);
}

test('loading, typing, every control shown, the link box, Insert file, the clipboard, pasted markup and a dropped picture reach nothing but the page', async ({ page, request, context }) => {
    test.setTimeout(90_000);
    await openEditor(page, request, { files: true });
    const strays = strayRequests(page);
    const surface = surfaceOf(page);

    await surface.click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Typed words');
    await expect(surface).toContainText('Typed words');

    await page.keyboard.press('Shift+Home');
    for (const name of ['Bold', 'Italic', 'Blockquote', 'Numbered list', 'Bulleted list', 'Undo', 'Redo']) {
        await control(page, name).click();
    }
    await control(page, 'Heading').click();
    await editorOf(page).getByRole('menuitem', { name: 'Heading 2' }).click();
    await expect(surface.getByRole('heading', { level: 2, name: 'Typed words' })).toBeVisible();
    await control(page, 'Horizontal rule').click();

    await surface.click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type('the manual');
    await page.keyboard.press('Shift+Home');
    await control(page, 'Link').click();
    await editorOf(page).getByLabel('Link URL').fill('https://example.org/manual');
    await editorOf(page).getByRole('button', { name: 'Save', exact: true }).click();
    const link = surface.getByRole('link', { name: 'the manual' });
    await expect(link).toHaveAttribute('href', 'https://example.org/manual');
    // A window opened arrives after the press, so the check waits for one before it says none came.
    const popup = context.waitForEvent('page', { timeout: 2_000 }).then((opened) => opened.url(), () => null);
    await link.click({ modifiers: ['ControlOrMeta'] });
    // A press in the line spacing just above the link, which the editor would read as a place inside it.
    await link.click({ modifiers: ['ControlOrMeta'], position: { x: 2, y: -2 }, force: true });
    expect(await popup, 'Ctrl+click on a link, or beside it, opens nothing').toBeNull();

    await page.keyboard.press('ControlOrMeta+End');
    await control(page, 'Insert file').click();
    await editorOf(page).getByRole('menuitem', { name: FILE }).click();
    await expect(surface.getByRole('link', { name: FILE }).last()).toHaveAttribute('href', /^file:[A-Za-z0-9]+$/);
    await control(page, 'Insert file').click();
    await editorOf(page).getByRole('menuitem', { name: PICTURE }).click();
    await expect(surface.getByRole('img', { name: PICTURE }).last()).toHaveAttribute('src', /^\/admin\/documents\/[A-Za-z0-9]+\/files\/[A-Za-z0-9]+$/);

    await surface.click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Moved words');
    await page.keyboard.press('Shift+Home');
    await page.keyboard.press('ControlOrMeta+C');
    await page.keyboard.press('ControlOrMeta+X');
    await expect(surface).not.toContainText('Moved words');
    await page.keyboard.press('ControlOrMeta+V');
    await expect(surface).toContainText('Moved words');

    await page.keyboard.press('Enter');
    await paste(surface, { 'text/plain': 'https://example.org/pasted' });
    await expect(surface.getByRole('link', { name: 'https://example.org/pasted' })).toHaveAttribute('href', 'https://example.org/pasted');

    await page.keyboard.press('Enter');
    await paste(surface, { 'text/html': '<table><tr><th style="text-align:right">Tool</th></tr><tr><td style="text-align:right">Lathe</td></tr></table>', 'text/plain': 'Tool Lathe' });
    await expect(surface).toContainText('Lathe');
    expect(await surface.evaluate((target) => target.querySelectorAll('[style]').length), 'A pasted aligned table is drawn with no style attribute').toBe(0);

    const box = await surface.boundingBox();
    await surface.evaluate((target, at) => {
        const data = new DataTransfer();
        data.items.add(new File([new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10])], 'dropped.png', { type: 'image/png' }));
        for (const type of ['dragenter', 'dragover', 'drop']) {
            target.dispatchEvent(new DragEvent(type, { dataTransfer: data, bubbles: true, cancelable: true, clientX: at.x, clientY: at.y }));
        }
    }, { x: box.x + box.width / 2, y: box.y + 20 });
    await expect(editorOf(page).locator('.js-image-uploader')).toHaveCount(0);
    await expect(surface.getByRole('img', { name: 'dropped.png' })).toHaveCount(0);

    expect(strays, 'The editor reached nothing but the page and its files').toEqual([]);
    expect(context.pages(), 'No window was opened').toHaveLength(1);
});

test('the switch takes the keyboard alone with its focus shown, gives the same text back, and Tab leaves the surface', async ({ page, request }) => {
    await openEditor(page, request);
    const surface = surfaceOf(page);
    await switchTo(page, 'Markdown mode');
    const before = await surface.textContent();
    await switchTo(page, 'Rich text mode');

    await surface.getByText('Read this before your').click();
    await page.keyboard.press('Shift+Tab');
    const rich = editorOf(page).getByRole('radio', { name: 'Rich text mode' });
    await expect(rich).toBeFocused();
    const shown = await editorOf(page).getByTitle('Rich text mode').evaluate((label) => window.getComputedStyle(label).boxShadow);
    expect(shown, 'The focused side of the switch shows its focus').not.toBe('none');

    await page.keyboard.press('ArrowRight');
    await expect(editorOf(page).getByRole('radio', { name: 'Markdown mode' })).toBeChecked();
    await expect.poll(() => surface.textContent()).toBe(before);
    await page.keyboard.press('ArrowLeft');
    await expect(rich).toBeChecked();
    await page.keyboard.press('ArrowRight');
    await expect.poll(() => surface.textContent()).toBe(before);
    await page.keyboard.press('ArrowLeft');
    await expect(rich).toBeChecked();

    await surface.getByText('Read this before your').click();
    await page.keyboard.press('Tab');
    await expect(surface).not.toBeFocused();
    await expect(page.getByTestId('preview')).toBeFocused();
    await surface.getByText('Read this before your').click();
    await page.keyboard.press('Shift+Tab');
    await expect(surface).not.toBeFocused();
});

test('at 360 pixels wide the page does not scroll sideways, every control shown is within reach, and typing works', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 780 });
    await openEditor(page, request, { files: true });

    await checkNoSidewaysScroll(page);
    for (const name of SHOWN_CONTROLS) {
        await control(page, name).scrollIntoViewIfNeeded();
        await expect(control(page, name)).toBeInViewport();
    }
    await expect(editorOf(page).getByTitle('Markdown mode')).toBeInViewport();
    await surfaceOf(page).click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type(' Typed on a phone.');
    await expect(surfaceOf(page)).toContainText('Typed on a phone.');
    await checkNoSidewaysScroll(page);
});

test('the page passes the accessibility check in the light and the dark theme, in rich text and in Markdown', async ({ page, request }) => {
    test.setTimeout(45_000);
    await openEditor(page, request, { files: true });
    for (const theme of ['dark', 'light']) {
        await page.evaluate((chosen) => document.documentElement.setAttribute('data-bs-theme', chosen), theme);
        await switchTo(page, 'Rich text mode');
        await surfaceOf(page).click();
        await page.mouse.move(0, 0);
        await checkAccessibility(page);
        await switchTo(page, 'Markdown mode');
        await surfaceOf(page).click();
        await page.mouse.move(0, 0);
        await checkAccessibility(page);
    }
});

test('the editor works with the frontend\'s stylesheets alone', async ({ page, request }) => {
    await openEditor(page, request);

    const sheets = await page.evaluate(() => Array.from(document.styleSheets, (sheet) => sheet.href));
    for (const sheet of sheets) {
        expect(sheet, 'Every stylesheet is the frontend\'s own file').toMatch(/^https?:\/\/[^/]+\/assets\//);
        expect(sheet).not.toMatch(/stacks(\.min)?\.css/);
    }
    expect(sheets.some((sheet) => sheet.includes('/assets/vendor/stacks-editor/styles.css'))).toBe(true);
    expect(sheets.some((sheet) => sheet.includes('/assets/documentEditor.css'))).toBe(true);
    await control(page, 'Bold').click();
    await expect(control(page, 'Bold')).toBeVisible();
});

test('every case of the shared Markdown cases that names its round trip comes back as that text, twice', async ({ page, request }) => {
    test.setTimeout(240_000);
    const ids = await openEditor(page, request, { files: true });

    for (const one of CASES.cases.filter((each) => each.roundTrip !== null)) {
        await putMarkdown(page, withOwnFiles(one.markdown, ids));
        const first = await roundTrip(page);
        expect.soft(first, `${one.name}: the text after one round`).toBe(withOwnFiles(one.roundTrip, ids));
        const second = await roundTrip(page);
        expect.soft(second, `${one.name}: the text after a second round`).toBe(first);
    }
});

test('every security case is drawn with no link of another scheme, no picture from elsewhere and no handler', async ({ page, request }) => {
    test.setTimeout(150_000);
    const ids = await openEditor(page, request, { files: true });
    const strays = strayRequests(page);
    const own = new RegExp(`^(https?:|mailto:|file:(${Object.values(ids).join('|')})$)`, 'i');

    for (const one of CASES.cases.filter((each) => each.group === 'security')) {
        await putMarkdown(page, withOwnFiles(one.markdown, ids));
        await switchTo(page, 'Rich text mode');
        const drawn = await surfaceOf(page).evaluate((surface) => ({
            links: Array.from(surface.querySelectorAll('a[href]'), (link) => link.getAttribute('href')),
            // The editor's own separator, an empty picture it puts beside the cursor, names no address and asks for nothing.
            pictures: Array.from(surface.querySelectorAll('img:not(.ProseMirror-separator)'), (picture) => picture.getAttribute('src') ?? ''),
            handlers: Array.from(surface.querySelectorAll('*')).flatMap((element) => element.getAttributeNames().filter((name) => name.startsWith('on'))),
            styled: surface.querySelectorAll('[style]').length,
        }));
        for (const href of drawn.links) {
            expect.soft(href, `${one.name}: a link's address`).toMatch(own);
        }
        for (const source of drawn.pictures) {
            expect.soft(source, `${one.name}: a picture's address`).toMatch(/^\/admin\/documents\/[A-Za-z0-9]+\/files\/[A-Za-z0-9]+$/);
        }
        expect.soft(drawn.handlers, `${one.name}: no handler`).toEqual([]);
        expect.soft(drawn.styled, `${one.name}: no style attribute`).toBe(0);
    }
    expect(strays).toEqual([]);
});

test('no control shown offers what a document does not hold', async ({ page, request }) => {
    await openEditor(page, request, { files: true });

    for (const view of ['Rich text mode', 'Markdown mode']) {
        await switchTo(page, view);
        const names = [];
        for (const button of await editorOf(page).getByRole('button').all()) {
            if (await button.isVisible()) {
                names.push((await button.getAttribute('aria-label')) ?? (await button.textContent()).trim());
            }
        }
        for (const name of names) {
            expect(name, `${view}: a control shown`).not.toMatch(OFF_CONTROLS);
            expect(SHOWN_CONTROLS.some((shown) => name.startsWith(shown)), `${view}: ${name} is one of the controls a document holds`).toBe(true);
        }
        await control(page, 'Insert file').click();
        await expect(editorOf(page).getByRole('menuitem')).toHaveText([PICTURE, FILE]);
        await page.keyboard.press('Escape');
    }
});

test('Save sends the editor\'s Markdown, its break of two spaces kept and not the editor\'s switch, and Edit opens on it again', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await putMarkdown(page, 'First line  \nsecond line with <b>markup</b>.');
    await switchTo(page, 'Rich text mode');

    const sending = page.waitForRequest((sent) => sent.method() === 'POST' && /\/admin\/documents\/[A-Za-z0-9]+$/.test(new URL(sent.url()).pathname));
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    const sent = (await sending).postDataBuffer()?.toString('utf8') ?? '';
    expect(sent, 'The editor\'s switch is not sent').not.toContain('mode-toggle');
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version' })).toBeVisible();

    // The page draws its form again, and the editor stands on it again, holding what was saved.
    await expect(surfaceOf(page)).toBeVisible();
    await switchTo(page, 'Markdown mode');
    await expect.poll(() => surfaceOf(page).textContent()).toBe('First line  \nsecond line with \\<b\\>markup\\</b\\>.');
});

test('a text nobody changed is no change, so Save stays off, and the menu\'s tick alone writes no version', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    // Written in the Markdown view and saved from it, as typed: the rich text would write it otherwise.
    await putMarkdown(page, '# Hours\nBold <b>x</b>, a `tick`, ~~struck~~ & [tag:x].\n\n    indented');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version 2.' })).toBeVisible();

    await expect(surfaceOf(page)).toBeVisible();
    await switchTo(page, 'Markdown mode');
    await switchTo(page, 'Rich text mode');
    await expect(page.getByRole('button', { name: 'Save', exact: true }), 'A text switched to Markdown and back is no change').toBeDisabled();
    await expect(page.getByTestId('version')).toContainText('Version 2,');

    await page.getByLabel('Show it in the menu').uncheck();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved.' })).toBeVisible();
    await expect(page.getByTestId('version')).toContainText('Version 2,');
});

test('a picture is drawn only from a path the browser reads on the page\'s own host', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    const strays = strayRequests(page);
    const own = JSON.parse(await page.getByTestId('documentBody').getAttribute('data-mh-document-files')).find((file) => file.name === PICTURE).address;
    // Each is read by the browser on another host: a tab, a line end or a backslash where a second slash would stand.
    const elsewhere = ['//elsewhere.example/x.png', '/\\elsewhere.example/x.png', '\\/elsewhere.example/x.png', '/\t/elsewhere.example/x.png',
        '/\n/elsewhere.example/x.png', '/\r/elsewhere.example/x.png', '/\t\\elsewhere.example/x.png', '\t//elsewhere.example/x.png',
        'https://elsewhere.example/x.png'];
    const read = await page.evaluate((table) => table.map((address) => new URL(address, window.location.origin).origin === window.location.origin), elsewhere);
    expect(read, 'The browser reads each address of the table on another host').toEqual(elsewhere.map(() => false));

    // A second text area for the editor, listing pictures at those addresses and the document's own, drawn by the editor's own file loaded again.
    await page.evaluate(({ table, ownAddress }) => {
        for (const drawn of document.querySelectorAll('textarea[data-mh-document-editor]')) {
            drawn.removeAttribute('data-mh-document-editor');
        }
        const files = [...table, ownAddress].map((address, index) => ({ id: `p${index}`, name: `p${index}.png`, picture: true, address }));
        const form = document.createElement('form');
        form.setAttribute('data-testid', 'pathCheck');
        const area = document.createElement('textarea');
        area.setAttribute('data-mh-document-editor', '');
        area.setAttribute('data-mh-document-files', JSON.stringify(files));
        area.value = files.map((file) => `![${file.name}](file:${file.id})`).join('\n\n');
        form.append(area);
        document.body.append(form);
    }, { table: elsewhere, ownAddress: own });
    await page.addScriptTag({ url: '/assets/documentEditor.js?pathCheck' });

    const check = page.getByTestId('pathCheck');
    const pictures = check.locator('img:not(.ProseMirror-separator)');
    await expect(check.getByTestId('documentEditor')).toBeVisible();
    await expect(pictures).toHaveCount(1);
    await expect(pictures).toHaveAttribute('src', own);
    for (const [index] of elsewhere.entries()) {
        await expect(check, `p${index}.png is drawn as its Markdown`).toContainText(`![p${index}.png](file:p${index})`);
    }
    expect(strays).toEqual([]);
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the text area shows and Create sends it', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: NEW_PAGE });
        const text = page.getByTestId('documentBody');
        await expect(text).toBeVisible();
        await page.getByLabel('Title').fill(`Plain text ${ownWord('doc')}`);
        await text.fill('Plain **text** from the text area.');

        await page.getByRole('button', { name: 'Create', exact: true }).click();

        await expect(page.getByTestId('pageBody')).toContainText('Plain text from the text area.');
        await expect(page.getByTestId('pageBody').locator('strong')).toHaveText('text');
    });
});

/**
 * Fail the test at any question the page asks: a file's press over text typed asks nothing.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
function askNothing(page) {
    page.on('dialog', (dialog) => {
        throw new Error(`The page asked: ${dialog.message()}`);
    });
}

/**
 * Change the document's title in a second tab of the same session, as another admin would, and save it.
 *
 * @param {import('@playwright/test').Page} page The page the document is open on.
 */
async function renameElsewhere(page) {
    const other = await page.context().newPage();
    await other.goto(page.url());
    await other.getByLabel('Title').fill(`Renamed ${ownWord('doc')}`);
    await other.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(other.locator('[data-mh-notice]').filter({ hasText: 'The document was saved' })).toBeVisible();
    await other.close();
}

test('on a document\'s page Save lights at the first keystroke, a text typed back puts it out, and the editor stands again after Discard', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    const save = page.getByRole('button', { name: 'Save', exact: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(save).toBeDisabled();

    await surfaceOf(page).click();
    await page.keyboard.press('ControlOrMeta+End');
    await page.keyboard.type('x');
    await expect(save).toBeEnabled();
    await expect(page.getByTestId('unsavedChanges')).toHaveText('Unsaved changes');
    await page.keyboard.press('Backspace');
    await expect(save).toBeDisabled();

    await page.keyboard.type('y');
    await page.getByTestId('discard').click();
    await expect(surfaceOf(page)).toBeVisible();
    await expect(save).toBeDisabled();
});

test('text typed, a file added: the text stands, nothing is asked, Insert file offers the file, and Save saves the text', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    askNothing(page);
    await putMarkdown(page, 'Typed before the file.');
    await addFile(page, { name: 'added-later.txt', mimeType: 'text/plain', buffer: Buffer.from('Later.\n') });

    await switchTo(page, 'Markdown mode');
    await expect.poll(() => surfaceOf(page).textContent()).toBe('Typed before the file.');
    await switchTo(page, 'Rich text mode');
    await control(page, 'Insert file').click();
    await expect(editorOf(page).getByRole('menuitem', { name: 'added-later.txt' })).toBeVisible();
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version' })).toBeVisible();
});

test('text typed, a file removed: the text stands, nothing is asked, and Save saves the text', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    askNothing(page);
    await putMarkdown(page, 'Typed before the removal.');
    await page.getByTestId('pageFile').filter({ hasText: FILE }).getByTestId('removeFile').click();
    await page.getByRole('button', { name: 'Remove it' }).click();
    await expect(page.getByTestId('pageFiles')).not.toContainText(FILE);

    await switchTo(page, 'Markdown mode');
    await expect.poll(() => surfaceOf(page).textContent()).toBe('Typed before the removal.');
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version' })).toBeVisible();
});

test('text typed, the title changed in another session, a file added: Save is refused as changed since it was read, with the text kept', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await putMarkdown(page, 'Typed while another renamed it.');
    await renameElsewhere(page);
    askNothing(page);
    await addFile(page, { name: 'added-after-rename.txt', mimeType: 'text/plain', buffer: Buffer.from('Later.\n') });

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByTestId('documentRefused')).toContainText('changed this since you opened it');
    await expect(page.getByTestId('openCurrentVersion')).toBeVisible();
    await switchTo(page, 'Markdown mode');
    await expect.poll(() => surfaceOf(page).textContent()).toBe('Typed while another renamed it.');
});

test('a Save refused as changed since it was read, then a file removed: the next Save is refused again', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await putMarkdown(page, 'Typed and refused.');
    await renameElsewhere(page);
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByTestId('documentRefused')).toContainText('changed this since you opened it');

    await page.getByTestId('pageFile').filter({ hasText: FILE }).getByTestId('removeFile').click();
    await page.getByRole('button', { name: 'Remove it' }).click();
    await expect(page.getByTestId('pageFiles')).not.toContainText(FILE);
    await expect(page.getByRole('button', { name: 'Save', exact: true }), 'The head stays marked as holding changes').toBeEnabled();
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.getByTestId('documentRefused')).toContainText('changed this since you opened it');
});

test('text typed, Preview, then Save: the preview shows the text, its request carries no key, and Save saves the text once', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    askNothing(page);
    await putMarkdown(page, 'Typed before the preview.');
    const previewing = page.waitForRequest((sent) => sent.method() === 'POST' && (sent.postData() ?? '').includes('preview=1'));
    await page.getByTestId('preview').click();
    expect((await previewing).postData(), 'Preview goes without the form\'s key').not.toContain('idempotencyKey');
    await expect(page.getByTestId('pagePreview')).toContainText('Typed before the preview.');

    const saving = page.waitForRequest((sent) => sent.method() === 'POST' && (sent.postData() ?? '').includes('idempotencyKey'));
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await saving;
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version' })).toBeVisible();
});

test('text typed, Preview, a file added, then Save: Save saves the text', async ({ page, request }) => {
    await openEditor(page, request, { files: true });
    await page.getByRole('button', { name: 'Save', exact: true }).click();
    askNothing(page);
    await putMarkdown(page, 'Typed before the preview and the file.');
    await page.getByTestId('preview').click();
    await expect(page.getByTestId('pagePreview')).toContainText('Typed before the preview and the file.');
    await addFile(page, { name: 'added-after-preview.txt', mimeType: 'text/plain', buffer: Buffer.from('Later.\n') });

    await page.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(page.locator('[data-mh-notice]').filter({ hasText: 'The document was saved as version' })).toBeVisible();
    await switchTo(page, 'Markdown mode');
    await expect.poll(() => surfaceOf(page).textContent()).toBe('Typed before the preview and the file.');
});
