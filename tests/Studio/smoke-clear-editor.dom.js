// Minimal DOM shim to smoke-test the Delete (clear editor) button of
// queries.html: the real inline script is extracted from the template and
// executed against a tiny document, then the button is clicked and the
// textarea state is asserted.
//
// Run from the project root:
//   node zara-framework/tests/Studio/smoke-clear-editor.dom.js
'use strict';
const fs = require('fs');
const path = require('path');

const TEMPLATE = path.join(__dirname, '..', '..', 'src', 'Studio', 'Resources', 'views', 'studio', 'queries.html');

class Emitter {
    constructor() { this._l = {}; }
    addEventListener(type, fn) { (this._l[type] = this._l[type] || []).push(fn); }
    dispatch(type, event = {}) {
        event.type = type;
        event.target = event.target || this;
        (this._l[type] || []).slice().forEach(fn => fn(event));
        return true;
    }
    dispatchEvent(ev) { return this.dispatch(ev.type, ev); }
}

class Element extends Emitter {
    constructor(tag, id) {
        super();
        this.tagName = tag.toUpperCase();
        this.id = id || '';
        this.children = [];
        this.attributes = {};
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.selectionStart = 0;
        this.selectionEnd = 0;
        this.parentNode = null;
    }
    setSelectionRange(start, end) { this.selectionStart = start; this.selectionEnd = end; }
    focus() { document.focused = this; }
    appendChild(child) { child.parentNode = this; this.children.push(child); return child; }
    querySelector() { return null; }
    querySelectorAll() { return []; }
    closest() { return null; }
}

const registry = new Map();
let document = null;

function setupGlobals() {
    registry.clear();
    document = new Element('#document');
    document.getElementById = id => registry.get(id) || null;
    document.querySelectorAll = () => [];
    document.createElement = tag => new Element(tag);
    document.body = new Element('body');

    global.document = document;
    global.window = {};
    global.Event = class Event {
        constructor(type, opts) { this.type = type; this.bubbles = !!(opts && opts.bubbles); }
    };
}

function extractInlineScript(template) {
    const open = template.lastIndexOf('<script>');
    const close = template.lastIndexOf('</script>');
    if (open === -1 || close === -1 || close < open) throw new Error('inline <script> block not found in queries.html');
    return template.slice(open + '<script>'.length, close);
}

function buildPage() {
    const editor = new Element('textarea', 'studio-sql');
    editor.attributes.name = 'sql';
    registry.set('studio-sql', editor);

    const clearButton = new Element('button', 'clear-sql-editor');
    clearButton.attributes.type = 'button';
    registry.set('clear-sql-editor', clearButton);

    document.body.appendChild(editor);
    document.body.appendChild(clearButton);
    return { editor, clearButton };
}

const assert = (cond, msg) => {
    if (!cond) { console.error('FAIL:', msg); process.exitCode = 1; }
    else console.log('ok  :', msg);
};

// ---- Load the real inline script from the template ----
const template = fs.readFileSync(TEMPLATE, 'utf8');
const src = extractInlineScript(template);

assert(/id="clear-sql-editor"[^>]*type="button"|type="button"[^>]*id="clear-sql-editor"/.test(template),
    'the Delete button exists in the template with type="button" (cannot submit the form)');

// Scenario 1: the button clears the editor, fires input, and keeps focus.
setupGlobals();
const { editor, clearButton } = buildPage();
let inputEvents = 0;
editor.addEventListener('input', () => { inputEvents += 1; });

editor.value = 'DELETE FROM users; SELECT 1;';
editor.setSelectionRange(5, 20);
new Function(src)();

clearButton.dispatch('click');
assert(editor.value === '', 'clicking Delete empties the SQL editor');
assert(inputEvents === 1, 'an input event is dispatched so the highlight overlay and analyzer stay in sync');
assert(editor.selectionStart === 0 && editor.selectionEnd === 0, 'the caret is back at the start of the editor');
assert(document.focused === editor, 'the editor keeps focus after clearing');

// Scenario 2: clearing is safe when the editor is already empty and repeatable.
clearButton.dispatch('click');
assert(editor.value === '' && inputEvents === 2, 'a second click on Delete is harmless');

console.log(process.exitCode ? 'SMOKE CLEAR-EDITOR FAILED' : 'SMOKE CLEAR-EDITOR PASSED');
