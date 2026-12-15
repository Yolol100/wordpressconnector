/* Pure Node contract for the WordPress React tab adapter, no browser package needed. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');

const source = fs.readFileSync(path.join(__dirname, '..', 'plugin', 'wordpressconnector', 'assets', 'admin-ui.js'), 'utf8');
const names = ['chatgpt', 'management', 'advanced'];
const panels = Object.fromEntries(names.map((name) => [
    'wpconnector-' + name,
    {
        hidden: false,
        attrs: {},
        setAttribute(k, v) { this.attrs[k] = v; },
        focus() { focusLast = 'wpconnector-' + name; }
    }
]));
const mount = { id: 'wpconnector-admin-tabs' };
const listeners = {};
const doc = {
    getElementById(id) { return id === mount.id ? mount : panels[id] || null; },
    addEventListener(name, callback) { listeners['document:' + name] = callback; },
    removeEventListener(name) { delete listeners['document:' + name]; }
};
let active;
let tree;
let focusLast = '';
let nav;
let refIndex = 0;
const refs = [];
let textDirection = 'ltr';
const win = {
    document: doc,
    getComputedStyle(node) { assert.equal(node, mount); return { direction: textDirection }; },
    location: { hash: '#wpconnector-chatgpt' },
    history: {
        replaceState(_state, _title, newHash) { win.location.hash = newHash; },
        pushState(_state, _title, newHash) { win.location.hash = newHash; }
    },
    addEventListener(name, callback) { listeners[name] = callback; },
    removeEventListener(name) { delete listeners[name]; },
    WPConnectorAdminUI: {
        navLabel: 'Sections',
        tabs: names.map((name) => ({ name, title: name }))
    }
};
const Button = Symbol('WordPressButton');
const element = {
    createElement(type, props, ...children) {
        if (typeof type === 'function') { nav = type; return type(props); }
        return { type, props: props || {}, children };
    },
    useState(getInitial) {
        if (active === undefined) {
            active = getInitial();
        }
        return [active, (next) => {
            active = next;
            refIndex = 0;
            tree = nav();
            attachRefs(tree);
        }];
    },
    useRef(initial) {
        const index = refIndex++;
        if (!refs[index]) { refs[index] = { current: initial }; }
        return refs[index];
    },
    useEffect(callback) { callback(); },
    createRoot(node) {
        assert.equal(node, mount);
        return { render(output) { tree = output; attachRefs(tree); } };
    }
};
function attachRefs(output) {
    for (const node of output.children.flat(Infinity)) {
        node.props.ref({ focus() { focusLast = node.props.id; } });
    }
}
win.wp = { element, components: { Button } };
const context = { window: win, document: doc };
vm.runInNewContext(source, context, { filename: 'admin-ui.js' });

assert.ok(tree);
assert.equal(tree.props.role, 'tablist');
assert.equal(tree.children.flat(Infinity).length, 3);
assert.equal(panels['wpconnector-chatgpt'].hidden, false);
assert.equal(panels['wpconnector-management'].hidden, true);
assert.equal(panels['wpconnector-chatgpt'].attrs.role, 'tabpanel');

const advancedTab = tree.children.flat(Infinity).find((node) => node.props.id === 'wpconnector-tab-advanced');
advancedTab.props.onClick();
assert.equal(active, 'advanced');
assert.equal(win.location.hash, '#wpconnector-advanced');
assert.equal(panels['wpconnector-advanced'].hidden, false);
assert.equal(panels['wpconnector-chatgpt'].hidden, true);

let prevented = false;
const lastTab = tree.children.flat(Infinity).find((node) => node.props.id === 'wpconnector-tab-advanced');
lastTab.props.onKeyDown({ key: 'ArrowRight', preventDefault() { prevented = true; } });
assert.equal(prevented, true);
assert.equal(active, 'chatgpt');
assert.equal(focusLast, 'wpconnector-tab-chatgpt');
textDirection = 'rtl';
const firstTab = tree.children.flat(Infinity).find((node) => node.props.id === 'wpconnector-tab-chatgpt');
firstTab.props.onKeyDown({ key: 'ArrowRight', preventDefault() {} });
assert.equal(active, 'advanced');
assert.equal(focusLast, 'wpconnector-tab-advanced');
textDirection = 'ltr';

win.location.hash = '#wpconnector-github';
assert.equal(typeof listeners.hashchange, 'function');
listeners.hashchange();
assert.equal(active, 'advanced');
assert.equal(panels['wpconnector-advanced'].hidden, false);
assert.equal(panels['wpconnector-management'].hidden, true);

// Back/forward uses the same panel contract. An overview CTA focuses the
// newly visible panel instead of leaving keyboard focus on a hidden link.
win.location.hash = '#wpconnector-overview';
listeners.popstate();
assert.equal(active, 'chatgpt');
assert.equal(panels['wpconnector-chatgpt'].hidden, false);
let linkPrevented = false;
const link = {
    getAttribute() { return '#wpconnector-management'; },
    target: '',
    hasAttribute() { return false; }
};
listeners['document:click']({
    target: { closest() { return link; } },
    button: 0,
    preventDefault() { linkPrevented = true; }
});
assert.equal(linkPrevented, true);
assert.equal(active, 'management');
assert.equal(focusLast, 'wpconnector-management');
assert.equal(panels['wpconnector-management'].hidden, false);

// Without React the server-side fallback must remain fully readable.
const fallbackPanels = Object.fromEntries(names.map((name) => [
    'wpconnector-' + name, { hidden: false }
]));
vm.runInNewContext(source, {
    window: { WPConnectorAdminUI: win.WPConnectorAdminUI },
    document: { getElementById(id) { return id === mount.id ? mount : fallbackPanels[id]; } }
}, { filename: 'admin-ui-fallback.js' });
assert.ok(Object.values(fallbackPanels).every((panel) => !panel.hidden));

console.log('WordPress React admin navigation PASS: tab selection, keyboard, hash links, and no-JS fallback.');

// Catalog filtering is progressive enhancement over escaped server-side rows.
// Use an independent hook fixture for the actual filter component.
const catalogRows = [
    { dataset: { group: 'plugin', kind: 'read' }, textContent: 'plugin.list Installed plugins', hidden: false },
    { dataset: { group: 'plugin', kind: 'write' }, textContent: 'plugin.install Install plugin', hidden: false },
    { dataset: { group: 'post', kind: 'write' }, textContent: 'post.update Update post', hidden: false }
];
const filterMount = { id: 'wpconnector-catalog-controls' };
const catalogTable = { id: 'wpconnector-catalog', querySelectorAll() { return catalogRows; } };
const filterNodes = { [filterMount.id]: filterMount, [catalogTable.id]: catalogTable, [mount.id]: mount, ...panels };
const nativeSearch = Symbol('SearchControl');
const nativeSelect = Symbol('SelectControl');
let activeRoot = '';
let hookIndex = 0;
const rootState = {};
const rootComponents = {};
const rootTrees = {};
const filterElement = {
    createElement(type, props, ...children) {
        return { type, props: props || {}, children };
    },
    useState(initial) {
        const root = activeRoot, index = hookIndex++;
        const state = rootState[root] || (rootState[root] = []);
        if (!(index in state)) state[index] = typeof initial === 'function' ? initial() : initial;
        return [state[index], function(next) {
            state[index] = next;
            renderRoot(root);
        }];
    },
    useRef(initial) { return { current: initial }; },
    useEffect(cb) { cb(); },
    createRoot(node) {
        return { render(vnode) { rootComponents[node.id] = vnode; renderRoot(node.id); } };
    }
};
function renderRoot(root) {
    activeRoot = root;
    hookIndex = 0;
    const vnode = rootComponents[root];
    rootTrees[root] = vnode.type(vnode.props);
}
const filterWindow = {
    ...win,
    location: { hash: '#wpconnector-management' },
    WPConnectorAdminUI: { ...win.WPConnectorAdminUI, search: 'Search', all: 'All groups', kind: 'Type', allKinds: 'All actions', read: 'Read', write: 'Write', visible: 'Visible', clear: 'Clear filters', empty: 'No actions found' },
    wp: { element: filterElement, components: { Button, SearchControl: nativeSearch, SelectControl: nativeSelect } }
};
vm.runInNewContext(source, {
    window: filterWindow,
    document: { ...doc, getElementById(id) { return filterNodes[id] || null; } }
}, { filename: 'admin-ui-catalog.js' });
function controls() { return rootTrees[filterMount.id].children[0].children; }
assert.equal(catalogRows.filter(r => !r.hidden).length, 3);
controls().find(n => n.type === nativeSearch).props.onChange('plugin.install');
assert.deepEqual(catalogRows.map(r => r.hidden), [true, false, true]);
controls().find(n => n.type === nativeSearch).props.onChange('');
controls().filter(n => n.type === nativeSelect)[0].props.onChange('plugin');
assert.deepEqual(catalogRows.map(r => r.hidden), [false, false, true]);
controls().filter(n => n.type === nativeSelect)[1].props.onChange('read');
assert.deepEqual(catalogRows.map(r => r.hidden), [false, true, true]);
function summary() { return rootTrees[filterMount.id].children[1]; }
assert.equal(summary().children[0].props.role, 'status');
controls().find(n => n.type === nativeSearch).props.onChange('not-an-action');
assert.equal(catalogRows.filter(r => !r.hidden).length, 0);
assert.equal(summary().children[0].children[0], 'No actions found');
assert.equal(summary().children[1].type, Button);
summary().children[1].props.onClick();
assert.equal(catalogRows.filter(r => !r.hidden).length, 3);
assert.equal(summary().children[1], null);
console.log('WordPress React action catalog PASS: search, group, type, empty state, reset and accessible result count.');
