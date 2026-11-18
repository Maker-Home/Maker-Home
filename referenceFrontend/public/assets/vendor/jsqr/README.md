# jsQR

The QR code decoder the teaching card reads a code from the phone's camera with, where the browser has no reader of its own (`public/assets/portal/scan.js`). It is one plain script with no dependency, which defines one function, `jsQR`. The card's script loads it only where the browser's own reader is missing. The file is committed exactly as the package publishes it and is never edited.

| | |
|---|---|
| Package | `jsqr` |
| Version | 1.4.0 |
| From | `https://registry.npmjs.org/jsqr/-/jsqr-1.4.0.tgz` |
| Integrity | `sha512-dxLob7q65Xg2DvstYkRpkYtmKm2sPJ9oFhrhmudT1dZvNFFTlroai3AWSpLey/w5vMcLBXRgOJsbXpdN9HzU/A==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/jsQR.js`, nothing else |
| License | Apache-2.0, in `LICENSE` beside it, as the package ships it |

Only the decoder's one function is called, on the pixels of a frame drawn to a canvas that is not on the page.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the file and the licence, and change the version and the integrity here. Then run the browser tests of the roster's parts.
