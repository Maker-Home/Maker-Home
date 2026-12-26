# api

The API contract: `openapi.json`, one OpenAPI 3.1 document that describes every operation. `mh api generate` writes it from the server's code, and nobody edits it by hand (API-1). To change an operation, change its route under `server/routes/api/`, or its controller, form request or resource class, and run the command again.

A test fails when the committed file differs from what the command would write. A check fails a change that would break a client built on the last released contract, `openapi.released.json`, which only `mh api release` writes (API-2). Until the first release that file is not here.

`callerAddressCases.json` holds the cases that every function which works out a caller's address passes, the server's and a frontend's own (SEC-54).

The layout of the repository and the rules for everything in this folder are in `docs/codingStandards.md`.

## Looking at it and trying it

Any API client imports `openapi.json` and then lists every operation, with what it takes and what it answers. No client's collection is committed here: it would be a second copy of the contract, and it would drift. A running server shows it as a page to read at `/specification`, every operation by tag with what it declares, and answers the document itself at `GET /api/v1/specification`.

On a development site the API is at `https://server.localhost:8192`, under the development certificate (`dev/README.md`). An operation whose `x-permission` is `public`, and which is not marked `x-firstParty`, needs nothing to call it with. For the rest:

- **A personal token,** sent as `Authorization: Bearer`. Make one on the frontend: Sign-in and security in the account menu, then the Personal tokens tab. It does everything its person may do.
- **A person's token through OAuth 2,** sent the same way. Register your API client on the admin pages under System, Apps, with its https callback address. It then runs the authorization code flow with PKCE at the two addresses `x-signInPages` gives, and the sign-in page it opens takes the sample admin.
- **An API key,** sent as `MH-Integration-Key`. An admin makes one under System, API keys, and gives it its permissions. The development frontend's own key, `MH_FRONTEND_KEY` in `compose.override.yml`, passes on sign-ins and holds no other permission.

The contract's own description says how each credential travels, and `dev/README.md` says how the development site is run and signed in to.

## What the extensions mean

The file says what OpenAPI has no word for in fields that begin `x-`. Tools that read the file can rely on them.

Every operation carries three, and one or both of the two after them:

| Extension | Value |
|---|---|
| `x-rateLimitClass` | A rate limit class |
| `x-reauthentication` | `none`, `each`, `recent` or `recentForOthers`, from the catalogue `reauthentication` |
| `x-scopes` | The scopes of token that include the operation. Empty for a public operation |
| `x-permission` | The permission for every record the operation asks, or `public`. Absent where the operation is built in alone |
| `x-builtIn` | Who the operation is built in for, by the permission's mine twin: `for`, a list of relationships or `goodStanding` or `signedIn`, any one of them answered; or `forEach`, a relationship to the record of each path parameter, all at once. Absent where nobody is |

The others:

| Extension | Where | Meaning |
|---|---|---|
| `x-catalogues` | The root | A copy of the catalogues the code holds (API-10): the areas, relationships, built-in holders, permissions and their rows, verbs, rate limit classes, reauthentication, credential changes, scopes, visibility classes, hooks, task lists, refusal codes, hardware types and hardware layouts. Every value another extension carries is in one of them |
| `x-signInPages` | The root | The addresses a client uses to sign a person in: the two addresses of the OAuth 2 standard, and the server's sign-in pages that a client sends a browser to. None of them is an operation (API-14) |
| `x-personRecord` | A schema | The record belongs to a person. A property in a visibility class carries `x-visibility`; one without goes with the record to whoever is given it (SEC-10) |
| `x-visibility` | A property | Its visibility class. An answer carries only the properties whose class the caller may see |
| `x-refusalCodes` | A response | The refusal codes the response can carry |
| `x-alsoAsks` | An operation | The permissions its own code asks beside its own, for some of what it does |
| `x-area`, `x-displayName` | A tag | The area of the permissions its operations ask, and its title on the permission screens |
| `x-freeForm` | A property of a request body or of an answer | Its shape belongs to what it holds, such as one setting's value, and not to this file. In a request body the server checks it against that |
| `x-ownRecords` | An operation | True where a caller who holds the permission only through a relationship on record may call it with no record in the path, and is answered only what is theirs. Without it, such a caller is refused there |
| `x-firstParty` | An operation | Present, and true, where only a first-party frontend may call the operation: one whose key holds the mark `system.signIn.pass` (API-13) |
| `x-namesPerson` | An operation | The operation is about the person its path names. It lists the visibility classes of that person which the caller must see. A caller who does not see them is refused, naming the permission that shows the first |
| `x-secret` | A property of a request body | The value is a secret, or a token an outside system gave. A client keeps it out of its logs and traces |
| `x-opaqueBody` | A request body | The body is stored as it arrives and is not JSON that this file describes. Only the incoming webhook has one |
| `x-rateLimitTarget` | An operation | The limit is also counted by what the call is aimed at, beside its source (SEC-7). `by` says what: `field` or `typedAddress`, the value of the input field `name`; `pathRecord`, the id in the path's parameter `name`; `caller`, the caller's person, or their address where there is none, counted by the number of the rate limit setting `setting` where it names one, in place of its class's |
| `x-ifMatch` | An operation | A write's version tag (API-26). `of` names the path parameter of the record whose tag the write takes in `If-Match`, and `readOperationId` the read whose answer, or whose row, gives that tag; `shapes`, where the record is given in several, the schemas any of whose tags it takes, in the order they are tried. A write that takes no tag says why in `none`: `makesRecord`, `setMember`, `safeToRepeat`, `namesNoRecord`, `ownCredential` or `lastWriteWins` |
| `x-credentialChange` | An operation | The credential the operation changes, from the catalogue `credentialChanges`: `password`, `signInAddress`, `secondFactor` or `tokenOrKey` |
| `x-countsMarkedResponses` | An operation | True where the operation also counts against its rate limit class's failures an ordinary answer that it says is a failure |
| `x-includable` | An operation | A read's includes, by name: each one's `type`, `list` or `object`, its permission, reauthentication and scopes, and the most statements it reads; a list's `size` and `listOperationId`, the list that goes on from it. A client asks for them by `include` |
| `x-shownWith` | A query parameter or a property | The permissions, any one of which a caller holds to be given it or to filter by it |
| `x-references` | A property | The type of record the reference or id names |
| `x-readAlone` | A property | Given on the read of the record alone, and left out of a row of its list |
| `x-visibleOutsideClass` | A property of a person's record | To whom it is also given beyond its visibility class, in words |

Beside JSON, an operation's body or answer may be one of these other types, each written in plain OpenAPI:

| Type | Where | Meaning |
|---|---|---|
| A file sent | A request body of `application/octet-stream`, a binary string | The body is the file's bytes and nothing else. Its type is decided from its bytes, and what it is called or said to be is never read. It is sent by a PUT, or a POST |
| A file answered | A response of `*/*`, a binary string | A stored file's bytes, of the type they are, sent as an attachment, never to be sniffed, in a sandbox and never to be stored |
| A text document answered | A response of `text/plain`, `text/calendar` or `text/xml` | A document in that type's own format and not JSON: a calendar feed, a hardware release's statement, or the reply an incoming webhook gives its sender |
| A form sent | A request body of `application/x-www-form-urlencoded` | A form of the fields its schema names, each of them text, for a caller that cannot send JSON. A POST may take one field in its query instead, which the operation's parameters name |
| What a caller says of itself | The `User-Agent` header of any call, as `name/1.4.0` | A name of at most 64 characters and a version of at most 32. For a call with an API key the server keeps the last one, at most once a minute, and shows it as the key's `clientName` and `clientVersion`. A header that does not fit is kept as none |

An operation that is refused without an `Idempotency-Key` names the header as required among its parameters, and is refused `idempotencyKeyNeeded` without it.

A permission's row in `x-catalogues` says how it is held: its area, resource and action, where a screen draws it (`row` and `column`, or `tick`), and whether it is built in and for whom (`builtIn`, `builtInFor`, `relationshipsUnder18`).

It also says whether it reads more than one person's data, whether good standing gives it (`grantedInGoodStanding`), and what a holding may be limited to (`mayBeLimitedTo`).
