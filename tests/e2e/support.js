import { execFileSync } from 'node:child_process';
import { expect } from '@playwright/test';

export const PACKAGE = new URL('../..', import.meta.url).pathname.replace(/\/$/, '');
export const SITE = `${PACKAGE}/tests/Fixtures/site`;
export const EDITOR = { email: 'e2e@example.com', password: 'e2e-secret-12345' };

/** Runs the test site's console (tests/Fixtures/site/lapis). */
export function lapis(...args) {
    return execFileSync('php', ['tests/Fixtures/site/lapis', ...args], { cwd: PACKAGE, encoding: 'utf8' });
}

export async function login(page, redirect = '/', account = EDITOR) {
    await page.goto(`/_lapis/login?redirect=${encodeURIComponent(redirect)}`);
    await page.fill('input[name=email]', account.email);
    await page.fill('input[name=password]', account.password);
    await Promise.all([page.waitForURL((url) => !url.pathname.startsWith('/_lapis/login')), page.click('button[type=submit]')]);
    await expect(toolbar(page)).toBeVisible();
    await page.locator('html[data-lapis-ready]').waitFor({ state: 'attached' });
}

/** The editor lives in an open shadow root; Playwright CSS locators pierce it. */
export const toolbar = (page) => page.locator('#lapis-editor .lp-bar');
export const editor = (page) => page.locator('#lapis-editor');

/** Replaces the text of an editable text block and lets autosave run. */
export async function typeInto(page, selector, text) {
    const block = page.locator(selector);
    await block.click();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type(text);
    return block;
}

export async function waitForSaved(page) {
    await expect(editor(page).locator('.lp-status')).toHaveText('Draft saved', { timeout: 10_000 });
}

/** Opens a toolbar panel, through "More" when its button did not fit. */
export async function openPanel(page, name) {
    const button = toolbar(page).locator(`[data-panel="${name}"]`);

    // After a reload the toolbar is built again: decide only once it is there and
    // its buttons are laid out (isVisible() answers at once, before that).
    await toolbar(page).locator('.lp-more').waitFor();
    await button.waitFor({ state: 'attached' });

    if (await button.isVisible()) {
        await button.click();
        return;
    }

    const label = (await button.getAttribute('data-label')) ?? (await button.textContent()).trim();
    await toolbar(page).locator('.lp-more').click();
    await editor(page).locator('.lp-more-menu').getByRole('menuitem', { name: new RegExp('^' + label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '\\b') }).click();
}
