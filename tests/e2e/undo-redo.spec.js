import { expect, test } from '@playwright/test';
import { editor, login, toolbar, typeInto, waitForSaved } from './support.js';

const undoButton = (page) => toolbar(page).getByRole('button', { name: 'Undo', exact: true });
const redoButton = (page) => toolbar(page).getByRole('button', { name: 'Redo', exact: true });

test('undo and redo step through the edits of two blocks, saved as drafts', async ({ page }) => {
    await login(page, '/list');
    const first = page.locator('[data-lapis-block="item_0_title"]');
    const second = page.locator('[data-lapis-block="item_1_title"]');

    await expect(undoButton(page)).toBeDisabled();
    await expect(redoButton(page)).toBeDisabled();
    await expect(undoButton(page)).toHaveAttribute('title', 'Undo (Ctrl+Z)');

    await typeInto(page, '[data-lapis-block="item_0_title"]', 'First edited');
    await waitForSaved(page);
    await typeInto(page, '[data-lapis-block="item_1_title"]', 'Second edited');
    await page.evaluate(() => document.activeElement.blur());
    await waitForSaved(page);
    await expect(undoButton(page)).toBeEnabled();

    // The button undoes the newest step: the second block.
    await undoButton(page).click();
    await expect(second).toHaveText('Second item');
    await expect(first).toHaveText('First edited');
    await expect(editor(page).locator('.lp-toast', { hasText: 'Undid the change to item_1_title' })).toBeVisible();
    await expect(redoButton(page)).toBeEnabled();
    await waitForSaved(page);

    // The shortcut, with the focus outside any text: the first block.
    await page.keyboard.press('ControlOrMeta+Z');
    await expect(first).toHaveText('First item');
    await expect(undoButton(page)).toBeDisabled();
    await waitForSaved(page);

    await page.keyboard.press('ControlOrMeta+Shift+Z');
    await expect(first).toHaveText('First edited');
    await redoButton(page).click();
    await expect(second).toHaveText('Second edited');
    await expect(redoButton(page)).toBeDisabled();
    await waitForSaved(page);

    await page.reload();
    await expect(first).toHaveText('First edited');
    await expect(second).toHaveText('Second edited');
    await expect(undoButton(page)).toBeDisabled();
});

test('inside a text block, Ctrl+Z undoes the typing first, then the page', async ({ page }) => {
    await login(page, '/list');
    const first = page.locator('[data-lapis-block="item_0_title"]');
    const second = page.locator('[data-lapis-block="item_1_title"]');
    const before = await first.textContent();

    await typeInto(page, '[data-lapis-block="item_0_title"]', 'Page step');
    await page.evaluate(() => document.activeElement.blur());
    await waitForSaved(page);

    await second.click();
    await page.keyboard.press('End');
    await page.keyboard.type('!');
    await page.keyboard.press('ControlOrMeta+Z');
    await expect(second).not.toContainText('!');
    await expect(first).toHaveText('Page step');

    // Nothing left to undo in the block: the page's step.
    await page.keyboard.press('ControlOrMeta+Z');
    await expect(first).toHaveText(before);
});

test('undo puts a removed list item back, redo removes it again', async ({ page }) => {
    await login(page, '/prices');
    const titles = page.locator('ul.price-list > li h3');
    const original = await titles.allTextContents();

    page.once('dialog', (dialog) => dialog.accept());
    await page.locator('ul.price-list > li').first().hover();
    await editor(page).locator('.lp-item-bar').getByRole('button', { name: 'Delete item' }).click();
    await expect(titles).toHaveText(original.slice(1));
    await waitForSaved(page);

    await undoButton(page).click();
    await expect(titles).toHaveText(original);
    await waitForSaved(page);

    await redoButton(page).click();
    await expect(titles).toHaveText(original.slice(1));
    await waitForSaved(page);
    await undoButton(page).click();
    await waitForSaved(page);

    await page.reload();
    await expect(titles).toHaveText(original);
});

test('Ctrl+Z in a panel field is the field\'s own undo', async ({ page }) => {
    await login(page, '/list');
    await typeInto(page, '[data-lapis-block="item_0_title"]', 'Kept');
    await page.evaluate(() => document.activeElement.blur());
    await waitForSaved(page);

    await toolbar(page).locator('[data-panel="page"]').click();
    const input = editor(page).locator('.lp-panel input').first();
    const title = await input.inputValue();
    await input.click();
    await page.keyboard.press('End');
    await page.keyboard.type('X');
    await page.keyboard.press('ControlOrMeta+Z');

    await expect(input).toHaveValue(title);
    await expect(page.locator('[data-lapis-block="item_0_title"]')).toHaveText('Kept');
    await expect(editor(page).locator('.lp-toast', { hasText: 'Undid' })).toHaveCount(0);
    await expect(undoButton(page)).toBeEnabled();
});
