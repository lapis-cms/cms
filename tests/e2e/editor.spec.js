import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar, typeInto, waitForSaved } from './support.js';

test('guests see the site without the editor', async ({ page }) => {
    await page.goto('/');
    await expect(page.locator('h1')).toBeVisible();
    await expect(page.locator('#lapis-editor')).toHaveCount(0);
});

test('a wrong password shows an error', async ({ page }) => {
    await page.goto('/_lapis/login');
    await page.fill('input[name=email]', 'e2e@example.com');
    await page.fill('input[name=password]', 'wrong-secret');
    await page.click('button[type=submit]');
    await expect(page.getByText('is wrong')).toBeVisible();
});

test('edit a block, publish it, and a guest sees it', async ({ page, browser }) => {
    await login(page);

    await typeInto(page, '[data-lapis-block="title"]', 'New title on the home page');
    await waitForSaved(page);
    await expect(page.locator('[data-lapis-block="title"]')).toHaveAttribute('data-lapis-draft', '');

    // Drafts stay private.
    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/');
    await expect(guest.locator('h1')).not.toHaveText('New title on the home page');

    await editor(page).locator('.lp-btn-primary', { hasText: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'published' })).toBeVisible();

    await guest.reload();
    await expect(guest.locator('h1')).toHaveText('New title on the home page');
    await guest.close();
});

test('discard drafts', async ({ page }) => {
    await login(page);
    const original = await page.locator('[data-lapis-block="lead"]').innerText();

    await typeInto(page, '[data-lapis-block="lead"]', 'Text to discard');
    await waitForSaved(page);

    await editor(page).locator('.lp-drafts').click();
    page.once('dialog', (dialog) => dialog.accept());
    // The editor reloads the page itself once the server has discarded the drafts;
    // a reload of our own could race it (ERR_ABORTED) or come too early.
    await Promise.all([
        page.waitForNavigation(),
        editor(page).getByRole('button', { name: 'Discard all' }).click(),
    ]);

    await expect(page.locator('[data-lapis-block="lead"]')).toHaveText(original);
});

test('global settings are saved and shown', async ({ page }) => {
    await login(page);

    await openPanel(page, 'settings');
    const phone = editor(page).locator('.lp-field', { hasText: 'Phone number' }).locator('input');
    await phone.fill('+36 30 123 4567');
    await editor(page).locator('.lp-panel .lp-btn-primary', { hasText: 'Save' }).click();

    await page.waitForLoadState('load');
    await expect(page.getByText('+36 30 123 4567').first()).toBeVisible();
});

test('create a page from the toolbar', async ({ page }) => {
    await login(page);

    await openPanel(page, 'pages');
    await editor(page).getByRole('button', { name: 'New page' }).click();
    await editor(page).locator('.lp-field', { hasText: 'Title' }).locator('input').first().fill('Frequently asked questions');
    await editor(page).getByRole('button', { name: 'Create' }).click();

    await page.waitForURL('**/frequently-asked-questions');
    await expect(page.locator('h1')).toHaveText('Frequently asked questions');
    await expect(toolbar(page)).toContainText('Hidden');
});

test('toggle edit mode off and on', async ({ page }) => {
    await login(page);
    await expect(page.locator('[data-lapis-block="title"]')).toHaveAttribute('contenteditable', /true|plaintext-only/);

    await editor(page).locator('.lp-toggle').click();
    await expect(page.locator('[data-lapis-block="title"]')).toHaveCount(0);

    await editor(page).locator('.lp-toggle').click();
    await expect(page.locator('[data-lapis-block="title"]')).toHaveAttribute('contenteditable', /true|plaintext-only/);
});

test('discarding right after typing does not bring the text back', async ({ page }) => {
    await login(page);
    const lead = page.locator('[data-lapis-block="lead"]');
    const original = await lead.innerText();

    await typeInto(page, '[data-lapis-block="lead"]', 'First draft');
    await waitForSaved(page);

    // More typing, and discard before the autosave (0.9 s) runs.
    await lead.click();
    await page.keyboard.type(' and more');
    await editor(page).locator('.lp-drafts').click();
    page.once('dialog', (dialog) => dialog.accept());
    await editor(page).getByRole('button', { name: 'Discard all' }).click();

    await page.waitForLoadState('load');
    await expect(lead).toHaveText(original);
    await page.waitForTimeout(1500); // no late save either
    await page.reload();
    await expect(lead).toHaveText(original);
    await expect(editor(page).locator('.lp-drafts')).toBeHidden();
});

test('a panel can be enlarged into a modal, and the choice is remembered', async ({ page }) => {
    await login(page);
    await openPanel(page, 'pages');

    const panel = editor(page).locator('.lp-panel');
    await expect(panel.locator('input[type=search]')).toBeFocused(); // with a mouse, typing can start right away
    await panel.getByRole('button', { name: 'Larger' }).click();
    await expect(panel).toHaveClass(/lp-panel-wide/);
    await expect(editor(page).locator('.lp-scrim')).toBeVisible();

    // Clicking beside the modal closes it; the next panel opens enlarged.
    await page.mouse.click(10, 10);
    await expect(panel).toHaveCount(0);
    await openPanel(page, 'media');
    await expect(panel).toHaveClass(/lp-panel-wide/);

    await panel.getByRole('button', { name: 'Smaller' }).click();
    await expect(panel).not.toHaveClass(/lp-panel-wide/);
    await expect(editor(page).locator('.lp-scrim')).toHaveCount(0);
});

test('the format bar fades while typing and comes back with the mouse', async ({ page }) => {
    await login(page);
    const body = page.locator('[data-lapis-block="body"]');
    await body.click();

    const bar = editor(page).locator('.lp-format-text');
    await expect(bar).toBeVisible();
    await expect(bar).not.toHaveClass(/lp-typing/);

    await page.keyboard.type('x');
    await expect(bar).toHaveClass(/lp-typing/);
    await expect(bar).toHaveCSS('pointer-events', 'none'); // the heading under it stays clickable

    await page.mouse.move(10, 10);
    await page.mouse.move(20, 20);
    await expect(bar).not.toHaveClass(/lp-typing/);
});

test('rich text links use a searchable page picker popover', async ({ page }) => {
    await login(page);
    const body = page.locator('[data-lapis-block="body"]');
    await typeInto(page, '[data-lapis-block="body"]', 'Read more on the home page');
    await waitForSaved(page);

    // Select the word "home" inside the richtext block.
    await body.evaluate((el) => {
        const walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT);
        const node = walker.nextNode();
        const start = node.textContent.indexOf('home');
        const range = document.createRange();
        range.setStart(node, start);
        range.setEnd(node, start + 4);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    });

    await editor(page).locator('.lp-format-text').getByRole('button', { name: 'Link' }).click();
    const popover = editor(page).locator('.lp-link-popover');
    await expect(popover).toBeVisible();

    // Pick a page from the searchable page list.
    const urlInput = popover.locator('input[type=text]');
    await urlInput.fill('Home');
    const option = popover.locator('.lp-link-page', { hasText: '/' }).first();
    await expect(option).toBeVisible();
    await option.click();

    await expect(popover).toHaveCount(0);
    const link = body.locator('a');
    await expect(link).toHaveAttribute('href', '/');
    await expect(link).toHaveText('home');
    await waitForSaved(page);

    // Edit the existing link: prefilled URL, enable "Open in a new tab".
    await link.evaluate((a) => {
        const range = document.createRange();
        range.setStart(a.firstChild, 1);
        range.collapse(true);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    });
    await editor(page).locator('.lp-format-text').getByRole('button', { name: 'Link' }).click();
    await expect(popover).toBeVisible();
    await expect(urlInput).toHaveValue('/');
    await popover.locator('input[type=checkbox]').check();
    await popover.getByRole('button', { name: 'Apply' }).click();

    await expect(link).toHaveAttribute('target', '_blank');
    await expect(link).toHaveAttribute('rel', 'noopener noreferrer');

    // Remove the link via the popover's Remove link button.
    await link.evaluate((a) => {
        const range = document.createRange();
        range.setStart(a.firstChild, 1);
        range.collapse(true);
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(range);
    });
    await editor(page).locator('.lp-format-text').getByRole('button', { name: 'Link' }).click();
    await popover.getByRole('button', { name: 'Remove link' }).click();
    await expect(body.locator('a')).toHaveCount(0);
});
