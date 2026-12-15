import { expect, test } from '@playwright/test';
import { editor, login, toolbar, typeInto, waitForSaved } from './support.js';

/** A second browser (its own session) signed in as the same editor: another tab, as far as Lapis knows. */
async function secondTab(browser) {
    const context = await browser.newContext({ ignoreHTTPSErrors: true });
    const tab = await context.newPage();
    await login(tab, '/');
    return { context, tab };
}

test('a second tab on the page shows in the toolbar', async ({ page, browser }) => {
    await login(page, '/');
    const { context, tab } = await secondTab(browser);

    // The second tab's first heartbeat already sees the first one.
    await expect(toolbar(tab).locator('.lp-badge-presence')).toHaveAttribute('aria-label', 'You also have this page open in another tab');

    // Closing it says goodbye: after a reload the first tab is alone again.
    await context.close();
    await page.reload();
    await page.locator('html[data-lapis-ready]').waitFor({ state: 'attached' });
    await expect(toolbar(page).locator('.lp-badge-presence')).toBeHidden();
});

test('a save over a newer version asks whose version stays', async ({ page, browser }) => {
    await login(page, '/');
    const { context, tab } = await secondTab(browser);
    const block = '[data-lapis-block="footer_note"]';
    const dialog = editor(page).getByRole('alertdialog', { name: 'This block was changed meanwhile' });

    // The other tab saves first; this tab still has the version it loaded.
    await typeInto(tab, block, 'Theirs, round one');
    await waitForSaved(tab);
    await typeInto(page, block, 'Mine, round one');

    await expect(dialog).toBeVisible({ timeout: 10_000 });
    await expect(dialog).toContainText('Theirs, round one');
    await expect(dialog).toContainText('Mine, round one');
    await dialog.getByRole('button', { name: 'Keep my version' }).click();
    await waitForSaved(page);

    // Round two, the other way: reload the other tab so it has the version we just forced, then save theirs.
    await tab.reload();
    await tab.locator('html[data-lapis-ready]').waitFor({ state: 'attached' });
    await typeInto(tab, block, 'Theirs, round two');
    await waitForSaved(tab);
    await typeInto(page, block, 'Mine, round two');

    await expect(dialog).toBeVisible({ timeout: 10_000 });
    await dialog.getByRole('button', { name: 'Use their version' }).click();
    await expect(page.locator(block).first()).toHaveText('Theirs, round two');

    // What is stored is theirs.
    await page.reload();
    await expect(page.locator(block).first()).toHaveText('Theirs, round two');
    await context.close();
});
