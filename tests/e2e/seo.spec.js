import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('page SEO fields are saved and shown in the Google preview', async ({ page }) => {
    await login(page, '/contact');

    await openPanel(page, 'page');
    const panel = editor(page).locator('.lp-panel');
    await panel.locator('summary', { hasText: 'Search engines and sharing' }).click();
    await panel.locator('.lp-field', { hasText: 'SEO title' }).locator('input').fill('Contact – write to us any time');
    await expect(panel.locator('.lp-g-title')).toHaveText('Contact – write to us any time');
    await panel.locator('.lp-field', { hasText: 'Description' }).first().locator('textarea').fill('Phone, e-mail and address in one place: the quickest way to reach us, on weekdays from morning to evening.');
    await panel.getByRole('button', { name: 'Save' }).click();

    await page.waitForLoadState('load');
    await expect(page).toHaveTitle('Contact – write to us any time');
});

test('the SEO panel checks the page and manages redirects and 404s', async ({ page, browser }) => {
    // A visitor hits a missing page first.
    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/contacts');
    await guest.close();

    await login(page, '/images');
    await openPanel(page, 'seo');
    const panel = editor(page).locator('.lp-panel');

    // Checks of this page.
    await expect(panel.locator('.lp-checks')).toContainText('Exactly one main heading (h1)');
    await expect(panel.locator('.lp-google')).toBeVisible();

    // 404 → redirect to the suggestion.
    await panel.getByRole('tab', { name: '404s' }).click();
    const row = panel.locator('.lp-redirects li', { hasText: '/contacts' });
    await expect(row.locator('input')).toHaveValue('/contact');
    await row.getByRole('button', { name: 'Redirect' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'Redirect saved.' })).toBeVisible();

    await panel.getByRole('tab', { name: 'Redirects' }).click();
    await expect(panel.locator('.lp-redirects')).toContainText('/contacts');

    const response = await page.request.get('/contacts', { maxRedirects: 0 });
    expect(response.status()).toBe(301);
    expect(response.headers().location).toBe('/contact');
});
