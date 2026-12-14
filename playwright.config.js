import { defineConfig, devices } from '@playwright/test';

/*
 * End-to-end tests of the editor on the package's own test site
 * (tests/Fixtures/site). Each run starts from an empty storage folder.
 *
 *   npm run e2e                                    starts `php -S` on 127.0.0.1:8000
 *   LAPIS_E2E_URL=https://lapis-fixture.test npm run e2e   against a site you serve yourself
 *
 * 127.0.0.1 counts as a secure context, so Chromium sends the Sec-Fetch-*
 * headers Tempest's CSRF protection needs even over plain HTTP.
 */
const external = process.env.LAPIS_E2E_URL;

export default defineConfig({
    testDir: 'tests/e2e',
    globalSetup: './tests/e2e/global-setup.js',
    // Tests share one database: run them one after another.
    workers: 1,
    fullyParallel: false,
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI ? 'github' : 'list',
    use: {
        baseURL: external ?? 'http://127.0.0.1:8000',
        ignoreHTTPSErrors: true,
        trace: 'retain-on-failure',
    },
    webServer: external ? undefined : {
        command: 'php -S 127.0.0.1:8000 -t tests/Fixtures/site/public tests/Fixtures/site/public/index.php',
        env: { ...process.env, PHP_CLI_SERVER_WORKERS: '4' },
        url: 'http://127.0.0.1:8000/',
        reuseExistingServer: !process.env.CI,
    },
    projects: [
        { name: 'desktop', use: { ...devices['Desktop Chrome'] }, testIgnore: /mobile\.spec\.js/ },
        { name: 'mobile', use: { ...devices['Pixel 7'] }, testMatch: /mobile\.spec\.js/ },
    ],
});
