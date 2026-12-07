// The kit's combobox (docs/codingStandards.md, Pages), driven as an admin does on Add guardian, in the
// modal over a young person's page: one letter asks nothing and the status says how many to type; from
// two, the rows show after the pause and the status says how many; Down and Up move the highlight with
// the focus kept in the box, and wrap; Escape closes the list and Down opens it again; Enter presses the
// highlighted row's Add, which adds the guardian.

import { runFixture } from '../../helpers/fixtures.js';
import { openPage } from '../../helpers/pages.js';
import { checkAccessibility } from '../../helpers/accessibility.js';
import { expect, test } from '../../helpers/watch.js';
import { ownWord, signInAsAdmin } from '../adminSession.js';

/** The admin these screens are for: one who holds a role at the top level of every area. */
const AS_ADMIN = { fixture: 'adminScreens', method: 'admin' };

test('Add guardian searches as the admin types, moves with the keys and adds with Enter', async ({ page, request }) => {
    await signInAsAdmin(page, request, AS_ADMIN);
    const young = ownWord('Young');
    const stem = ownWord('Ward');
    const minor = await runFixture(request, 'adminScreens', 'minorWithoutGuardian', { name: young });
    await runFixture(request, 'adminScreens', 'personNamed', { name: `${stem} Ann` });
    await runFixture(request, 'adminScreens', 'personNamed', { name: `${stem} Bea` });

    await openPage(page, `/admin/people/${minor.publicId}`);
    await page.getByTestId('addGuardian').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('heading', { level: 1 })).toHaveText('Add guardian');
    const field = dialog.getByRole('combobox', { name: 'Name or email' });
    const status = dialog.locator('[data-mh-combobox-status]');
    const rows = dialog.getByRole('listbox').getByRole('option');

    await field.pressSequentially('W');
    await expect(status).toHaveText('Type 2 or more letters.');
    await expect(field).toHaveAttribute('aria-expanded', 'false');

    await field.fill(stem);
    await expect(rows).toHaveCount(2);
    await expect(status).toHaveText('2 results');
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await expect(dialog.getByRole('listbox').getByRole('option').first().locator('mark').first()).toHaveText(stem);
    await expect(dialog.getByText('↑ ↓ to move · Enter to pick · Esc to close')).toBeVisible();
    await checkAccessibility(page);

    await field.press('ArrowDown');
    await expect(field).toBeFocused();
    await expect(rows.nth(0)).toHaveAttribute('aria-selected', 'true');
    await expect(field).toHaveAttribute('aria-activedescendant', (await rows.nth(0).getAttribute('id')) || '');
    await field.press('ArrowDown');
    await expect(rows.nth(1)).toHaveAttribute('aria-selected', 'true');
    await field.press('ArrowDown');
    await expect(rows.nth(0)).toHaveAttribute('aria-selected', 'true');
    await field.press('ArrowUp');
    await expect(rows.nth(1)).toHaveAttribute('aria-selected', 'true');

    await field.press('Escape');
    await expect(field).toHaveAttribute('aria-expanded', 'false');
    await expect(field).toHaveValue(stem);
    await field.press('ArrowDown');
    await expect(field).toHaveAttribute('aria-expanded', 'true');
    await field.press('ArrowDown');
    const chosen = (await rows.nth(0).getAttribute('data-name')) || '';

    await field.press('Enter');
    await expect(page.getByTestId('notices').getByTestId('notice')).toHaveText('The guardian was added.');
    await expect(page.getByTestId('guardians')).toContainText(chosen);
});
