// The PayPal plugin's own checkout script (docs/design.md section 8.2, PAY-1, PAY-2, D228): the frontend
// serves it from its own origin, after PayPal's JavaScript SDK, which the checkout's presentation names
// with its buttons and card fields components and which sets window.paypal. It sets
// window.mhCheckoutPlugin.
//
// mount() draws, into the element it is given, PayPal's button for the order or the setup token the plugin
// made at PayPal for it, and, where PayPal says the card fields can be used here, the four card fields for
// the order or the setup token made for them, as the settings carry their ids. It draws what it can, and
// fails only when it can draw neither. The page's own button sends the card fields. When the payer
// approves in PayPal's window, the script asks the page's form to submit, as the page's button does.
// submit() answers, as a promise, the object the frontend passes to completeCheckout unread:
// { checkout: <the checkout's id, as the settings carry it>, orderId: <the order PayPal approved> } for a
// checkout that charges, or { checkout, setupToken } for one that only saves, so the entry completes only
// the checkout it was entered for. Closing PayPal's window, or the check of the card's bank, leaves the
// page as it was and says nothing was charged. No card number passes through this script: the fields
// and the window are PayPal's own. It writes no inline script and no inline style: a line is shown or
// hidden by the hidden attribute, and spaced by the page's own classes.
//
// PayPal's script lays out its button and its fields' frames with style attributes on the elements it
// puts into the mount, and sizes each card field with a style element that carries no nonce, inside the
// mount or in the document's head. The page's policy, which allows no inline style, blocks both, and the
// browser reports each one it blocks. A script the page trusts may set an element's styles through its
// style object, and may adopt a stylesheet it constructs, and the policy allows both. So this script
// carries each style attribute PayPal's script writes in the mount, as it adds or changes it, onto that
// element's style object; and it takes the text of each style element PayPal's script adds that the policy
// blocked into a constructed stylesheet of its own, which it adopts, and drops when the element goes or
// its text changes. It adopts a text only where every selector in it begins with the id of an element
// inside the mount, so nothing else on the page is styled by it. Where the browser has no constructed
// stylesheets, the rules of a text whose selectors are each such an id alone are set on those elements'
// style objects. What PayPal's script asks for is then what is laid out, however it changes from one
// version to the next.
//
// The card fields are drawn in the page's own look. Before drawing them the script reads the computed
// style of a form field of the page's own kit, drawn unseen for a moment in the mount, and of the same
// field marked invalid, and passes its colours, border, corners, shadow, type, padding, height and
// placeholder colour to PayPal as the card fields' style option; where the field's background is
// transparent, it passes the background of the nearest element around the fields that has one, so it
// follows the page's light and dark theme with nothing written twice. It reads them before the mount
// asks for the light color scheme, since the kit's colours follow the scheme and the field would
// otherwise be read in its light look. The mount then asks for the light color scheme, which is what
// PayPal's frames are drawn in: a browser paints a frame whose scheme differs from its element's with an
// opaque background, which on a dark page shows as white boxes and a white strip between PayPal's
// buttons. Nothing the script puts in the mount draws a background of its own.
(function () {
    'use strict';

    /** What the page says, by the moment it is said at. */
    var WORDS = {
        windowOpen: 'Finish in the PayPal window. This page waits for you.',
        windowClosed: 'The PayPal window was closed, so nothing was charged. You can try again.',
        bankClosed: 'The check with your bank was closed, so nothing was charged. You can try again.',
        cardRefused: 'The card could not be used. Check the card details, or use another card.',
        notStarted: 'PayPal could not start, so nothing was charged. Load this page again to try again.',
        noCard: 'A card cannot be used here. Use the PayPal button above.',
        notReady: 'The payment fields are not ready yet. Wait a moment and try again.',
    };

    /** The four card fields, by the name PayPal gives each. */
    var CARD_FIELDS = ['NameField', 'NumberField', 'ExpiryField', 'CVVField'];

    var type = null;
    var checkout = null;
    var fields = null;
    var approved = null;
    var waiting = null;
    var status = null;
    var watchers = [];
    var mount = null;
    var closed = false;

    /** The style attribute last carried onto each element, as the element then wrote it back. */
    var carried = typeof WeakMap === 'function' ? new WeakMap() : null;

    /** The blocked style elements taken in, each with the text taken and the sheet adopted for it. */
    var adopted = typeof Map === 'function' ? new Map() : null;

    /** The blocked style elements whose text names an element not yet inside the mount. */
    var waitingStyles = [];

    /** The class of the page's own form field, whose look the card fields take. */
    var FIELD_CLASS = 'form-control';

    /** The class the page's own form field takes when what was typed in it is refused. */
    var INVALID_CLASS = 'is-invalid';

    /** What an id at the start of a selector looks like. */
    var LEADING_ID = /^#([A-Za-z0-9_-]+)(?![A-Za-z0-9_-])/;

    /**
     * Carry an element's style attribute onto its style object, where it is not carried already.
     *
     * @param {Node} node The element.
     */
    function carryStyle(node) {
        if (carried === null || node.nodeType !== 1 || !node.hasAttribute('style')) {
            return;
        }
        var text = node.getAttribute('style');
        if (carried.get(node) === text) {
            return;
        }
        node.style.cssText = text;
        carried.set(node, node.getAttribute('style'));
    }

    /**
     * Whether the element of an id is inside the mount, and is not the mount itself.
     *
     * @param {string} id The id.
     * @return {boolean}
     */
    function insideMount(id) {
        var found = document.getElementById(id);

        return mount !== null && found !== null && found !== mount && mount.contains(found);
    }

    /**
     * The element inside the mount that a selector begins with the id of; null where it begins otherwise.
     *
     * @param {string} selector One selector.
     * @param {boolean} alone Whether the selector must be the id and nothing more.
     * @return {Element|null}
     */
    function ownerOf(selector, alone) {
        var trimmed = selector.trim();
        var found = LEADING_ID.exec(trimmed);
        if (found === null || (alone && found[0] !== trimmed) || !insideMount(found[1])) {
            return null;
        }

        return document.getElementById(found[1]);
    }

    /**
     * Whether every selector of some rules begins with the id of an element inside the mount: a style
     * rule's own, and those of the rules inside a media or a supports rule. Any other rule is not.
     *
     * @param {CSSRuleList} rules The rules.
     * @return {boolean}
     */
    function ownedRules(rules) {
        return Array.prototype.every.call(rules, function (rule) {
            if (typeof rule.selectorText === 'string') {
                return (!rule.cssRules || rule.cssRules.length === 0)
                    && rule.selectorText.split(',').every(function (selector) {
                        return ownerOf(selector, false) !== null;
                    });
            }

            return (rule.type === 4 || rule.type === 12) && rule.cssRules ? ownedRules(rule.cssRules) : false;
        });
    }

    /** Whether the browser adopts a stylesheet a script constructs. */
    function constructs() {
        return typeof window.CSSStyleSheet === 'function' && Array.isArray(document.adoptedStyleSheets)
            && typeof window.CSSStyleSheet.prototype.replaceSync === 'function';
    }

    /**
     * Drop what was taken in of a style element.
     *
     * @param {Element} node The style element.
     */
    function dropStyle(node) {
        var taken = adopted === null ? undefined : adopted.get(node);
        if (taken === undefined) {
            return;
        }
        adopted.delete(node);
        if (taken.sheet !== null) {
            document.adoptedStyleSheets = document.adoptedStyleSheets.filter(function (sheet) {
                return sheet !== taken.sheet;
            });
        }
    }

    /**
     * Set the rules of a text whose selectors are each the id of an element inside the mount alone on
     * those elements' style objects, for a browser with no constructed stylesheets.
     *
     * @param {string} text The text.
     * @return {boolean} Whether the text was of that form, and was set.
     */
    function setSimpleRules(text) {
        var rules = [];
        var rule = /([^{}]+)\{([^{}]*)\}/g;
        var found = rule.exec(text);
        while (found !== null) {
            var owners = found[1].split(',').map(function (selector) {
                return ownerOf(selector, true);
            });
            if (owners.indexOf(null) !== -1) {
                return false;
            }
            rules.push({ owners: owners, declarations: found[2] });
            found = rule.exec(text);
        }
        if (rules.length === 0 || text.replace(/([^{}]+)\{([^{}]*)\}/g, '').trim() !== '') {
            return false;
        }
        rules.forEach(function (one) {
            one.declarations.split(';').forEach(function (declaration) {
                var colon = declaration.indexOf(':');
                if (colon > 0) {
                    var value = declaration.slice(colon + 1).trim();
                    var important = /!\s*important$/i.test(value);
                    one.owners.forEach(function (owner) {
                        owner.style.setProperty(declaration.slice(0, colon).trim(), value.replace(/!\s*important$/i, '').trim(), important ? 'important' : '');
                    });
                }
            });
        });

        return true;
    }

    /**
     * Take in a style element the page's policy blocked: its text into a constructed stylesheet that is
     * adopted, where every selector in it begins with the id of an element inside the mount; one whose
     * elements are not inside the mount yet waits for them. A style element the policy let through has a
     * sheet with its rules, and is left to itself.
     *
     * @param {Element} node The style element.
     */
    function takeStyle(node) {
        if (adopted === null || !node.isConnected) {
            dropStyle(node);

            return;
        }
        var text = node.textContent || '';
        var taken = adopted.get(node);
        if (taken !== undefined && taken.text === text) {
            return;
        }
        dropStyle(node);
        if (text.trim() === '' || (node.sheet && node.sheet.cssRules && node.sheet.cssRules.length > 0)) {
            return;
        }
        if (constructs()) {
            var sheet = new window.CSSStyleSheet();
            try {
                sheet.replaceSync(text);
            } catch (unreadable) {
                return;
            }
            if (sheet.cssRules.length === 0 || !ownedRules(sheet.cssRules)) {
                waitFor(node);

                return;
            }
            document.adoptedStyleSheets = document.adoptedStyleSheets.concat([sheet]);
            adopted.set(node, { text: text, sheet: sheet });
        } else if (setSimpleRules(text)) {
            adopted.set(node, { text: text, sheet: null });
        } else {
            waitFor(node);
        }
    }

    /**
     * Keep a style element to take in again once more of the mount is drawn.
     *
     * @param {Element} node The style element.
     */
    function waitFor(node) {
        if (waitingStyles.indexOf(node) === -1) {
            waitingStyles.push(node);
        }
    }

    /**
     * The style elements among some nodes and under them.
     *
     * @param {NodeList|Array<Node>} nodes The nodes.
     * @return {Array<Element>}
     */
    function stylesIn(nodes) {
        var found = [];
        Array.prototype.forEach.call(nodes, function (node) {
            if (node.nodeType !== 1) {
                return;
            }
            if (node.tagName === 'STYLE') {
                found.push(node);
            }
            Array.prototype.forEach.call(node.querySelectorAll('style'), function (style) {
                found.push(style);
            });
        });

        return found;
    }

    /**
     * The style element a change of text was made in, if it was made in one.
     *
     * @param {Node} node What changed.
     * @return {Element|null}
     */
    function styleOf(node) {
        var element = node.nodeType === 1 ? node : node.parentNode;

        return element && element.tagName === 'STYLE' ? element : null;
    }

    /**
     * Act on the changes to the mount or the head: carry the style attributes, take in the style elements
     * added or changed, drop those removed, and try again those that wait.
     *
     * @param {Array<MutationRecord>} changes The changes.
     */
    function changed(changes) {
        changes.forEach(function (change) {
            if (change.type === 'attributes') {
                carryStyle(change.target);

                return;
            }
            var style = styleOf(change.target);
            if (style !== null) {
                takeStyle(style);
            }
            Array.prototype.forEach.call(change.addedNodes || [], function (node) {
                if (node.nodeType === 1 && mount !== null && mount.contains(node)) {
                    carryStyle(node);
                    Array.prototype.forEach.call(node.querySelectorAll('[style]'), carryStyle);
                }
            });
            stylesIn(change.addedNodes || []).forEach(takeStyle);
            stylesIn(change.removedNodes || []).forEach(function (node) {
                dropStyle(node);
                waitingStyles = waitingStyles.filter(function (one) {
                    return one !== node;
                });
            });
        });
        var again = waitingStyles;
        waitingStyles = [];
        again.forEach(takeStyle);
    }

    /**
     * Watch the mount for the style attributes and the style elements PayPal's script writes there, and
     * the document's head for the style elements it writes there, and drop all that was taken in before.
     *
     * @param {HTMLElement} element The mount.
     */
    function watchStyles(element) {
        watchers.forEach(function (watcher) {
            watcher.disconnect();
        });
        watchers = [];
        if (adopted !== null) {
            Array.from(adopted.keys()).forEach(dropStyle);
        }
        waitingStyles = [];
        mount = element;
        if (typeof window.MutationObserver !== 'function') {
            return;
        }
        var inMount = new window.MutationObserver(changed);
        inMount.observe(element, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['style'] });
        watchers.push(inMount);
        if (document.head) {
            var inHead = new window.MutationObserver(changed);
            inHead.observe(document.head, { subtree: true, childList: true, characterData: true });
            watchers.push(inHead);
        }
    }

    /**
     * Show a sentence in the line under the button, or hide the line.
     *
     * @param {string} sentence What to say; empty to say nothing.
     */
    function say(sentence) {
        if (status !== null) {
            status.textContent = sentence;
            status.hidden = sentence === '';
        }
    }

    /**
     * Whether an error PayPal's script reports is of its window being closed.
     *
     * @param {*} error What it reported.
     * @return {boolean}
     */
    function windowWasClosed(error) {
        var text = error && error.message ? String(error.message) : String(error || '');

        return /\bclos(e|ed|ing)\b/i.test(text);
    }

    /**
     * The entry for an id PayPal approved.
     *
     * @param {*} id The id PayPal gave.
     * @return {Object}
     */
    function entryOf(id) {
        return type === 'order'
            ? { checkout: checkout, orderId: String(id || '') }
            : { checkout: checkout, setupToken: String(id || '') };
    }

    /**
     * The id PayPal's approval names, for the checkout's type.
     *
     * @param {Object} data What PayPal's onApprove gave.
     * @return {*}
     */
    function approvedId(data) {
        return data ? (type === 'order' ? data.orderID : data.vaultSetupToken) : null;
    }

    /**
     * Settle the card fields' submit that waits, once.
     *
     * @param {boolean} done Whether PayPal approved.
     * @param {*} value The entry, or the refusal.
     */
    function settle(done, value) {
        var pending = waiting;
        waiting = null;
        if (pending !== null) {
            if (done) {
                pending.resolve(value);
            } else {
                pending.reject(value);
            }
        }
    }

    /**
     * The options that tell one of PayPal's components which order or setup token it is for.
     *
     * @param {string} id PayPal's id for it.
     * @return {Object}
     */
    function madeFor(id) {
        var options = {};
        options[type === 'order' ? 'createOrder' : 'createVaultSetupToken'] = function () {
            return id;
        };

        return options;
    }

    /**
     * Draw PayPal's button into a holder.
     *
     * @param {HTMLElement} holder Where.
     * @param {string} id PayPal's id for its order or setup token.
     * @param {HTMLFormElement|null} form The page's form.
     * @return {Promise<boolean>} Whether it was drawn.
     */
    function drawButton(holder, id, form) {
        if (typeof window.paypal.Buttons !== 'function') {
            return Promise.resolve(false);
        }
        var options = madeFor(id);
        options.onClick = function () {
            closed = false;
            say(WORDS.windowOpen);
        };
        options.onApprove = function (data) {
            approved = entryOf(approvedId(data));
            say('');
            if (form !== null && typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            }
        };
        options.onCancel = function () {
            closed = true;
            say(WORDS.windowClosed);
        };
        options.onError = function (error) {
            // PayPal's script may report the window it closed as an error too, after its cancel or in its place.
            // Its own message, which holds nothing of the payer, goes to the console, to tell which it was.
            if (window.console && typeof window.console.error === 'function') {
                window.console.error('PayPal\'s button reported an error:', error && error.message ? String(error.message) : String(error));
            }
            say(closed || windowWasClosed(error) ? WORDS.windowClosed : WORDS.notStarted);
        };
        var buttons = window.paypal.Buttons(options);
        if (typeof buttons.isEligible === 'function' && !buttons.isEligible()) {
            return Promise.resolve(false);
        }

        return Promise.resolve(buttons.render(holder)).then(function () {
            return true;
        });
    }

    /**
     * Whether a computed colour lets everything behind it show: transparent, or with no opacity.
     *
     * @param {string} colour The colour, as the browser computed it.
     * @return {boolean}
     */
    function seeThrough(colour) {
        var text = String(colour || '').trim();
        if (text === '' || text === 'transparent') {
            return true;
        }
        var alpha = /\/\s*([\d.]+)(%?)\s*\)$/.exec(text) || /^rgba\([^,]+,[^,]+,[^,]+,\s*([\d.]+)(%?)\s*\)$/.exec(text);

        return alpha !== null && parseFloat(alpha[1]) === 0;
    }

    /**
     * The background of the nearest element at or around a node that draws one; empty where none does.
     *
     * @param {Node} node Where to begin.
     * @return {string}
     */
    function backgroundAround(node) {
        for (var at = node; at && at.nodeType === 1; at = at.parentNode) {
            var colour = window.getComputedStyle(at).backgroundColor;
            if (!seeThrough(colour)) {
                return colour;
            }
        }

        return '';
    }

    /**
     * Some properties of a look, those it has.
     *
     * @param {Object<string, string>} look The look.
     * @param {Array<string>} names The properties.
     * @return {Object<string, string>}
     */
    function some(look, names) {
        var picked = {};
        names.forEach(function (name) {
            if (look[name] !== undefined) {
                picked[name] = look[name];
            }
        });

        return picked;
    }

    /**
     * The look of the page's own form field drawn in a holder, in the names of the card fields' style
     * option, with the colour of its placeholder as `placeholder`. The field is laid out, so that its
     * height is computed, but it is neither seen nor in the way, and it is removed once it is read.
     *
     * @param {HTMLElement} holder Where the field is drawn for as long as it is read.
     * @param {string} className The field's classes.
     * @return {Object<string, string>}
     */
    function fieldLook(holder, className) {
        var probe = document.createElement('input');
        probe.className = className;
        probe.setAttribute('aria-hidden', 'true');
        probe.setAttribute('tabindex', '-1');
        // A browser computes a placeholder's own style only for a field that has one.
        probe.setAttribute('placeholder', ' ');
        probe.style.position = 'absolute';
        probe.style.visibility = 'hidden';
        holder.appendChild(probe);
        var computed = window.getComputedStyle(probe);
        var placeholder = window.getComputedStyle(probe, '::placeholder');
        var look = {
            color: computed.color,
            background: seeThrough(computed.backgroundColor) ? backgroundAround(holder) : computed.backgroundColor,
            border: computed.borderTopWidth && computed.borderTopStyle && computed.borderTopColor
                ? computed.borderTopWidth + ' ' + computed.borderTopStyle + ' ' + computed.borderTopColor : '',
            'border-radius': computed.borderTopLeftRadius,
            'box-shadow': computed.boxShadow,
            'font-family': computed.fontFamily,
            'font-size': computed.fontSize,
            'font-weight': computed.fontWeight,
            'line-height': computed.lineHeight,
            padding: computed.paddingTop && computed.paddingRight && computed.paddingBottom && computed.paddingLeft
                ? [computed.paddingTop, computed.paddingRight, computed.paddingBottom, computed.paddingLeft].join(' ') : '',
            height: /px$/.test(String(computed.height || '')) ? computed.height : '',
            placeholder: placeholder ? placeholder.color : '',
        };
        holder.removeChild(probe);
        Object.keys(look).forEach(function (name) {
            if (typeof look[name] !== 'string' || look[name] === '') {
                delete look[name];
            }
        });

        return look;
    }

    /**
     * The card fields' style option: the look of the page's own form field, its placeholder's colour, and
     * its colour, border and shadow when what was typed is refused. Focus keeps the field's border and
     * shadow, refused or not, as the page's own field does; PayPal's own focus is a black ring. Each frame's
     * body loses PayPal's own padding around its field, so the field is as wide and as tall as its frame,
     * like the page's own fields beside it. Null where the browser computes no style.
     *
     * @param {HTMLElement} holder Where the field is drawn for as long as it is read, in the page's own scheme.
     * @return {Object|null}
     */
    function pageFieldStyle(holder) {
        if (typeof window.getComputedStyle !== 'function') {
            return null;
        }
        var field = fieldLook(holder, FIELD_CLASS);
        var invalid = fieldLook(holder, FIELD_CLASS + ' ' + INVALID_CLASS);
        var input = some(field, ['color', 'background', 'border', 'border-radius', 'box-shadow', 'font-family', 'font-size',
            'font-weight', 'line-height', 'padding', 'height']);

        return {
            body: { padding: '0' },
            input: input,
            '::placeholder': field.placeholder === undefined ? {} : { color: field.placeholder },
            ':focus': some(field, ['border', 'box-shadow']),
            '.invalid': some(invalid, ['color', 'border', 'box-shadow']),
            ':focus.invalid': some(invalid, ['border', 'box-shadow']),
        };
    }

    /**
     * Draw PayPal's four card fields into a holder, where PayPal says they can be used here.
     *
     * @param {HTMLElement} holder Where.
     * @param {string} id PayPal's id for their order or setup token.
     * @param {Object|null} style Their style option; null to leave PayPal's own look.
     * @return {Promise<boolean>} Whether they were drawn.
     */
    function drawCardFields(holder, id, style) {
        if (typeof window.paypal.CardFields !== 'function') {
            return Promise.resolve(false);
        }
        var options = madeFor(id);
        options.onApprove = function (data) {
            settle(true, entryOf(approvedId(data)));
        };
        options.onError = function () {
            settle(false, new Error(WORDS.cardRefused));
        };
        options.onCancel = function () {
            settle(false, new Error(WORDS.bankClosed));
        };
        if (style !== null) {
            options.style = style;
        }
        var made = window.paypal.CardFields(options);
        if (!made.isEligible()) {
            return Promise.resolve(false);
        }
        var drawn = CARD_FIELDS.map(function (name) {
            var field = document.createElement('div');
            field.className = 'mb-2';
            holder.appendChild(field);

            return made[name]().render(field);
        });

        return Promise.all(drawn).then(function () {
            fields = made;

            return true;
        });
    }

    window.mhCheckoutPlugin = {
        mount: function (element, settings) {
            if (!window.paypal || !settings || !settings.checkout || (settings.type !== 'order' && settings.type !== 'setup')
                || (!settings.paypal && !settings.card)) {
                return Promise.reject(new Error(WORDS.notStarted));
            }
            element.textContent = '';
            // The page's field is read first, in the page's own scheme: the kit's colours follow the scheme.
            var style = settings.card ? pageFieldStyle(element) : null;
            // PayPal's frames are drawn in the light scheme; a mount of the same scheme lets them show the page behind them.
            element.style.colorScheme = 'light';
            watchStyles(element);
            type = String(settings.type);
            checkout = String(settings.checkout);
            fields = null;
            approved = null;
            closed = false;
            var form = typeof element.closest === 'function' ? element.closest('form') : null;
            var button = document.createElement('div');
            button.className = 'mb-2';
            status = document.createElement('p');
            status.className = 'text-secondary';
            status.setAttribute('role', 'status');
            status.hidden = true;
            var card = document.createElement('div');
            element.appendChild(button);
            element.appendChild(status);
            element.appendChild(card);

            return Promise.all([
                settings.paypal ? drawButton(button, String(settings.paypal), form) : Promise.resolve(false),
                settings.card ? drawCardFields(card, String(settings.card), style) : Promise.resolve(false),
            ]).then(function (drawn) {
                if (!drawn[0] && !drawn[1]) {
                    throw new Error(WORDS.notStarted);
                }
            });
        },
        submit: function () {
            if (approved !== null) {
                return Promise.resolve(approved);
            }
            if (checkout === null) {
                return Promise.reject(new Error(WORDS.notReady));
            }
            if (fields === null) {
                return Promise.reject(new Error(WORDS.noCard));
            }
            say('');
            var answered = new Promise(function (resolve, reject) {
                waiting = { resolve: resolve, reject: reject };
            });
            Promise.resolve(fields.submit()).catch(function () {
                settle(false, new Error(WORDS.cardRefused));
            });

            return answered;
        },
    };
}());
