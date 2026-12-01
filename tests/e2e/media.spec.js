import { expect, test } from '@playwright/test';
import { editor, login, waitForSaved } from './support.js';

const PNG = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64');

test('upload an image into an image block', async ({ page }) => {
    await login(page);

    await page.locator('[data-lapis-block="portrait"]').click();
    const modal = editor(page).locator('.lp-modal, [role=dialog]').last();
    await expect(modal).toBeVisible();

    await modal.locator('input[type=file]').setInputFiles({ name: 'portrait.png', mimeType: 'image/png', buffer: PNG });
    await expect(modal.locator('img[src*="/uploads/"]').first()).toBeVisible();

    await modal.locator('img[src*="/uploads/"]').first().click();
    const confirm = modal.getByRole('button', { name: /Select|Insert|Done|Save/ });
    if (await confirm.count()) await confirm.first().click();

    await waitForSaved(page);
    await expect(page.locator('[data-lapis-block="portrait"]')).toHaveAttribute('src', /\/uploads\/.*portrait/);
});

test('rejects a php file disguised as an image', async ({ page }) => {
    await login(page);

    await page.locator('[data-lapis-block="portrait"]').click();
    const modal = editor(page).locator('.lp-modal, [role=dialog]').last();
    await modal.locator('input[type=file]').setInputFiles({ name: 'image.png', mimeType: 'image/png', buffer: Buffer.from('<?php echo 1;') });

    await expect(editor(page).locator('.lp-toast.lp-error')).toContainText('does not match');
});
