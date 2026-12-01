import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar, typeInto, waitForSaved } from './support.js';

test('schedule a page\'s drafts and share a preview link', async ({ page, browser }) => {
    await login(page, '/contact');
    await typeInto(page, '[data-lapis-block="title"]', 'Going live soon');
    await waitForSaved(page);

    // Schedule.
    await editor(page).locator('.lp-drafts').click();
    const group = editor(page).locator('.lp-change-group').first();
    await group.getByRole('button', { name: 'Schedule…' }).click();
    await group.getByRole('button', { name: 'Schedule', exact: true }).click();
    await expect(group.locator('.lp-schedule')).toContainText('Scheduled:');
    await page.keyboard.press('Escape');

    // Preview link: a visitor sees the draft, without the editor.
    await openPanel(page, 'page');
    await editor(page).locator('.lp-panel').getByRole('button', { name: 'Preview link' }).click();
    const url = await editor(page).locator('.lp-preview-link input').inputValue();
    expect(url).toContain('/contact?preview=');

    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto(url.replace(/^https?:\/\/[^/]+/, ''));
    await expect(guest.locator('h1')).toHaveText('Going live soon');
    await expect(guest.locator('#lapis-editor')).toHaveCount(0);

    await guest.goto('/contact');
    await expect(guest.locator('h1')).not.toHaveText('Going live soon');
    await guest.close();
});
