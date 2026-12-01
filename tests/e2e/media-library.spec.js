import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

import { crc32, deflateSync } from 'node:zlib';

/** A solid-colour RGB PNG of the given size. */
const png = (width, height) => {
    const chunk = (type, data) => {
        const length = Buffer.alloc(4);
        length.writeUInt32BE(data.length);
        const crc = Buffer.alloc(4);
        crc.writeUInt32BE(crc32(Buffer.concat([Buffer.from(type), data])));
        return Buffer.concat([length, Buffer.from(type), data, crc]);
    };
    const header = Buffer.alloc(13);
    header.writeUInt32BE(width, 0);
    header.writeUInt32BE(height, 4);
    header.set([8, 2, 0, 0, 0], 8); // 8 bit, RGB
    const row = Buffer.concat([Buffer.from([0]), Buffer.alloc(width * 3, 0x5a)]);
    const pixels = Buffer.concat(Array.from({ length: height }, () => row));

    return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', header), chunk('IDAT', deflateSync(pixels)), chunk('IEND', Buffer.alloc(0))]);
};

test('the media library: upload, alt text, focus point, usage, delete', async ({ page }) => {
    await login(page, '/images');

    await openPanel(page, 'media');
    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('h2')).toHaveText('Media library');

    // Upload through the hidden input behind "Upload".
    await panel.locator('input[type=file]').first().setInputFiles({ name: 'clinic.png', mimeType: 'image/png', buffer: png(200, 150) });
    const thumb = panel.locator('.lp-thumb[title="clinic.png"]');
    await expect(thumb).toBeVisible();

    // Details: alt text and focus point.
    await thumb.click();
    await expect(panel.locator('.lp-facts')).toContainText('clinic.png');
    await expect(panel.locator('.lp-usages, .lp-help', { hasText: 'Nowhere' })).toBeVisible();
    await panel.locator('.lp-field', { hasText: 'Alternative text' }).locator('input').fill('The clinic entrance');
    await panel.locator('.lp-focus').click({ position: { x: 20, y: 20 } });
    await panel.getByRole('button', { name: 'Save' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'Saved.' })).toBeVisible();

    // Search finds it by the alt text.
    await panel.locator('input[type=search]').fill('entrance');
    await expect(panel.locator('.lp-thumb')).toHaveCount(1);

    // The picker offers the stored alt text.
    await page.keyboard.press('Escape');
    await page.locator('[data-lapis-block="portrait"]').click();
    const modal = editor(page).locator('.lp-modal');
    await modal.locator('.lp-thumb[title="clinic.png"]').click();
    await expect(modal.locator('.lp-field', { hasText: 'Alternative text' }).locator('input')).toHaveValue('The clinic entrance');
    await modal.getByRole('button', { name: 'Select' }).click();
    await expect(page.locator('[data-lapis-block="portrait"]')).toHaveAttribute('src', /\/uploads\/_variants\/.*clinic/);

    // Now it is used: the library says where, and deleting asks first.
    await openPanel(page, 'media');
    await editor(page).locator('.lp-panel .lp-thumb[title="clinic.png"]').click();
    await expect(editor(page).locator('.lp-usages')).toContainText('portrait');

    page.once('dialog', (dialog) => dialog.dismiss());
    await editor(page).locator('.lp-panel').getByRole('button', { name: 'Delete' }).click();
    await expect(editor(page).locator('.lp-usages')).toBeVisible(); // still there
});

test('a document from the media library becomes a download link', async ({ page }) => {
    await login(page);

    // Upload a PDF through the media library.
    await openPanel(page, 'media');
    const pdf = Buffer.from('%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n');
    await editor(page).locator('.lp-panel input[type=file]').first().setInputFiles({ name: 'Price list 2026.pdf', mimeType: 'application/pdf', buffer: pdf });
    await expect(editor(page).locator('.lp-panel .lp-thumb-doc[title="Price list 2026.pdf"]')).toBeVisible();
    await page.keyboard.press('Escape');

    // Link block → "File from the media library…".
    await page.locator('[data-lapis-block="cta"]').click();
    const popover = editor(page).locator('.lp-popover');
    await popover.locator('.lp-field', { hasText: 'Label' }).locator('input').fill('');
    await popover.getByRole('button', { name: 'File from the media library…' }).click();

    const modal = editor(page).locator('.lp-modal');
    await expect(modal.locator('h2')).toHaveText('Choose a file');
    await modal.locator('.lp-thumb[title="Price list 2026.pdf"]').click();
    await modal.getByRole('button', { name: 'Select' }).click();

    await expect(popover.locator('.lp-field', { hasText: 'Target' }).locator('input')).toHaveValue(/\/uploads\/.*price-list-2026.*\.pdf$/);
    await expect(popover.locator('.lp-field', { hasText: 'Label' }).locator('input')).toHaveValue('Price list 2026');
    await expect(popover.locator('input[type=checkbox]')).toBeChecked();
    await popover.getByRole('button', { name: 'Done' }).click();

    const link = page.locator('[data-lapis-block="cta"]');
    await expect(link).toHaveText('Price list 2026');
    await expect(link).toHaveAttribute('href', /\.pdf$/);
});
