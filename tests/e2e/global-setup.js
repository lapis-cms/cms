import { rmSync } from 'node:fs';
import { EDITOR, SITE, lapis } from './support.js';

/** Fresh test site: empty database, no uploads, no caches, one editor. */
export default function globalSetup() {
    for (const dir of ['content', 'uploads', 'maintenance.json']) {
        rmSync(`${SITE}/storage/${dir}`, { recursive: true, force: true });
    }

    // Page, route and view caches: new fixture files must be picked up.
    lapis('cache:clear');

    lapis('user:create', `--email=${EDITOR.email}`, '--name=E2E', `--password=${EDITOR.password}`);
}
