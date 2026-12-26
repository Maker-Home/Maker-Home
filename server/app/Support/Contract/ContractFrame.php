<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\RefusalType;
use App\Http\Middleware\KeepIdempotency;
use App\Providers\SignInServiceProvider;
use App\Services\Contract\CatalogueBlock;
use App\Support\Api\PageRequest;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Lists\DatePreset;
use App\Support\PublicId;

/**
 * The parts of the API contract that are not operations (API-1): the document's
 * information, its server, its tags, its two security schemes, and the headers, parameters, answers
 * and schemas that every operation shares. The generator writes the operations, the schemas they
 * declare, and the catalogues around these; nothing here is inferred from code.
 *
 * An operation's tag is the folder of its controller, and a tag must be one of {@see TAGS}, which holds
 * every tag with its area, its title and what it covers, a tag no operation carries included. A tag lies
 * in one area (PRM-1), so an operation's area is its tag's. The contract lists only the tags
 * an operation carries, in this order, each with its area as `x-area` and its title as `x-displayName`.
 */
final readonly class ContractFrame
{
    /** The OpenAPI version the contract is written in. */
    public const string OPENAPI = '3.1.0';

    /** The shared answer to a request that does not match the contract. */
    public const string INVALID_ARGUMENT = 'invalidArgument';

    /** The shared answer to a call with no credential, or one that is unknown, ended or run out. */
    public const string NO_CREDENTIAL = 'noCredential';

    /** The shared answer for a record that does not exist, to a caller who would be given it. */
    public const string NOT_FOUND = 'notFound';

    /** The shared answer to a caller over a rate limit. */
    public const string OVER_LIMIT = 'overLimit';

    /** The shared answer to a request larger than the server takes. */
    public const string TOO_LARGE = 'requestTooLarge';

    /** The shared answer to a failure that is not the caller's doing. */
    public const string UNEXPECTED = 'unexpected';

    /** The shared answer when the server cannot answer now. */
    public const string UNAVAILABLE = 'unavailable';

    /** The shared schema of every refusal. */
    public const string REFUSAL_SCHEMA = 'refusal';

    /** The shared schema of every id. */
    public const string ID_SCHEMA = 'id';

    /** The shared parameter of the address a frontend states. */
    public const string CALLER_ADDRESS = 'callerAddress';

    /** The shared parameter of another key a frontend carries for a browser, such as a check-in tablet's (HW-13). */
    public const string CALLER_KEY = 'callerKey';

    /** The shared parameter of the address a first-party frontend states, which it must state. */
    public const string FIRST_PARTY_CALLER_ADDRESS = 'firstPartyCallerAddress';

    /** The shared parameter, and the shared header of an answer, of a browser's handle (API-16). */
    public const string BROWSER_SESSION = 'browserSession';

    /** The shared parameter of what the browser says it is. */
    public const string CALLER_DEVICE = 'callerDevice';

    /** The shared parameter of a first-party frontend's own address. */
    public const string FRONTEND_ORIGIN = 'frontendOrigin';

    /** The parameters every first-party operation takes, after the idempotency key's place, in order. */
    public const array FIRST_PARTY_PARAMETERS = [self::FIRST_PARTY_CALLER_ADDRESS, self::BROWSER_SESSION, self::CALLER_DEVICE, self::FRONTEND_ORIGIN];

    /** The shared parameter of the key that makes a call safe to repeat. */
    public const string IDEMPOTENCY_KEY = 'idempotencyKey';

    /** The shared parameters of a page of a list. */
    public const array PAGE_PARAMETERS = ['cursor', 'limit', 'returnTotalSize'];

    /** The shared headers. */
    public const string NO_STORE = 'noStore';

    /** The header of the id of the request. */
    public const string REQUEST_ID = 'requestId';

    /** The header of the version tag of the record answered (API-26). */
    public const string ETAG = 'etag';

    /** The headers the description says every answer carries, which no answer declares one by one (SEC-19). */
    public const array EVERY_ANSWER_HEADERS = ['Server-Timing', 'X-Content-Type-Options'];

    /** The header of the origin rule (SEC-49): carried by an answer of a public operation not marked `x-firstParty`, and no other. */
    public const string ORIGIN_HEADER = 'Access-Control-Allow-Origin';

    /** The headers of the rate limit (SEC-7): carried by an answer of an operation whose class counts its calls, as the description says. */
    public const array RATE_LIMIT_HEADERS = ['X-RateLimit-Limit', 'X-RateLimit-Remaining'];

    /** The headers HTTP itself gives an answer, which the contract leaves to it. */
    public const array HTTP_HEADERS = ['Content-Type', 'Content-Length', 'Date'];

    /** The document's description, what holds for every operation, but for the refusal statuses ({@see self::description()}). */
    private const string DESCRIPTION = <<<'TEXT'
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

**Lists** are paged by cursor: an answer carries `items`, `nextCursor`, null on the last page,
and `previousCursor`, null on the first. Either is sent back as `cursor`, which carries its own
direction. The page before holds the items just before this page's first, as many as `limit`;
where the list starts sooner, the first page is answered whole. Sent `returnTotalSize=true`, it carries `totalSize` too, exactly
how many records the caller would be given over every page under the filters sent, and
`totalSizeIsMore`, true where the count stopped at 10,000 and the list holds more. A count
stopped for its time is left out. A list is filtered and sorted only on the fields it declares,
and only on fields the caller may see (API-5).

**Refusals.** Every refusal is the one envelope, `{"error": {"code", "message", "devMessage",
"fields"}}` (API-3); a refusal for a missing permission also carries `permission`, the key of the
permission that was missing, and a refusal that a record is for a set of people the caller is
not in carries `audience`, that set. The statuses are {statuses}.
A caller who may not be given a record is answered 403, `permissionMissing`, whether or not
it exists, and 404 only where it does not exist and the caller would be given it (SEC-10).
The codes are `x-catalogues.refusalCodes`, and each response names the codes it
can carry in `x-refusalCodes`.

**Input.** A request is checked against this specification before any code acts on it. What
is not described here is refused, not ignored (SEC-17). A blank string, empty or of spaces
alone, is refused in every field but one whose whole value is the caller's own, which says so:
a field with nothing to say is left out, or sent as null where it takes null. A field the
operation requires is never empty: a required text, list or object carries something.

**Credentials** (API-13 to API-17). A person's token is a signed token and travels as `Authorization: Bearer`.
A personal token travels the same way. An integration key travels in `MH-Integration-Key`.
A frontend presents its own key on every call: alone for a public operation, beside the
person's token for a signed-in one (API-17). It states the address of the person it is
calling for in `MH-Caller-Address`, and the API believes that header from such a key and from
nothing else (SEC-54). It states its own address in `MH-Frontend-Origin` on every call, and a link
the call causes lands there where it is the origin of one of the return addresses of the client
its marked key names; otherwise on that client's first (API-13). For a browser that holds a key of its own, such as a check-in tablet, it carries
that key in `MH-Caller-Key` beside its own and no token: the call is that key's, and the address it
states is the one that key's allowed networks are held to (HW-13, SEC-60). It presents its key and states the browser's address at the token
address too, beside its client secret, and the limit there is counted by that address (R109). The API never accepts a cookie as a credential (API-16).
A password, a second factor, a link's secret and a reauthentication are typed on the server's own
sign-in pages (`x-signInPages`), or on a first-party frontend's own pages, which pass them on to
the operations marked `x-firstParty` and to no other (API-13). Only a frontend's key that holds
the mark `system.signIn.pass`, and names the one registered client it serves, may call those. It
states its own address in `MH-Frontend-Origin`, which must be the origin of one of that client's
return addresses, and the person's in `MH-Caller-Address`; it names the browser's session at the
sign-in part by its handle in `MH-Browser-Session`, which an answer gives back to keep; and it
states what the browser says it is in `MH-Caller-Device` (API-16, API-17). A client that is not
first-party gets a person's token by the OAuth 2 authorization code flow with PKCE, at the two
addresses `x-signInPages` gives (API-14). A first-party frontend is given the one-time code by an
operation and exchanges it at the token address in the same way. Those two addresses follow
OAuth's own names and are not operations of this API.

**What every operation declares** (API-10). Four extensions, each drawing its value from
`x-catalogues`:

- `x-permission`: a key from `permissions`, or `public`. Absent where the operation is built in
  alone: `x-builtIn` then says whom it is built in for, and the call still needs a credential.
- `x-rateLimitClass`: a key from `rateLimitClasses`. A call answered with a refusal of a type
  that fails is also counted against the class's much lower number of failures a minute; an
  operation marked `x-countsMarkedResponses: true` also counts there an ordinary answer that it
  says is a failure. Past that number every call of the class from that source is answered
  `overLimit` with `Retry-After` until the minute ends. An answer counted against a class carries
  `X-RateLimit-Limit`, the class's number, and `X-RateLimit-Remaining`, the calls left this minute.
- `x-reauthentication`: `none`, `each`, `recent` or `recentForOthers`, from `reauthentication`. An
  install may switch the asking off: an operation still declares what it asks, and a client is then
  never answered `reauthenticationNeeded`.
- `x-scopes`: the scopes of token that include the operation, from `scopes`. A public
  operation consults no scope and lists none. A call made with a key alone consults none.

The API layer enforces all four before the operation's own code runs (SEC-47).

An operation that only a first-party frontend may call is marked `x-firstParty` (API-13). Its
security requires the integration key, alone or beside the person's token, and a call without a
marked key is refused `permissionMissing`, naming `system.signIn.pass`, whatever its
`x-permission`. It takes no `Idempotency-Key` (API-4), and its answers are never stored.

**A personal token** (API-18, PRM-14). A personal token does everything its person may do at that
call, money included, and stands for a reauthentication. An operation that changes how the caller's
own person signs in, or makes a personal token or a key, is marked `x-credentialChange`, a key from
`credentialChanges`, and refuses a personal token and a key alone `scopeExcludes`.

**Fields of a person.** A schema of a record that belongs to a person is marked
`x-personRecord`. A property of it in a visibility class carries `x-visibility`, a key from
`visibilityClasses`, and an answer carries it only where the caller may see that class (SEC-10). A
property without one goes with the record to whoever is given it.

**References.** A record mentioned inside another is given in one shape for every type,
`reference`: its id and its name. The property that holds it names the type it mentions in
`x-references` (`person`, `area`, `program`). A reference to a person is given where the caller may
see that person's name, as a field of the class `name` is, and is a `personReference`, which adds
`photoUrl`, the address of the person's picture: null where they have none, and left out where the
caller may not see it. A picture of a record is always given as the address of its read.

**Fields read alone.** A property marked `x-readAlone` is given by the record's own read, and by
an answer that gives the record as its read does, and is left out of every row of a list of such
records. It is never required.

**Safe to retry.** A POST that moves money, creates a registration or sends a message accepts
an `Idempotency-Key` header and answers a repeat with the first result (API-4).

**Nothing private is stored along the way.** Every answer to a signed-in caller or a key
carries `Cache-Control: no-store` (SEC-62), and so does a public answer. Every answer carries `X-Content-Type-Options: nosniff`,
and a JSON answer writes `<`, `>` and `&` in its text as escapes, so no browser reads an answer as a
page (SEC-19). Every answer carries `MH-Request-Id`, the id that
ties the request to its log lines and audit entries (LOG-2). A frontend may send the id of its
own request in the same header: from a frontend's key, and in the shape of an id, the server
keeps it in its log beside its own, so one click can be followed through both logs.
Every answer carries `Server-Timing` (https://www.w3.org/TR/server-timing/) with four metrics and
nothing else: `boot` and `app`, the server's time before and inside its API's steps; `db`, the
time of its database statements, with their count; and `mem`, its peak memory.

**Origins** (SEC-49). The origin rule is a courtesy to browsers and stops no request. Any
origin may read the answer of a public operation that is not marked `x-firstParty`, which
carries `Access-Control-Allow-Origin: *` (EVT-16). The answer of an operation that takes a
credential, or that only a first-party frontend may call, carries no such header, so no page of
another site can read it (API-16).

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

    /**
     * Every tag, in the order the contract lists them: the areas in the catalogue's order, and inside each the
     * tags in the order the permission screens draw them, its main tag first. Each says its area, its title and
     * what it covers.
     */
    public const array TAGS = [
        'people' => ['area' => Area::Members, 'title' => 'People', 'description' => 'The people on record, their households, their profile fields and their photos, what a person still needs to use the space, a person brought up to date from the old member system, and the link that confirms a person\'s email address (MEM-1, MEM-13).'],
        'guardians' => ['area' => Area::Members, 'title' => 'Guardians', 'description' => 'A guardian of a person under 18 added and taken off (AGE-8).'],
        'identityChecks' => ['area' => Area::Members, 'title' => 'ID checks', 'description' => 'The record that a person\'s identity document was looked at in person, in onboarding or on the admin\'s page of a person: recording a check and listing a person\'s checks (MEM-18).'],
        'affiliations' => ['area' => Area::Members, 'title' => 'Affiliations', 'description' => 'A person\'s affiliations for a lower price, such as student or educator: recording one, ending one early and listing a person\'s affiliations, and the affiliation types the organization names (MEM-23).'],
        'violations' => ['area' => Area::Members, 'title' => 'Violations', 'description' => 'The violation types the organization keeps, and the violations recorded on people: recording, changing, withdrawing and reviewing one, its files, and the lists of a person\'s violations and of every one (VIO-1 to VIO-12).'],
        'memberships' => ['area' => Area::Members, 'title' => 'Memberships', 'description' => 'Plans, memberships, paid-through dates and standing, as records (MEM-3, MEM-6, MEM-11).'],
        'membershipPeople' => ['area' => Area::Members, 'title' => 'People on a plan', 'description' => 'A plan\'s other people added, sent the link that sets them up, and taken off (MEM-2).'],
        'membershipPlanChanges' => ['area' => Area::Members, 'title' => 'Plan changes', 'description' => 'A change of a membership\'s plan previewed, made and removed (MEM-7).'],
        'membershipInvitations' => ['area' => Area::Members, 'title' => 'Invitations', 'description' => 'An invitation to a plan read, accepted or declined by the person invited, and withdrawn before it is taken up (MEM-2).'],
        'membershipChanges' => ['area' => Area::Members, 'title' => 'Membership changes', 'description' => 'Changing a plan, canceling and the people a membership covers (MEM-2, MEM-7, MEM-9).'],
        'agreements' => ['area' => Area::Members, 'title' => 'Agreements', 'description' => 'Who has signed which agreement, a document that must be signed, and the scans of signatures on paper, and the requests for a signature on a person\'s page (AGR-1 to AGR-3, AGR-5, AGR-8, CNT-7).'],
        'items' => ['area' => Area::Members, 'title' => 'Items', 'description' => 'Extra services and their units (SVC-1, SVC-12).'],
        'recurringItems' => ['area' => Area::Members, 'title' => 'Recurring items', 'description' => 'Who holds an extra service, taking one and ending one (SVC-2 to SVC-8).'],
        'itemWaitlists' => ['area' => Area::Members, 'title' => 'Item waitlists', 'description' => 'Waiting for a unit of an extra service, and the offer of a unit that frees (SVC-10).'],
        'referrals' => ['area' => Area::Members, 'title' => 'Referrals', 'description' => 'Members\' referral codes, and the people who joined with one (REF-1 to REF-4).'],
        'activity' => ['area' => Area::Members, 'title' => 'Activity', 'description' => 'A person\'s activity, one list in time order, merged from the records each part keeps (ADM-2).'],
        'handOvers' => ['area' => Area::Members, 'title' => 'Hand-overs', 'description' => 'A hand-over, in which a person fills in their own forms on an admin\'s screen (ADM-10, SEC-33).'],
        'websiteDirectory' => ['area' => Area::Members, 'title' => 'Website directory', 'description' => 'The website directory: the members who chose to be listed, searched and read by members, and a person\'s own listing (DIR-1 to DIR-5).'],
        'appData' => ['area' => Area::Members, 'title' => 'App data', 'description' => 'What an app keeps about a person, one object for one app and one person, read and changed by that person alone (API-27).'],
        'links' => ['area' => Area::Members, 'title' => 'Links', 'description' => 'Single-purpose links exchanged for a token of one scope (SEC-32, API-19, API-20).'],
        'frontendSignIn' => ['area' => Area::Members, 'title' => 'Frontend sign-in', 'description' => 'Signing a browser in with a password on a first-party frontend\'s own pages, the one-time code a signed-in browser is given, and signing it out (API-13, API-14).'],
        'frontendSignInLinks' => ['area' => Area::Members, 'title' => 'Frontend sign-in links', 'description' => 'Emailed sign-in and reset links asked for, opened and pressed on a first-party frontend, and a password set from one (API-13, SEC-20, SEC-32).'],
        'frontendSecondFactorStep' => ['area' => Area::Members, 'title' => 'Frontend second factor step', 'description' => 'The second factor\'s step of a sign-in or of a link, on a first-party frontend (API-13, SEC-2).'],
        'frontendReauthentication' => ['area' => Area::Members, 'title' => 'Reauthentication', 'description' => 'A reauthentication asked and given in one dialog on a first-party frontend (API-13, SEC-59, D200).'],
        'frontendSecondFactorAgain' => ['area' => Area::Members, 'title' => 'Second factor', 'description' => 'The second factor given again on a first-party frontend, which brings a role\'s powers back (API-13, SEC-59).'],
        'frontendSecurity' => ['area' => Area::Members, 'title' => 'Sign-in security', 'description' => 'A person\'s own password and sign-in address, read and changed on a first-party frontend (API-13, SEC-20).'],
        'frontendAuthenticators' => ['area' => Area::Members, 'title' => 'Authenticators', 'description' => 'A person\'s own authenticator apps and recovery codes, on a first-party frontend (API-13, SEC-2).'],
        'frontendPasskeys' => ['area' => Area::Members, 'title' => 'Passkeys', 'description' => 'A person\'s own passkeys and security keys, each of the address it was made at, on a first-party frontend (API-13, SEC-2).'],
        'signIn' => ['area' => Area::Members, 'title' => 'Sign-in', 'description' => 'Tokens, sign-in sessions, personal tokens and reauthentication (API-13 to API-17).'],
        'invoices' => ['area' => Area::Money, 'title' => 'Invoices', 'description' => 'Invoices, their lines and what they come to, listed, read and raised by hand (PAY-5, PAY-12, PAY-13).'],
        'invoiceAdjustments' => ['area' => Area::Money, 'title' => 'Invoice adjustments', 'description' => 'A void or an amount waived of part of a line of an invoice, made as a record of its own beside the line, which is never changed (PAY-5, P7).'],
        'payments' => ['area' => Area::Money, 'title' => 'Payments', 'description' => 'Payments with their receipts, a payment made outside recorded, the payment company\'s reference of a payment brought over, and credit held for a decision released (PAY-10, PAY-12, PAY-19).'],
        'creditPayouts' => ['area' => Area::Money, 'title' => 'Credit payouts', 'description' => 'A payout of a person\'s credit ordered, then confirmed, and read back with where it stands (PAY-41).'],
        'pricing' => ['area' => Area::Money, 'title' => 'Pricing', 'description' => 'The price quote, discount codes and the tax table (PAY-17, PAY-65 to PAY-72, INT-10).'],
        'discountCodeClaims' => ['area' => Area::Money, 'title' => 'Discount code claims', 'description' => 'The claims of a discount code listed, and one released (PAY-17).'],
        'charges' => ['area' => Area::Money, 'title' => 'Charges', 'description' => 'Saved payment methods and the charges made with them (PAY-1 to PAY-4, PAY-45 to PAY-51).'],
        'checkouts' => ['area' => Area::Money, 'title' => 'Checkouts', 'description' => 'Paying with a payment company\'s own fields or pages: starting, completing and retrying a checkout (PAY-4).'],
        'purchases' => ['area' => Area::Money, 'title' => 'Purchases', 'description' => 'What a person buys before an invoice exists, a seat at a session or a membership: read, signed for, paid at a checkout or completed with nothing to pay, and canceled (PAY-2).'],
        'billing' => ['area' => Area::Money, 'title' => 'Billing', 'description' => 'A payer\'s account, the billing day and the billing runs (PAY-6 to PAY-8, PAY-32, PAY-33).'],
        'membershipRenewals' => ['area' => Area::Money, 'title' => 'Renewals', 'description' => 'How a membership renews: by invoice, and resumed where a term given back held it (PAY-32, PAY-33).'],
        'recovery' => ['area' => Area::Money, 'title' => 'Payment recovery', 'description' => 'Cases of failed payments, as a member reads them (PAY-21 to PAY-31).'],
        'graceExtensions' => ['area' => Area::Money, 'title' => 'Grace extensions', 'description' => 'An admin\'s extension of a membership\'s grace, and its end (PAY-21 to PAY-26).'],
        'recoveryWork' => ['area' => Area::Money, 'title' => 'Recovery work', 'description' => 'The admins\' work on cases of failed payments and the steps of the sequence (PAY-26, ADM-12).'],
        'refunds' => ['area' => Area::Money, 'title' => 'Refunds', 'description' => 'A refund of a payment ordered, confirmed, read until it settles and settled by hand where it is stuck, and a refund made outside recorded (PAY-10, PAY-11, PAY-16).'],
        'paymentReports' => ['area' => Area::Money, 'title' => 'Disputes and reports', 'description' => 'The disputes payment companies reported, and what the payment companies and the ledger report: the sales made outside, the reconciliation and the export for the books (PAY-11, PAY-14, PAY-15).'],
        'legacySubscriptions' => ['area' => Area::Money, 'title' => 'Legacy subscriptions', 'description' => 'Subscriptions a payment company runs itself, the payments they bring and the move to a saved method (PAY-52 to PAY-60).'],
        'billingSwitch' => ['area' => Area::Money, 'title' => 'Billing switch', 'description' => 'Switching a membership\'s biller, matching saved cards and handing back (MIG-13, MIG-14, MIG-16, MIG-17).'],
        'shadowBilling' => ['area' => Area::Money, 'title' => 'Shadow billing', 'description' => 'What this system would charge while the import source bills, and how it compares (MIG-15).'],
        'instructorPay' => ['area' => Area::Money, 'title' => 'Instructor pay', 'description' => 'What each instructor earned for a session and was paid, the payment of a person\'s reimbursement lines among them, and correcting an instructor\'s time entry with a reason (INS-3 to INS-7).'],
        'accountingPostings' => ['area' => Area::Money, 'title' => 'Accounting postings', 'description' => 'Each record of money posted to the books by the accounting plugin once it is recorded: where it stands, its tries and the books\' words for a refusal, with Retry and Post again, and the books\' ids of a person (PAY-15, QBO-5, QBO-6).'],
        'reimbursements' => ['area' => Area::Money, 'title' => 'Reimbursements', 'description' => 'A person\'s ask to be paid back for something they bought for the organization, with the receipt, answered by the treasurer and paid out or given as credit (PAY-74 to PAY-78).'],
        'payArrangements' => ['area' => Area::Money, 'title' => 'Pay arrangements', 'description' => 'How the instructors of a program\'s sessions, and of one session, are paid, and each instructor\'s share of a session, set and cleared (INS-3).'],
        'donations' => ['area' => Area::Money, 'title' => 'Donations', 'description' => 'Donations, one-off and recurring (PAY-18).'],
        'readIn' => ['area' => Area::Money, 'title' => 'Read in', 'description' => 'Sales and payments read in from outside, reconciliation and the plain file for the books (PAY-14, PAY-15, PAY-61 to PAY-63).'],
        'categories' => ['area' => Area::Events, 'title' => 'Categories', 'description' => 'The organization\'s own categories of program, which the calendar filters on (EVT-29).'],
        'programs' => ['area' => Area::Events, 'title' => 'Programs', 'description' => 'What the calendar offers, of type class or event, and what every session of one shares (EVT-1).'],
        'sessions' => ['area' => Area::Events, 'title' => 'Sessions', 'description' => 'Making, scheduling, publishing, moving, canceling and repeating the dated sessions of a program (EVT-1, EVT-8, EVT-11, EVT-15).'],
        'sessionListings' => ['area' => Area::Events, 'title' => 'Session listings', 'description' => 'Where sessions are posted outside the member system: the places a session can be posted to now, and marking a listing that waits as posted by hand (EVT-13, EVT-38).'],
        'calendar' => ['area' => Area::Events, 'title' => 'Calendar', 'description' => 'The published sessions as anyone reads them (EVT-2).'],
        'calendarFeeds' => ['area' => Area::Events, 'title' => 'Calendar feeds', 'description' => 'The sessions as calendar files that any calendar program subscribes to: the public feed, and a person\'s private feed of what they are registered for, at a secret address the person makes (EVT-14, API-23).'],
        'registrations' => ['area' => Area::Events, 'title' => 'Registrations', 'description' => 'Registering for a session and canceling, a person\'s own registrations, who is registered for a session, and taking a session\'s attendance, a session\'s check-in tablets, and the requests for a signature that a tablet and a check-in make (EVT-3, EVT-7, AGE-6, EVT-9, EVT-10).'],
        'sessionPurchases' => ['area' => Area::Events, 'title' => 'Session purchases', 'description' => 'Seats at a session bought as a purchase, the purchases of a session listed, and one canceled (EVT-3, EVT-4).'],
        'sessionWaitlistEntries' => ['area' => Area::Events, 'title' => 'Waitlist entries', 'description' => 'Joining the waitlist of a session and leaving it, and the entries of a session and of a person, read (EVT-6, EVT-31).'],
        'registrationMessages' => ['area' => Area::Events, 'title' => 'Registration messages', 'description' => 'The messages about a registration between its person\'s side and its session\'s instructors, listed and sent (EVT-46).'],
        'waitlistPurchases' => ['area' => Area::Events, 'title' => 'Waitlist purchases', 'description' => 'A seat offered from a session\'s waitlist taken, as a purchase (EVT-6, EVT-31).'],
        'sessionRequests' => ['area' => Area::Events, 'title' => 'Session requests', 'description' => 'Asking for a session of a program or suggesting a program, a person\'s own requests and every one, and withdrawing or closing one (EVT-17).'],
        'teachingOffers' => ['area' => Area::Events, 'title' => 'Teaching offers', 'description' => 'Offering to teach a program or a session that needs a teacher, a person\'s own offers and every one, and accepting, declining or withdrawing one (EVT-18).'],
        'instructorApplications' => ['area' => Area::Events, 'title' => 'Instructor applications', 'description' => 'Applying to teach a program, to be evaluated by an admin, a person\'s own applications and every one, and accepting, declining or withdrawing one (EVT-41).'],
        'sessionChangeRequests' => ['area' => Area::Events, 'title' => 'Session change requests', 'description' => 'An instructor asking for a session they teach to be moved or canceled, the requests of a session and every one, withdrawing one\'s own, and an admin approving or declining one (EVT-11).'],
        'noShows' => ['area' => Area::Events, 'title' => 'No-shows', 'description' => 'The blocks from registering that missed sessions call for, every one or one person\'s, an admin approving, declining or ending one early, and excusing a no-show or clearing its excuse (EVT-21).'],
        'sessionReviews' => ['area' => Area::Events, 'title' => 'Session reviews', 'description' => 'A person\'s review of a session of a class they came to, asked once its attendance is handed in, read and answered once through the link its notice carries or from the person\'s registration, the permission to quote it withdrawn, every review listed for admins, and what a program\'s reviews say, naming nobody, for its instructors (EVT-47).'],
        'closures' => ['area' => Area::Events, 'title' => 'Closures', 'description' => 'Declaring the organization closed for a period, as for a storm, with the sessions of it canceled or their instructors asked, lifting a closure, and reading them (EVT-27).'],
        'timeEntries' => ['area' => Area::Events, 'title' => 'Time entries', 'description' => 'When each instructor of a session of a class paid by the hours taught really started and stopped it: Start session, End session, the stop that submitting attendance records, and a session\'s list of them (INS-1, INS-2, POR-12).'],
        'certifications' => ['area' => Area::Certifications, 'title' => 'Certifications', 'description' => 'The certifications as admins define them, who holds each and where each holding stands, granting one by hand and revoking one (CERT-1, CERT-4, CERT-6, CERT-7, CERT-9).'],
        'access' => ['area' => Area::Access, 'title' => 'Access records', 'description' => 'The access check: whether the person who showed a code may use what it guards now, and if not why not (ACC-1, ACC-3, ACC-8).'],
        'accessCards' => ['area' => Area::Access, 'title' => 'Access cards', 'description' => 'The access cards people carry, each assigned to one person at a time: listing a person\'s cards, assigning one or replacing one in the same step, and unassigning one. A card\'s number is never shown (ACC-6, ACC-18).'],
        'badges' => ['area' => Area::Access, 'title' => 'Badges', 'description' => 'The phones enrolled for a person\'s badge, the QR code a phone makes anew every few seconds: enrolling one\'s own, listing them and revoking one (ACC-5, ACC-26, ACC-28, POR-5).'],
        'hardware' => ['area' => Area::Access, 'title' => 'Hardware', 'description' => 'What the organization attaches or places, such as a reader: adding it, where it is located, what it reads, what it shows and retiring it. A piece is set up by making an integration key tied to it (D38, HW-3, HW-4).'],
        'tools' => ['area' => Area::Access, 'title' => 'Tools', 'description' => 'The tools that access is controlled to, each in one area or in none, and taking one out of service (ACC-29, ACC-12, D284).'],
        'areas' => ['area' => Area::Access, 'title' => 'Areas', 'description' => 'The places that access is controlled to, each inside another area or at the top, where it is a building or a site, and taking one out of service with everything inside it (ACC-29, ACC-12, D284, D285).'],
        'messages' => ['area' => Area::Messages, 'title' => 'Notifications', 'description' => 'The catalogue of notifications, and the record of messages sent (MSG-1, NTF-1).'],
        'chatAccounts' => ['area' => Area::Messages, 'title' => 'Chat accounts', 'description' => 'A person\'s chat account tied and untied (SLK-2).'],
        'textConsents' => ['area' => Area::Messages, 'title' => 'Text consents', 'description' => 'A person\'s consent to texts given, read and withdrawn (MSG-5, MSG-9).'],
        'mailingLists' => ['area' => Area::Messages, 'title' => 'Mailing lists', 'description' => 'Mailing lists, subscriptions and unsubscribes (MSG-3, MSG-5, MSG-11).'],
        'documents' => ['area' => Area::Messages, 'title' => 'Documents', 'description' => 'Documents for an audience, and their files (CNT-1 to CNT-6).'],
        'broadcasts' => ['area' => Area::Messages, 'title' => 'Broadcasts', 'description' => 'Broadcasts to mailing lists, by email, text or a destination (MSG-4, MSG-7).'],
        'announcements' => ['area' => Area::Messages, 'title' => 'Announcements', 'description' => 'Announcements on the homes, sent once beyond them where that is ticked (MSG-12).'],
        'directorySyncs' => ['area' => Area::Messages, 'title' => 'Directory syncs', 'description' => 'Directory syncs, each keeping the people in one channel at a chat transport in step with a part of the directory, outward (SLK-4).'],
        'reports' => ['area' => Area::Reports, 'title' => 'Reports', 'description' => 'The catalogue of reports, saved views and schedules (REP-1 to REP-9).'],
        'reportRuns' => ['area' => Area::Reports, 'title' => 'Report runs', 'description' => 'A report run for any day or period, a run read, and its personal data exported (REP-2, REP-3, REP-8, REP-9).'],
        'metrics' => ['area' => Area::Reports, 'title' => 'Metrics', 'description' => 'The numbers to watch, each one count with its written definition, worked out when asked (REP-1, REP-6).'],
        'roles' => ['area' => Area::System, 'title' => 'Roles', 'description' => 'Permissions, roles and who holds them (PRM-1 to PRM-15).'],
        'tasks' => ['area' => Area::System, 'title' => 'Tasks', 'description' => 'What needs a person (QUE-1 to QUE-4).'],
        'clients' => ['area' => Area::System, 'title' => 'Client apps', 'description' => 'The registered clients that ask people to sign in to them, each with its return addresses and its secret (API-14, SEC-2).'],
        'integrationKeys' => ['area' => Area::System, 'title' => 'API keys', 'description' => 'Named keys for callers that are not people, and the health of each (API-22, INT-14).'],
        'plugins' => ['area' => Area::System, 'title' => 'Plugins', 'description' => 'The plugin registry (INT-1).'],
        'hooks' => ['area' => Area::System, 'title' => 'Webhooks', 'description' => 'Outgoing webhook subscriptions and their delivery log, and incoming webhooks (INT-8, INT-9).'],
        'jobs' => ['area' => Area::System, 'title' => 'Scheduled jobs', 'description' => 'Scheduled jobs, their runs and the job queue (OPS-12, OPS-20).'],
        'audit' => ['area' => Area::System, 'title' => 'Audit', 'description' => 'The audit trail and the logs (AUD-1, LOG-1).'],
        'rateLimits' => ['area' => Area::System, 'title' => 'Rate limits', 'description' => 'What is being limited (SEC-7).'],
        'blockedAddresses' => ['area' => Area::System, 'title' => 'Blocked addresses', 'description' => 'The blocked addresses listed, an address blocked and unblocked (SEC-7, SEC-29).'],
        'settings' => ['area' => Area::System, 'title' => 'Settings', 'description' => 'System settings (OPS-9, OPS-16).'],
        'imports' => ['area' => Area::System, 'title' => 'Imports', 'description' => 'Import runs and their comparisons (MIG-2, MIG-3).'],
        'importLinks' => ['area' => Area::System, 'title' => 'Import links', 'description' => 'A record of an import linked to a person by hand, and the link undone (MIG-6, MIG-29).'],
        'system' => ['area' => Area::System, 'title' => 'System status', 'description' => 'Health, the published specification and what the organization calls itself, and retrying a failed job (OPS-4, API-9, OPS-9).'],
        'checkoutGuard' => ['area' => Area::System, 'title' => 'Checkout guard', 'description' => 'The guard in front of public payment forms: attempts counted, a challenge, a pause (SEC-12, SEC-15).'],
        'search' => ['area' => Area::System, 'title' => 'Search', 'description' => 'Searching across the system for what the caller may read, the results grouped by type (ADM-13).'],
        'feedback' => ['area' => Area::System, 'title' => 'Feedback', 'description' => 'Reports sent with the Feedback button, and the admins reading, closing, reopening and deleting them (ADM-19).'],
    ];

    /**
     * How a caller proves who it is. The scopes of the person's token's flow are those of the catalogue that
     * the authorization address grants, each with its meaning, and the generator writes them in
     * ({@see CatalogueBlock::scopeMeanings()}).
     */
    public const array SECURITY_SCHEMES = [
        'personToken' => [
            'type' => 'oauth2',
            'description' => 'A person\'s token: a signed token sent as `Authorization: Bearer`. The server keeps its id and can revoke it. A personal token is sent the same way (API-15, API-18).',
            'flows' => [
                'authorizationCode' => [
                    'authorizationUrl' => '/'.SignInServiceProvider::AUTHORIZATION_URL,
                    'tokenUrl' => '/'.SignInServiceProvider::TOKEN_URL,
                    'refreshUrl' => '/'.SignInServiceProvider::TOKEN_URL,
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
            'description' => 'Always `no-store`, on every answer (SEC-62).',
            'schema' => [
                'type' => 'string',
                'const' => 'no-store',
            ],
        ],
        'requestId' => [
            'description' => 'The id that ties this request to every log line, plugin call, hook, job and audit entry it led to (LOG-2). A frontend may send its own request\'s id in this header; from a frontend\'s key it is kept in the log beside the server\'s.',
            'schema' => [
                '$ref' => '#/components/schemas/requestId',
            ],
        ],
        self::ETAG => [
            'description' => 'The answer\'s own `etag`, as an HTTP entity-tag (RFC 9110): the version of the record answered, as this caller was given it. A write that changes the record takes it back in `If-Match` (API-26).',
            'schema' => [
                'type' => 'string',
                'pattern' => RecordTag::PATTERN,
            ],
        ],
        'browserSession' => [
            'description' => 'The handle of the browser\'s session at the sign-in part, on an answer of an operation marked `x-firstParty` (API-16): exactly 40 letters and digits. Where it differs from the handle stated, or none was stated, the frontend keeps this one for the browser and states it on the next such call. An answer that carries none kept nothing for the browser: the frontend keeps what it held. It is a secret: never logged, never in an address.',
            'schema' => [
                'type' => 'string',
                'pattern' => FirstPartyCall::HANDLE_PATTERN,
            ],
        ],
        'retryAfter' => [
            'description' => 'The seconds to wait before sending the call again: over a rate limit (SEC-7), or where the server could not answer for the moment and knows the wait (API-28).',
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
            'description' => 'The nextCursor or the previousCursor of a page of this list. Left out for the first page (API-5).',
            'schema' => [
                'type' => 'string',
                'minLength' => 1,
                'maxLength' => 512,
            ],
        ],
        'limit' => [
            'name' => 'limit',
            'in' => 'query',
            'required' => false,
            'description' => 'The most items to return. A list has a largest page, and a larger limit is brought down to it (SEC-48).',
            'schema' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => PageRequest::MAXIMUM_LIMIT,
                'default' => PageRequest::DEFAULT_LIMIT,
            ],
        ],
        'returnTotalSize' => [
            'name' => 'returnTotalSize',
            'in' => 'query',
            'required' => false,
            'description' => 'True for the list\'s total beside the page, as totalSize and totalSizeIsMore. Left out, nothing is counted and both are left out (API-5).',
            'schema' => [
                'type' => 'boolean',
            ],
        ],
        'idempotencyKey' => [
            'name' => 'Idempotency-Key',
            'in' => 'header',
            'required' => false,
            'description' => 'A value of the caller\'s choosing, of printable ASCII characters and no space. A repeat of the call with the same value is answered with the first result (API-4).',
            'schema' => [
                'type' => 'string',
                'pattern' => KeepIdempotency::KEY_PATTERN,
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
        'callerKey' => [
            'name' => 'MH-Caller-Key',
            'in' => 'header',
            'required' => false,
            'description' => 'Another integration key a frontend carries for a browser that holds a key of its own, such as a check-in tablet (HW-13). It is read only beside a frontend\'s key in `MH-Integration-Key` and with no `Authorization` header; the call is then the carried key\'s, with what it holds, and the address the frontend states in `MH-Caller-Address` is the one the carried key\'s allowed networks are held to (SEC-60). Sent any other way, or holding anything but a working key, the call is refused as `noCredential`. It is a secret: never logged, never in an address.',
            'schema' => [
                'type' => 'string',
            ],
        ],
        'firstPartyCallerAddress' => [
            'name' => 'MH-Caller-Address',
            'in' => 'header',
            'required' => true,
            'description' => 'The address of the person the call is made for. A first-party operation is refused as invalidArgument without it (API-17, SEC-54).',
            'schema' => [
                'type' => 'string',
                'maxLength' => 45,
            ],
        ],
        'browserSession' => [
            'name' => 'MH-Browser-Session',
            'in' => 'header',
            'required' => false,
            'description' => 'The handle of the browser\'s session at the sign-in part, as an answer gave it (API-16): exactly 40 letters and digits. A handle the server did not give through this same key, one of another form, or none, starts a new session, which is kept, and its handle answered, only where the call left something in it and did not fail. It is a secret: never logged, never in an address.',
            'schema' => [
                'type' => 'string',
                'pattern' => FirstPartyCall::HANDLE_PATTERN,
            ],
        ],
        'callerDevice' => [
            'name' => 'MH-Caller-Device',
            'in' => 'header',
            'required' => false,
            'description' => 'What the browser says it is, as it says it. The server keeps its first 200 characters, shows them to the person as text and uses them for nothing else (API-17).',
            'schema' => [
                'type' => 'string',
            ],
        ],
        'frontendOrigin' => [
            'name' => 'MH-Frontend-Origin',
            'in' => 'header',
            'required' => true,
            'description' => 'The first-party frontend\'s own address: a scheme, a host and a port where it is not the default. It is believed only where it is, in canonical form, the origin of one of the return addresses of the client the key names, and a call is refused as invalidArgument otherwise. A link lands there, and a passkey is checked for it (API-17).',
            'schema' => [
                'type' => 'string',
                'minLength' => 1,
            ],
        ],
    ];

    /**
     * The refusals operations share, each the answer of one status that carries one code alone: an
     * operation whose refusals of that status are that code alone refers to it.
     */
    public const array SHARED_REFUSALS = [
        self::INVALID_ARGUMENT => RefusalCode::InvalidArgument,
        self::NO_CREDENTIAL => RefusalCode::NoCredential,
        self::NOT_FOUND => RefusalCode::NotFound,
        self::TOO_LARGE => RefusalCode::RequestTooLarge,
        self::OVER_LIMIT => RefusalCode::OverLimit,
        self::UNEXPECTED => RefusalCode::Unexpected,
        self::UNAVAILABLE => RefusalCode::Unavailable,
    ];

    /** What the answer of each refusal status says, by status. */
    public const array REFUSAL_DESCRIPTIONS = [
        400 => 'The request does not match this specification.',
        401 => 'No credential was sent, or it is unknown, ended or run out.',
        403 => 'The caller may not use the operation, or may not be given a record it names, whether or not that record exists (SEC-10).',
        404 => 'The record does not exist, and the caller would be given it if it did (SEC-10).',
        409 => 'Conflict.',
        412 => 'The caller is given the record, and it changed since they read the version tag they sent, in If-Match or in the body, so nothing was written. Read it again, and make the change there.',
        413 => 'The request is larger than the server takes.',
        422 => 'Refused by a rule.',
        428 => 'The write changes a record the caller is given, and came without its version tag in If-Match.',
        429 => 'The caller is over a rate limit.',
        500 => 'A failure that is not the caller\'s doing.',
        503 => 'The server cannot answer now.',
    ];

    /** How the document's description names each refusal status. */
    private const array STATUS_WORDS = [
        400 => 'invalidArgument',
        401 => 'no credential',
        403 => 'the caller may not use the operation',
        404 => 'not found',
        409 => 'conflict',
        412 => 'the record changed since it was read',
        413 => 'a request too large',
        422 => 'refused by a rule',
        428 => 'the record\'s version tag missing',
        429 => 'over the limit',
        500 => 'a failure that is not the caller\'s doing',
        503 => 'the server cannot answer now',
    ];

    /** The schemas every operation leans on. */
    public const array SCHEMAS = [
        'id' => [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9]{'.PublicId::LENGTH.'}$',
            'description' => 'A string of '.PublicId::LENGTH.' letters and digits drawn from the system\'s random source. Never a counter and never a database key (SEC-10).',
            'examples' => ['Kq7m8sHd'],
        ],
        'requestId' => [
            'type' => 'string',
            'pattern' => '^[A-Za-z0-9]{'.PublicId::LENGTH.',64}$',
            'description' => 'A request\'s id (LOG-2): letters and digits, from '.PublicId::LENGTH.' to 64 of them, since a frontend may state its own longer id. It names no record.',
            'examples' => ['Kq7m8sHd'],
        ],
        'datePreset' => [
            'type' => 'string',
            'pattern' => DatePreset::PATTERN,
            'description' => "A range of whole days asked for by name, in place of its first and last day: counted from today in the organization's time zone when a list is read, or from the day a report is run for, so a saved view or a schedule of thisMonth covers the month it is read in. T is that day. Both days are included, a week runs Sunday to Saturday, and a quarter is a calendar quarter.\n\n- `today`, `yesterday`: T, or the day before, alone.\n- `last<N>Days`, N from 1 to 999: T less N - 1 days, to T.\n- `last<N>Weeks`: T less 7N - 1 days, to T.\n- `last<N>Months`, `last<N>Years`: the day after the day N months, or years, before T, that month's last day taken where it lacks T's day, to T.\n- `weekToDate`, `monthToDate`, `quarterToDate`, `yearToDate`: the first day of T's week, month, quarter or year, to T.\n- `thisWeek`, `thisMonth`, `thisQuarter`, `thisYear`: the whole of T's period, the days still to come included.\n- `lastWeek`, `lastMonth`, `lastQuarter`, `lastYear`: the whole period before T's.\n\nThe unit of a count is always plural (`last1Days`).",
            'examples' => ['last30Days'],
        ],
        'refusal' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'error',
            ],
            'description' => 'The one shape of every refusal (API-3).',
            'examples' => [['error' => ['code' => 'invalidArgument', 'message' => 'Check the fields marked.', 'devMessage' => 'The body does not match the operation\'s input.', 'fields' => ['email' => 'This is an email address.']]]],
            'properties' => [
                'error' => [
                    'type' => 'object',
                    'description' => 'What was refused: its code, its words for a person and for a developer, and the fields it names.',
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
                        'permission' => [
                            'type' => 'string',
                            'description' => 'For the code permissionMissing alone: the key of the permission that was missing, from x-catalogues.permissions (PRM-8). A screen may show it, and that a system admin can give a role that holds it.',
                        ],
                        'audience' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['set', 'recordId'],
                            'description' => 'For the code audienceExcludes alone: the set of people the record is for (CNT-2), so a screen can say whom it is for.',
                            'properties' => [
                                'set' => [
                                    'type' => 'string',
                                    'description' => 'The set: goodStanding, goodStandingOrGrace, onPlan or roleHolders.',
                                ],
                                'recordId' => [
                                    'type' => ['string', 'null'],
                                    'description' => 'The id of the plan or role the set names; null for a set that names none.',
                                ],
                            ],
                        ],
                        'certifications' => [
                            'type' => 'array',
                            'description' => 'For the code certificationRequired: the certifications the person does not hold that the session requires, by name (CERT-5). For the code requirementsNotMet: the certifications the person does not meet the requirements of, each with what is missing, its own requirements and those it takes from an area that marks it as required (CERT-15). So a screen can name them; given for no other code.',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['id', 'name'],
                                'properties' => [
                                    'id' => [
                                        'type' => 'string',
                                        'description' => 'The certification\'s id.',
                                    ],
                                    'name' => [
                                        'type' => 'string',
                                        'description' => 'Its name.',
                                    ],
                                    'unmetRequirements' => [
                                        'type' => 'array',
                                        'description' => 'For the code requirementsNotMet alone, where it is always given: each requirement of the certification the person does not meet, in the order the grant judges them, by its type and what it names, and nothing of the person\'s records.',
                                        'items' => [
                                            'type' => 'object',
                                            'additionalProperties' => false,
                                            'required' => ['type', 'document', 'accepts'],
                                            'properties' => [
                                                'type' => ['type' => 'string', 'enum' => ['agreement', 'identityCheck', 'credential'], 'description' => 'What it asks: `agreement`, an agreement the person is current in; `identityCheck`, an ID check on record; or `credential`, a credential of theirs.'],
                                                'document' => [
                                                    'type' => ['object', 'null'],
                                                    'additionalProperties' => false,
                                                    'required' => ['id', 'title', 'mustBeSigned'],
                                                    'description' => 'The agreement, at the version it stands at; null for any other type.',
                                                    'properties' => [
                                                        'id' => ['type' => 'string', 'description' => 'The document\'s id.'],
                                                        'title' => ['type' => 'string', 'description' => 'Its title, at the version it stands at.'],
                                                        'mustBeSigned' => ['type' => 'boolean', 'description' => 'Whether it must be signed: an agreement.'],
                                                    ],
                                                ],
                                                'accepts' => ['type' => ['string', 'null'], 'enum' => ['accessCard', 'badge', 'either', null], 'description' => 'Which credential meets it: `accessCard`, an access card; `badge`, a QR badge; or `either`; null for any other type.'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'checkIn' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['id', RecordTag::FIELD, 'registrationId', 'person', 'guestCount', 'guestsPresent', 'arrivedAt', 'checkedInAt', 'toSign', 'late', 'leftEarly', 'credentialType'],
                            'description' => 'For the code alreadyCheckedIn alone: the check-in as it stands, as checking in answers it (EVT-9), so a screen can say when the person was checked in.',
                            'properties' => [
                                'id' => ['type' => 'string', 'description' => 'The check-in\'s id.'],
                                RecordTag::FIELD => ['type' => 'string', 'description' => RecordTag::DESCRIPTION],
                                'registrationId' => ['type' => 'string', 'description' => 'The registration.'],
                                'person' => ['$ref' => '#/components/schemas/personReference', 'description' => 'Who is registered.', 'x-references' => 'person'],
                                'guestCount' => ['type' => 'integer', 'description' => 'How many guests they bring.'],
                                'guestsPresent' => ['type' => 'integer', 'description' => 'How many of those guests came, whom this check-in covers: 0 to guestCount, and 0 while it waits to sign.'],
                                'arrivedAt' => ['type' => 'string', 'format' => 'date-time', 'description' => 'When they were marked as arrived.'],
                                'checkedInAt' => ['type' => ['string', 'null'], 'format' => 'date-time', 'description' => 'When they were checked in; null while it waits to sign.'],
                                'toSign' => [
                                    'type' => 'array',
                                    'description' => 'Each document the session asks to be signed that they are not current in now, with who still signs it, in order: where the session asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each its program asks; empty where nothing is left. A check-in waits until it is empty.',
                                    'items' => [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'required' => ['documentId', 'title', 'stillToSign', 'signers'],
                                        'properties' => [
                                            'documentId' => ['type' => 'string', 'description' => 'The document that must be signed.'],
                                            'title' => ['type' => 'string', 'description' => 'The title of the version it stands at.'],
                                            'stillToSign' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['person', 'guardian']], 'description' => 'Who still signs it now: `person`, and for a person under 18 `guardian`, each until their part counts; never empty.'],
                                            'signers' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['person', 'guardian']], 'description' => 'The parts it takes for the person now: `person` alone for an adult, and `person` then `guardian` for a person under 18; stillToSign is always among them.'],
                                        ],
                                    ],
                                ],
                                'late' => ['type' => 'boolean', 'description' => 'Whether they came late.'],
                                'leftEarly' => ['type' => 'boolean', 'description' => 'Whether they left before the session ended.'],
                                'credentialType' => ['type' => ['string', 'null'], 'enum' => ['badge', 'sessionPass', 'accessCard', null], 'description' => 'The type of code scanned to check them in: `badge`, a QR badge; `sessionPass`, a session pass; or `accessCard`, an access card; null where they were checked in by a tap on their name.'],
                            ],
                        ],
                        'linked' => [
                            'type' => 'array',
                            'description' => 'For the code cancelsLinked alone: the registrations of the person linked to the one being canceled, which would be canceled with it (CERT-5, EVT-7), as the read of a registration names them, so a screen can say which before the person confirms. The earliest session first.',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['id', 'sessionId', 'sessionTitle', 'startsOn', 'link'],
                                'properties' => [
                                    'id' => ['type' => 'string', 'description' => 'The linked registration\'s id.'],
                                    'sessionId' => ['type' => 'string', 'description' => 'Its session.'],
                                    'sessionTitle' => ['type' => 'string', 'description' => 'Its session\'s title.'],
                                    'startsOn' => ['type' => 'string', 'format' => 'date', 'description' => 'The day its session starts, where the organization is.'],
                                    'link' => ['type' => 'string', 'enum' => ['restsOnThis', 'thisRestsOn'], 'description' => '`restsOnThis` where it rests on the one being canceled (a later session), `thisRestsOn` where the one being canceled rests on it (an earlier session).'],
                                ],
                            ],
                        ],
                        'changeRequest' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['id', 'type'],
                            'description' => 'For the code changeRequestPending alone: the request to move or cancel the session that is waiting already (EVT-11), so a screen can open it.',
                            'properties' => [
                                'id' => ['type' => 'string', 'description' => 'The request\'s id.'],
                                'type' => ['type' => 'string', 'enum' => ['move', 'cancel'], 'description' => 'What it asks: `move` or `cancel`.'],
                            ],
                        ],
                        'seatFree' => [
                            'type' => 'boolean',
                            'description' => 'For the code notRegistered alone: whether a seat of the session is free for the person scanned to register themselves (POR-12). It names nobody.',
                        ],
                        'reason' => [
                            'type' => 'string',
                            'enum' => ['credentialUnknown', 'badgeExpired', 'badgeReplayed', 'enrollmentRevoked'],
                            'description' => 'For the code credentialNotAccepted alone: why the scanned code is not taken (POR-12). `credentialUnknown`: no code was found in what was scanned, or the code belongs to nobody. `badgeExpired`: the badge\'s code was made too long before the scan. `badgeReplayed`: the badge\'s code was taken already. `enrollmentRevoked`: the badge is from a phone no longer enrolled. It never says whose the code is.',
                        ],
                        'total' => [
                            'type' => 'object',
                            'additionalProperties' => false,
                            'required' => ['amount', 'currency'],
                            'description' => 'For the code priceChanged alone: what the call would charge, tax included (EVT-40, PAY-16), so a screen can show the amount and the person can go on with it.',
                            'properties' => [
                                'amount' => ['type' => 'integer', 'description' => 'A count of minor units.'],
                                'currency' => ['type' => 'string', 'description' => 'An ISO 4217 currency code.'],
                            ],
                        ],
                        'registrations' => [
                            'type' => 'array',
                            'description' => 'For the code requirementsNotMet, where a session\'s attendance is not submitted: the registrations marked completed whose person does not meet a requirement of a certification the session\'s program grants (CERT-15), each with its person as the roster names them to the caller, so a screen can say who is missing something. Given for no other code.',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'required' => ['id', 'person'],
                                'properties' => [
                                    'id' => ['type' => 'string', 'description' => 'The registration\'s id.'],
                                    'person' => [
                                        'type' => 'object',
                                        'additionalProperties' => false,
                                        'required' => ['id', 'name'],
                                        'description' => 'Who is registered.',
                                        'properties' => [
                                            'id' => ['type' => 'string', 'description' => 'The person\'s id.'],
                                            'name' => ['type' => 'string', 'description' => 'Their name.'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'blockedUntil' => [
                            'type' => ['string', 'null'],
                            'format' => 'date-time',
                            'description' => 'For the code registrationBlocked alone: when what keeps the person from registering ends, so a screen can say from when they can register again; null where it holds until lifted (EVT-21).',
                        ],
                        'opensAt' => [
                            'type' => 'string',
                            'format' => 'date-time',
                            'description' => 'For the code tooEarly alone: from when the check-in, or Start session, is taken without allowEarly (EVT-9), the session\'s start less the organization\'s minutes, so a screen with nobody to confirm it can say when check-in opens.',
                        ],
                    ],
                ],
            ],
        ],
    ];

    /**
     * The document's description, with every status a refusal can have, as the API layer gives them.
     *
     * @throws \LogicException For a status this frame has no words for.
     */
    public static function description(): string
    {
        $statuses = [];
        foreach (RefusalType::cases() as $type) {
            $status = RefusalResponse::statusOf($type);
            $statuses[$status] = $status.' '.(self::STATUS_WORDS[$status] ?? throw new \LogicException("The contract frame has no words for the refusal status {$status}."));
        }
        ksort($statuses);
        $last = array_pop($statuses);

        return str_replace('{statuses}', implode(', ', $statuses).' and '.$last, self::DESCRIPTION);
    }

    /**
     * The shared refusals, as the contract's `components.responses`, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function responses(): array
    {
        $responses = [];
        foreach (self::SHARED_REFUSALS as $name => $code) {
            $responses[$name] = self::refusalResponse(RefusalResponse::statusOf($code->type()), [$code->value]);
        }
        ksort($responses, SORT_STRING);

        return $responses;
    }

    /**
     * The answer of one refusal status that carries some codes.
     *
     * @param  int  $status  The status.
     * @param  list<string>  $codes  The codes, in the order they are listed.
     * @param  bool  $firstParty  Whether it is an operation's that only a first-party frontend may call,
     *                            whose every answer may carry the browser's handle.
     * @return array<string, mixed>
     *
     * @throws \LogicException For a status this frame has no words for.
     */
    public static function refusalResponse(int $status, array $codes, bool $firstParty = false): array
    {
        $headers = $status === 429 || $status === 503 ? ['Retry-After' => ['$ref' => '#/components/headers/retryAfter']] : [];
        if ($firstParty) {
            $headers['MH-Browser-Session'] = ['$ref' => '#/components/headers/'.self::BROWSER_SESSION];
        }

        return [
            'description' => self::REFUSAL_DESCRIPTIONS[$status] ?? throw new \LogicException("The contract frame has no words for the refusal status {$status}."),
            'x-refusalCodes' => $codes,
            'headers' => [...$headers,
                'Cache-Control' => ['$ref' => '#/components/headers/'.self::NO_STORE],
                'MH-Request-Id' => ['$ref' => '#/components/headers/'.self::REQUEST_ID],
            ],
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.self::REFUSAL_SCHEMA]]],
        ];
    }

    /**
     * A frame of the tags operations may carry, in order: {@see TAGS}, or a sketch's own.
     *
     * @param  array<string, array{area: Area, title: string, description: string}>  $tags  Each tag with its area, its title and what it covers.
     */
    public function __construct(public array $tags = self::TAGS) {}

    /**
     * The area a tag of this frame lies in.
     *
     * @param  string  $tag  The tag.
     *
     * @throws \LogicException For a tag this frame does not declare.
     */
    public function areaOf(string $tag): Area
    {
        return $this->declarationOf($tag)['area'];
    }

    /**
     * The title a tag of this frame is shown by.
     *
     * @param  string  $tag  The tag.
     *
     * @throws \LogicException For a tag this frame does not declare.
     */
    public function titleOf(string $tag): string
    {
        return $this->declarationOf($tag)['title'];
    }

    /**
     * What a tag of this frame covers.
     *
     * @param  string  $tag  The tag.
     *
     * @throws \LogicException For a tag this frame does not declare.
     */
    public function descriptionOf(string $tag): string
    {
        return $this->declarationOf($tag)['description'];
    }

    /**
     * A tag's declaration in this frame.
     *
     * @param  string  $tag  The tag.
     * @return array{area: Area, title: string, description: string}
     *
     * @throws \LogicException For a tag this frame does not declare.
     */
    private function declarationOf(string $tag): array
    {
        return $this->tags[$tag] ?? throw new \LogicException("The contract frame declares no tag {$tag}.");
    }
}
