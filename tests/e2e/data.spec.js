import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('records of a data table are managed from the toolbar and shown on the page', async ({ page, browser }) => {
    await login(page, '/products');
    await openPanel(page, 'data');
    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('.lp-empty')).toContainText('No records yet');

    const field = (label) => panel.locator('.lp-field', { hasText: label });

    // Errors per field.
    await panel.getByRole('button', { name: 'New' }).click();
    await panel.getByRole('button', { name: 'Create' }).click();
    await expect(field('Name').locator('.lp-field-error')).toHaveText('Required field.');

    // Two products.
    await field('Name').locator('input').fill('Pass (5 sessions)');
    await field('Price').locator('input').fill('55000');
    await field('Category').locator('select').selectOption('yoga');
    await panel.getByRole('button', { name: 'Create' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'Created.' })).toBeVisible();

    await panel.getByRole('button', { name: 'New' }).click();
    await field('Name').locator('input').fill('Single session');
    await field('Price').locator('input').fill('12000');
    await panel.getByRole('button', { name: 'Create' }).click();
    await expect(panel.locator('.lp-record')).toHaveCount(2);

    // Edit: not available any more.
    await panel.locator('.lp-record', { hasText: 'Pass' }).click();
    await field('Available').locator('input[type=checkbox]').uncheck();
    await panel.getByRole('button', { name: 'Save' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'Saved.' })).toBeVisible();

    // The page shows the available ones (the cache was emptied).
    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/products');
    await expect(guest.locator('.products li')).toHaveCount(1);
    await expect(guest.locator('.products li')).toContainText('Single session');
    await guest.close();
});
