/**
 * Core editor state, i18n, DOM builder, API client, and HTML/URL sanitizers.
 */

export const state = JSON.parse(document.getElementById('lapis-state').textContent);
export const STORE_KEY = 'lapis.toolbar';

/** The audit log's change names (detail keys) that have a text. */
export const CHANGE_LABELS = {
    description: 'lapis.editor.description_lower',
    file: 'lapis.editor.file_lower',
    type: 'lapis.editor.type_lower',
    text: 'lapis.editor.text_lower',
    link: 'lapis.editor.link_lower',
};

const PATTERN = /\{\{((?:\{[^}]*\}|[^{}])*)\}\}/;
const fillPattern = (pattern, params) => pattern.replace(/\{\s*\$(\w+)[^}]*\}/g, (_, name) => {
    const value = params[name];
    return typeof value === 'number' ? new Intl.NumberFormat(state.locale).format(value) : String(value ?? '');
});

/** MessageFormat 2 as Lapis's messages use it: a simple pattern, or .match on one number. */
export function formatMessage(message, params) {
    if (!message.trimStart().startsWith('.')) return fillPattern(message, params);

    const selector = message.match(/\.match\s+\$(\w+)/);
    if (!selector) return fillPattern(message.match(PATTERN)?.[1] ?? message, params);

    const value = params[selector[1]];
    const category = new Intl.PluralRules(state.locale).select(Number(value));
    const variants = [...message.slice(selector.index + selector[0].length).matchAll(new RegExp(`(\\S+)\\s*${PATTERN.source}`, 'g'))];
    const chosen = variants.find(([, k]) => k === String(value)) ?? variants.find(([, k]) => k === category) ?? variants.find(([, k]) => k === '*');

    return chosen ? fillPattern(chosen[2], params) : message;
}

/**
 * Translates a message key using state.strings (MessageFormat 2).
 */
export const t = (key, params = {}) => {
    const message = state.strings?.[key];

    return typeof message === 'string' ? formatMessage(message, params) : key;
};

export const h = (tag, attrs = {}, ...children) => {
    const el = document.createElement(tag);

    for (const [key, value] of Object.entries(attrs)) {
        if (value === null || value === undefined || value === false) continue;
        if (key.startsWith('on')) el.addEventListener(key.slice(2).toLowerCase(), value);
        else if (key === 'class') el.className = value;
        else if (key === 'html') el.innerHTML = value;
        else if (key in el && typeof value !== 'string') el[key] = value;
        else el.setAttribute(key, value === true ? '' : value);
    }

    for (const child of children.flat(Infinity)) {
        if (child === null || child === undefined || child === false) continue;
        el.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }

    return el;
};

export const icon = (name) => {
    const paths = {
        pen: 'M12 20h9M16.5 3.5a2.1 2.1 0 1 1 3 3L7 19l-4 1 1-4Z',
        page: 'M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9Zm0 0v6h6',
        pages: 'M4 6h16M4 12h16M4 18h10',
        cog: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm7.4-3a7.4 7.4 0 0 0-.1-1.2l2-1.6-2-3.4-2.4 1a7.4 7.4 0 0 0-2-1.2L14.5 3h-4l-.4 2.6a7 7.4 0 0 0-2 1.2l-2.4-1-2 3.4 2 1.6a7.4 7.4 0 0 0 0 2.4l-2 1.6 2 3.4 2.4-1a7.4 7.4 0 0 0 2 1.2l.4 2.6h4l.4-2.6a7.4 7.4 0 0 0 2-1.2l2.4 1 2-3.4-2-1.6c.1-.4.1-.8.1-1.2Z',
        down: 'm6 9 6 6 6-6',
        x: 'M18 6 6 18M6 6l12 12',
        up: 'm18 15-6-6-6 6',
        plus: 'M12 5v14M5 12h14',
        logout: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9',
        trash: 'M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6',
        undo: 'M3 7v6h6M3 13a9 9 0 1 0 3-7.7L3 8',
        redo: 'M21 7v6h-6M21 13a9 9 0 1 1-3-7.7L21 8',
        image: 'M4 5h16v14H4zM4 15l4-4 5 5 3-3 4 4M15 9h.01',
        dots: 'M5 12h.01M12 12h.01M19 12h.01',
        check: 'M20 6 9 17l-5-5',
        expand: 'M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7',
        shrink: 'M4 14h6v6M20 10h-6V4M14 10l7-7M3 21l7-7',
        info: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20ZM12 16v-4M12 8h.01',
        external: 'M14 3h7v7M10 14 21 3M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5',
        back: 'm15 18-6-6 6-6',
        devices: 'M18 8V6a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2v7a2 2 0 0 0 2 2h8M10 15v4M7 19h5M18 12h2a2 2 0 0 1 2 2v6a2 2 0 0 1-2 2h-2a2 2 0 0 1-2-2v-6a2 2 0 0 1 2-2Z',
        mobile: 'M8 2h8a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Zm4 16h.01',
        tablet: 'M6 2h12a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2Zm6 16h.01',
        desktop: 'M4 3h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Zm4 18h8m-4-4v4',
        rotate: 'M21 12a9 9 0 1 1-9-9c2.52 0 4.93 1 6.74 2.74L21 8M21 3v5h-5',
    };

    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
    path.setAttribute('d', paths[name] ?? '');
    svg.append(path);

    return svg;
};

export const slugify = (text) => text
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .toLowerCase().replace(/[^a-z0-9/]+/g, '-').replace(/-{2,}/g, '-').replace(/(^-|-$)/g, '');

export const debounce = (fn, ms) => {
    let timer;
    const wrapped = (...args) => { clearTimeout(timer); timer = setTimeout(() => fn(...args), ms); };
    wrapped.flush = (...args) => { clearTimeout(timer); return fn(...args); };
    wrapped.cancel = () => clearTimeout(timer);
    return wrapped;
};

export const store = {
    get() { try { return JSON.parse(localStorage.getItem(STORE_KEY)) ?? {}; } catch { return {}; } },
    set(patch) { try { localStorage.setItem(STORE_KEY, JSON.stringify({ ...store.get(), ...patch })); } catch { /* private mode */ } },
};

/** kind: 'offline' (no network), 'auth' (signed out), 'token' (stale token), 'server' */
export class ApiError extends Error {
    constructor(message, kind, status = 0) {
        super(message);
        this.kind = kind;
        this.status = status;
    }

    get recoverable() { return this.kind !== 'server' || this.status >= 500; }
}

export async function api(path, body = undefined, { method = body === undefined ? 'GET' : 'POST', form = false } = {}) {
    const headers = { 'X-Lapis-Token': state.token, Accept: 'application/json' };
    let payload;
    let response;

    if (body !== undefined) {
        if (form) payload = body;
        else { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
    }

    try {
        response = await fetch(state.prefix + '/api/' + path, { method, headers, body: payload, credentials: 'same-origin' });
    } catch {
        throw new ApiError(t('lapis.editor.no_connection_server'), 'offline');
    }

    const data = await response.json().catch(() => ({ ok: false, error: t('lapis.editor.server_returned_error_status', { status: response.status }) }));

    if (!response.ok || data.ok === false) {
        const kind = response.status === 401 ? 'auth' : response.status === 403 ? 'token' : 'server';
        const message = kind === 'auth' ? t('lapis.editor.session_has_expired') : (data.error ?? t('lapis.editor.server_returned_error_status', { status: response.status }));
        const error = new ApiError(message, kind, response.status);
        error.data = data; // e.g. errors per field of a 422
        throw error;
    }

    return data;
}

let pagesCache = null;
let pagesCachedAt = 0;
let pagesPromise = null;
const PAGES_CACHE_TTL = 30_000;

/** Cached list of site pages for link pickers (refreshes every 30 s). */
export function fetchPages(force = false) {
    if (!force && pagesCache && Date.now() - pagesCachedAt < PAGES_CACHE_TTL) {
        return Promise.resolve(pagesCache);
    }

    if (!force && pagesPromise) return pagesPromise;

    pagesPromise = api('pages')
        .then((data) => {
            pagesCache = Array.isArray(data.items) ? data.items : [];
            pagesCachedAt = Date.now();
            return pagesCache;
        })
        .finally(() => { pagesPromise = null; });

    return pagesPromise;
}

export const snapshot = (value) => (value === undefined || value === null ? null : Object.freeze(structuredClone(value)));

let fieldSeq = 0;

export function field(label, control, help = null) {
    const id = 'lp-f-' + ++fieldSeq;
    const labelable = control?.matches?.('input, select, textarea')
        ? control
        : (control?.classList?.contains('lp-input-prefix') ? control.querySelector('input') : null);
    const helpId = help ? `${id}-help` : null;
    const helpEl = help ? h('p', { class: 'lp-help', id: helpId }, help) : null;

    if (labelable) {
        if (!labelable.id) labelable.id = id;
        if (helpId) labelable.setAttribute('aria-describedby', [labelable.getAttribute('aria-describedby'), helpId].filter(Boolean).join(' '));
        return h('div', { class: 'lp-field' },
            h('label', { class: 'lp-label', for: labelable.id }, label),
            control,
            helpEl,
        );
    }

    if (control && typeof control.setAttribute === 'function') {
        if (!control.hasAttribute('aria-labelledby') && !control.hasAttribute('aria-label')) {
            control.setAttribute('aria-labelledby', id);
        }
        if (helpId) control.setAttribute('aria-describedby', [control.getAttribute('aria-describedby'), helpId].filter(Boolean).join(' '));
    }

    return h('div', { class: 'lp-field' },
        h('span', { class: 'lp-label', id }, label),
        control,
        helpEl,
    );
}

export const typeOptions = (selected) => Object.entries(state.pageTypes).map(([value, label]) => h('option', { value, selected: value === selected }, label));

/** "Home · /" for panel headers: a lone path reads like a typo. */
export function pageLabel() {
    return `${state.page.title || t('lapis.editor.untitled_page')} · ${state.page.url}`;
}

export function isStaticPage() {
    return !state.dynamic && !state.notFound;
}

export const isMultilingual = () => Object.keys(state.locales ?? {}).length > 1;

export const localePrefix = (locale = state.locale) => {
    const loc = locale || state.locale;
    return isMultilingual() && (loc !== state.defaultLocale || state.prefixDefaultLocale) ? `/${loc}/` : '/';
};

export function isSafeHref(url) {
    const trimmed = String(url ?? '').trim();
    if (/[\x00-\x1f\x7f]/.test(trimmed)) return false;
    if (trimmed.startsWith('//') || trimmed.startsWith('/\\') || trimmed.startsWith('\\')) return false;
    if (trimmed === '' || /^[/#?.]/.test(trimmed)) return true;
    const compact = trimmed.replace(/[\x00-\x20]+/g, '');
    const scheme = compact.match(/^([a-z][a-z0-9+.-]*):/i);
    return !scheme ? !compact.split('/')[0].includes(':') : ['http', 'https', 'mailto', 'tel'].includes(scheme[1].toLowerCase());
}

export function cleanPastedHtml(html) {
    const allowed = new Set(['P', 'BR', 'STRONG', 'B', 'EM', 'I', 'U', 'A', 'H2', 'H3', 'H4', 'UL', 'OL', 'LI', 'BLOCKQUOTE']);
    const doc = new DOMParser().parseFromString(html, 'text/html');

    const walk = (node) => {
        for (const child of [...node.childNodes]) {
            if (child.nodeType === Node.COMMENT_NODE) { child.remove(); continue; }
            if (child.nodeType !== Node.ELEMENT_NODE) continue;

            const tag = child.tagName.toUpperCase();
            if (['SCRIPT', 'STYLE', 'META', 'LINK', 'TITLE', 'SVG', 'MATH', 'IFRAME', 'OBJECT', 'EMBED', 'TEMPLATE'].includes(tag)) {
                child.remove();
                continue;
            }

            walk(child);

            if (!allowed.has(tag)) {
                child.replaceWith(...child.childNodes);
                continue;
            }

            for (const attr of [...child.attributes]) {
                const name = attr.name.toLowerCase();
                if (tag === 'A' && name === 'href' && isSafeHref(attr.value)) continue;
                if (tag === 'A' && name === 'target' && attr.value === '_blank') continue;
                child.removeAttribute(attr.name);
            }
            if (tag === 'A' && child.getAttribute('target') === '_blank') {
                child.setAttribute('rel', 'noopener noreferrer');
            }
        }
    };

    walk(doc.body);

    return doc.body.innerHTML;
}

/**
 * Plain text of an HTML string. DOMParser documents run no scripts and load no
 * images; innerHTML on a detached element would (<img onerror>).
 */
export function htmlToText(html) {
    return new DOMParser().parseFromString(String(html ?? ''), 'text/html').body.textContent ?? '';
}
