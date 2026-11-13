# Tabler

The built stylesheet of the Tabler dashboard kit, which is built on Bootstrap 5 (`docs/design.md` D168, D190), for the server's sign-in pages, so that they look like the reference frontend in the kit's dark theme. The server and the frontend share no code, so each has its own copy. The file is committed exactly as the kit publishes it and is never edited: what the sign-in pages change is set over it in `public/assets/signIn.css`.

| | |
|---|---|
| Package | `@tabler/core` |
| Version | 1.7.5 |
| From | `https://registry.npmjs.org/@tabler/core/-/core-1.7.5.tgz` |
| Integrity | `sha512-lqR2kfrxvH6q0fESm4ABJk3lhUJGQ/tBtiNi4oSCvDgMNljStTLpY38F+e5EtaUqufpbZq8MIxN94QK8cTApAA==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/css/tabler.min.css`, nothing else |
| License | MIT, in `LICENSE` beside it, with the copyright lines the file itself carries |

Not taken: the kit's script, since the sign-in pages run no script at all; the theme script, which keeps a theme choice in browser storage; the kit's other stylesheets; the libraries under `dist/libs/`; the pictures; the right-to-left and module builds; the sources; the icon font; the source map.

To move to another version, do it in the same change as the frontend's copy (`referenceFrontend/public/assets/vendor/tabler/README.md`), so the two stay one version: replace the file, change the version and the integrity here, and run the browser tests of the sign-in pages (`mh test e2e signIn`).
