// The admin's API documentation page (docs/design.md API-9, SEC-18, SEC-19): with script off the page says
// it needs JavaScript and links to the file.

import { expect, test } from '../../helpers/watch.js';
import { signedInAdmin } from '../adminSession.js';

test.describe('with script off', () => {
    test.use({ javaScriptEnabled: false });

    test('the page says it needs JavaScript and links to the OpenAPI file', async ({ page }) => {
        await signedInAdmin(page, '/admin/api-documentation');
        await expect(page.getByTestId('needsScript')).toContainText('This page needs JavaScript.');
        await expect(page.getByRole('link', { name: 'Download the OpenAPI file' })).toHaveAttribute('href', '/admin/api-documentation/openapi.json');
    });
});
