// A widget an outside service draws into an element, on a page of its own or in the dialog (docs/design.md
// SEC-18): the check a public paying page draws is one. An element marked data-mh-widget declares it: the
// address of the service's script (data-mh-widget-script), the script's function that draws a widget into
// an element and answers its id (data-mh-widget-render), the one that removes a widget by that id, where
// the script has one (data-mh-widget-remove), and the widget's options as a JSON object
// (data-mh-widget-options). The script is loaded once a page, the first time an element names it. A widget
// is drawn into each element so marked as the page is drawn, as the dialog shows what it opened
// (mh:modal-shown) and as parts are drawn again in place (mh:parts); once its element has left the page,
// the dialog closed (mh:modal-closed) or its part drawn again, the widget is removed. The widget's three
// callbacks, by the names the widely used checks share (callback, expired-callback, error-callback),
// become events on its element, which bubble: mh:widget-answer with the value given, mh:widget-expired and
// mh:widget-error. A script that cannot be loaded, or a widget that cannot be drawn, is mh:widget-error.
// The page shell loads this file only on an answer whose policy allows the service's host. It reads no
// markup from text, keeps nothing, and talks to no address itself: the service's script talks to its own.
'use strict';

(() => {
    if (window.mhWidgets === true) {
        return;
    }
    window.mhWidgets = true;

    /** What a function's name must be: names of letters, digits, _ and $ joined by dots. */
    const FUNCTION = /^[A-Za-z_$][\w$]{0,39}(\.[A-Za-z_$][\w$]{0,39}){0,3}$/;

    /** The scripts loaded or loading, by address. */
    const scripts = new Map();

    /** The elements drawn into or being drawn, with the widget's id and its remove function once drawn. */
    const drawn = new Map();

    /**
     * A function of the page's scripts by its dotted name, with what it is called on; null where there is none.
     *
     * @param {string} name The name.
     * @returns {{call: Function, on: object}|null}
     */
    const named = (name) => {
        if (!FUNCTION.test(name)) {
            return null;
        }
        let on = window;
        let value = window;
        for (const part of name.split('.')) {
            on = value;
            value = value !== null && (typeof value === 'object' || typeof value === 'function') && Object.prototype.hasOwnProperty.call(value, part) ? value[part] : undefined;
        }
        return typeof value === 'function' ? { call: value, on } : null;
    };

    /**
     * Load a script once a page.
     *
     * @param {string} address The script's address.
     * @returns {Promise<void>}
     */
    const load = (address) => {
        if (!scripts.has(address)) {
            scripts.set(address, new Promise((loaded, failed) => {
                const script = document.createElement('script');
                script.src = address;
                script.async = true;
                script.addEventListener('load', () => loaded());
                script.addEventListener('error', () => failed(new Error('The script was not loaded.')));
                document.head.append(script);
            }));
        }
        return scripts.get(address);
    };

    /**
     * Fire one of a widget's events on its element.
     *
     * @param {HTMLElement} element The element.
     * @param {string} type The event.
     * @param {*} detail What it carries.
     */
    const fire = (element, type, detail = null) => {
        element.dispatchEvent(new CustomEvent(type, { bubbles: true, detail }));
    };

    /**
     * Draw a widget into its element.
     *
     * @param {HTMLElement} element The element.
     */
    const draw = async (element) => {
        drawn.set(element, null);
        const address = element.getAttribute('data-mh-widget-script') || '';
        let options = null;
        try {
            options = JSON.parse(element.getAttribute('data-mh-widget-options') || '{}');
        } catch {
            options = null;
        }
        if (!address.startsWith('https://') || options === null || typeof options !== 'object' || Array.isArray(options)) {
            fire(element, 'mh:widget-error');
            return;
        }
        try {
            await load(address);
        } catch {
            fire(element, 'mh:widget-error');
            return;
        }
        if (!element.isConnected) {
            drawn.delete(element);
            return;
        }
        const render = named(element.getAttribute('data-mh-widget-render') || '');
        if (render === null) {
            fire(element, 'mh:widget-error');
            return;
        }
        try {
            const id = render.call.call(render.on, element, {
                ...options,
                callback: (value) => fire(element, 'mh:widget-answer', value),
                'expired-callback': () => fire(element, 'mh:widget-expired'),
                'error-callback': () => fire(element, 'mh:widget-error'),
            });
            drawn.set(element, { id, remove: element.getAttribute('data-mh-widget-remove') || '' });
        } catch {
            fire(element, 'mh:widget-error');
        }
    };

    /** Remove each widget whose element has left the page. */
    const prune = () => {
        for (const [element, widget] of drawn) {
            if (element.isConnected) {
                continue;
            }
            drawn.delete(element);
            const remove = widget && widget.id !== undefined && widget.id !== null ? named(widget.remove) : null;
            if (remove !== null) {
                try {
                    remove.call.call(remove.on, widget.id);
                } catch {
                    // The service has dropped it already.
                }
            }
        }
    };

    /** Draw every widget the page declares that is not drawn yet. */
    const drawAll = () => {
        prune();
        for (const element of document.querySelectorAll('[data-mh-widget]')) {
            if (element instanceof HTMLElement && !drawn.has(element)) {
                draw(element);
            }
        }
    };

    document.addEventListener('mh:modal-shown', drawAll);
    document.addEventListener('mh:parts', drawAll);
    document.addEventListener('mh:modal-closed', prune);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', drawAll);
    } else {
        drawAll();
    }
})();
