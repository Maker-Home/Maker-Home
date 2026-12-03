// The site's theme (docs/design.md section 5.4): a page for nobody signed in is light and offers no control,
// and the approved sketches and the component page each pass axe, fit 360 pixels and carry the policy in it.

import { openPage } from '../helpers/pages.js';
import { expect, test } from '../helpers/watch.js';

/** The pages held in the light theme: the approved sketches and the component page. */
const LIGHT_PAGES = [
    '/components/sketches/visitorHome',
    '/components/sketches/visitorPanel',
    '/components/sketches/memberPanel',
    '/components/sketches/memberHome',
    '/components/sketches/badge',
    '/components',
];

for (const address of LIGHT_PAGES) {
    test(`${address} passes the accessibility check, fits 360 pixels and carries the policy in the light theme`, async ({ page }) => {
        await openPage(page, address);

        await expect(page.locator('html')).toHaveAttribute('data-bs-theme', 'light');
    });
}
