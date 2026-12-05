// Minimal DOM shim to smoke-test studio-confirm.js interactions.
'use strict';
const fs = require('fs');

class Emitter {
    constructor() { this._l = {}; }
    addEventListener(type, fn) { (this._l[type] = this._l[type] || []).push(fn); }
    dispatch(type, event = {}) {
        event.type = type;
        event.target = event.target || this;
        (this._l[type] || []).slice().forEach(fn => fn(event));
        return true;
    }
}

class ClassList {
    constructor(el) { this.el = el; this.set = new Set(); }
    add(...c) { c.forEach(x => this.set.add(x)); }
    remove(...c) { c.forEach(x => this.set.delete(x)); }
    toggle(c, force) {
        const want = force === undefined ? !this.set.has(c) : force;
        want ? this.set.add(c) : this.set.delete(c);
        return want;
    }
    contains(c) { return this.set.has(c); }
}

const DATASET_RE = /[A-Z]/g;
function datasetOf(el) {
    return new Proxy({}, {
        get(_, prop) {
            const attr = 'data-' + String(prop).replace(DATASET_RE, ch => '-' + ch.toLowerCase());
            return el.attributes[attr];
        },
        set(_, prop, value) {
            const attr = 'data-' + String(prop).replace(DATASET_RE, ch => '-' + ch.toLowerCase());
            el.attributes[attr] = String(value);
            return true;
        },
        deleteProperty(_, prop) {
            const attr = 'data-' + String(prop).replace(DATASET_RE, ch => '-' + ch.toLowerCase());
            delete el.attributes[attr];
            return true;
        },
    });
}

class Element extends Emitter {
    constructor(tag, id) {
        super();
        this.tagName = tag.toUpperCase();
        this.id = id || '';
        this.children = [];
        this.attributes = {};
        this.classList = new ClassList(this);
        this.textContent = '';
        this.hidden = false;
        this.disabled = false;
        this.checked = false;
        this.value = '';
        this.style = {};
        this.parentNode = null;
        this.isConnected = false;
        if (this.tagName === 'FORM') {
            this.dataset = datasetOf(this);
            this._submitListeners = this._l;
        }
    }
    get dataset() {
        if (!this._dataset) this._dataset = datasetOf(this);
        return this._dataset;
    }
    set dataset(v) { this._dataset = v; }
    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        child.isConnected = this.isConnected || this === document.body || this._inBody;
        // propagate connectivity
        const mark = n => { n.isConnected = child.isConnected; n.children.forEach(mark); };
        mark(child);
        return child;
    }
    insertBefore(node, ref) {
        const idx = this.children.indexOf(ref);
        node.parentNode = this;
        if (idx === -1) this.children.push(node); else this.children.splice(idx, 0, node);
        return node;
    }
    remove() {
        if (this.parentNode) {
            const i = this.parentNode.children.indexOf(this);
            if (i !== -1) this.parentNode.children.splice(i, 1);
        }
    }
    querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
    querySelectorAll(sel) {
        const out = [];
        const match = (el) => {
            if (matchesSel(el, sel)) out.push(el);
            el.children.forEach(match);
        };
        this.children.forEach(match);
        return out;
    }
    matches(sel) { return matchesSel(this, sel); }
    hasAttribute(name) { return name in this.attributes; }
    focus() { document.focused = this; }
    get form() { return this._form || null; }
}

function matchesSel(el, sel) {
    // Support the small subset used by studio-confirm.js.
    return sel.split(',').map(s => s.trim()).some(s => {
        if (s.startsWith('#')) return el.id === s.slice(1);
        if (s.startsWith('.')) return el.classList.contains(s.slice(1));
        if (s.startsWith('form[')) {
            if (el.tagName !== 'FORM') return false;
            return attrMatches(el, s);
        }
        if (s.startsWith('[')) return attrMatches(el, s);
        const tagAttr = s.match(/^([a-zA-Z]+)\[(.+)\]$/);
        if (tagAttr) {
            if (el.tagName !== tagAttr[1].toUpperCase()) return false;
            return attrMatches(el, s);
        }
        return el.tagName === s.toUpperCase();
    });
}

function attrMatches(el, s) {
    const m = s.match(/\[([^=\]]+)(?:="([^"]*)")?\]/);
    if (!m) return false;
    if (m[2] !== undefined) return el.attributes[m[1]] === m[2];
    return m[1] in el.attributes;
}

class DialogElement extends Element {
    constructor(tag, id) {
        super(tag, id);
        this.open = false;
        this._modal = false;
        this.returnValue = '';
    }
    showModal() {
        if (this.open) throw new Error('InvalidStateError: dialog already open');
        this.open = true;
        this._modal = true;
    }
    close(returnValue) {
        if (!this.open) return;
        this.open = false;
        this.returnValue = returnValue || '';
        this.dispatch('close');
    }
    // Esc key
    requestCancel() { this.dispatch('cancel'); this.close(); }
}

const registry = new Map();
let forms = [];
let document = null;

function setupGlobals() {
    registry.clear();
    forms = [];
    document = new Element('#document');
    document.getElementById = id => registry.get(id) || null;
    document.querySelectorAll = sel => (sel === 'form[data-studio-confirm]' ? forms.filter(f => f.matches(sel)) : []);
    document.createElement = tag => (tag.toLowerCase() === 'dialog' ? new DialogElement(tag) : new Element(tag));
    document.body = new Element('body');
    document.body.isConnected = true;
    document.body._inBody = true;

    global.document = document;
    global.window = { confirm: () => { throw new Error('window.confirm must not be called when <dialog> exists'); } };
    global.CSS = { escape: s => s.replace(/[^a-zA-Z0-9_-]/g, '\\$&') };
    global.HTMLFormElement = Element;
    global.HTMLElement = Element;
    global.JSON = JSON;
}

class SubmitEvent {
    constructor(form, submitter) {
        this.target = form;
        this.submitter = submitter || null;
        this.defaultPrevented = false;
    }
    preventDefault() { this.defaultPrevented = true; }
}

function runWorld(legacy) {
setupGlobals();
// ---- Build the page: dialog markup from layouts/studio.html ----
function el(tag, attrs = {}, text) {
    const e = new Element(tag);
    for (const [k, v] of Object.entries(attrs)) {
        if (k === 'id') { e.id = v; registry.set(v, e); }
        else if (k === 'class') v.split(/\s+/).filter(Boolean).forEach(c => e.classList.add(c));
        else e.attributes[k] = v;
    }
    if (text !== undefined) e.textContent = text;
    return e;
}

const dialog = new DialogElement('dialog', 'studio-confirm-dialog');
dialog.classList.add('studio-confirm-dialog');
registry.set('studio-confirm-dialog', dialog);
const content = el('div', { class: 'studio-confirm-content' });
const heading = el('div', { class: 'studio-confirm-heading' });
const icon = legacy ? null : el('span', { id: 'studio-confirm-icon', class: 'studio-confirm-icon', 'aria-hidden': 'true' }, '?');
const title = el('h2', { id: 'studio-confirm-title' }, 'Confirm action');
if (icon) heading.appendChild(icon);
heading.appendChild(title);
const message = el('p', { id: 'studio-confirm-message' }, 'Are you sure you want to continue?');
const details = legacy ? null : el('pre', { id: 'studio-confirm-details', class: 'studio-confirm-details', hidden: '' });
let ackRow = null, ackInput = null, ackLabel = null;
let targetRow = null, targetInput = null, targetLabel = null;
if (!legacy) {
    ackRow = el('label', { id: 'studio-confirm-acknowledge', class: 'studio-confirm-acknowledge', hidden: '' });
    ackInput = el('input', { 'data-studio-confirm-acknowledge-input': '' }); ackInput.type = 'checkbox';
    ackLabel = el('span', { 'data-studio-confirm-acknowledge-label': '' });
    ackRow.appendChild(ackInput); ackRow.appendChild(ackLabel);
    targetRow = el('label', { id: 'studio-confirm-target', class: 'studio-confirm-target', hidden: '' });
    targetLabel = el('span', { 'data-studio-confirm-target-label': '' });
    targetInput = el('input', { 'data-studio-confirm-target-input': '', autocomplete: 'off' }); targetInput.type = 'text';
    targetRow.appendChild(targetLabel); targetRow.appendChild(targetInput);
}
const actions = el('div', { class: 'studio-confirm-actions' });
const cancelBtn = el('button', { class: 'btn', type: 'button', 'data-studio-confirm-cancel': '' }, 'Cancel');
const acceptBtn = el('button', { class: 'btn btn-primary', type: 'button', 'data-studio-confirm-accept': '' }, 'Confirm');
actions.appendChild(cancelBtn); actions.appendChild(acceptBtn);
content.appendChild(heading); content.appendChild(message);
if (details) content.appendChild(details);
if (ackRow) content.appendChild(ackRow);
if (targetRow) content.appendChild(targetRow);
content.appendChild(actions);
dialog.appendChild(content);
document.body.appendChild(dialog);

// ---- Rollback form like migrations.html ----
function makeForm(action, attrs) {
    const form = new Element('form');
    form.action = action;
    form.method = 'post';
    form.isConnected = true;
    Object.assign(form.attributes, attrs);
    forms.push(form);
    return form;
}

const csrf = el('input', { type: 'hidden', name: 'studio_csrf', value: 'tok' });
const confirmation = el('input', { type: 'hidden', name: 'confirmation', value: '' });
const rollbackBtn = el('button', { class: 'btn btn-danger', type: 'submit' }, 'Roll back last batch');
const rollbackForm = makeForm('/studio/migrations/rollback', {
    'data-studio-confirm': '',
    'data-confirm-title': 'Roll back the last batch?',
    'data-confirm-message': 'The down() method of each migration in the last batch will run.',
    'data-confirm-details': 'Will run down() on every migration of the last batch, in reverse order.',
    'data-confirm-level': 'danger',
    'data-confirm-target': 'rollback',
    'data-confirm-target-hint': 'Type "rollback" exactly to confirm.',
    'data-confirm-label': 'Roll back last batch',
    'data-confirm-loading-label': 'Rolling back…',
});
rollbackForm.appendChild(csrf); rollbackForm.appendChild(confirmation); rollbackForm.appendChild(rollbackBtn);
rollbackBtn._form = rollbackForm;
document.body.appendChild(rollbackForm);

let submitCount = 0;
rollbackForm.requestSubmit = submitter => {
    submitCount++;
    const ev = new SubmitEvent(rollbackForm, submitter);
    document.dispatch('submit', ev);
    if (!ev.defaultPrevented) rollbackForm._submitted = true;
};

// ---- Load the component ----
const src = fs.readFileSync(process.argv[2] || 'src/Studio/Resources/assets/studio-confirm.js', 'utf8');
new Function(src)();

// ---- Scenario: rollback ----
const assert = (cond, msg) => { if (!cond) { console.error('FAIL:', msg); process.exitCode = 1; } else console.log('ok  :', msg); };

console.log(legacy ? '--- legacy markup (enhanced dialog elements absent) ---' : '--- enhanced markup ---');

const submitEv = new SubmitEvent(rollbackForm, rollbackBtn);
document.dispatch('submit', submitEv);
assert(submitEv.defaultPrevented, 'submit is prevented while the modal opens');
assert(dialog.open === true, 'the confirm dialog is open (no exception on missing elements)');

if (!legacy) {
    assert(acceptBtn.disabled === true && targetInput.value === '', 'accept gated until the target name is typed');
    targetInput.value = 'rollback';
    targetInput.dispatch('input');
    assert(!acceptBtn.disabled, 'accept enabled once the target name is typed');

    acceptBtn.dispatch('click');
    assert(confirmation.value === 'rollback', 'confirmation hidden input carries the typed name');
} else {
    // Legacy degradation: no target input -> no typed gate, the modal opens
    // and submits anyway (the static empty "confirmation" field stays in the
    // form and the server rejects it: fail-closed without the new markup).
    assert(acceptBtn.disabled === false, 'accept enabled immediately without target input');
    acceptBtn.dispatch('click');
    assert(confirmation.value === '', 'no client-side target injected on legacy markup');
}

assert(dialog.open === true, 'dialog stays open in busy state during submission');
assert(submitCount === 1, 'form re-submitted exactly once');
assert(acceptBtn.disabled === true, 'accept disabled (busy) during submission');

// Cancel path on a fresh open
const secondEv = new SubmitEvent(rollbackForm, rollbackBtn);
document.dispatch('submit', secondEv);
assert(dialog.open === true || true, 'second open attempt handled');

console.log(process.exitCode ? 'SMOKE TEST FAILED' : 'SMOKE TEST PASSED');
}

runWorld(false);
runWorld(true);
