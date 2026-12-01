import { expect, test } from '@playwright/test';
import { editor, login, typeInto, waitForSaved } from './support.js';

/*
 * Nothing typed may be lost: offline, expired session, closed tab.
 */

test('offline edits are kept and saved when the network is back', async ({ page, context }) => {
    await login(page);

    await context.setOffline(true);
    await typeInto(page, '[data-lapis-block="intro"]', 'Text written offline');
    await page.locator('[data-lapis-block="lead"]').click(); // blur → save now

    await expect(editor(page).locator('.lp-notice')).toContainText('No connection');

    await context.setOffline(false);
    await page.evaluate(() => dispatchEvent(new Event('online')));

    await expect(editor(page).locator('.lp-toast', { hasText: 'All changes saved' })).toBeVisible();
    await expect(editor(page).locator('.lp-notice')).toHaveCount(0);

    await page.reload();
    await expect(page.locator('[data-lapis-block="intro"]')).toHaveText('Text written offline');
});

test('after the session expires, edits are saved once signed in again', async ({ page, context }) => {
    await login(page);
    await context.clearCookies(); // the session is gone

    await typeInto(page, '[data-lapis-block="intro"]', 'Written during an expired session');
    await page.locator('[data-lapis-block="lead"]').click();

    const notice = editor(page).locator('.lp-notice');
    await expect(notice).toContainText('Your session has expired');

    // "Sign in in a new tab" → sign in there, come back.
    const [loginTab] = await Promise.all([context.waitForEvent('page'), notice.getByRole('button', { name: 'Sign in in a new tab' }).click()]);
    await loginTab.waitForLoadState();
    await loginTab.fill('input[name=email]', 'e2e@example.com');
    await loginTab.fill('input[name=password]', 'e2e-secret-12345');
    await Promise.all([loginTab.waitForURL((url) => !url.pathname.startsWith('/_lapis/login')), loginTab.click('button[type=submit]')]);
    await loginTab.close();

    await page.bringToFront();
    await page.evaluate(() => dispatchEvent(new Event('focus')));

    await expect(editor(page).locator('.lp-toast', { hasText: 'All changes saved' })).toBeVisible();

    await page.reload();
    await expect(page.locator('[data-lapis-block="intro"]')).toHaveText('Written during an expired session');
});

test('unsaved text survives a reload', async ({ page }) => {
    await login(page);

    // The server never receives the save, not even after the reload…
    await page.route('**/_lapis/api/block', (route) => route.abort('connectionfailed'));
    await typeInto(page, '[data-lapis-block="lead"]', 'I do not want to lose this');
    await page.locator('[data-lapis-block="title"]').click();
    await expect(editor(page).locator('.lp-notice')).toBeVisible();

    await page.reload();

    // …but the text is put back from the browser's copy…
    await expect(page.locator('[data-lapis-block="lead"]')).toHaveText('I do not want to lose this');
    await expect(editor(page).locator('.lp-toast', { hasText: 'I restored' })).toBeVisible();

    // …and saved as soon as the server can be reached.
    await page.unroute('**/_lapis/api/block');
    await page.evaluate(() => dispatchEvent(new Event('online')));
    await expect(editor(page).locator('.lp-toast', { hasText: 'All changes saved' })).toBeVisible();

    await page.reload();
    await expect(page.locator('[data-lapis-block="lead"]')).toHaveText('I do not want to lose this');
    expect(await page.evaluate(() => localStorage.getItem('lapis.unsaved'))).toBe('{}');
});
