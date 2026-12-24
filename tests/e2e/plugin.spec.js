import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar, waitForSaved } from './support.js';

/* The fixture plugin (tests/Fixtures/plugin) through the editor. */

test('a plugin adds a toolbar panel that saves a setting', async ({ page }) => {
    await login(page, '/opening-hours');

    await expect(toolbar(page).locator('[data-panel="opening-hours"]')).toHaveText('Opening hours');
    await openPanel(page, 'opening-hours');

    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('h2')).toHaveText('Opening hours – note');
    await panel.locator('input').fill('Closed at Whitsun.');
    await panel.getByRole('button', { name: 'Save' }).click();

    await expect(editor(page).locator('.lp-toast', { hasText: 'Note saved.' })).toBeVisible();
    await page.reload();
    await expect(page.locator('.hours-note')).toHaveText('Closed at Whitsun.');
});

test('a plugin block type is edited in place and rendered by the server', async ({ page, browser }) => {
    await login(page, '/opening-hours');

    const block = page.locator('[data-lapis-block="opening_hours"]');
    await expect(block).toHaveAttribute('data-lapis-type', 'hours');
    await block.click();

    const dialog = page.locator('dialog.lapis-hours-dialog');
    await dialog.locator('textarea').fill('Monday–Friday: 08:00-16:00\nSunday: closed');
    await dialog.getByRole('button', { name: 'Save' }).click();

    await waitForSaved(page);
    await expect(block.locator('table.opening-hours tr')).toHaveCount(2);
    await expect(block).toContainText('08:00–16:00');

    await editor(page).locator('.lp-btn-primary', { hasText: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'published' })).toBeVisible();

    // A visitor sees the table and the plugin's JSON-LD.
    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/opening-hours');
    await expect(guest.locator('table.opening-hours')).toContainText('closed');
    const jsonLd = await guest.locator('script[type="application/ld+json"]').evaluateAll((scripts) => scripts.map((s) => s.textContent).join('\n'));
    expect(jsonLd).toContain('OpeningHoursSpecification');
    expect(jsonLd).toContain('"opens":"08:00"');
    await guest.close();
});

test('a block type declared with fields is edited in the editor’s own panel', async ({ page }) => {
    await login(page, '/opening-hours');

    const block = page.locator('[data-lapis-block="schedule"]');
    await block.click();

    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('h2')).toHaveText('Schedule');
    await panel.getByRole('button', { name: 'New row' }).click();
    await panel.getByRole('button', { name: 'New row' }).click();

    const rows = panel.locator('.lp-list-row');
    await rows.nth(0).getByLabel('Event').fill('Tasting');
    await rows.nth(0).getByLabel('At').fill('17:30');
    await rows.nth(1).getByLabel('Event').fill('Opening');
    await rows.nth(1).getByLabel('At').fill('09:00');
    await rows.nth(1).getByLabel('Live').check();
    // The order buttons keep what was typed.
    await rows.nth(1).getByRole('button', { name: 'Up' }).click();
    await expect(rows.nth(0).getByLabel('Event')).toHaveValue('Opening');
    await panel.getByRole('button', { name: 'Save' }).click();

    await waitForSaved(page);
    await expect(panel).toHaveCount(0);
    await expect(block.locator('li')).toHaveText(['09:00 Opening (live)', '17:30 Tasting']);

    // Opened again, it shows the stored rows; closing without saving changes nothing.
    await block.click();
    await expect(panel.locator('.lp-list-row').first().getByLabel('At')).toHaveValue('09:00');
    await panel.locator('.lp-list-row').first().getByRole('button', { name: 'Delete' }).click();
    await panel.getByRole('button', { name: 'Cancel' }).click();
    await expect(block.locator('li')).toHaveCount(2);
});

test('a plugin block opens with its default value, and changing one field keeps the others', async ({ page }) => {
    await login(page, '/default-schedule');

    const block = page.locator('[data-lapis-block="events"]');
    await expect(block.locator('li')).toHaveText(['17:30 Tasting (live)', '22:00 Closing']);
    await expect(block).not.toHaveAttribute('data-lapis-draft', /.*/);
    await block.click();

    const panel = editor(page).locator('.lp-panel');
    const rows = panel.locator('.lp-list-row');
    await expect(rows).toHaveCount(2);
    await rows.nth(0).getByLabel('At').fill('18:00');
    await panel.getByRole('button', { name: 'Save' }).click();

    await waitForSaved(page);
    await page.reload();
    await expect(block.locator('li')).toHaveText(['18:00 Tasting (live)', '22:00 Closing']);
});

test('a settings panel declared in PHP saves its settings', async ({ page }) => {
    await login(page, '/opening-hours');
    await openPanel(page, 'hours-note');

    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('h2')).toHaveText('Hours note');
    await expect(panel.locator('.lp-field')).toHaveCount(1);
    await panel.locator('input').fill('Closed on Easter Monday.');
    await panel.getByRole('button', { name: 'Save' }).click();

    await page.waitForLoadState('load');
    await expect(page.locator('.hours-note')).toHaveText('Closed on Easter Monday.');
});
