import { expect, test } from '@playwright/test';
import { editor, login, waitForSaved } from './support.js';

// The type of each section on /builder (the class of its template's root), in order. Retrying: the list changes a moment after a click.
const types = (page) => page.locator('.sections > .section > :first-child');
const section = (page, n) => page.locator('.sections > .section').nth(n);

test('a page of sections: add from the picker, edit, reorder, duplicate, delete, publish', async ({ page, browser }) => {
    await login(page, '/builder');
    await expect(types(page)).toHaveClass(['hero', 'text']);

    const bar = editor(page).locator('.lp-item-bar');
    const picker = editor(page).getByRole('dialog', { name: 'Add a section' });

    // "Add section" under the list opens the picker; searching and Enter add the type found, at the end.
    await page.getByRole('button', { name: 'Add section' }).click();
    await expect(picker).toBeVisible();
    await expect(picker.getByRole('heading', { name: 'Intro' })).toBeVisible();
    await page.keyboard.type('quot');
    await expect(picker.locator('.lp-section-option')).toHaveCount(1);
    await page.keyboard.press('Enter');
    await expect(picker).toBeHidden();
    await expect(types(page)).toHaveClass(['hero', 'text', 'quotes']);
    await waitForSaved(page);

    // The cursor is in the new section: typing edits its first text.
    await expect(section(page, 2).locator('blockquote').first()).toBeFocused();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Five stars');
    await page.locator('.after').click();
    await waitForSaved(page);

    // The bar names the section; move the hero down, duplicate the text, delete the first one.
    await section(page, 0).hover();
    await expect(bar.locator('.lp-item-badge')).toHaveText('Hero');
    await bar.getByRole('button', { name: 'Move down' }).click();
    await expect(types(page)).toHaveClass(['text', 'hero', 'quotes']);

    await section(page, 0).hover();
    await bar.getByRole('button', { name: 'Duplicate section' }).click();
    await expect(types(page)).toHaveClass(['text', 'text', 'hero', 'quotes']);
    await waitForSaved(page);

    page.once('dialog', (dialog) => dialog.accept());
    await section(page, 0).hover();
    await bar.getByRole('button', { name: 'Delete section' }).click();
    await expect(types(page)).toHaveClass(['text', 'hero', 'quotes']);
    await waitForSaved(page);

    // Escape closes the picker without adding anything.
    await section(page, 1).hover();
    await bar.getByRole('button', { name: 'New section after this one' }).click();
    await expect(picker).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(picker).toBeHidden();
    await expect(types(page)).toHaveClass(['text', 'hero', 'quotes']);

    // From the bar, a section goes after the one it belongs to; the fourth fills the list (:max="4").
    await section(page, 1).hover();
    await bar.getByRole('button', { name: 'New section after this one' }).click();
    await picker.getByRole('button', { name: /^Text/ }).click();
    await expect(types(page)).toHaveClass(['text', 'hero', 'text', 'quotes']);
    await expect(page.getByRole('button', { name: 'This list is full: it takes at most 4 sections.' })).toBeDisabled();
    await waitForSaved(page);

    // A reload shows the draft as edited.
    await page.reload();
    await expect(types(page)).toHaveClass(['text', 'hero', 'text', 'quotes']);
    await expect(section(page, 3)).toContainText('Five stars');

    // Visitors see it after publishing.
    await editor(page).locator('.lp-btn-primary', { hasText: 'Publish' }).click();
    await expect(editor(page).locator('.lp-toast', { hasText: 'published' })).toBeVisible();

    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/builder');
    await expect(types(guest)).toHaveClass(['text', 'hero', 'text', 'quotes']);
    await expect(section(guest, 3)).toContainText('Five stars');
    await expect(guest.locator('.lp-sections-add')).toHaveCount(0);
    await guest.close();
});

test('the last section deleted leaves the empty state', async ({ page }) => {
    await login(page, '/builder');
    const bar = editor(page).locator('.lp-item-bar');

    for (let n = await types(page).count(); n > 0; n--) {
        page.once('dialog', (dialog) => dialog.accept());
        await section(page, 0).hover();
        await bar.getByRole('button', { name: 'Delete section' }).click();
        await expect(types(page)).toHaveCount(n - 1);
    }

    await waitForSaved(page);
    const empty = page.getByRole('button', { name: 'Add the first section' });
    await expect(empty).toBeEnabled();
    await empty.click();
    await editor(page).getByRole('dialog', { name: 'Add a section' }).getByRole('button', { name: /^Hero/ }).click();
    await expect(types(page)).toHaveClass(['hero']);
    await expect(page.getByRole('button', { name: 'Add section' })).toBeVisible();
});
