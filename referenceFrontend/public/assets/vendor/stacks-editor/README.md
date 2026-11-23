# Stacks-Editor

The editor a document's text is written in: rich text, with a switch to the Markdown it is kept as. It is one plain script, which defines `window.stacksEditor`, and its stylesheet. Only the frontend's own `public/assets/documentEditor.js` calls it, and it is loaded only by the page that edits a document's text. The files are committed exactly as the package publishes them and are never edited.

| | |
|---|---|
| Package | `@stackoverflow/stacks-editor` |
| Version | 1.1.0 |
| From | `https://registry.npmjs.org/@stackoverflow/stacks-editor/-/stacks-editor-1.1.0.tgz` |
| Integrity | `sha512-ZvXy6QzKVFMQ/i2knf2V9qNUacgkEbqRcWOvjlDSK1B2olfK2Sx00LELe009AeP2WM5TE+gSC3cMDKbosyvrMQ==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/app.bundle.js` and `dist/styles.css`, nothing else |
| SHA-256 of `app.bundle.js` | `3971813d167bec576a0321c7cfa61fc9a42dccc621465a7416e563885c9acc0b` (629,583 bytes) |
| SHA-256 of `styles.css` | `9d52574f5edc75143c3de2de01f689f354ad3578a363f78cbfa3140ddc7c26fb` (37,887 bytes) |
| License | MIT, in `LICENSE` beside it, the package's own `LICENSE.md` |

The package's stylesheet reads variables that only its vendor's design system defines, and that design system is not taken: `public/assets/documentEditor.css` defines them, and styles the classes the editor writes, under the editor's own container. `documentEditor.js` turns the picture upload off, which would otherwise send a picture to an address on the frontend, and turns off the parts of Markdown a document does not hold.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the two files and the licence, and change the version, the integrity and the two SHA-256 values here. Read the release notes for changed options, then run the browser spec of the editor's page.
