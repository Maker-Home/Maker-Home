// The document editor: a text area marked data-mh-document-editor is drawn as the committed rich text and
// Markdown editor (vendor/stacks-editor/, window.stacksEditor), and the text area is hidden. The editor
// starts in rich text, and its own switch at the end of its toolbar turns it to the Markdown and back. As
// the text area's form is sent, the editor's Markdown is written back into it where it was changed, so the
// form sends it as it would the text area. With script off, or where the editor's file is missing, the text area shows and
// is sent as it is. The editing surface is named by the text area's label. The editor's own switch is a
// pair of radio buttons inside the form, which is not sent with it. The pages that write a document's text
// load it, with public/assets/documentEditor.css: a document's page, which is its form, New document and a
// certification's New document (resources/views/admin/documents/show.blade.php, with and without a
// document), and Publish version of an agreement (publish.blade.php). So do the pages that write a program's
// or an event's description, which is Markdown with no files (docs/design.md EVT-1, EVT-11): a
// program's page (admin/programs/show.blade.php), an event's page (admin/events/show.blade.php), and an
// instructor's Edit the class (portal/teaching/programText.blade.php), with the pages that open it in the
// modal, a class's teaching card and the Teaching page. So does the page of the setting About teaching,
// which is Markdown as a description is (admin/settings/show.blade.php). No other page does.
//
// The text area follows the editor as it changes, not only as the form is sent: at every change of what the
// editor holds the text area is written by the rule below and raises input, so the record head's script
// (recordHead.js), which reads the form's fields, sees the change at the first keystroke, and a text typed
// and typed back is no change. A text area a part redrawn in place brings (mh:parts), as Discard or Preview
// draws one, or a page opened in the modal brings (mh:modal-shown), is drawn as the editor again; one is
// never drawn twice.
//
// The list of the document's files is read from the part the text area names in
// data-mh-document-files-from, where it names one (the Files card, drawn again as a file is added or
// removed while the form stays as typed), and from the text area's own data-mh-document-files otherwise.
// Where a redrawn part brings a list other than the one the editor was drawn with, the editor is drawn
// again from the text as it stands, so Insert file offers a file just added at once.
//
// The editor is set to the Markdown a document holds (docs/design.md SEC-19). Its upload of a pasted,
// dropped or chosen picture, which would send the picture to an address on the frontend, is off, and so
// is its Image button. HTML, tables, strikethrough, tag links and snippets are off by its options, and
// spoilers and code, fenced, indented and inline, by switching off its parser's rules. A link is made only
// to an address that begins http:, https: or mailto:, or to one of the document's own files, file:<id>.
// The document's files are listed on the text area, in data-mh-document-files, each its id, its name,
// whether it is a picture, and for a picture the path on the frontend it is drawn from, taken only where it
// is a path of the page's own host, as the browser reads it, with no backslash, tab or line end; the
// toolbar's Insert file adds one, a picture as a picture and any other file as a link to it. A press with
// Ctrl, or Cmd, held anywhere in the editing surface, which on a link the editor would open in a new window
// that could reach back to this page, does nothing: the link's own box opens it.
//
// The text area is written, as the editor changes and as the form is sent, with the text as loaded where
// the editor holds what it held once drawn, and with what it holds otherwise: only where it holds something
// other than what it held once drawn, its own writing of the text loaded. A text nobody changed, or changed and changed back,
// is sent exactly as it was loaded, so saving only who can read it or the menu publishes no version.
//
// The editor draws a picture by the address its Markdown names, so a picture is drawn here instead: one
// of the document's own pictures from its address on the frontend, and anything else as its Markdown,
// as typed text with no picture, so nothing is fetched from another address. A table pasted in is drawn
// with no style attribute, which the content security policy would refuse. A picture's description is
// read whole, where the editor keeps only its first piece and loses what follows an escape. An address
// written bare, or in angle brackets, whose text is not the address itself (an email address, which
// links to mailto:) is written back as a link with its text, so the text is not lost.
//
// It keeps nothing, writes nothing to a browser store, and talks to no address.
'use strict';

(() => {
    /** The parser's rules a document does not hold: spoilers, code fenced, indented and inline, and the vendor's comments that name a code block's language. */
    const RULES_OFF = ['spoiler', 'code', 'fence', 'backticks', 'stack_language_comment', 'stack_language_all_comment'];

    /** The schemes a link to an address may have, whatever their case. */
    const LINK_SCHEMES = /^(?:https?|mailto):/i;

    /** A link to a file of the document, with the file's id. */
    const FILE_LINK = /^file:([A-Za-z0-9_-]+)$/i;

    /** The marks of a link that the editor writes back bare or in angle brackets, as its address. */
    const ADDRESS_MARKUPS = ['linkify', 'autolink'];

    /** The start of a path: one slash, then anything but a second slash or a backslash. */
    const PATH_START = /^\/(?![/\\])/;

    /** What a browser reads as a slash, or drops, in an address: a backslash, a tab, a line feed, a carriage return. */
    const READ_AS_SLASH_OR_DROPPED = /[\\\t\n\r]/;

    /**
     * Whether an address is a path on the page's own host: it starts with one slash, holds nothing a browser
     * would read as a second slash or drop before one, and the browser's own reading of it keeps the page's
     * host.
     *
     * @param {unknown} address
     * @returns {boolean}
     */
    const ownPath = (address) => {
        if (typeof address !== 'string' || !PATH_START.test(address) || READ_AS_SLASH_OR_DROPPED.test(address)) {
            return false;
        }
        try {
            return new URL(address, window.location.origin).origin === window.location.origin;
        } catch {
            return false;
        }
    };

    /** The start of the name of the editor's switch's radio buttons. */
    const SWITCH_NAME = 'mode-toggle-';

    /**
     * Where a text area's list of the document's files is read: the part it names in
     * data-mh-document-files-from, where it names one that is on the page, since that part is drawn again as a
     * file is added or removed; the text area itself otherwise.
     *
     * @param {HTMLTextAreaElement} textarea
     * @returns {Element}
     */
    const listHolder = (textarea) => {
        const from = textarea.getAttribute('data-mh-document-files-from');
        return (from ? document.getElementById(from) : null) ?? textarea;
    };

    /**
     * The list of the document's files as it is written now, for telling whether it changed.
     *
     * @param {HTMLTextAreaElement} textarea
     * @returns {string}
     */
    const listedNow = (textarea) => listHolder(textarea).getAttribute('data-mh-document-files') || '[]';

    /**
     * The document's files a text area's list holds, by id.
     *
     * @param {HTMLTextAreaElement} textarea
     * @returns {Map<string, { id: string, name: string, picture: boolean, address: ?string }>}
     */
    const filesOf = (textarea) => {
        const files = new Map();
        const listed = JSON.parse(listedNow(textarea));
        for (const file of Array.isArray(listed) ? listed : []) {
            if (file && typeof file.id === 'string' && FILE_LINK.test(`file:${file.id}`) && typeof file.name === 'string') {
                files.set(file.id, {
                    id: file.id,
                    name: file.name,
                    picture: file.picture === true,
                    address: ownPath(file.address) ? file.address : null,
                });
            }
        }
        return files;
    };

    /**
     * Whether a link may be made to an address: one of the three schemes, or a file of the document.
     *
     * @param {Map<string, object>} files
     * @param {string} address
     * @returns {boolean}
     */
    const allowed = (files, address) => {
        const text = String(address ?? '');
        if (LINK_SCHEMES.test(text)) {
            return true;
        }
        const file = FILE_LINK.exec(text);
        return file !== null && files.has(file[1]);
    };

    /**
     * The text of a picture's description, from all of its pieces, as CommonMark reads it.
     *
     * @param {{ children: ?Array<{ type: string, content: string }> }} token
     * @returns {?string}
     */
    const descriptionOf = (token) => {
        let text = '';
        for (const child of token.children || []) {
            if (child.type === 'text' || child.type === 'text_special' || child.type === 'code_inline') {
                text += child.content;
            } else if (child.type === 'softbreak' || child.type === 'hardbreak') {
                text += '\n';
            }
        }
        return text === '' ? null : text;
    };

    /**
     * The editor's reading of a picture: its attributes, its description whole.
     *
     * @param {object} token
     * @returns {object}
     */
    const pictureAttributes = (token) => {
        const attributes = {
            markup: token.markup,
            src: token.attrGet('src'),
            width: token.attrGet('width'),
            height: token.attrGet('height'),
            alt: token.attrGet('alt') || descriptionOf(token),
            title: token.attrGet('title'),
        };
        if (token.markup === 'reference') {
            attributes.referenceType = token.meta?.reference?.type;
            attributes.referenceLabel = token.meta?.reference?.label;
        }
        return attributes;
    };

    /**
     * The editor's reading of a link: its address and title, and how it was written, but a bare address
     * or one in angle brackets whose text is not the address is kept as a link with its own text.
     *
     * @param {object} token The link's opening token.
     * @param {Array<object>} tokens The tokens around it.
     * @param {number} index Its place among them.
     * @returns {object}
     */
    const linkAttributes = (token, tokens, index) => {
        const href = token.attrGet('href');
        const attributes = { href, title: token.attrGet('title') || null, markup: token.markup };
        if (token.markup === 'reference') {
            attributes.referenceType = token.meta?.reference?.type;
            attributes.referenceLabel = token.meta?.reference?.label;
        }
        const text = tokens?.[index + 1];
        if (ADDRESS_MARKUPS.includes(token.markup) && !(text?.type === 'text' && text.content === href)) {
            attributes.markup = '';
        }
        return attributes;
    };

    /**
     * The view of a picture in the rich text: one of the document's own pictures, drawn from its address
     * on the frontend, or the Markdown of anything else, as typed text.
     *
     * @param {Map<string, { picture: boolean, address: ?string }>} files
     * @returns {function(object): { dom: HTMLElement, ignoreMutation: function(): boolean }}
     */
    const pictureView = (files) => (node) => {
        const source = String(node.attrs.src ?? '');
        const description = node.attrs.alt || '';
        const match = FILE_LINK.exec(source);
        const file = match === null ? undefined : files.get(match[1]);
        const dom = document.createElement('span');
        dom.className = 'mh-editor__picture';
        if (file !== undefined && file.picture && file.address !== null) {
            const picture = document.createElement('img');
            picture.src = file.address;
            picture.alt = description;
            if (node.attrs.title) {
                picture.title = node.attrs.title;
            }
            dom.append(picture);
        } else {
            dom.textContent = `![${description}](${source})`;
        }
        return { dom, ignoreMutation: () => true };
    };

    /**
     * The view of a table's cell, with no style attribute.
     *
     * @param {string} tag td or th.
     * @returns {function(): { dom: HTMLElement, contentDOM: HTMLElement }}
     */
    const cellView = (tag) => () => {
        const dom = document.createElement(tag);
        return { dom, contentDOM: dom };
    };

    /**
     * A file's Markdown: a picture, or a link to the file.
     *
     * @param {{ id: string, name: string, picture: boolean }} file
     * @returns {string}
     */
    const markdownOf = (file) => {
        const name = file.name.replace(/[\\[\]]/g, '\\$&');
        return `${file.picture ? '!' : ''}[${name}](file:${file.id})`;
    };

    /**
     * Insert file's entry for one file, in rich text and in Markdown.
     *
     * @param {{ id: string, name: string, picture: boolean }} file
     * @returns {object}
     */
    const fileEntry = (file) => {
        const key = `insert-file-${file.id}`;
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.key = key;
        button.textContent = file.name;
        button.setAttribute('role', 'menuitem');
        button.className = 's-menu--action s-editor--dropdown-item js-editor-btn';
        return {
            key,
            display: button,
            richText: {
                command: (state, dispatch) => {
                    if (dispatch) {
                        const href = `file:${file.id}`;
                        const node = file.picture
                            ? state.schema.nodes.image.create({ src: href, alt: file.name })
                            : state.schema.text(file.name, [state.schema.marks.link.create({ href })]);
                        dispatch(state.tr.replaceSelectionWith(node, false).scrollIntoView());
                    }
                    return true;
                },
                active: () => false,
            },
            commonmark: {
                command: (state, dispatch) => {
                    if (dispatch) {
                        dispatch(state.tr.insertText(markdownOf(file)).scrollIntoView());
                    }
                    return true;
                },
                active: () => false,
            },
        };
    };

    /**
     * The editor's settings for a document with these files, as an editor plugin of plain functions.
     *
     * @param {Map<string, { id: string, name: string, picture: boolean, address: ?string }>} files
     * @returns {function(): object}
     */
    const documentPlugin = (files) => () => ({
        markdown: {
            alterMarkdownIt: (parser) => {
                parser.disable(RULES_OFF);
            },
            parser: {
                image: { node: 'image', getAttrs: pictureAttributes },
                link: { mark: 'link', getAttrs: linkAttributes },
            },
        },
        richText: {
            nodeViews: {
                image: pictureView(files),
                table_cell: cellView('td'),
                table_header: cellView('th'),
            },
        },
        menuItems: () => (files.size === 0 ? [] : [{
            name: 'documentFiles',
            priority: 15,
            entries: [window.stacksEditor.makeMenuDropdown(
                'Image',
                'Insert file',
                'insert-file-dropdown',
                () => true,
                () => false,
                ...Array.from(files.values(), fileEntry),
            )],
        }]),
    });

    /**
     * Draw the editor in place of a text area.
     *
     * @param {HTMLTextAreaElement} textarea
     */
    const draw = (textarea) => {
        const library = window.stacksEditor;
        const form = textarea.form;
        if (!library || !form) {
            return;
        }
        const before = editors.get(textarea);
        const listed = listedNow(textarea);
        const files = filesOf(textarea);
        const label = textarea.labels?.[0] ?? null;
        const holder = document.createElement('div');
        holder.className = 'mh-editor';
        holder.setAttribute('data-testid', 'documentEditor');
        textarea.after(holder);
        let editor;
        try {
            editor = new library.StacksEditor(holder, textarea.value, {
                defaultView: library.EditorType.RichText,
                parserFeatures: {
                    html: false,
                    tables: false,
                    extraEmphasis: false,
                    snippets: false,
                    tagLinks: { validate: () => false, disableMetaTags: true },
                    validateLink: (address) => allowed(files, address),
                },
                imageUpload: { handler: null },
                elementAttributes: label !== null && label.id !== '' ? { ariaLabelledby: label.id } : { ariaLabel: 'Text' },
                editorPlugins: [documentPlugin(files)],
            });
        } catch (failure) {
            holder.remove();
            throw failure;
        }
        textarea.hidden = true;
        // What the editor holds once drawn is its own writing of the text, which may differ from the text as
        // loaded (a blank line between blocks, escapes) though nobody touched it. The text area is written
        // only where the editor now holds something else, so an untouched text is sent exactly as loaded. An
        // editor drawn again for a new list of files keeps the first drawing's baseline.
        const state = { holder, editor, listed, loaded: before?.loaded ?? editor.content, original: before?.original ?? textarea.value };
        editors.set(textarea, state);
        const written = () => {
            const current = editors.get(textarea) ?? state;
            const content = current.editor.content;

            return content === current.loaded ? current.original : content;
        };
        // Each change of the editor, typed, pasted or made by its toolbar, changes what it draws: once a
        // frame the text area is written where it now differs, and raises input as a typed field would.
        // The editor's switch between its two modes is the editor's own and no field of the document: its
        // radio buttons carry a name the editor makes anew at each drawing, so they are taken out of the form
        // they stand in. They are then never sent, and a page that compares its fields with how they were
        // drawn (public/assets/recordHead.js) never reads an editor drawn again as a change.
        const freeSwitch = () => {
            for (const button of holder.querySelectorAll(`input[name^="${SWITCH_NAME}"]:not([form])`)) {
                button.setAttribute('form', '');
            }
        };
        freeSwitch();
        let pending = false;
        const follow = () => {
            pending = false;
            freeSwitch();
            if (editors.get(textarea) !== state) {
                return;
            }
            const value = written();
            if (value !== textarea.value) {
                textarea.value = value;
                textarea.dispatchEvent(new Event('input', { bubbles: true }));
            }
        };
        new MutationObserver(() => {
            if (!pending) {
                pending = true;
                window.requestAnimationFrame(follow);
            }
        }).observe(holder, { subtree: true, childList: true, characterData: true });
        if (before === undefined) {
            if (label !== null) {
                label.addEventListener('click', (event) => {
                    event.preventDefault();
                    editors.get(textarea)?.editor.focus();
                });
            }
            form.addEventListener('submit', (event) => {
                if (event.target === form) {
                    textarea.value = written();
                }
            });
            form.addEventListener('formdata', (event) => {
                for (const name of Array.from(new Set(event.formData.keys()))) {
                    if (name.startsWith(SWITCH_NAME)) {
                        event.formData.delete(name);
                    }
                }
            });
        }
        // Every press with Ctrl or Cmd held inside the editing surface is stopped, wherever it lands: the
        // editor opens a link by the place in the text a press reaches, which may be inside a link though
        // the press landed in the line spacing beside it.
        const held = (event) => (event.ctrlKey || event.metaKey) && event.target instanceof Element
            && event.target.closest('.ProseMirror') !== null;
        for (const type of ['mousedown', 'click']) {
            holder.addEventListener(type, (event) => {
                if (held(event)) {
                    event.preventDefault();
                    event.stopPropagation();
                }
            }, true);
        }
    };

    /** Each text area drawn as the editor, with its editor, the list of files it was drawn with and the text it was loaded with. */
    const editors = new WeakMap();

    /**
     * Draw the editor in place of each text area marked for it that is not drawn yet, and draw again, from
     * the text as it now stands, each editor whose list of the document's files changed, so Insert file
     * offers a file added at once and no longer one removed, with nothing typed touched.
     */
    const drawAll = () => {
        document.querySelectorAll('textarea[data-mh-document-editor]').forEach((textarea) => {
            const drawnAs = editors.get(textarea);
            if (drawnAs === undefined) {
                draw(textarea);
            } else if (drawnAs.listed !== listedNow(textarea)) {
                textarea.value = drawnAs.editor.content === drawnAs.loaded ? drawnAs.original : drawnAs.editor.content;
                drawnAs.editor.destroy?.();
                drawnAs.holder.remove();
                draw(textarea);
            }
        });
    };

    drawAll();
    document.addEventListener('mh:parts', drawAll);
    document.addEventListener('mh:modal-shown', drawAll);
})();
