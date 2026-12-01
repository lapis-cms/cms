import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('a page joins the menu and can be duplicated', async ({ page }) => {
    await login(page, '/contact');
    await expect(page.locator('nav.menu a')).toHaveText(['Home']); // from the settings

    // Contact into the menu, with its own label.
    await openPanel(page, 'page');
    const panel = editor(page).locator('.lp-panel');
    await panel.getByText('Show in menu').click();
    await panel.locator('.lp-field', { hasText: 'Menu label' }).locator('input').fill('Write to us');
    await panel.getByRole('button', { name: 'Save' }).click();
    await page.waitForLoadState('load');
    await expect(page.locator('nav.menu a')).toHaveText(['Write to us']);

    // Duplicate a dynamic page.
    await openPanel(page, 'pages');
    await editor(page).getByRole('button', { name: 'New page' }).click();
    await editor(page).locator('.lp-field', { hasText: 'Title' }).locator('input').first().fill('Services');
    await editor(page).getByRole('button', { name: 'Create' }).click();
    await page.waitForURL('**/services');

    await openPanel(page, 'page');
    await editor(page).locator('.lp-panel').getByRole('button', { name: 'Duplicate' }).click();
    await page.waitForURL('**/services-copy');
    await expect(page.locator('h1')).toHaveText('Services (copy)');
    await expect(toolbar(page)).toContainText('Hidden');
});

test('route files are listed apart from the pages, folded', async ({ page }) => {
    await login(page);
    await openPanel(page, 'pages');

    const group = editor(page).locator('.lp-list-group');
    await expect(group).not.toHaveAttribute('open');
    await expect(group.locator('.lp-page-item', { hasText: '/feed.xml' })).toHaveCount(1);
    await expect(editor(page).locator('.lp-pages > .lp-page-item', { hasText: '/feed.xml' })).toHaveCount(0);

    await editor(page).locator('.lp-panel input[type=search]').fill('feed');
    await expect(group).toHaveAttribute('open');
});
