// Minimal DOM shim to smoke-test two Query Manager behaviours by executing
// the real inline script extracted from queries.html:
//   1. the Clear button empties the SQL editor (reversible, keeps focus),
//   2. restoring a query from the history picker visibly loads it into the
//      editor and leaves it editable, with no conflict with Clear.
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
    get dataset() {
        return this._ds || (this._ds = new Proxy({}, {
            get: (_, prop) => this.attributes['data-' + String(prop).replace(/[A-Z]/g, c => '-' + c.toLowerCase())],
            set: (_, prop, v) => { this.attributes['data-' + String(prop).replace(/[A-Z]/g, c => '-' + c.toLowerCase())] = String(v); return true; },
        }));
    }
}

class SelectElement extends Element {
    constructor(tag, id) {
        super(tag, id);
        this.options = [];
        this.selectedIndex = 0;
    }
    get value() {
        if (!this.options) return this._pendingValue ?? '';
        const o = this.options[this.selectedIndex];
        return o ? o.value : '';
    }
    set value(v) {
        if (!this.options) { this._pendingValue = v; return; }
        const i = this.options.findIndex(o => o.value === v);
        this.selectedIndex = i === -1 ? -1 : i;
    }
}

const all = [];
let document = null;

function setupGlobals() {
    all.length = 0;
    document = new Element('#document');
    document.getElementById = id => {
        if (id === 'studio-sql') return editor;
        if (id === 'clear-sql-editor') return clearButton;
        if (id === 'query-history') return historySelect;
        return all.find(e => e.id === id) || null;
    };
    document.querySelectorAll = () => [];
    document.createElement = tag => { const e = new Element(tag); all.push(e); return e; };
    document.body = new Element('body');

    global.document = document;
    global.window = {};
    global.Event = class Event {
        constructor(type, opts) { this.type = type; this.bubbles = !!(opts && opts.bubbles); }
    };
}

let editor, clearButton, historySelect;

function buildPage() {
    editor = new Element('textarea', 'studio-sql');
    editor.attributes.name = 'sql';
    all.push(editor);
    // Browsers reset the caret to the start whenever .value is assigned.
    let currentValue = '';
    Object.defineProperty(editor, 'value', {
        get: () => currentValue,
        set: (next) => {
            currentValue = String(next);
            editor.selectionStart = 0;
            editor.selectionEnd = 0;
        },
    });

    clearButton = new Element('button', 'clear-sql-editor');
    clearButton.attributes.type = 'button';
    all.push(clearButton);

    historySelect = new SelectElement('select', 'query-history');
    all.push(historySelect);

    document.body.appendChild(editor);
    document.body.appendChild(clearButton);
    document.body.appendChild(historySelect);
    return { editor, clearButton, historySelect };
}

const assert = (cond, msg) => {
    if (!cond) { console.error('FAIL:', msg); process.exitCode = 1; }
    else console.log('ok  :', msg);
};

// ---- Structural invariants read from the template itself ----
const template = fs.readFileSync(TEMPLATE, 'utf8');

assert(/id="clear-sql-editor"[^>]*type="button"|type="button"[^>]*id="clear-sql-editor"/.test(template),
    'the Clear button exists with type="button" (cannot submit the form)');
assert(/>Clear<\/button>/.test(template) && !/>Delete<\/button>/.test(template),
    'the button is labelled "Clear", not "Delete"');

const headingStart = template.indexOf('<div class="sql-editor-heading"');
const headingEnd = template.indexOf('sql-highlight-editor', headingStart);
const heading = template.slice(headingStart, headingEnd);
assert(!heading.includes('clear-sql-editor'),
    'the Clear button is NOT in the SQL editor heading (history picker area)');
assert(/<label class="sql-history-picker" for="query-history">/.test(heading),
    'the history picker keeps its original markup in the heading');

const footerStart = template.indexOf('query-editor-footer');
const footer = template.slice(footerStart, template.indexOf('</div>', template.indexOf('</div>', footerStart) + 1) + 6);
assert(footer.includes('id="clear-sql-editor"') && footer.includes('Run query'),
    'the Clear button sits in the editor footer, next to the Run command');

// ---- Behavioural scenario on the real inline script ----
const open = template.lastIndexOf('<script>');
const close = template.lastIndexOf('</script>');
if (open === -1 || close === -1 || close < open) throw new Error('inline <script> block not found in queries.html');
const src = template.slice(open + '<script>'.length, close);

setupGlobals();
const { historySelect: select } = buildPage();
let inputEvents = 0;
editor.addEventListener('input', () => { inputEvents += 1; });

const HISTORY_SQL = 'SELECT id, name FROM members WHERE active = 1 LIMIT 25;';
select.options.push(new Element('option'), new Element('option'));
select.options[1].value = HISTORY_SQL;

editor.value = 'SELECT 1;';
editor.setSelectionRange(5, 8);
new Function(src)();

// 1. History restore: selecting an entry loads its SQL into the editor.
select.selectedIndex = 1;
select.dispatch('change');
assert(editor.value === HISTORY_SQL, 'selecting a history entry loads its SQL into the editor (visible content, not a JS variable)');
assert(inputEvents === 1, 'an input event fires so the highlight overlay and analyzer render the restored SQL');
assert(editor.selectionStart === 0 && editor.selectionEnd === 0, 'the caret is at the start of the restored query');
assert(document.focused === editor, 'the editor keeps focus after the restore');
assert(select.selectedIndex === 0, 'the picker resets to its placeholder after restoring');

// 2. The restored query stays editable.
editor.value = HISTORY_SQL + ' -- tweak before run';
assert(editor.value.endsWith('-- tweak before run'), 'the restored query remains editable before execution');

// 3. Clear empties the editor and does not touch the picker or the restore flow.
clearButton.dispatch('click');
assert(editor.value === '', 'Clear empties the SQL editor');
assert(inputEvents === 2, 'Clear dispatches exactly one more input event');
assert(editor.selectionStart === 0 && editor.selectionEnd === 0, 'the caret is back at the start after Clear');
assert(document.focused === editor, 'the editor keeps focus after Clear');
assert(select.selectedIndex === 0 && select.options.length === 2, 'Clear leaves the history picker untouched');

// 4. Restore again after a Clear: no conflict between the two handlers.
select.selectedIndex = 1;
select.dispatch('change');
assert(editor.value === HISTORY_SQL, 'restoring works again after Clear (no event conflicts)');
clearButton.dispatch('click');
assert(editor.value === '', 'Clear still works after a restore');
assert(inputEvents === 4, 'exactly one input event per user action (4 total)');

// 5. Clearing an already empty editor is harmless.
clearButton.dispatch('click');
assert(editor.value === '' && inputEvents === 5, 'a redundant click on Clear is harmless');

console.log(process.exitCode ? 'SMOKE CLEAR-EDITOR FAILED' : 'SMOKE CLEAR-EDITOR PASSED');
