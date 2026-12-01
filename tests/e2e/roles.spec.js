import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('an admin adds an editor, the editor has no admin tools, and the log shows it all', async ({ page, browser }) => {
    await login(page, '/');
    await openPanel(page, 'users');
    const panel = editor(page).locator('.lp-panel');

    // A new editor account: the admin gets a password to pass on.
    await panel.getByRole('button', { name: 'New user' }).click();
    const email = `writer-${Date.now()}@example.com`;
    await panel.locator('.lp-field', { hasText: 'E-mail address' }).locator('input').fill(email);
    await panel.locator('.lp-field', { hasText: 'Name' }).locator('input').fill('Writer');
    await panel.getByRole('button', { name: 'Create' }).click();
    const password = await panel.locator('.lp-field', { hasText: 'Password' }).locator('input').inputValue();
    expect(password).toHaveLength(16);
    await panel.getByRole('button', { name: 'Done' }).click();
    await expect(panel.locator('.lp-user', { hasText: email })).toBeVisible();

    // The editor signs in: content tools, but no settings, users or log.
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    const writer = await context.newPage();
    await login(writer, '/', { email, password });
    await expect(toolbar(writer).locator('[data-panel=pages]')).toBeVisible();
    await expect(toolbar(writer).locator('[data-panel=settings], [data-panel=users], [data-panel=log]')).toHaveCount(0);
    await writer.locator('[data-lapis-block="footer_note"]').click();
    await writer.keyboard.press('ControlOrMeta+A');
    await writer.keyboard.type('Written by the editor');
    await writer.keyboard.press('ControlOrMeta+Shift+S');
    await expect(editor(writer).locator('.lp-toast', { hasText: 'published' })).toBeVisible();
    await context.close();

    // The admin disables the account and reads the log.
    await page.reload();
    await page.locator('html[data-lapis-ready]').waitFor({ state: 'attached' });
    await openPanel(page, 'users');
    await panel.locator('.lp-user', { hasText: email }).getByRole('button', { name: 'Disable' }).click();
    await expect(panel.locator('.lp-user', { hasText: email })).toHaveClass(/lp-user-disabled/);

    await openPanel(page, 'log');
    const log = editor(page).locator('.lp-panel .lp-log-list');
    await expect(log.locator('li', { hasText: 'Published' }).first()).toContainText('Writer');
    await expect(log.locator('li', { hasText: 'User created' }).first()).toContainText(email);
    await expect(log.locator('li', { hasText: 'Account disabled' }).first()).toBeVisible();
});
