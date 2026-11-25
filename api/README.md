# api

The API contract: `openapi.json`, one OpenAPI 3.1 document that describes every operation. It is generated. `mh api generate` writes it from the server's code, and nobody edits it by hand (`docs/design.md` API-1). To add or change an operation, change its route under `server/routes/api/`, or its controller, form request or resource class, and run the command again. A test fails when the committed file differs from what the command would write. A check fails a change that would break a client built on the last released contract, `openapi.released.json`, which only `mh api release` writes (`docs/design.md` API-2). Until the first release that file is not here, and there is nothing to compare with.

`callerAddressCases.json` holds the cases that every function which works out a caller's address passes, the server's and a frontend's own (`docs/design.md` SEC-54).

The layout of the repository and the rules for everything in this folder are in `docs/codingStandards.md`.

## Looking at it and trying it

Any API client imports `openapi.json` and then lists every operation, with what it takes and what it answers. No client's collection is committed here: it would be a second copy of the contract, and it would drift. A running server shows it as a page to read at `/specification`, every operation by tag with what it declares, and answers the document itself at `GET /api/v1/specification`.

On a development site the API is at `https://server.localhost:8192`, under the development certificate (`dev/README.md`). An operation whose `x-permission` is `public`, and which is not marked `x-firstParty`, needs nothing to call it with. For the rest:

- **A person's token,** sent as `Authorization: Bearer`. Sign in on the frontend as the sample admin and register a client on the admin pages, under Clients, with your API client's own callback address, which must be an https address. The API client then runs OAuth 2's authorization code flow with PKCE at the two addresses `x-signInPages` gives, and the server's sign-in page that it opens takes the sample admin. That token does everything the person may do. For a member's own records alone, a personal token is quicker: make one on the frontend, under Sign-in and security in the account menu, on the Personal tokens tab.
- **The development key,** sent as `MH-Integration-Key`: the value of `MH_FRONTEND_KEY` in `compose.override.yml`. It is the development frontend's own key, so it states a caller's address and passes on sign-ins, and holds no other permission. A key with permissions of its own is made on the admin pages, under Integration keys.

The contract's own description says how each credential travels, and `dev/README.md` says how the development site is run and signed in to.

## What the extensions mean

The file says what OpenAPI has no word for in fields that begin `x-`. Tools that read the file can rely on them.

Every operation carries three, and one or both of the two after them:

| Extension | Value |
|---|---|
| `x-rateLimitClass` | A rate limit class |
| `x-reauthentication` | `none`, `each` or `recent` |
| `x-scopes` | The scopes of token that include the operation. Empty for a public operation |
| `x-permission` | The permission for every record the operation asks, or `public`. Absent where the operation is built in alone |
| `x-builtIn` | Who the operation is built in for, by the permission's mine twin: `for`, a list of relationships or `goodStanding` or `signedIn`, any one of them answered; or `forEach`, a relationship to the record of each path parameter, all at once. Absent where nobody is |

The others:

| Extension | Where | Meaning |
|---|---|---|
| `x-catalogues` | The root | A copy of the catalogues the code holds (`docs/design.md` API-10). Every value another extension carries is in one of them |
| `x-signInPages` | The root | The addresses a client uses to sign a person in: the two addresses of the OAuth 2 standard, and the server's sign-in pages that a client sends a browser to. None of them is an operation (`docs/design.md` API-14) |
| `x-personRecord` | A schema | The record belongs to a person. Every one of its properties carries `x-visibility` |
| `x-visibility` | A property | Its visibility class. An answer carries only the properties whose class the caller may see |
| `x-refusalCodes` | A response | The refusal codes the response can carry |
| `x-alsoAsks` | An operation | The permissions its own code asks beside its own, for some of what it does |
| `x-area`, `x-displayName` | A tag | The area of the permissions its operations ask, and its title on the permission screens |
| `x-freeForm` | A property of a request body or of an answer | Its shape belongs to what it holds, such as one setting's value, and not to this file. In a request body the server checks it against that |
| `x-ownRecords` | An operation | Present, and true, where the permission is one a caller may hold through a relationship on record and the operation acts on the caller's own records alone. Such a caller is then not refused where the path names no record: the operation answers only what is theirs. Where it is absent, a caller who holds the permission only through a relationship is refused where the path names no record |
| `x-firstParty` | An operation | Present, and true, where only a first-party frontend may call the operation: one whose key holds the mark `system.signIn.pass` (`docs/design.md` API-13) |
| `x-namesPerson` | An operation | The operation is about the person its path names. It lists the visibility classes of that person which the caller must see. A caller who does not see them is refused, naming the permission that shows the first |
| `x-secret` | A property of a request body | The value is a secret, or a token an outside system gave. A client keeps it out of its logs and traces |
| `x-opaqueBody` | A request body | The body is stored as it arrives and is not JSON that this file describes. Only the incoming webhook has one |
| `x-rateLimitTarget` | An operation | The operation's limit is also counted by what the call is aimed at, beside its source (`docs/design.md` SEC-7). `by` says what: `field`, the value of the input field `name`; `pathRecord`, the id the path's parameter `name` holds; `caller`, the caller's person, or the caller's address where there is none; `typedAddress`, an address a person typed for their own messages in the field `name`, counted under one count that every operation aimed at that address shares. The number a minute is a setting of the rate limit class, or for a typed address its own |
| `x-firstParty` | An operation | Only a first-party frontend's marked key may call it (`docs/design.md` API-13) |
| `x-secret` | A property of a request body | The value is a secret and is never logged or kept (`docs/design.md` LOG-3) |
| `x-namesPerson` | An operation | Its path names a person. It lists the visibility classes of that person a caller must see, and a caller who may not see them is refused |

Beside JSON, an operation's body or answer may be one of three other types, each written in plain OpenAPI:

| Type | Where | Meaning |
|---|---|---|
| A file sent | A request body of `application/octet-stream`, a binary string | The body is the file's bytes and nothing else. Its type is decided from its bytes, and what it is called or said to be is never read. It is sent by a PUT, or a POST |
| A file answered | A response of `*/*`, a binary string | The answer is a stored file's bytes, of the type they are, sent as an attachment (`Content-Disposition`), never to be sniffed (`X-Content-Type-Options`), in a sandbox (`Content-Security-Policy`) and never to be stored (`Cache-Control: no-store`) |
| A form sent | A request body of `application/x-www-form-urlencoded` | The body is a form of the fields its schema names, each of them text, for a caller that cannot send JSON. A POST may take one field in its query instead of its body, which the operation's parameters name; it is refused sent in the body, as a field of the body is refused sent in the query |
| What a caller says of itself | The `User-Agent` header of any call, as `name/1.4.0` | Not a body: the first product of the header, a name of at most 64 characters and a version of at most 32, each of letters, digits and ``!#$%&'*+-.^_`|~``. For a call with an integration key the server keeps the last one, at most once a minute, and shows it to admins as the key's `clientName` and `clientVersion`. A header that does not fit is kept as none, and the call is answered all the same |

An operation that is refused without an `Idempotency-Key` names the header as required among its parameters, and is refused `idempotencyKeyNeeded` without it.

A permission's row in `x-catalogues` says how it is held: its area, resource and action, where a screen draws it (`row` and `column`, or `tick`), whether it is built in and for whom (`builtIn`, `builtInFor`, and `relationshipsUnder18` for those that hold only under 18), whether it reads the personal data of more than one person, whether a person holds it by being in good standing (`heldInGoodStanding`), and the types of record a holding of it may be limited to (`mayBeLimitedTo`).
