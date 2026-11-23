// The check of the document editor (the committed rich text and Markdown editor, vendor/stacks-editor/,
// drawn by public/assets/documentEditor.js) on its page under the admin area, served in development
// alone. Under the suite's watch, which fails on a breach of the content security policy, a page or
// console error and a request to another host, and with every request after the page opened held to the
// page itself and the frontend's own files:
//  1. loading, typing, each toolbar control shown, the heading menu, the link box, Insert file for a file
//     and a picture, undo and redo, copy, cut and paste inside the editor, pasting a plain address and
//     dropping a picture file, which sends nothing anywhere;
//  2. the switch between rich text and Markdown by the keyboard alone, with its focus shown, giving back
//     the same text, and Tab and Shift+Tab leaving the editing surface from a paragraph;
//  3. at 360 pixels wide, no sideways scroll of the page, every control shown within reach, and typing;
//  4. with script off, the text area, which Save sends;
//  5. the accessibility check, in the light and the dark theme, in rich text and in Markdown;
//  6. the editor working with the frontend's stylesheets alone, its vendor's design system not loaded;
//  7. each case of the shared Markdown cases that names its round trip coming back as that text, the
//     same again after a second round, and every security case drawn with no link of another scheme and
//     no picture from anywhere but the frontend;
//  8. no control shown that offers what a document does not hold.
// The cases are referenceFrontend/tests/Fixtures/markdown.json, which the frontend's Markdown reader
// reads too.

import fs from 'node:fs';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { checkNoSidewaysScroll, NARROWEST } from '../../helpers/pages.js';
import { expect, test } from '../../helpers/watch.js';
import { signInAsAdmin } from '../adminSession.js';

/** The editor's page. */
const PAGE = '/admin/documentEditor';

/** The shared Markdown cases. */
const CASES = JSON.parse(fs.readFileSync(new URL('../../../../referenceFrontend/tests/Fixtures/markdown.json', import.meta.url), 'utf8'));

/** What the toolbar's buttons are named, each followed by its shortcut: everything it shows. */
const SHOWN_CONTROLS = ['Heading', 'Bold', 'Italic', 'Link', 'Blockquote', 'Insert file', 'Numbered list', 'Bulleted list', 'Horizontal rule', 'Undo', 'Redo'];

/** Words of a control for what a document does not hold. */
const OFF_CONTROLS = /code|strikethrough|spoiler|table|image|subscript|superscript|keyboard|tag|help|more/i;

/**
 * Keep every request the page makes from now on that is not the page itself or one of the frontend's
 * own files.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @returns {string[]} The requests found, as they are made.
 */
function strayRequests(page) {
    const strays = [];
    page.on('request', (request) => {
        const address = new URL(request.url());
        if ((address.protocol === 'http:' || address.protocol === 'https:')
            && !address.pathname.startsWith('/assets/') && address.pathname !== PAGE) {
            strays.push(`${request.method()} ${address.pathname}`);
        }
    });
    return strays;
}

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
    return editorOf(page).getByRole('textbox', { name: 'Text' });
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
 * Sign an admin in and open the editor's page, with the editor drawn.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {import('@playwright/test').APIRequestContext} request Playwright's request context.
 */
async function openEditor(page, request) {
    await signInAsAdmin(page, request, { path: PAGE });
    await expect(surfaceOf(page)).toBeVisible();
    await expect(page.getByTestId('documentEditorText')).toBeHidden();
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
 * Put a Markdown text into the editor, in its Markdown view, as a paste over everything in it.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} text The text.
 */
async function putMarkdown(page, text) {
    await switchTo(page, 'Markdown mode');
    const surface = surfaceOf(page);
    await surface.click();
    await page.keyboard.press('ControlOrMeta+A');
    await paste(surface, text);
    await expect.poll(() => surface.textContent()).toBe(text);
}

/**
 * Paste a plain text into an element, as the browser hands a paste to the page.
 *
 * @param {import('@playwright/test').Locator} element The element.
 * @param {string} text The text.
 */
async function paste(element, text) {
    await element.evaluate((target, value) => {
        const data = new DataTransfer();
        data.setData('text/plain', value);
        target.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    }, text);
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

test('loading, typing, every control shown, the link box, Insert file, the clipboard, a pasted address and a dropped picture reach nothing but the page', async ({ page, request }) => {
    test.setTimeout(60_000);
    await openEditor(page, request);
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
    await expect(surface.getByRole('link', { name: 'the manual' })).toHaveAttribute('href', 'https://example.org/manual');

    await page.keyboard.press('ControlOrMeta+End');
    await control(page, 'Insert file').click();
    await editorOf(page).getByRole('menuitem', { name: 'Shop rules' }).click();
    await expect(surface.getByRole('link', { name: 'Shop rules' }).last()).toHaveAttribute('href', 'file:sampleShopRules');
    await control(page, 'Insert file').click();
    await editorOf(page).getByRole('menuitem', { name: 'Floor plan' }).click();
    await expect(surface.getByRole('img', { name: 'Floor plan' }).last()).toHaveAttribute('src', '/assets/portal/icon.svg');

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
    await paste(surface, 'https://example.org/pasted');
    await expect(surface.getByRole('link', { name: 'https://example.org/pasted' })).toHaveAttribute('href', 'https://example.org/pasted');

    await surface.evaluate((target) => {
        const data = new DataTransfer();
        data.items.add(new File([new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10])], 'dropped.png', { type: 'image/png' }));
        for (const type of ['dragenter', 'dragover', 'drop']) {
            target.dispatchEvent(new DragEvent(type, { dataTransfer: data, bubbles: true, cancelable: true }));
        }
    });
    await expect(surface.getByRole('img', { name: 'dropped.png' })).toHaveCount(0);

    expect(strays, 'The editor reached nothing but the page and its files').toEqual([]);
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
    await expect(page.getByTestId('documentEditorSave')).toBeFocused();
    await surface.getByText('Read this before your').click();
    await page.keyboard.press('Shift+Tab');
    await expect(surface).not.toBeFocused();
});

test('at 360 pixels wide the page does not scroll sideways, every control shown is within reach, and typing works', async ({ page, request }) => {
    await page.setViewportSize({ width: NARROWEST, height: 780 });
    await openEditor(page, request);

    await checkNoSidewaysScroll(page);
    for (const name of SHOWN_CONTROLS) {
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
    test.setTimeout(30_000);
    await openEditor(page, request);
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
    test.setTimeout(180_000);
    await openEditor(page, request);

    for (const one of CASES.cases.filter((each) => each.roundTrip !== null)) {
        await putMarkdown(page, one.markdown);
        const first = await roundTrip(page);
        expect.soft(first, `${one.name}: the text after one round`).toBe(one.roundTrip);
        const second = await roundTrip(page);
        expect.soft(second, `${one.name}: the text after a second round`).toBe(first);
    }
});

test('every security case is drawn with no link of another scheme, no picture from elsewhere and no handler', async ({ page, request }) => {
    test.setTimeout(120_000);
    await openEditor(page, request);
    const strays = strayRequests(page);

    for (const one of CASES.cases.filter((each) => each.group === 'security')) {
        await putMarkdown(page, one.markdown);
        await switchTo(page, 'Rich text mode');
        const drawn = await surfaceOf(page).evaluate((surface) => ({
            links: Array.from(surface.querySelectorAll('a[href]'), (link) => link.getAttribute('href')),
            // The editor's own separator, an empty picture it puts beside the cursor, names no address and asks for nothing.
            pictures: Array.from(surface.querySelectorAll('img:not(.ProseMirror-separator)'), (picture) => picture.getAttribute('src') ?? ''),
            handlers: Array.from(surface.querySelectorAll('*')).flatMap((element) => element.getAttributeNames().filter((name) => name.startsWith('on'))),
            styled: surface.querySelectorAll('[style]').length,
        }));
        for (const href of drawn.links) {
            expect.soft(href, `${one.name}: a link's address`).toMatch(/^(https?:|mailto:|file:sample)/i);
        }
        for (const source of drawn.pictures) {
            expect.soft(source, `${one.name}: a picture's address`).toMatch(/^\/assets\//);
        }
        expect.soft(drawn.handlers, `${one.name}: no handler`).toEqual([]);
        expect.soft(drawn.styled, `${one.name}: no style attribute`).toBe(0);
    }
    expect(strays).toEqual([]);
});

test('no control shown offers what a document does not hold', async ({ page, request }) => {
    await openEditor(page, request);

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
        await expect(editorOf(page).getByRole('menuitem')).toHaveText(['Floor plan', 'Shop rules']);
        await page.keyboard.press('Escape');
    }
});

test('Save sends the editor\'s Markdown, its line breaks of two spaces kept, and the page draws it back', async ({ page, request }) => {
    await openEditor(page, request);
    await putMarkdown(page, 'First line  \nsecond line with <b>markup</b>.');
    await switchTo(page, 'Rich text mode');

    await page.getByTestId('documentEditorSave').click();

    await expect.poll(() => page.getByTestId('documentEditorPostedText').textContent()).toBe('First line  \nsecond line with \\<b\\>markup\\</b\\>.');
    await expect(surfaceOf(page)).toContainText('second line with <b>markup</b>.');
});

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the text area shows and Save sends it', async ({ page, request }) => {
        await signInAsAdmin(page, request, { path: PAGE });
        const text = page.getByTestId('documentEditorText');
        await expect(text).toBeVisible();
        await text.fill('Plain **text** from the text area.');

        await page.getByTestId('documentEditorSave').click();

        await expect.poll(() => page.getByTestId('documentEditorPostedText').textContent()).toBe('Plain **text** from the text area.');
        await expect(page.getByTestId('documentEditorText')).toHaveValue('Plain **text** from the text area.');
    });
});
