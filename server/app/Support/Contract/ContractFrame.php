<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The parts of the API contract that are not operations (docs/design.md API-1, D153): the document's
 * information, its server, its tags, its two security schemes, and the headers, parameters, answers
 * and schemas that every operation shares. The generator writes the operations, the schemas they
 * declare, and the catalogues around these; nothing here is inferred from code.
 *
 * An operation's tag is the folder of its controller, and a tag must be one of {@see TAGS}, which holds
 * every tag with what it covers, those no operation carries yet included. The contract lists only the
 * tags an operation carries, in this order.
 */
final readonly class ContractFrame
{
    /** The OpenAPI version the contract is written in. */
    public const string OPENAPI = '3.1.0';

    /** The shared answer to a request that does not match the contract. */
    public const string MALFORMED = 'malformed';

    /** The shared answer to a call with no credential, or one that is unknown, ended or run out. */
    public const string NO_CREDENTIAL = 'noCredential';

    /** The shared answer to a caller who may not use the operation. */
    public const string NOT_PERMITTED = 'notPermitted';

    /** The shared answer for a record that does not exist or is not the caller's. */
    public const string NOT_FOUND = 'notFound';

    /** The shared answer to a caller over a rate limit. */
    public const string OVER_LIMIT = 'overLimit';

    /** The shared schema of every refusal. */
    public const string REFUSAL_SCHEMA = 'refusal';

    /** The shared schema of every id. */
    public const string ID_SCHEMA = 'id';

    /** The shared parameter of the address a frontend states. */
    public const string CALLER_ADDRESS = 'callerAddress';

    /** The shared parameter of the key that makes a call safe to repeat. */
    public const string IDEMPOTENCY_KEY = 'idempotencyKey';

    /** The shared parameters of a page of a list. */
    public const array PAGE_PARAMETERS = ['cursor', 'limit'];

    /** The shared headers. */
    public const string NO_STORE = 'noStore';

    /** The header of the id of the request. */
    public const string REQUEST_ID = 'requestId';

    /** The document's description: what holds for every operation. */
    public const string DESCRIPTION = <<<'TEXT'
Every capability of the member system is an operation here before it is a screen (P1, API-1).
The reference frontend uses only these operations (P2, API-8).

**Paths and versions.** Paths start `/api/v1`. Within a version the API only grows. Removing a
field or changing what one means is a new version (API-2). So a client ignores a property or
an enum value it does not know. Names are lowerCamelCase. A primary id travels in the path.
A GET never changes state.

**How long a version keeps working** (APP-2, API-2). When a new version is announced, the
version it replaces keeps working, unchanged, for twelve months from the day of that
announcement. Only then is it switched off.

**Formats.** JSON. Times are UTC in ISO 8601. A day is an ISO 8601 date. Money is an integer
count of minor units with an ISO 4217 currency code. Durations are seconds (API-6).

**Ids.** Every id is a long random string. It is never a counter and never a database key
(SEC-10). A person's id is their one stable id (SSO-12).

**Lists** are paged by cursor: an answer carries `items` and `nextCursor`, and `nextCursor`
is null on the last page. A list is filtered and sorted only on the fields it declares, and
only on fields the caller may see (API-5).

**Refusals.** Every refusal is the one envelope, `{"error": {"code", "message", "devMessage",
"fields"}}` (API-3). The statuses are 400 malformed, 401 no credential, 403 the caller may not
use the operation, 404 not found, 409 conflict, 422 refused by a rule and 429 over the limit.
A record that is not the caller's is answered 404, exactly as one that does not exist
(SEC-10). The codes are `x-catalogues.refusalCodes`, and each response names the codes it
can carry in `x-refusalCodes`.

**Input.** A request is checked against this specification before any code acts on it. What
is not described here is refused, not ignored (SEC-17).

**Credentials** (design section 5.3). A person's token is a signed token and travels as `Authorization: Bearer`.
A personal token travels the same way. An integration key travels in `MH-Integration-Key`.
A frontend presents its own key on every call: alone for a public operation, beside the
person's token for a signed-in one (API-17). It states the address of the person it is
calling for in `MH-Caller-Address`, and the API believes that header from such a key and from
nothing else (SEC-54). It presents its key and states the browser's address at the token
address too, beside its client secret, and the limit there is counted by that address (R109). The API never accepts a cookie as a credential (API-16). No operation
accepts a password or a second factor: those are typed only on the server's own sign-in
pages (API-13, `x-signInPages`). A client gets a person's token by the OAuth 2
authorization code flow with PKCE, at the two addresses `x-signInPages` gives (API-14). Those
two addresses follow OAuth's own names and are not operations of this API.

**What every operation declares** (API-10). Four extensions, each drawing its value from
`x-catalogues`:

- `x-permission`: a key from `permissions`, or `public`.
- `x-rateLimitClass`: a key from `rateLimitClasses`.
- `x-freshProof`: `none`, `each` or `recent`, from `freshProof`.
- `x-scopes`: the scopes of token that include the operation, from `scopes`. A public
  operation consults no scope and lists none. A call made with a key alone consults none.

The API layer enforces all four before the operation's own code runs (SEC-47).

**Fields of a person.** Every property of a record that belongs to a person carries
`x-visibility`, a key from `visibilityClasses`. An answer carries only the properties whose
class the caller may see (SEC-10). Such a schema is marked `x-personRecord`.

**Safe to retry.** A POST that moves money, creates a registration or sends a message accepts
an `Idempotency-Key` header and answers a repeat with the first result (API-4).

**Nothing private is stored along the way.** Every answer to a signed-in caller or a key
carries `Cache-Control: no-store` (SEC-62). Every answer carries `MH-Request-Id`, the id that
ties the request to its log lines and audit entries (LOG-2). A frontend may send the id of its
own request in the same header: from a frontend's key, and in the shape of an id, the server
keeps it in its log beside its own, so one click can be followed through both logs.

**Origins** (SEC-49). The origin rule is a courtesy to browsers and stops no request. Any
origin may read the answer of a public operation, which carries `Access-Control-Allow-Origin: *`
(EVT-16). The answer of an operation that takes a credential carries no such header, so no
page of another site can read it (API-16).

TEXT;

    /** The document's information, its license among it, but for its description. */
    public const array INFO = [
        'title' => 'MakerHome API',
        'version' => '1',
        'summary' => 'The published API of MakerHome, the member system. Version 1.',
        'license' => [
            'name' => 'GNU Affero General Public License, version 3 or any later version',
            'identifier' => 'AGPL-3.0-or-later',
        ],
    ];

    /** The server the API is on. */
    public const array SERVERS = [
        [
            'url' => 'https://{serverHost}',
            'description' => 'The server\'s host name, which serves the API and the sign-in pages (SEC-19). It is set at install.',
            'variables' => [
                'serverHost' => [
                    'default' => 'server.example.org',
                    'description' => 'The server\'s host name.',
                ],
            ],
        ],
    ];

    /** Every tag, in the order the contract lists them, with what each covers. */
    public const array TAGS = [
        'signIn' => 'Tokens, sign-in sessions, personal tokens, fresh proof and registered clients (design sections 5.3 and 15.3).',
        'people' => 'The people on record, their households and guardians (design section 7).',
        'memberships' => 'Plans, memberships, paid-through dates and standing, as records (MEM-3, MEM-6, MEM-11).',
        'roles' => 'Permissions, roles and who holds them (design section 13.3).',
        'queues' => 'What needs a person (design section 13.1).',
        'messages' => 'The catalogue of notifications, the record of messages sent, and a person\'s chat account (design section 14).',
        'integrationKeys' => 'Named keys for callers that are not people, and the health of each (API-22, INT-14).',
        'providers' => 'The provider registry (design section 6.1).',
        'hooks' => 'Outgoing webhook subscriptions and their delivery log, and incoming webhooks (design section 6.4).',
        'jobs' => 'Scheduled jobs, their runs and the job queue (design section 5.5, OPS-12).',
        'audit' => 'The audit trail and the logs (design section 15.8).',
        'rateLimits' => 'What is being limited, and blocked addresses (SEC-7).',
        'settings' => 'System settings (OPS-9, OPS-16).',
        'imports' => 'Import runs and their comparisons (MIG-2, MIG-3).',
        'system' => 'Health, the published specification and what the organization calls itself (OPS-4, API-9, OPS-9).',
        'ledger' => 'Invoices, their lines, payments, credits and the corrections of each (PAY-5, PAY-12).',
        'pricing' => 'The price quote, discount codes and the tax table (PAY-17, PAY-65 to PAY-72, INT-10).',
        'agreements' => 'Agreements, their versions and who has signed which (AGR-1 to AGR-3, AGR-5, AGR-8).',
        'payments' => 'Saved payment methods and the charges made with them (PAY-1 to PAY-4, PAY-45 to PAY-51).',
        'checkouts' => 'Paying with a payment provider\'s own fields or pages: starting, completing and retrying a checkout (design section 8.2).',
        'checkoutGuard' => 'The guard in front of public payment forms: attempts counted, a challenge, a pause (SEC-12, SEC-15).',
        'links' => 'Single-purpose links exchanged for a token of one scope (SEC-32, API-19, API-20).',
        'mailingLists' => 'Mailing lists, subscriptions and unsubscribes (MSG-3, MSG-5, MSG-11).',
        'directory' => 'The member directory and the profile fields a member fills in (DIR-1 to DIR-5, POR-9).',
        'pages' => 'Pages for an audience, and their files (CNT-1 to CNT-6).',
        'reports' => 'The catalogue of reports, running them for any date, saved views and schedules (REP-1 to REP-9).',
        'claims' => 'Claiming a record the move brought, and the invitations to (MIG-4).',
        'services' => 'Extra services and their units (SVC-1, SVC-12).',
        'serviceHoldings' => 'Who holds an extra service, taking one and ending one (SVC-2 to SVC-8).',
        'serviceWaits' => 'Waiting for a unit of an extra service, offers and included units (SVC-10, SVC-11).',
        'billing' => 'A payer\'s account, the billing day and the billing runs (PAY-6 to PAY-8, PAY-32, PAY-33).',
        'membershipChanges' => 'Changing a plan, pausing, resuming, canceling and the people a membership covers (MEM-2, MEM-7 to MEM-9).',
        'recovery' => 'Cases of failed payments and requests to save a method, as a member reads them (PAY-21 to PAY-31).',
        'recoveryWork' => 'The admins\' work on cases of failed payments and the steps of the sequence (PAY-26, ADM-12).',
        'paymentReports' => 'Refunds, disputes and what the payment companies report (PAY-10, PAY-11, PAY-14).',
        'donations' => 'Donations, one-off and recurring (PAY-18).',
        'joining' => 'Joining online, paid at once, and approving a joining (MEM-4, MEM-5).',
        'legacySubscriptions' => 'Subscriptions a payment company runs itself, the payments they bring and the move to a saved method (PAY-52 to PAY-60).',
        'readIn' => 'Sales and payments read in from outside, reconciliation and the plain file for the books (PAY-14, PAY-15, PAY-61 to PAY-63).',
        'blasts' => 'Blasts to mailing lists, by email, text or a shared place (MSG-4, MSG-7).',
        'channels' => 'Automatic channels at a chat transport, which follow a set of people (SLK-3, SLK-4).',
        'handOvers' => 'A hand-over, in which a person fills in their own forms on a volunteer\'s screen (ADM-10, SEC-33).',
        'shadowBilling' => 'What this system would charge while the import source bills, and how it compares (MIG-15).',
        'billingSwitch' => 'Switching a membership\'s biller, matching saved cards and handing back (MIG-13, MIG-14, MIG-16, MIG-17).',
    ];

    /** How a caller proves who it is. */
    public const array SECURITY_SCHEMES = [
        'personToken' => [
            'type' => 'oauth2',
            'description' => 'A person\'s token: a signed token sent as `Authorization: Bearer`. The server keeps its id and can revoke it. A personal token is sent the same way (API-15, API-18).',
            'flows' => [
                'authorizationCode' => [
                    'authorizationUrl' => '/oauth/authorize',
                    'tokenUrl' => '/oauth/token',
                    'refreshUrl' => '/oauth/token',
                    'scopes' => [
                        'everything' => 'Everything the person may do. What a registered client\'s tokens carry (API-14, API-24).',
                        'personalToken' => 'A personal token. It reads its member\'s own records and acts for the member, with none of the member\'s roles (API-18).',
                    ],
                ],
            ],
        ],
        'integrationKey' => [
            'type' => 'apiKey',
            'in' => 'header',
            'name' => 'MH-Integration-Key',
            'description' => 'A named key for a caller that is not a person (API-22). A frontend\'s key is one of these and is sent on every call the frontend makes, at the token address too (API-17, R109).',
        ],
    ];

    /** The headers answers share. */
    public const array HEADERS = [
        'noStore' => [
            'description' => 'Always `no-store` on an answer to a signed-in caller or a key (SEC-62).',
            'schema' => [
                'type' => 'string',
                'const' => 'no-store',
            ],
        ],
        'requestId' => [
            'description' => 'The id that ties this request to every log line, provider call, hook, job and audit entry it led to (LOG-2). A frontend may send its own request\'s id in this header; from a frontend\'s key it is kept in the log beside the server\'s.',
            'schema' => [
                '$ref' => '#/components/schemas/id',
            ],
        ],
        'retryAfter' => [
            'description' => 'The time to wait, in seconds (SEC-7).',
            'schema' => [
                'type' => 'integer',
                'minimum' => 1,
            ],
        ],
    ];

    /** The parameters operations share; a path's own parameters are written beside them. */
    public const array PARAMETERS = [
        'cursor' => [
            'name' => 'cursor',
            'in' => 'query',
            'required' => false,
            'description' => 'The nextCursor of the page before. Left out for the first page (API-5).',
            'schema' => [
                'type' => 'string',
                'maxLength' => 512,
            ],
        ],
        'limit' => [
            'name' => 'limit',
            'in' => 'query',
            'required' => false,
            'description' => 'The most items to return. A list has a largest page (SEC-48).',
            'schema' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 200,
                'default' => 50,
            ],
        ],
        'idempotencyKey' => [
            'name' => 'Idempotency-Key',
            'in' => 'header',
            'required' => false,
            'description' => 'A value of the caller\'s choosing. A repeat of the call with the same value is answered with the first result (API-4).',
            'schema' => [
                'type' => 'string',
                'minLength' => 16,
                'maxLength' => 128,
            ],
        ],
        'callerAddress' => [
            'name' => 'MH-Caller-Address',
            'in' => 'header',
            'required' => false,
            'description' => 'The address of the person the call is made for. Believed only from a frontend\'s key (API-17, SEC-54).',
            'schema' => [
                'type' => 'string',
                'maxLength' => 45,
            ],
        ],
    ];

    /** The refusals operations share. */
    public const array RESPONSES = [
        'malformed' => [
            'description' => 'The request does not match this specification.',
            'x-refusalCodes' => [
                'malformed',
            ],
            'headers' => [
                'Cache-Control' => [
                    '$ref' => '#/components/headers/noStore',
                ],
                'MH-Request-Id' => [
                    '$ref' => '#/components/headers/requestId',
                ],
            ],
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/refusal',
                    ],
                ],
            ],
        ],
        'noCredential' => [
            'description' => 'No credential was sent, or it is unknown, ended or run out.',
            'x-refusalCodes' => [
                'noCredential',
            ],
            'headers' => [
                'Cache-Control' => [
                    '$ref' => '#/components/headers/noStore',
                ],
                'MH-Request-Id' => [
                    '$ref' => '#/components/headers/requestId',
                ],
            ],
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/refusal',
                    ],
                ],
            ],
        ],
        'notPermitted' => [
            'description' => 'The caller may not use the operation.',
            'x-refusalCodes' => [
                'permissionMissing',
                'scopeExcludes',
                'secondFactorNeeded',
                'freshProofNeeded',
            ],
            'headers' => [
                'Cache-Control' => [
                    '$ref' => '#/components/headers/noStore',
                ],
                'MH-Request-Id' => [
                    '$ref' => '#/components/headers/requestId',
                ],
            ],
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/refusal',
                    ],
                ],
            ],
        ],
        'notFound' => [
            'description' => 'The record does not exist, or is not the caller\'s. The two are answered alike (SEC-10).',
            'x-refusalCodes' => [
                'notFound',
            ],
            'headers' => [
                'Cache-Control' => [
                    '$ref' => '#/components/headers/noStore',
                ],
                'MH-Request-Id' => [
                    '$ref' => '#/components/headers/requestId',
                ],
            ],
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/refusal',
                    ],
                ],
            ],
        ],
        'overLimit' => [
            'description' => 'The caller is over a rate limit.',
            'x-refusalCodes' => [
                'overLimit',
            ],
            'headers' => [
                'Retry-After' => [
                    '$ref' => '#/components/headers/retryAfter',
                ],
                'Cache-Control' => [
                    '$ref' => '#/components/headers/noStore',
                ],
                'MH-Request-Id' => [
                    '$ref' => '#/components/headers/requestId',
                ],
            ],
            'content' => [
                'application/json' => [
                    'schema' => [
                        '$ref' => '#/components/schemas/refusal',
                    ],
                ],
            ],
        ],
    ];

    /** The schemas every operation leans on. */
    public const array SCHEMAS = [
        'id' => [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9]{22,64}$',
            'description' => 'A long random string from the system\'s random source. Never a counter and never a database key (SEC-10).',
        ],
        'refusal' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'error',
            ],
            'description' => 'The one shape of every refusal (API-3).',
            'properties' => [
                'error' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => [
                        'code',
                        'message',
                        'devMessage',
                        'fields',
                    ],
                    'properties' => [
                        'code' => [
                            'type' => 'string',
                            'description' => 'A stable code from x-catalogues.refusalCodes.',
                        ],
                        'message' => [
                            'type' => 'string',
                            'description' => 'For the person.',
                        ],
                        'devMessage' => [
                            'type' => 'string',
                            'description' => 'For the developer who called. It goes to every caller, so it never says whether another record exists and never carries a query, a path or a secret.',
                        ],
                        'fields' => [
                            'type' => 'object',
                            'description' => 'For a form, the fields at fault. Each property is a field\'s name and its value says what is wrong with it. Empty where no field is at fault.',
                            'additionalProperties' => [
                                'type' => 'string',
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];

    /**
     * @param  array<string, string>  $tags  The tags operations may carry, with what each covers, in order.
     */
    public function __construct(public array $tags = self::TAGS) {}
}
