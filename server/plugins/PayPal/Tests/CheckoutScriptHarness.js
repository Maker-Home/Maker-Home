// Runs the PayPal plugin's checkout script (../checkout.js) under Node, in a small stand-in of a browser's
// page and of PayPal's script, and prints what it did in each case as one JSON object, for
// PayPalCheckoutScriptTest to read. The page stand-in keeps elements, their attributes and their style
// objects, a document head, adopted stylesheets, and change watchers that are told of each change the
// case makes, after it, as a browser tells them. A style element stands for one the page's policy blocked
// unless the case gives it a sheet. Nothing leaves the process.
'use strict';

const fs = require('fs');
const vm = require('vm');

/** A stylesheet's rules read from a text: style rules, and media rules holding style rules. */
function rulesOf(text) {
    const rules = [];
    let rest = text.trim();
    while (rest !== '') {
        const open = rest.indexOf('{');
        if (open === -1) {
            break;
        }
        const head = rest.slice(0, open).trim();
        if (head.startsWith('@media')) {
            let depth = 0;
            let end = open;
            for (; end < rest.length; end++) {
                depth += rest[end] === '{' ? 1 : rest[end] === '}' ? -1 : 0;
                if (depth === 0) {
                    break;
                }
            }
            rules.push({ type: 4, cssRules: rulesOf(rest.slice(open + 1, end)) });
            rest = rest.slice(end + 1).trim();
        } else if (head.startsWith('@')) {
            const close = rest.indexOf('}');
            rules.push({ type: 7, cssRules: [] });
            rest = rest.slice(close + 1).trim();
        } else {
            const close = rest.indexOf('}');
            rules.push({ type: 1, selectorText: head, cssRules: [], text: rest.slice(open + 1, close).trim() });
            rest = rest.slice(close + 1).trim();
        }
    }

    return rules;
}

/** A fresh page, with its own watchers and stylesheets, and the computed style a case gives its elements. */
function page(constructed, computed) {
    const watchers = [];
    const records = [];
    const all = [];

    /** Tell each watcher of the changes made since, as a browser does once a task ends. */
    function flush() {
        while (records.length > 0) {
            const changes = records.splice(0, records.length);
            watchers.forEach((watcher) => {
                const seen = changes.filter((change) => watcher.targets.some((target) => target.root === change.target || (target.options.subtree && target.root.contains(change.target))));
                if (seen.length > 0) {
                    watcher.callback(seen);
                }
            });
        }
    }

    function element(tagName) {
        const node = {
            nodeType: 1, tagName: tagName.toUpperCase(), children: [], parentNode: null, attributes: {}, hidden: false,
            className: '', id: '', sheet: null, ownText: '',
            get textContent() { return this.ownText; },
            set textContent(value) {
                if (this.tagName === 'STYLE') {
                    this.ownText = value;
                    records.push({ type: 'characterData', target: this, addedNodes: [], removedNodes: [] });
                } else {
                    this.ownText = value;
                    const removed = this.children.splice(0, this.children.length);
                    removed.forEach((child) => { child.parentNode = null; });
                    records.push({ type: 'childList', target: this, addedNodes: [], removedNodes: removed });
                }
            },
            get isConnected() { let at = this; while (at.parentNode) { at = at.parentNode; } return at === documentElement; },
            appendChild(child) {
                child.parentNode = this;
                this.children.push(child);
                records.push({ type: 'childList', target: this, addedNodes: [child], removedNodes: [] });
                return child;
            },
            removeChild(child) {
                this.children = this.children.filter((one) => one !== child);
                child.parentNode = null;
                records.push({ type: 'childList', target: this, addedNodes: [], removedNodes: [child] });
                return child;
            },
            setAttribute(name, value) {
                this.attributes[name] = String(value);
                if (name === 'id') {
                    this.id = String(value);
                }
                records.push({ type: 'attributes', target: this, attributeName: name, addedNodes: [], removedNodes: [] });
            },
            getAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name) ? this.attributes[name] : null; },
            hasAttribute(name) { return Object.prototype.hasOwnProperty.call(this.attributes, name); },
            contains(other) { for (let at = other; at; at = at.parentNode) { if (at === this) { return true; } } return false; },
            closest() { return null; },
            querySelectorAll(selector) {
                const found = [];
                const walk = (at) => at.children.forEach((child) => {
                    if ((selector === '[style]' && child.hasAttribute('style')) || (selector === 'style' && child.tagName === 'STYLE')) {
                        found.push(child);
                    }
                    walk(child);
                });
                walk(this);
                return found;
            },
        };
        const declared = {};
        node.style = {
            declared,
            get cssText() { return Object.keys(declared).map((name) => name + ': ' + declared[name] + ';').join(' '); },
            set cssText(value) {
                Object.keys(declared).forEach((name) => delete declared[name]);
                String(value).split(';').forEach((one) => {
                    const colon = one.indexOf(':');
                    if (colon > 0) {
                        declared[one.slice(0, colon).trim()] = one.slice(colon + 1).trim();
                    }
                });
                node.attributes.style = this.cssText;
                records.push({ type: 'attributes', target: node, attributeName: 'style', addedNodes: [], removedNodes: [] });
            },
            setProperty(name, value, priority) { declared[name] = value + (priority ? ' !' + priority : ''); },
        };
        all.push(node);
        return node;
    }

    const documentElement = element('html');
    const head = documentElement.appendChild(element('head'));
    const body = documentElement.appendChild(element('body'));
    records.splice(0, records.length);
    const document = {
        head,
        body,
        adoptedStyleSheets: [],
        createElement: element,
        getElementById: (id) => all.find((node) => node.id === id && node.isConnected) || null,
    };
    function MutationObserver(callback) {
        const watcher = { callback, targets: [] };
        watchers.push(watcher);
        this.observe = (root, options) => watcher.targets.push({ root, options });
        this.disconnect = () => { watcher.targets = []; };
    }
    function CSSStyleSheet() {
        this.cssRules = [];
        this.text = '';
    }
    CSSStyleSheet.prototype.replaceSync = function (text) {
        this.text = text;
        this.cssRules = rulesOf(text);
    };
    const window = { MutationObserver, console };
    if (computed) {
        window.getComputedStyle = (node, pseudo) => computed(node, pseudo);
    }
    if (constructed) {
        window.CSSStyleSheet = CSSStyleSheet;
    }

    return { window, document, element, flush, body };
}

/** Load the script into a fresh page, with a stand-in of PayPal's script. */
function loaded(source, constructed, computed) {
    const at = page(constructed, computed);
    const paypal = { buttons: null, fields: null };
    at.window.paypal = {
        Buttons(options) {
            paypal.buttons = options;
            return { isEligible: () => true, render: (holder) => { paypal.buttonHolder = holder; return Promise.resolve(); } };
        },
        CardFields(options) {
            paypal.fields = options;
            const field = () => ({ render: (holder) => { (paypal.fieldHolders = paypal.fieldHolders || []).push(holder); return Promise.resolve(); } });
            return { isEligible: () => true, NameField: field, NumberField: field, ExpiryField: field, CVVField: field, submit: () => Promise.resolve() };
        },
    };
    const context = vm.createContext({ window: at.window, document: at.document, WeakMap, Map, Array, Promise, Error, String, Object, JSON });
    vm.runInContext(source, context);
    const mount = at.body.appendChild(at.element('div'));
    at.flush();
    return { at, paypal, mount, plugin: at.window.mhCheckoutPlugin };
}

/** Whether an element or one around it asks for the light color scheme, which is inherited. */
function inLightScheme(node) {
    for (let at = node; at; at = at.parentNode) {
        if (at.style && at.style.colorScheme === 'light') {
            return true;
        }
    }
    return false;
}

/**
 * The computed style of a page in a theme: its form field's, the same field's when it is marked invalid,
 * its placeholder's for a field that has a placeholder (a browser computes a placeholder's own style only
 * then, and otherwise answers the field's), the background of the element the mount is in, and nothing
 * drawn by any other element. As the page's kit does, a field inside an element that asks for the light
 * color scheme takes the theme's light look, where it has one.
 */
function themed(theme) {
    return (node, pseudo) => {
        if (node.tagName === 'INPUT') {
            const look = inLightScheme(node) && theme.inLight ? theme.inLight : theme;
            const field = { ...look.field, ...(String(node.className).split(' ').includes('is-invalid') ? look.invalid : {}) };
            return pseudo === '::placeholder' && node.hasAttribute('placeholder') ? { color: look.placeholder } : field;
        }

        return { backgroundColor: node.tagName === 'BODY' ? theme.page : 'rgba(0, 0, 0, 0)' };
    };
}

/** Whether an element or any element under it is a form field. */
function holdsInput(node) {
    return node.tagName === 'INPUT' || node.children.some(holdsInput);
}

/** The line under the button: its words, or nothing when it is hidden. */
function said(mount) {
    const line = mount.children.find((child) => child.tagName === 'P');
    return line && !line.hidden ? line.textContent : '';
}

async function run() {
    const source = fs.readFileSync(process.argv[2], 'utf8');
    const settings = { type: 'order', checkout: 'PAYPALORDER1', paypal: 'PAYPALORDER1', card: 'CARDORDER1' };
    const out = {};

    for (const [name, steps] of Object.entries({
        closed: (buttons) => { buttons.onClick(); buttons.onCancel(); },
        closedThenError: (buttons) => { buttons.onClick(); buttons.onCancel(); buttons.onError(new Error('Unexpected error')); },
        closedAsError: (buttons) => { buttons.onClick(); buttons.onError(new Error('Detected popup close')); },
        error: (buttons) => { buttons.onClick(); buttons.onError(new Error('Unexpected error')); },
        closedThenErrorAfterAnotherTry: (buttons) => { buttons.onClick(); buttons.onCancel(); buttons.onClick(); buttons.onError(new Error('Unexpected error')); },
    })) {
        const { paypal, mount, plugin } = loaded(source, true);
        await plugin.mount(mount, settings);
        steps(paypal.buttons);
        out[name] = said(mount);
    }

    {
        const { at, paypal, mount, plugin } = loaded(source, true);
        await plugin.mount(mount, settings);
        at.flush();
        const holder = paypal.fieldHolders[1];
        const container = at.element('div');
        container.setAttribute('id', 'zoid-paypal-card-number-field-uid_1');
        container.setAttribute('style', 'height: 78px');
        const frame = container.appendChild(at.element('iframe'));
        const own = container.appendChild(at.element('style'));
        own.textContent = '#zoid-paypal-card-number-field-uid_1 { display: inline-block; width: 100%; height: 30px; } #zoid-paypal-card-number-field-uid_1 > iframe { width: 100%; }';
        holder.appendChild(container);
        const outside = at.body.appendChild(at.element('div'));
        outside.setAttribute('id', 'page-part');
        const reaching = container.appendChild(at.element('style'));
        reaching.textContent = '#zoid-paypal-card-number-field-uid_1 { height: 30px; } #page-part { display: none; }';
        const bare = container.appendChild(at.element('style'));
        bare.textContent = 'iframe { height: 1px; }';
        const allowed = container.appendChild(at.element('style'));
        allowed.textContent = '#zoid-paypal-card-number-field-uid_1 { color: red; }';
        allowed.sheet = { cssRules: [{}] };
        const inHead = at.document.head.appendChild(at.element('style'));
        inHead.textContent = '@media (max-width: 500px) { #zoid-paypal-card-number-field-uid_1 { height: 40px; } }';
        const headElsewhere = at.document.head.appendChild(at.element('style'));
        headElsewhere.textContent = '#page-part { color: red; }';
        const later = at.document.head.appendChild(at.element('style'));
        later.textContent = '#zoid-paypal-card-expiry-field-uid_2 { height: 30px; }';
        at.flush();
        out.carried = container.style.declared;
        out.frameUntouched = Object.keys(frame.style.declared).length === 0;
        out.adopted = at.document.adoptedStyleSheets.map((sheet) => sheet.text);
        const expiry = at.element('div');
        expiry.setAttribute('id', 'zoid-paypal-card-expiry-field-uid_2');
        paypal.fieldHolders[2].appendChild(expiry);
        at.flush();
        out.adoptedOnceItsElementCame = at.document.adoptedStyleSheets.map((sheet) => sheet.text);
        own.textContent = '#zoid-paypal-card-number-field-uid_1 { height: 32px; }';
        at.flush();
        out.adoptedAfterChange = at.document.adoptedStyleSheets.map((sheet) => sheet.text);
        container.removeChild(own);
        at.document.head.removeChild(inHead);
        at.flush();
        out.adoptedAfterRemoval = at.document.adoptedStyleSheets.map((sheet) => sheet.text);
        await plugin.mount(mount, settings);
        at.flush();
        out.adoptedAfterMountAgain = at.document.adoptedStyleSheets.length;
    }

    const field = {
        borderTopWidth: '1px', borderTopStyle: 'solid', borderTopLeftRadius: '6px', boxShadow: 'none',
        fontFamily: '"Inter", sans-serif', fontSize: '14px', fontWeight: '400', lineHeight: '20px',
        paddingTop: '8px', paddingRight: '12px', paddingBottom: '8px', paddingLeft: '12px', height: '44px',
    };
    const light = {
        field: { ...field, color: 'rgb(24, 36, 51)', backgroundColor: 'rgb(255, 255, 255)', borderTopColor: 'rgb(218, 223, 229)' },
        invalid: { color: 'rgb(214, 57, 57)', borderTopColor: 'rgb(214, 57, 57)', boxShadow: '0px 0px 0px 1px rgb(214, 57, 57)' },
        placeholder: 'rgb(110, 120, 135)',
    };
    const dark = {
        field: { ...field, color: 'rgb(220, 225, 231)', backgroundColor: 'rgb(26, 36, 51)', borderTopColor: 'rgb(56, 70, 89)' },
        invalid: { color: 'rgb(255, 120, 120)', borderTopColor: 'rgb(214, 57, 57)', boxShadow: '0px 0px 0px 1px rgb(214, 57, 57)' },
        placeholder: 'rgb(150, 160, 175)',
    };
    const themes = {
        dark: { page: 'rgb(21, 31, 44)', ...dark, inLight: light },
        light: { page: 'rgb(255, 255, 255)', ...light },
        clear: { page: 'rgb(21, 31, 44)', field: { ...dark.field, backgroundColor: 'rgba(0, 0, 0, 0)' }, invalid: {}, placeholder: dark.placeholder, inLight: light },
    };
    out.look = {};
    for (const [name, theme] of Object.entries(themes)) {
        const { paypal, mount, plugin } = loaded(source, true, themed(theme));
        await plugin.mount(mount, settings);
        out.look[name] = { style: paypal.fields.style || null, colorScheme: mount.style.colorScheme || null, fieldLeft: holdsInput(mount) };
    }
    {
        const { paypal, mount, plugin } = loaded(source, true);
        await plugin.mount(mount, settings);
        out.look.uncomputed = { style: paypal.fields.style || null, colorScheme: mount.style.colorScheme || null, fieldLeft: holdsInput(mount) };
    }

    {
        const { at, paypal, mount, plugin } = loaded(source, false);
        await plugin.mount(mount, settings);
        at.flush();
        const container = at.element('div');
        container.setAttribute('id', 'zoid-paypal-card-cvv-field-uid_3');
        const own = container.appendChild(at.element('style'));
        own.textContent = '#zoid-paypal-card-cvv-field-uid_3 { width: 100%; height: 30px !important; }';
        const complex = container.appendChild(at.element('style'));
        complex.textContent = '#zoid-paypal-card-cvv-field-uid_3 > iframe { height: 1px; }';
        paypal.fieldHolders[3].appendChild(container);
        at.flush();
        out.setWithoutConstructed = container.style.declared;
    }

    process.stdout.write(JSON.stringify(out));
}

run().catch((failed) => {
    process.stdout.write(JSON.stringify({ failed: String(failed && failed.stack || failed) }));
});
