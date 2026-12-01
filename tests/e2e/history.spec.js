import { expect, test } from '@playwright/test';
import { editor, login, typeInto, waitForSaved } from './support.js';

const publish = async (page) => {
    await editor(page).locator('.lp-btn-primary', { hasText: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'published' })).toBeVisible();
};

test('an earlier version of a block is restored as a draft', async ({ page }) => {
    await login(page, '/contact');
    const title = '[data-lapis-block="title"]';

    await typeInto(page, title, 'First version');
    await waitForSaved(page);
    await publish(page);

    await typeInto(page, title, 'Second version');
    await waitForSaved(page);
    await publish(page);

    await page.locator(title).click();
    await editor(page).locator('.lp-history-chip').click();

    const modal = editor(page).locator('.lp-modal');
    await expect(modal.locator('li')).toHaveCount(2);
    await expect(modal.locator('li').first()).toContainText('currently published');
    await modal.locator('li', { hasText: 'First version' }).getByRole('button', { name: 'Restore' }).click();

    await expect(page.locator(title)).toHaveText('First version');
    await waitForSaved(page);
    await expect(page.locator(title)).toHaveAttribute('data-lapis-draft', '');
});

test('drafts can be published one page at a time', async ({ page }) => {
    await login(page, '/contact');
    await typeInto(page, '[data-lapis-block="title"]', 'Contact draft');
    await waitForSaved(page);
    await page.goto('/');
    await typeInto(page, '[data-lapis-block="lead"]', 'Home draft');
    await waitForSaved(page);

    await editor(page).locator('.lp-drafts').click();
    const groups = editor(page).locator('.lp-change-group');
    await expect(groups).toHaveCount(2);
    await groups.filter({ hasText: 'Contact' }).getByRole('button', { name: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: '1 draft published' })).toBeVisible();
    await expect(editor(page).locator('.lp-drafts')).toHaveText('1 draft');
});

test('the history chip stays with its block while the page scrolls', async ({ page }) => {
    await login(page, '/');
    await page.evaluate(() => document.body.insertAdjacentHTML('beforeend', '<div style="height:2000px"></div>'));

    const block = page.locator('[data-lapis-block="lead"]');
    await block.click();
    const chip = editor(page).locator('.lp-history-chip');
    await expect(chip).toBeVisible();

    const gap = async () => (await chip.boundingBox()).y - ((await block.boundingBox()).y + (await block.boundingBox()).height);
    expect(Math.round(await gap())).toBe(6);

    await page.mouse.wheel(0, 60);
    await expect.poll(() => page.evaluate(() => scrollY)).toBeGreaterThan(0);
    await expect.poll(async () => Math.round(await gap())).toBe(6);
});
