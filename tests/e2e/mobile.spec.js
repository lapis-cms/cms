import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('the toolbar fits a phone screen', async ({ page }) => {
    await login(page);

    await expect(toolbar(page)).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(0);

    const box = await toolbar(page).boundingBox();
    expect(box.width).toBeLessThanOrEqual(page.viewportSize().width);

    await openPanel(page, 'pages');
    await expect(editor(page).locator('.lp-panel')).toBeVisible();
});

test('opening a panel on a touch screen does not pop up the keyboard', async ({ page }) => {
    await login(page);
    await openPanel(page, 'page');

    const panel = editor(page).locator('.lp-panel');
    await expect(panel).toBeFocused();
    await expect(panel.locator('input:focus, textarea:focus')).toHaveCount(0);
});
