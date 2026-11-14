# api

The API contract: `openapi.json`, one OpenAPI 3.1 document that describes every operation. It is generated. `mh api generate` writes it from the server's code, and nobody edits it by hand (`docs/design.md` API-1). To add or change an operation, change its route under `server/routes/api/`, or its controller, form request or resource class, and run the command again. A test fails when the committed file differs from what the command would write. A check fails a change that would break a client built on the last released contract, `openapi.released.json`, which only `mh api release` writes (`docs/design.md` API-2).

The layout of the repository and the rules for everything in this folder are in `docs/codingStandards.md`.

## What the extensions mean

The file says what OpenAPI has no word for in fields that begin `x-`. Tools that read the file can rely on them.

Every operation carries four:

| Extension | Value |
|---|---|
| `x-permission` | A permission key, or `public` |
| `x-rateLimitClass` | A rate limit class |
| `x-freshProof` | `none`, `each` or `recent` |
| `x-scopes` | The scopes of token that include the operation. Empty for a public operation |

The others:

| Extension | Where | Meaning |
|---|---|---|
| `x-catalogues` | The root | A copy of the catalogues the code holds (`docs/design.md` API-10). Every value another extension carries is in one of them |
| `x-signInPages` | The root | The addresses a client uses to sign a person in: the two addresses of the OAuth 2 standard, and the server's sign-in pages that a client sends a browser to. None of them is an operation (`docs/design.md` API-14) |
| `x-personRecord` | A schema | The record belongs to a person. Every one of its properties carries `x-visibility` |
| `x-visibility` | A property | Its visibility class. An answer carries only the properties whose class the caller may see |
| `x-refusalCodes` | A response | The refusal codes the response can carry |
| `x-freeForm` | A property of a request body or of an answer | Its shape belongs to what it holds, such as one setting's value, and not to this file. In a request body the server checks it against that |
| `x-ownRecords` | An operation | Present, and true, where the permission is one a caller may hold through a relationship on record and the operation acts on the caller's own records alone. Such a caller is then not refused where the path names no record: the operation answers only what is theirs. Where it is absent, a caller who holds the permission only through a relationship is refused where the path names no record |
| `x-opaqueBody` | A request body | The body is stored as it arrives and is not JSON that this file describes. Only the incoming webhook has one |
| `x-rateLimitTarget` | An operation | The operation's limit is also counted by what the call is aimed at, beside its source (`docs/design.md` SEC-7). `by` says what: `field`, the value of the input field `name`; `pathRecord`, the id the path's parameter `name` holds; `caller`, the caller's person, or the caller's address where there is none; `typedAddress`, an address a person typed for their own messages in the field `name`, counted under one count that every operation aimed at that address shares. The number a minute is a setting of the rate limit class, or for a typed address its own |

Beside JSON, an operation's body or answer may be one of three other kinds, each written in plain OpenAPI:

| Kind | Where | Meaning |
|---|---|---|
| A file sent | A request body of `application/octet-stream`, a binary string | The body is the file's bytes and nothing else. Its type is decided from its bytes, and what it is called or said to be is never read. It is sent by a PUT, or a POST |
| A file answered | A response of `*/*`, a binary string | The answer is a stored file's bytes, of the type they are, sent as an attachment (`Content-Disposition`), never to be sniffed (`X-Content-Type-Options`), in a sandbox (`Content-Security-Policy`) and never to be stored (`Cache-Control: no-store`) |
| A form sent | A request body of `application/x-www-form-urlencoded` | The body is a form of the fields its schema names, each of them text, for a caller that cannot send JSON. A POST may take one field in its query instead of its body, which the operation's parameters name; it is refused sent in the body, as a field of the body is refused sent in the query |

An operation that is refused without an `Idempotency-Key` names the header as required among its parameters, and is refused `idempotencyKeyNeeded` without it.

A permission's row in `x-catalogues` says how it is held: its area and level, the relationships on record that also give it on one record, whether it is for a person only, whether it reads the personal data of more than one person, whether a person holds it by being in good standing (`heldInGoodStanding`), and the kinds of record a holding of it may be limited to (`mayBeLimitedTo`).
