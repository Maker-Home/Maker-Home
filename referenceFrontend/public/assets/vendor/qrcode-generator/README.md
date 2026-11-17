# qrcode-generator

The QR code encoder the badge page draws a member's badge with, on the phone itself (`public/assets/portal/badge.js`). It is one plain script with no dependency, which defines one function, `qrcode`. The file is committed exactly as the package publishes it and is never edited.

| | |
|---|---|
| Package | `qrcode-generator` |
| Version | 2.0.4 |
| From | `https://registry.npmjs.org/qrcode-generator/-/qrcode-generator-2.0.4.tgz` |
| Integrity | `sha512-mZSiP6RnbHl4xL2Ap5HfkjLnmxfKcPWpWe/c+5XxCuetEenqmNFf1FH/ftXPCtFG5/TDobjsjz6sSNL0Sr8Z9g==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/qrcode.js`, nothing else |
| License | MIT, in `LICENSE` beside it. The package ships no licence file, so the text is the one in the package's own repository, `https://github.com/kazuhikoarase/qrcode-generator` |

Only the encoder's modules are read: the page builds the drawing itself with DOM methods, and the encoder's functions that write markup as text are never called.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the file, and change the version and the integrity here. Then run the browser tests of the badge page.
