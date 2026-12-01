import { expect, test } from '@playwright/test';
import { editor, login, waitForSaved } from './support.js';

// A retrying assertion: the list changes a moment after a click.
const titles = (page) => page.locator('ul.price-list > li h3');

test('a repeatable list: add, edit, reorder, duplicate, remove, publish', async ({ page, browser }) => {
    await login(page, '/prices');
    await expect(titles(page)).toHaveText(['Single session', 'Pass (5 sessions)']);

    const bar = editor(page).locator('.lp-item-bar');

    // New item after the first one.
    await page.locator('ul.price-list > li').first().hover();
    await bar.getByRole('button', { name: 'New item after this one' }).click();
    const added = page.locator('ul.price-list > li').nth(1);
    await expect(added.locator('h3')).toHaveText('New item');
    await waitForSaved(page);

    await added.locator('h3').click();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Group class');
    await added.locator('p').click();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('4 000 EUR');
    await page.locator('h1').click();
    await waitForSaved(page);

    // Move it to the top, duplicate the last one, remove the duplicate's original.
    await added.hover();
    await bar.getByRole('button', { name: 'Move up' }).click();
    await expect(titles(page)).toHaveText(['Group class', 'Single session', 'Pass (5 sessions)']);

    await page.locator('ul.price-list > li').last().hover();
    await bar.getByRole('button', { name: 'Duplicate item' }).click();
    await expect(titles(page)).toHaveText(['Group class', 'Single session', 'Pass (5 sessions)', 'Pass (5 sessions)']);
    await waitForSaved(page);

    page.once('dialog', (dialog) => dialog.accept());
    await page.locator('ul.price-list > li').nth(1).hover();
    await bar.getByRole('button', { name: 'Delete item' }).click();
    await waitForSaved(page);
    await expect(titles(page)).toHaveText(['Group class', 'Pass (5 sessions)', 'Pass (5 sessions)']);

    // A reload shows the draft as edited.
    await page.reload();
    await expect(titles(page)).toHaveText(['Group class', 'Pass (5 sessions)', 'Pass (5 sessions)']);
    await expect(page.locator('ul.price-list > li').first().locator('p')).toHaveText('4 000 EUR');

    // Visitors see it after publishing.
    await editor(page).locator('.lp-btn-primary', { hasText: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'published' })).toBeVisible();

    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/prices');
    await expect(titles(guest)).toHaveText(['Group class', 'Pass (5 sessions)', 'Pass (5 sessions)']);
    await guest.close();
});
