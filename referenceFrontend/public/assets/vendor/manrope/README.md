# Manrope

The font the header writes the organization's name in, beside the logo or the mark (`public/assets/app.css`, `.mh-header__name`). It is one variable font file, which holds every weight from 200 to 800 and the Latin letters. A name in another script is drawn in the font the rest of the page uses. The file is committed exactly as the package publishes it and is never edited, and the frontend serves it itself, so a page fetches nothing from another address.

| | |
|---|---|
| Package | `@fontsource-variable/manrope` |
| Version | 5.3.0 |
| From | `https://registry.npmjs.org/@fontsource-variable/manrope/-/manrope-5.3.0.tgz` |
| Integrity | `sha512-6D5dgokHsWDDMtmXHznKa0hK229NN+1a4BLPmUCLqcO1Pw5EEhWY5RFt0AcXnVRAljFFPfRtLkJePQj6LSsV6g==`, as the registry publishes it, checked against the downloaded file |
| Files | `files/manrope-latin-wght-normal.woff2`, nothing else. Its SHA-256 is `a30ddcd349703aff7464c34bef3fffdff405ee50c113440d7c8693c02d210972` |
| License | SIL Open Font License 1.1, in `LICENSE` beside it, as the package ships it |

Not taken: the package's stylesheets, and the files of the other scripts (Cyrillic, Greek, Vietnamese and the extended Latin letters). The one `@font-face` rule is the frontend's own, in `public/assets/app.css`.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the file and the licence, and change the version, the integrity and the checksum here. Then look at the header in both themes.
