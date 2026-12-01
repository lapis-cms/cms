import { expect, test } from '@playwright/test';

test('a page handles its own form with a #[Post] function', async ({ page }) => {
    await page.goto('/welcome');
    await expect(page.locator('h1.greeting')).toHaveText('Hello, guest!');

    // Empty: the same page with the error (and the loader's data).
    await page.locator('form button').click();
    await expect(page.locator('p.error')).toHaveText('Enter your name.');
    await expect(page.locator('h1.greeting')).toHaveText('Hello, guest!');

    // Filled: the function redirects, the loader greets.
    await page.locator('input[name=name]').fill('Sophie');
    await page.locator('form button').click();
    await expect(page).toHaveURL(/\/welcome\?name=Sophie/);
    await expect(page.locator('h1.greeting')).toHaveText('Hello, Sophie!');
});

test('route files answer with JSON and feeds', async ({ request }) => {
    const api = await request.get('/api/products');
    expect(api.ok()).toBeTruthy();
    expect(await api.json()).toHaveProperty('items');

    const feed = await request.get('/feed.xml');
    expect(feed.headers()['content-type']).toContain('application/rss+xml');
});
