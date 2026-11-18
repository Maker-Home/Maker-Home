# Driver.js

The library that draws a page's guided tour (`docs/design.md` POR-21): it dims the page, lights one control, and shows the step's popover beside it, with the keys, the focus and a live region for a screen reader. It is one plain script with no dependency, which defines `driver.js.driver`, and its stylesheet. Only the frontend's own `public/assets/tour.js` calls it, and it is loaded only by a page that draws `<x-tour>`. The files are committed exactly as the package publishes them and are never edited.

| | |
|---|---|
| Package | `driver.js` |
| Version | 1.14.0 |
| From | `https://registry.npmjs.org/driver.js/-/driver.js-1.14.0.tgz` |
| Integrity | `sha512-BnCFuNU8QO2rrYiDra43Ortx6D6chqMvEMF1q3fWQfsC3xNyCX4T1P1vZDTXTxGdtcXh2v5r11hxSpNLF3DJVw==`, as the registry publishes it, checked against the downloaded file |
| Files | `dist/driver.js.iife.js` and `dist/driver.css`, nothing else |
| License | MIT, in `LICENSE` beside it, the package's own |

It talks to no address and keeps nothing. `tour.js` gives it no markup: each popover's title and text are filled with `textContent`.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the two files and the licence, and change the version and the integrity here. Then run the browser spec of the kit's tour page.
