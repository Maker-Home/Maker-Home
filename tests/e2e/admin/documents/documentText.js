// Writing a document's text on the page that writes it (New document and the Edit of a text), for the
// specs that make or change a document: the text is put into the editor's Markdown view as a paste over
// everything in it, and the editor writes it back into the form as the form is sent. The editor's own
// check is documentEditor.spec.js.

import { expect } from '../../helpers/watch.js';

/**
 * Put a Markdown text into the editor of the page that writes a document's text.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string} text The text.
 */
export async function writeText(page, text) {
    const editor = page.getByTestId('documentEditor');
    await editor.getByTitle('Markdown mode').click();
    const surface = editor.getByRole('textbox', { name: 'Text', exact: true });
    await surface.click();
    // Select all only where there is something to replace: over an empty text the editor drops a paste's line ends.
    if ((await surface.textContent()) !== '') {
        await page.keyboard.press('ControlOrMeta+A');
    }
    await surface.evaluate((target, value) => {
        const data = new DataTransfer();
        data.setData('text/plain', value);
        target.dispatchEvent(new ClipboardEvent('paste', { clipboardData: data, bubbles: true, cancelable: true }));
    }, text);
    await expect.poll(() => surface.textContent()).toBe(text);
}
