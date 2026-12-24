import { expect, test } from '@playwright/test';
import { editor, login, openPanel, toolbar } from './support.js';

test('a visitor sends the form and the editor reads it', async ({ page, browser }) => {
    const guest = await browser.newPage({ ignoreHTTPSErrors: true });
    await guest.goto('/form-page');

    // Errors first: the browser's own checks are skipped to see the server's.
    await guest.locator('form.contact').evaluate((form) => { form.noValidate = true; });
    await guest.waitForTimeout(3200); // the time trap: people need a few seconds
    await guest.getByRole('button', { name: 'Send' }).click();
    await expect(guest.locator('.form-error').first()).toHaveText('Please check the fields marked in red.');
    await expect(guest.locator('#form-contact-name')).toHaveAttribute('aria-invalid', 'true');

    await guest.getByLabel('Name').fill('Mary Example');
    await guest.getByLabel('E-mail address').fill('maria@example.com');
    await guest.getByLabel('Topic').selectOption('question');
    await guest.getByLabel('Message').fill('Is Saturday possible too?');
    await guest.getByLabel('I accept the privacy policy').check();
    await guest.waitForTimeout(3200);
    await guest.getByRole('button', { name: 'Send' }).click();

    await expect(guest.locator('.done')).toContainText('Thank you!');
    await guest.close();

    // The editor: a badge, the submission, read state.
    await login(page, '/form-page');
    await expect(toolbar(page).locator('.lp-more .lp-count')).toHaveText('1');
    await openPanel(page, 'submissions');

    const item = editor(page).locator('.lp-submission').first();
    await expect(item).toHaveClass(/lp-unread/);
    await item.locator('summary').click();
    await expect(item).toContainText('Is Saturday possible too?');
    await expect(item).not.toHaveClass(/lp-unread/);
    await expect(editor(page).locator('.lp-panel a', { hasText: 'Download CSV' })).toHaveAttribute('href', /forms\/export\?form=contact/);
});

test('a form with the fields and the button of the site shows its errors and keeps what was typed', async ({ page }) => {
    await page.goto('/own-form-page');
    const form = page.locator('form.own');
    await form.evaluate((element) => { element.noValidate = true; });
    await page.waitForTimeout(3200); // the time trap
    await form.locator('[name=name]').fill('Mary Example');
    await form.getByRole('button', { name: 'Send it' }).click();

    await expect(form.locator('[name=email]')).toHaveAttribute('aria-invalid', 'true');
    await expect(form.locator('[name=name]')).toHaveValue('Mary Example');
});

test('form labels are edited in place without jumping into the field', async ({ page }) => {
    await login(page, '/form-page');

    const label = page.locator('[data-lapis-block="form.contact.name.label"]');
    await label.click();
    await expect(label).toBeFocused();
    await page.keyboard.press('ControlOrMeta+A');
    await page.keyboard.type('Teljes neved');
    await page.locator('h1').click();
    await expect(editor(page).locator('.lp-status')).toHaveText('Draft saved', { timeout: 10_000 });
    await expect(label).toHaveText('Teljes neved');
});
