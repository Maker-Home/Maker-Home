# Tabler

The built stylesheet and script of the Tabler dashboard kit, which is built on Bootstrap 5 (`docs/design.md` D168). Bootstrap's script and Popper are inside `tabler.min.js`. The files are committed exactly as the kit publishes them and are never edited: what MakerHome changes is set over them in `public/assets/app.css`.

| | |
|---|---|
| Package | `@tabler/core` |
| Version | 1.7.5 |
| From | `https://registry.npmjs.org/@tabler/core/-/core-1.7.5.tgz` |
| Integrity | `sha512-lqR2kfrxvH6q0fESm4ABJk3lhUJGQ/tBtiNi4oSCvDgMNljStTLpY38F+e5EtaUqufpbZq8MIxN94QK8cTApAA==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/css/tabler.min.css` and `dist/js/tabler.min.js`, nothing else |
| License | MIT, in `LICENSE` beside them, with the copyright lines the files themselves carry |

Not taken, as `docs/codingStandards.md` Pages says: the theme script, which keeps a theme choice in browser storage; the kit's other stylesheets; the libraries under `dist/libs/`; the pictures; the right-to-left and module builds; the sources; the icon font. Each file's source map is not taken either, so a browser's developer tools say the map is missing.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the two files, and change the version and the integrity here. Then run the browser tests of the component page (`/components`), which prove the kit still meets the project's needs.
