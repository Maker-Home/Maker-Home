# Redoc

The viewer the admin's API documentation page draws the API's contract with (`docs/design.md` API-9). It is one script, loaded as a module, that finds the page's `<redoc>` element and draws the contract its `spec-url` names. The file is committed exactly as the package publishes it and is never edited.

| | |
|---|---|
| Package | `redoc` |
| Version | 3.1.0 |
| From | `https://registry.npmjs.org/redoc/-/redoc-3.1.0.tgz` |
| Integrity | `sha512-hYsN0ABpoDAPE2+A+mNvs6DDTzhPlJaIeJK2jCFgvxtiXHpWzBXqNBWWKUNq/VLBMZGnyT4qiQnODVWEX031uQ==`, as the registry publishes it, checked against the downloaded file |
| Files | `bundles/redoc.standalone.js`, nothing else |
| SHA-256 of the file | `d99813b04c68d5f80585c2f1319ed16b16dca2a84f32cf1b5e105a713567562b` |
| License | MIT, in `LICENSE` beside it, the package's own |

The viewer reports how it is used to its maker unless told not to. The page turns that off with the element's `disable-telemetry="true"`, and the page's content security policy refuses every other host in any case. `sanitize="true"` makes it remove markup in the contract that could run a script.

To move to another version: download the new tarball from the registry, check it against the `dist.integrity` the registry gives for that version, replace the file, and change the version, the integrity and the SHA-256 here. Read the release notes for what it reports and which options changed. Then run the browser tests of the API documentation page.
