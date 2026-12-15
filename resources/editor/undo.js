/**
 * Page-wide undo and redo of the saved drafts: every block and list (repeat, sections)
 * save made in this tab is a step. Typing is one step per autosave (saveBlock debounces).
 *
 * Ctrl+Z / Cmd+Z, Ctrl+Shift+Z / Cmd+Shift+Z and Ctrl+Y. Inside a text block the browser's
 * own undo goes first: while the text differs from what it was when the block got focus
 * (redo: once something was typed in it), the keys are the browser's. After that, and with
 * the focus anywhere else on the page or the toolbar, they step through the page's changes.
 * Never in an input, textarea or select, an open panel or a dialog.
 */

import { applyValue, blockPayload, flushAll, saveBlock } from './blocks.js';
import { state, t } from './core.js';
import { isPreviewOpen } from './preview.js';
import { restoreList } from './repeat.js';
import { els, shadow, toast } from './shell.js';

const LIMIT = 50;
const past = [];
const future = [];
let busy = false;

const isList = (target) => target.dataset.lapisBlock === undefined;

export function syncUndo() {
    if (els.undo) els.undo.disabled = busy || past.length === 0;
    if (els.redo) els.redo.disabled = busy || future.length === 0;
}

/** A save went through: `before` and `after` are the serialized values of a block or a list element. */
export function remember(target, before, after) {
    const top = past.at(-1);

    // Back to the value before the last step of the same block (the browser's undo): the step cancels out.
    if (top?.target === target && top.before === after) past.pop();
    else {
        const name = target.dataset.lapisBlock ?? target.dataset.lapisRepeat ?? target.dataset.lapisSections;
        const type = target.dataset.lapisType ?? (target.dataset.lapisSections === undefined ? 'repeat' : 'sections');
        past.push({ target, name, type, before, after, label: name.replace(/\.[a-z0-9_]+\./g, ' › ') });
        if (past.length > LIMIT) past.shift();
    }

    future.length = 0;
    syncUndo();
}

/** After publishing: what went live is no draft to step back through. Without scopes, everything. */
export function forget(scopes = null) {
    for (const stack of [past, future]) {
        const kept = stack.filter((entry) => scopes && !scopes.includes(entry.target.dataset.lapisScope));
        stack.splice(0, stack.length, ...kept);
    }
    syncUndo();
}

async function step(from, to, undoing) {
    if (busy || from.length === 0) return;
    busy = true;
    syncUndo();

    try {
        await flushAll(); // an edit still waiting for autosave is the newest step

        let entry;
        // A block of an item removed since (its list's step is gone too) is skipped.
        do entry = from.pop(); while (entry && !entry.target.isConnected);
        if (!entry) return;

        to.push(entry);
        const value = JSON.parse(undoing ? entry.before : entry.after);

        if (isList(entry.target)) await restoreList(entry.target, value);
        else {
            applyValue(entry.target, value);
            // The browser's undo of a focused block starts again from here.
            entry.target._lapisFocused = blockPayload(entry.target);
            entry.target._lapisTyped = false;
            await saveBlock(entry.target, { record: false });
        }

        toast(t(undoing ? 'lapis.editor.undid_change_to' : 'lapis.editor.redid_change_to', { name: entry.label }));
    } finally {
        busy = false;
        syncUndo();
    }
}

export const undo = () => step(past, future, true);
export const redo = () => step(future, past, false);

document.addEventListener('focusin', (e) => {
    const el = e.target;
    if (!el.isContentEditable || el.dataset?.lapisBlock === undefined) return;
    el._lapisFocused = blockPayload(el);
    el._lapisTyped = false;
});
document.addEventListener('input', (e) => { e.target._lapisTyped = true; }, true);

document.addEventListener('keydown', (e) => {
    if (!state.editMode || !(e.ctrlKey || e.metaKey) || e.altKey) return;
    const key = e.key.toLowerCase();
    const redoing = (key === 'z' && e.shiftKey) || (key === 'y' && !e.shiftKey);
    if (key !== 'z' && !redoing) return;
    if ((redoing ? future : past).length === 0 || isPreviewOpen()) return;

    const path = e.composedPath();
    if (path.some((el) => el.matches?.('input, textarea, select')) || (els.panel && path.includes(els.panel))) return;
    if (shadow.querySelector('[aria-modal="true"], .lp-popover')) return;

    if (e.target.isContentEditable) {
        const block = e.target.closest('[data-lapis-block]');
        if (!block || (redoing ? block._lapisTyped : blockPayload(block) !== block._lapisFocused)) return;
    }

    e.preventDefault();
    redoing ? redo() : undo();
});
