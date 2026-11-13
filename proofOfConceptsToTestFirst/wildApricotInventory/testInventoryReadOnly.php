#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * TEST ONLY. Proof of concept. Read only. Not part of the member system.
 *
 * Answers what is in this Wild Apricot account, for docs/design.md section 16: volumes, every
 * contact field with its type and fill rate, memberships, renewals and bundles, invoices and
 * payments, events and registrations, and which resources the key can read at all. Every data
 * request is a GET to one fixed host and a fixed set of path patterns. The one other request is
 * the POST that exchanges the API key for an access token, which the API requires; it goes to one
 * fixed address and changes nothing. The report holds counts, field names, types, fill rates,
 * month and year buckets and value shapes, never a person's name, email, id or any field value,
 * so it can be shared. The key is never printed. No file is written.
 *
 * Run it with --help for usage. Delete this directory once the result is written into the design.
 */

const API_HOST = 'api.wildapricot.org';
const TOKEN_URL = 'https://oauth.wildapricot.org/auth/token';
const API_KEY_VARIABLE = 'WILD_APRICOT_API_KEY';
const PREFERRED_API_VERSION = 'v2.3';
const API_PATH_PATTERN_LIST = [
    '#^/$#',
    '#^/v2(\.[0-9])?/accounts$#',
    '#^/v2(\.[0-9])?/accounts/[0-9]+/(contacts|contactfields|membershiplevels|bundles|membergroups|savedsearches|invoices|payments|refunds|donations|tenders|events|eventregistrations|EventRegistrationTypes|auditLogItems|ceuRecords)$#',
    '#^/v2(\.[0-9])?/accounts/[0-9]+/invoices/[0-9]+$#',
];
const PAGE_SIZE = 100;
const MAX_CONTACT_PAGES = 200;
const MAX_LIST_PAGES = 300;
const MAX_AUDIT_PAGES = 10;
const DEFAULT_MAX_EVENTS = 300;
const MAX_EVENTS_LIMIT = 1500;
const AUDIT_WINDOW_DAYS = 35;
const CONTACT_LIST_PAUSE_MICROSECONDS = 1_600_000;
const OTHER_PAUSE_MICROSECONDS = 300_000;
const RATE_LIMIT_WAIT_SECONDS = 60;
const ASYNC_POLL_SECONDS = 5;
const ASYNC_POLL_LIMIT = 24;
const TOKEN_MARGIN_SECONDS = 120;

const FLAG_PATTERN_LIST = [
    'email or text-message consent or opt-out' => '/e-?mail|newsletter|bulk|subscri|opt.?(out|in)|consent|\bsms\b|text.?messag|notif|mailing/i',
    'directory visibility or privacy' => '/director|privacy|private|public|visib|\bshow\b|\bhide\b|listing|profile access/i',
    'recurring payment, card, token or payment profile' => '/recurr|auto.?renew|auto.?pay|card|token|payment|profile id|billing|vault|gateway|processor|merchant|subscription/i',
    'terms or waiver acceptance' => '/terms|waiver|release|liabil|agree|accept|code of conduct|polic|rules/i',
    'tool certification or sign-off' => '/certif|sign.?off|signed off|check.?out|trained|training|orientation|authori[sz]ed|qualif|induction|safety|\btools?\b|equipment|machine/i',
    'access card or badge number' => '/badge|key.?card|access card|card (number|no|id|#)|\bfob\b|rfid|nfc|\bdoor\b|access code|\bprox/i',
    'identity check' => '/identity|\bid check|\bid verif|verif|driver|licen[cs]e|photo id|passport|government|birth/i',
];

const PAYPAL_NAME_PATTERN = '/pay\s*pal|subscr|profile|payer|recurring|ipn/i';
const PAYPAL_TENDER_PATTERN = '/pay\s*pal/i';
const PAYPAL_SHAPE_LIST = [
    'I-X{12}' => ['pattern' => '/^I-[A-Z0-9]{12}$/', 'meaning' => 'I- then 12 capital letters or digits, a subscription or recurring payments profile id'],
    'S-X{17}' => ['pattern' => '/^S-[A-Z0-9]{17}$/', 'meaning' => 'S- then 17 capital letters or digits, an older subscription id (19 characters in all)'],
    'X{13}' => ['pattern' => '/^(?![0-9]+$)[A-Z0-9]{13}$/', 'meaning' => '13 capital letters or digits, not all digits, a payer id'],
];
const PAYPAL_NO_SHAPE = 'no known shape';
const PAYPAL_TRANSACTION_PATTERN = '/(?<![A-Za-z0-9])(?=[A-Z0-9]{0,16}[0-9])[A-Z0-9]{17}(?![A-Za-z0-9])/';
const PAYPAL_CANDIDATE_MIN_VALUES = 3;
const PAYPAL_CANDIDATE_MIN_SHARE = 0.25;
const PAYPAL_MAX_CANDIDATES = 12;
const PAYPAL_SKELETON_LIMIT = 6;
const FIELD_SETTING_KEY_PATTERN = '/access|only|edit|visib|public|admin|member|privacy/i';

const DEFAULT_MAX_INVOICES = 200;
const MAX_INVOICES_LIMIT = 1500;
const INVOICE_KIND_LIST = [
    'MembershipApplication' => 'membership',
    'MembershipRenewal' => 'membership',
    'MembershipLevelChange' => 'membership',
    'EventRegistration' => 'event',
    'OnlineStore' => 'online store',
    'Donation' => 'donation',
    'Undefined' => 'manual or other',
];
const TAX_SOURCE_LIST = 'list';
const TAX_SOURCE_DETAILS = 'details';
const TAX_SOURCE_SKIPPED = 'skipped';
const TAX_SOURCE_NONE = 'none';

exit(main($argv));

/**
 * Runs the test and prints its report.
 *
 * @param array<int, string> $argumentList The command line, script name first.
 * @return int Exit code: 0 the report was printed, 1 no token or no account, 2 wrong usage or no
 *             key, 3 the self-test failed.
 */
function main(array $argumentList): int {
    $options = readOptions($argumentList);
    if ($options['problem'] !== '') {
        fwrite(STDERR, $options['problem'] . "\n\n" . usageText());
        return 2;
    }
    if ($options['help']) {
        echo usageText();
        return 0;
    }
    if ($options['selfTest']) {
        return runSelfTest();
    }

    $apiKey = trim((string) getenv(API_KEY_VARIABLE));
    if ($apiKey === '') {
        fwrite(STDERR, 'Set ' . API_KEY_VARIABLE . " to the API key of an authorized server application first (see README.md).\n\n" . usageText());
        return 2;
    }

    echo bannerText();

    $session = newSession($apiKey);
    $tokenProblem = ensureToken($session);
    if ($tokenProblem !== '') {
        printSection('The access token', ['No access token: ' . $tokenProblem . '.', 'Nothing else was attempted.']);
        return 1;
    }

    $rootAnswer = apiGet($session, '/', []);
    recordResource($session, 'base address (list of versions)', $rootAnswer);
    $versionList = versionsListed($rootAnswer['json']);
    $session['apiVersion'] = pickApiVersion($versionList);

    $accountsAnswer = apiGet($session, '/' . $session['apiVersion'] . '/accounts', []);
    recordResource($session, 'accounts', $accountsAnswer);
    $accountRowList = rowsOf($accountsAnswer['json'], '');
    if ($session['accountId'] === 0 && $accountRowList !== []) {
        $session['accountId'] = intOf($accountRowList[0]['Id'] ?? null);
    }
    if ($session['accountId'] === 0) {
        printSection('The account', ['No account is reachable with this key: ' . classifyAnswer($accountsAnswer) . '.', 'Nothing else was attempted.']);
        return 1;
    }
    $account = findById($accountRowList, $session['accountId']);
    printSection('0. The account and the key', describeAccount($account, count($accountRowList), $session, $versionList));

    $totalCount = countOnly($session, 'contacts, count of all', 'contacts', []);
    $memberCount = countOnly($session, 'contacts, count of members', 'contacts', ['$filter' => 'Member eq true']);
    $archivedCount = countOnly($session, 'contacts, count of archived', 'contacts', ['$filter' => 'Archived eq true']);

    $fieldAnswer = apiGet($session, resourcePath($session, 'contactfields'), []);
    recordResource($session, 'contactfields', $fieldAnswer);
    $fieldDefinitionList = rowsOf($fieldAnswer['json'], '');

    $contactListing = listAll($session, 'contacts', 'contacts', ['$async' => 'false'], 'Contacts', MAX_CONTACT_PAGES);
    printSection('1. Volumes', describeVolumes($totalCount, $memberCount, $archivedCount, $contactListing));

    $fieldStatList = fieldFillStats($fieldDefinitionList, $contactListing['rowList']);
    printSection('2. Contact fields', describeFieldInventory($fieldAnswer, $fieldStatList, count($contactListing['rowList'])));
    printSection('2a. Fields flagged by name', describeFlaggedFields($fieldStatList, count($contactListing['rowList'])));
    printSection('2b. Directory privacy set per contact', describePrivacyChoices($fieldStatList));

    $levelListing = listAll($session, 'membershiplevels', 'membershiplevels', [], '', MAX_LIST_PAGES);
    $bundleListing = listAll($session, 'bundles', 'bundles', [], '', MAX_LIST_PAGES);
    printSection('3. Memberships, renewals and bundles', describeMemberships($levelListing, $bundleListing, $contactListing, $fieldStatList));

    $invoiceListing = listAll($session, 'invoices', 'invoices', ['includeVoided' => 'true'], 'Invoices', MAX_LIST_PAGES);
    $paymentListing = listAll($session, 'payments', 'payments', [], 'Payments', MAX_LIST_PAGES);
    $tenderListing = listAll($session, 'tenders', 'tenders', [], '', 1);
    $refundCount = countOnly($session, 'refunds, count', 'refunds', []);
    $today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $auditListing = listAll($session, 'auditLogItems (last ' . AUDIT_WINDOW_DAYS . ' days)', 'auditLogItems', [
        'StartDate' => $today->modify('-' . AUDIT_WINDOW_DAYS . ' days')->format('Y-m-d'),
        'EndDate' => $today->modify('+1 day')->format('Y-m-d'),
    ], 'Items', MAX_AUDIT_PAGES);
    printSection('4. Money', describeMoney($invoiceListing, $paymentListing, $tenderListing, $refundCount, $auditListing));
    printSection('4a. The PayPal link field', describePaypalLink($fieldStatList, $fieldDefinitionList, $contactListing, $paymentListing, $tenderListing, $options['paypalField']));
    printSection('4b. Sales tax charged today', describeSalesTax(salesTaxSource($session, $invoiceListing, $options['maxInvoices'])));

    $eventListing = listAll($session, 'events', 'events', ['$async' => 'false', '$sort' => 'ByStartDate desc'], 'Events', MAX_LIST_PAGES);
    $memberIdSet = memberIdSet($contactListing['rowList']);
    $registrationStats = emptyRegistrationStats();
    $typeStats = emptyRegistrationTypeStats();
    foreach (array_slice($eventListing['rowList'], 0, $options['maxEvents']) as $event) {
        $eventId = intOf($event['Id'] ?? null);
        if ($eventId === 0) {
            continue;
        }
        $registrationListing = listAll($session, 'eventregistrations', 'eventregistrations', ['eventId' => $eventId, 'includeWaitlist' => 'true', 'includeDetails' => 'false'], '', MAX_LIST_PAGES);
        $registrationStats = addRegistrationStats($registrationStats, $registrationListing, $memberIdSet);
        $typeListing = listAll($session, 'EventRegistrationTypes', 'EventRegistrationTypes', ['eventId' => $eventId], '', 1);
        $typeStats = addRegistrationTypeStats($typeStats, $typeListing);
    }
    printSection('5. Events', describeEvents($eventListing, $options['maxEvents'], $registrationStats, $typeStats));

    foreach (['membergroups' => [], 'savedsearches' => ['$count' => 'true'], 'donations' => ['$count' => 'true'], 'ceuRecords' => ['ReturnCount' => 'true']] as $resource => $query) {
        recordResource($session, $resource . ' (probe)', apiGet($session, resourcePath($session, $resource), $query));
    }
    printSection('6. What this key could read', describeResources($session['resourceLog']));
    printSection('7. Rate limits', describeRateLimits($session));
    printSection('How to read this', readingGuide());

    return 0;
}

/**
 * Reads the command line options.
 *
 * @param array<int, string> $argumentList The command line, script name first.
 * @return array{maxEvents: int, maxInvoices: int, paypalField: string, help: bool, selfTest: bool, problem: string}
 *         `maxInvoices` caps the invoices fetched one at a time for section 4b, 0 for none.
 *         `paypalField` is the exact field name given with --paypal-field, empty when none was.
 *         `problem` is empty when the options are usable, otherwise the sentence to show.
 */
function readOptions(array $argumentList): array {
    $options = ['maxEvents' => DEFAULT_MAX_EVENTS, 'maxInvoices' => DEFAULT_MAX_INVOICES, 'paypalField' => '', 'help' => false, 'selfTest' => false, 'problem' => ''];

    foreach (array_slice($argumentList, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif ($argument === '--self-test') {
            $options['selfTest'] = true;
        } elseif (preg_match('/^--max-events=(\d{1,4})$/', $argument, $match) === 1 && (int) $match[1] <= MAX_EVENTS_LIMIT) {
            $options['maxEvents'] = (int) $match[1];
        } elseif (preg_match('/^--max-invoices=(\d{1,4})$/', $argument, $match) === 1 && (int) $match[1] <= MAX_INVOICES_LIMIT) {
            $options['maxInvoices'] = (int) $match[1];
        } elseif (preg_match('/^--paypal-field=(.*)$/s', $argument, $match) === 1) {
            $options['paypalField'] = trim($match[1]);
            if ($options['paypalField'] === '') {
                $options['problem'] = 'The field name after --paypal-field= is empty.';
            }
        } else {
            $options['problem'] = 'Not understood: ' . $argument;
        }
    }

    return $options;
}

/**
 * A fresh session: the key, the token once obtained, and what the run has seen of the API.
 *
 * @param string $apiKey The API key; it stays in memory and is never printed.
 * @return array{apiKey: string, token: string, tokenExpiresAt: int, accountId: int, scopeList: list<string>, apiVersion: string, requestCount: int, rateLimitHitCount: int, rateLimitGaveUpCount: int, lastRequestAt: float, resourceLog: array<string, array<string, int>>}
 */
function newSession(string $apiKey): array {
    return [
        'apiKey' => $apiKey,
        'token' => '',
        'tokenExpiresAt' => 0,
        'accountId' => 0,
        'scopeList' => [],
        'apiVersion' => PREFERRED_API_VERSION,
        'requestCount' => 0,
        'rateLimitHitCount' => 0,
        'rateLimitGaveUpCount' => 0,
        'lastRequestAt' => 0.0,
        'resourceLog' => [],
    ];
}

/**
 * The one request that is not a GET: it exchanges the API key for an access token at the fixed
 * token address, as the API requires. It reads nothing from the account and changes nothing.
 *
 * @param string $apiKey The API key, sent as the Basic password of the fixed user name APIKEY.
 * @return array{status: int, json: ?array<mixed>, transportError: string} `status` is 0 when no
 *         answer arrived, and `transportError` then says why.
 */
function requestToken(string $apiKey): array {
    $handle = curl_init(TOKEN_URL);
    if ($handle === false) {
        return answerOf(false);
    }
    curl_setopt_array($handle, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => 'grant_type=client_credentials&scope=auto',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Authorization: Basic ' . base64_encode('APIKEY:' . $apiKey),
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ],
        CURLOPT_USERAGENT => 'wildApricotInventory-test-readOnly',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    return answerOf($handle);
}

/**
 * Obtains a token, or a new one when the current one is about to expire. Tokens are documented
 * to last 1800 seconds, and a full run can take longer than that.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @return string Empty on success, otherwise a phrase saying why there is no token.
 */
function ensureToken(array &$session): string {
    if ($session['token'] !== '' && time() < $session['tokenExpiresAt'] - TOKEN_MARGIN_SECONDS) {
        return '';
    }

    $answer = requestToken($session['apiKey']);
    $session['requestCount']++;
    $token = readTokenAnswer($answer['json']);
    if ($answer['status'] !== 200 || $token['token'] === '') {
        return describeTokenFailure($answer);
    }

    $session['token'] = $token['token'];
    $session['tokenExpiresAt'] = time() + $token['expiresIn'];
    $session['scopeList'] = $token['scopeList'];
    if ($session['accountId'] === 0 && $token['accountIdList'] !== []) {
        $session['accountId'] = $token['accountIdList'][0];
    }

    return '';
}

/**
 * Reads the token service's answer. The documented example writes the keys in lower case
 * (access_token, permissions, accountId, availableScopes); they are matched without regard to case.
 *
 * @param ?array<mixed> $json The decoded answer.
 * @return array{token: string, expiresIn: int, accountIdList: list<int>, scopeList: list<string>}
 *         `token` is empty when the answer holds none; `expiresIn` is in seconds, 1800 when absent.
 */
function readTokenAnswer(?array $json): array {
    $json ??= [];
    $token = valueOfKey($json, 'access_token');
    $expiresIn = intOf(valueOfKey($json, 'expires_in'));
    $accountIdList = [];
    $scopeList = [];
    $permissionList = valueOfKey($json, 'permissions');
    foreach (is_array($permissionList) ? $permissionList : [] as $permission) {
        if (!is_array($permission)) {
            continue;
        }
        $accountId = intOf(valueOfKey($permission, 'accountId'));
        if ($accountId > 0) {
            $accountIdList[] = $accountId;
        }
        $availableScopeList = valueOfKey($permission, 'availableScopes');
        foreach (is_array($availableScopeList) ? $availableScopeList : [] as $scope) {
            if (is_string($scope) && !in_array($scope, $scopeList, true)) {
                $scopeList[] = $scope;
            }
        }
    }

    return [
        'token' => is_string($token) ? $token : '',
        'expiresIn' => $expiresIn > 0 ? $expiresIn : 1800,
        'accountIdList' => $accountIdList,
        'scopeList' => $scopeList,
    ];
}

/**
 * Says why the token service refused, using only the status and the standard OAuth error code.
 * The service's free-text description is not shown, in case it echoes what was sent.
 *
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer From requestToken().
 * @return string A phrase with no trailing period.
 */
function describeTokenFailure(array $answer): string {
    if ($answer['transportError'] !== '') {
        return 'no connection to the token address (' . $answer['transportError'] . ')';
    }

    $errorCode = valueOfKey($answer['json'] ?? [], 'error');
    $errorText = is_string($errorCode) && preg_match('/^[a-z_]{1,40}$/', $errorCode) === 1 ? ' [' . $errorCode . ']' : '';
    $meaning = match (true) {
        $answer['status'] === 200 => 'an answer with no token in it',
        $answer['status'] === 400 || $answer['status'] === 401 => 'the key was not accepted',
        $answer['status'] === 429 => 'too many requests, wait a minute',
        default => 'an unexpected answer',
    };

    return 'HTTP ' . $answer['status'] . ', ' . $meaning . $errorText;
}

/**
 * Whether a path is one this test may read. Any other path is a bug in this script.
 *
 * @param string $path A path on API_HOST, without the query string.
 * @return bool True when the path matches one of API_PATH_PATTERN_LIST.
 */
function isAllowedApiPath(string $path): bool {
    foreach (API_PATH_PATTERN_LIST as $pattern) {
        if (preg_match($pattern, $path) === 1) {
            return true;
        }
    }

    return false;
}

/**
 * The one function that reads data. It can only send a GET, only to API_HOST, and only to a path
 * that isAllowedApiPath() accepts; anything else throws before a request is made. It keeps to the
 * documented request rates, and waits out a rate-limit answer once before giving up.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param string $path  An allowed path, for example "/v2.3/accounts/1/contacts".
 * @param array<string, string|int> $query Query parameters.
 * @return array{status: int, json: ?array<mixed>, transportError: string} `status` is 0 when no
 *         answer arrived, and `transportError` then says why. `json` is the decoded body when it
 *         was a JSON object or list.
 */
function apiGet(array &$session, string $path, array $query): array {
    if (!isAllowedApiPath($path)) {
        throw new LogicException('Path is not on the read-only list: ' . $path);
    }

    $tokenProblem = ensureToken($session);
    if ($tokenProblem !== '') {
        return ['status' => 0, 'json' => null, 'transportError' => 'could not renew the access token: ' . $tokenProblem];
    }

    $url = 'https://' . API_HOST . $path . queryString($query);
    $isContactList = str_ends_with($path, '/contacts');
    $answer = ['status' => 0, 'json' => null, 'transportError' => 'not sent'];

    for ($attempt = 1; $attempt <= 2; $attempt++) {
        usleep(pauseNeeded($session['lastRequestAt'], microtime(true), $isContactList));
        $handle = curl_init($url);
        if ($handle === false) {
            return answerOf(false);
        }
        curl_setopt_array($handle, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $session['token'], 'Accept: application/json'],
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'wildApricotInventory-test-readOnly',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
        ]);
        $answer = answerOf($handle);
        $session['requestCount']++;
        $session['lastRequestAt'] = microtime(true);

        if ($answer['status'] !== 429) {
            return $answer;
        }
        $session['rateLimitHitCount']++;
        if ($attempt === 1) {
            sleep(RATE_LIMIT_WAIT_SECONDS);
        }
    }

    $session['rateLimitGaveUpCount']++;

    return $answer;
}

/**
 * Runs a prepared curl request and reads its answer.
 *
 * @param CurlHandle|false $handle A handle with every option set, or false when curl could not make one.
 * @return array{status: int, json: ?array<mixed>, transportError: string}
 */
function answerOf(CurlHandle|false $handle): array {
    if ($handle === false) {
        return ['status' => 0, 'json' => null, 'transportError' => 'curl could not start a request'];
    }
    $body = curl_exec($handle);
    if (!is_string($body)) {
        return ['status' => 0, 'json' => null, 'transportError' => curl_error($handle)];
    }

    $decoded = json_decode($body, true);

    return [
        'status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'json' => is_array($decoded) ? $decoded : null,
        'transportError' => '',
    ];
}

/**
 * How long to wait before the next request so the documented limits are kept: 40 contact-list
 * requests a minute and 400 of other kinds, with room to spare.
 *
 * @param float $lastRequestAt Seconds since the epoch of the previous request, 0 for none.
 * @param float $now           Seconds since the epoch now.
 * @param bool  $isContactList True for a request to the contact list.
 * @return int Microseconds to wait, 0 or more.
 */
function pauseNeeded(float $lastRequestAt, float $now, bool $isContactList): int {
    $gap = $isContactList ? CONTACT_LIST_PAUSE_MICROSECONDS : OTHER_PAUSE_MICROSECONDS;
    $elapsed = (int) (($now - $lastRequestAt) * 1_000_000);

    return max(0, $gap - $elapsed);
}

/**
 * The query string for a request, with spaces as %20 so filter expressions arrive intact.
 *
 * @param array<string, string|int> $query Query parameters.
 * @return string Empty, or "?" followed by the encoded parameters.
 */
function queryString(array $query): string {
    return $query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}

/**
 * The path of a resource under the account.
 *
 * @param array<string, mixed> $session From newSession(), with the account and version known.
 * @param string $resource The resource name as the API writes it, for example "contactfields".
 * @return string The path.
 */
function resourcePath(array $session, string $resource): string {
    return '/' . $session['apiVersion'] . '/accounts/' . $session['accountId'] . '/' . $resource;
}

/**
 * Reads every page of a list with $top and $skip, as the pagination article requires. A page that
 * starts with the same record as the page before means the server ignored $skip there, and the
 * reading stops instead of counting the same records twice.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param string $label    The name the resource is reported under in section 6.
 * @param string $resource The resource name under the account.
 * @param array<string, string|int> $query Filters, without the paging parameters.
 * @param string $wrapperKey The key that holds the rows when the answer is an object; empty when the answer is a list.
 * @param int $maxPages The most pages to read.
 * @return array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string}
 *         `readable` is false when the first page was refused, and `failure` then says how.
 *         `truncated` is true when the reading stopped early: the page cap, or a later page refused.
 */
function listAll(array &$session, string $label, string $resource, array $query, string $wrapperKey, int $maxPages): array {
    $path = resourcePath($session, $resource);
    $rowList = [];
    $previousFirstId = null;

    for ($page = 0; $page < $maxPages; $page++) {
        $answer = apiGet($session, $path, $query + ['$top' => PAGE_SIZE, '$skip' => $page * PAGE_SIZE]);
        $answer = awaitAsyncResult($session, $path, $answer, $wrapperKey);
        if ($page === 0) {
            recordResource($session, $label, $answer);
        }
        if ($answer['status'] !== 200 || $answer['json'] === null) {
            return ['readable' => $page > 0, 'rowList' => $rowList, 'truncated' => $page > 0, 'pagingIgnored' => false, 'failure' => classifyAnswer($answer)];
        }

        $pageRowList = rowsOf($answer['json'], $wrapperKey);
        $firstId = $pageRowList === [] ? null : ($pageRowList[0]['Id'] ?? null);
        if ($page > 0 && $firstId !== null && $firstId === $previousFirstId) {
            return ['readable' => true, 'rowList' => $rowList, 'truncated' => false, 'pagingIgnored' => true, 'failure' => ''];
        }
        $previousFirstId = $firstId;
        $rowList = array_merge($rowList, $pageRowList);

        if (count($pageRowList) < PAGE_SIZE) {
            return ['readable' => true, 'rowList' => $rowList, 'truncated' => false, 'pagingIgnored' => false, 'failure' => ''];
        }
    }

    return ['readable' => true, 'rowList' => $rowList, 'truncated' => true, 'pagingIgnored' => false, 'failure' => ''];
}

/**
 * When the server answered a list request asynchronously anyway (a ResultId and no rows), polls
 * the documented second step with resultId every 5 seconds until it completes or fails.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param string $path The list path.
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer The first answer.
 * @param string $wrapperKey The key that holds the rows.
 * @return array{status: int, json: ?array<mixed>, transportError: string} The answer that holds the
 *         rows, or the last one seen.
 */
function awaitAsyncResult(array &$session, string $path, array $answer, string $wrapperKey): array {
    $resultId = is_array($answer['json']) ? ($answer['json']['ResultId'] ?? null) : null;
    if ($answer['status'] !== 200 || !is_string($resultId) || $resultId === '' || rowsOf($answer['json'], $wrapperKey) !== []) {
        return $answer;
    }

    for ($poll = 1; $poll <= ASYNC_POLL_LIMIT; $poll++) {
        sleep(ASYNC_POLL_SECONDS);
        $answer = apiGet($session, $path, ['resultId' => $resultId]);
        $state = is_array($answer['json']) ? ($answer['json']['ProcessingState'] ?? '') : '';
        if ($answer['status'] !== 200 || $state === 'Complete' || $state === 'Failed') {
            return $answer;
        }
    }

    return $answer;
}

/**
 * Asks only for the number of matching records ($count), so no record is read.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param string $label    The name reported in section 6.
 * @param string $resource The resource under the account.
 * @param array<string, string|int> $query Filters.
 * @return ?int The count, or null when the server did not give one.
 */
function countOnly(array &$session, string $label, string $resource, array $query): ?int {
    $answer = apiGet($session, resourcePath($session, $resource), $query + ['$count' => 'true']);
    recordResource($session, $label, $answer);
    $count = is_array($answer['json']) ? ($answer['json']['Count'] ?? null) : null;

    return $answer['status'] === 200 && is_int($count) ? $count : null;
}

/**
 * The rows of a list answer: the answer itself when it is a list, otherwise the list under the
 * wrapper key. Both shapes are documented for the contact list.
 *
 * @param ?array<mixed> $json The decoded answer.
 * @param string $wrapperKey The key that holds the rows, or empty.
 * @return list<array<mixed>> The rows that are objects.
 */
function rowsOf(?array $json, string $wrapperKey): array {
    if ($json === null) {
        return [];
    }
    $candidate = array_is_list($json) ? $json : ($wrapperKey !== '' ? ($json[$wrapperKey] ?? []) : []);

    return is_array($candidate) ? array_values(array_filter($candidate, 'is_array')) : [];
}

/**
 * Says in a few words how a request went, from the status and the API's own error code only.
 *
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer From apiGet().
 * @return string For example "readable (HTTP 200)" or "refused (HTTP 403)".
 */
function classifyAnswer(array $answer): string {
    if ($answer['transportError'] !== '') {
        return 'no answer (' . $answer['transportError'] . ')';
    }

    $code = is_array($answer['json']) ? valueOfKey($answer['json'], 'code') : null;
    $codeText = is_string($code) && preg_match('/^[A-Za-z]{1,40}$/', $code) === 1 ? ' [' . $code . ']' : '';
    $meaning = match ($answer['status']) {
        200 => $answer['json'] === null ? 'answered, but not with JSON' : 'readable',
        400 => 'not understood',
        401, 403 => 'refused',
        404 => 'not found',
        429 => 'rate limited',
        default => 'unexpected answer',
    };

    return $meaning . ' (HTTP ' . $answer['status'] . ')' . $codeText;
}

/**
 * Notes how a request to a resource went, for section 6.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param string $label The resource's name in the report.
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer From apiGet().
 */
function recordResource(array &$session, string $label, array $answer): void {
    $outcome = classifyAnswer($answer);
    $session['resourceLog'][$label][$outcome] = ($session['resourceLog'][$label][$outcome] ?? 0) + 1;
}

/**
 * The API versions the base address lists. Its answer's shape is not documented, so any text in
 * it that looks like a version ("v2.3", or a URL ending in one) is taken.
 *
 * @param ?array<mixed> $json The decoded answer of the base address.
 * @return list<string> Versions such as "v2.3", sorted, without repeats.
 */
function versionsListed(?array $json): array {
    $versionList = [];
    $json ??= [];
    array_walk_recursive($json, static function (mixed $value) use (&$versionList): void {
        if (is_string($value) && (preg_match('#(?:^|/)v(2(?:\.[0-9])?)/?$#i', $value, $match) === 1 || preg_match('#^(2\.[0-9])$#', $value, $match) === 1)) {
            $versionList['v' . $match[1]] = true;
        }
    });
    $versionList = array_keys($versionList);
    sort($versionList, SORT_NATURAL);

    return $versionList;
}

/**
 * The version to use: the one the published specification names when the base address lists it
 * or lists nothing, otherwise the newest listed.
 *
 * @param list<string> $versionList From versionsListed().
 * @return string A version such as "v2.3".
 */
function pickApiVersion(array $versionList): string {
    if ($versionList === [] || in_array(PREFERRED_API_VERSION, $versionList, true)) {
        return PREFERRED_API_VERSION;
    }

    return $versionList[count($versionList) - 1];
}

/**
 * Describes the account and the key, without the organization's name.
 *
 * @param array<mixed> $account The account row, or empty.
 * @param int $accountCount How many accounts the key reaches.
 * @param array<string, mixed> $session From newSession().
 * @param list<string> $versionList Versions the base address listed.
 * @return list<string> Report lines.
 */
function describeAccount(array $account, int $accountCount, array $session, array $versionList): array {
    $limitInfo = is_array($account['ContactLimitInfo'] ?? null) ? $account['ContactLimitInfo'] : [];
    $currency = is_array($account['Currency'] ?? null) ? $account['Currency'] : [];
    $resourceList = is_array($account['Resources'] ?? null) ? $account['Resources'] : [];

    $lineList = [
        'Accounts this key reaches: ' . $accountCount,
        'API version used: ' . $session['apiVersion'] . ' (the base address listed: ' . ($versionList === [] ? 'nothing readable' : implode(', ', $versionList)) . ')',
        'Scopes the token was given: ' . ($session['scopeList'] === [] ? '(none listed)' : implode(', ', $session['scopeList'])),
        'Contacts, as the account reports them (archived excluded): ' . textOf($limitInfo['CurrentContactsCount'] ?? null),
        'Contact limit of the billing plan: ' . textOf($limitInfo['BillingPlanContactsLimit'] ?? null),
        'Currency: ' . textOf($currency['Code'] ?? null),
        'Resources the account lists, with the operations it says this token may use:',
    ];
    foreach ($resourceList as $resource) {
        if (is_array($resource)) {
            $operationList = is_array($resource['AllowedOperations'] ?? null) ? array_filter($resource['AllowedOperations'], 'is_string') : [];
            $lineList[] = '    ' . textOf($resource['Name'] ?? null) . ': ' . ($operationList === [] ? '(none listed)' : implode(', ', $operationList));
        }
    }
    if ($resourceList === []) {
        $lineList[] = '    (none listed)';
    }
    $lineList[] = 'A key made with the Read only setting should show GET only above.';

    return $lineList;
}

/**
 * Summarizes how many contacts and members there are.
 *
 * @param ?int $totalCount    The server's count of all contacts, archived included.
 * @param ?int $memberCount   The server's count for the filter Member eq true.
 * @param ?int $archivedCount The server's count for the filter Archived eq true.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $contactListing From listAll().
 * @return list<string> Report lines.
 */
function describeVolumes(?int $totalCount, ?int $memberCount, ?int $archivedCount, array $contactListing): array {
    $lineList = [
        'Contacts, counted by the server: ' . countText($totalCount),
        'Members (filter Member eq true): ' . countText($memberCount),
        'Archived (filter Archived eq true): ' . countText($archivedCount),
    ];
    if (!$contactListing['readable']) {
        $lineList[] = 'The contact list could not be read: ' . $contactListing['failure'] . '. Sections 2 and 3 are empty for that reason.';
        return $lineList;
    }

    $contactList = $contactListing['rowList'];
    $lineList[] = 'Contacts read for the counts below: ' . count($contactList) . listingNote($contactListing);
    $lineList[] = 'Membership enabled (MembershipEnabled true): ' . count(array_filter($contactList, static fn (array $contact): bool => ($contact['MembershipEnabled'] ?? null) === true));
    $lineList[] = 'Account administrators: ' . count(array_filter($contactList, static fn (array $contact): bool => ($contact['IsAccountAdministrator'] ?? null) === true));
    $lineList[] = 'Accepted the platform terms of use (TermsOfUseAccepted true): ' . count(array_filter($contactList, static fn (array $contact): bool => ($contact['TermsOfUseAccepted'] ?? null) === true));
    $lineList[] = 'By membership level (contacts that have one):';
    $levelled = array_values(array_filter($contactList, static fn (array $contact): bool => is_array($contact['MembershipLevel'] ?? null)));
    array_push($lineList, ...countLines(countBy($levelled, static fn (array $contact): string => textOf($contact['MembershipLevel']['Name'] ?? null)), 40));
    $lineList[] = 'By membership status (given for members only):';
    array_push($lineList, ...countLines(countBy($contactList, static fn (array $contact): string => textOf($contact['Status'] ?? null)), 20));
    $lineList[] = 'Status by whether membership is enabled:';
    array_push($lineList, ...countLines(countBy($contactList, static fn (array $contact): string => 'enabled ' . textOf($contact['MembershipEnabled'] ?? null) . ', status ' . textOf($contact['Status'] ?? null)), 20));

    return $lineList;
}

/**
 * Fill statistics for every contact field: each field the field list defines, plus any that
 * appears on contacts without being defined.
 *
 * @param list<array<mixed>> $fieldDefinitionList Rows of the contactfields answer.
 * @param list<array<mixed>> $contactList Contacts with their FieldValues.
 * @return array<string, array{name: string, systemCode: string, type: string, isSystem: bool, access: string, hasTermsInfo: bool, present: int, filled: int, trueCount: int, labelCount: array<string, int>, shapeCount: array<string, int>, privacyCount: array<string, int>}>
 *         Keyed by field name, in the field list's order. `present` counts contacts whose
 *         FieldValues carry the field at all; `filled` those where it is not empty;
 *         `privacyCount` the CustomAccessLevel each contact's value carries.
 */
function fieldFillStats(array $fieldDefinitionList, array $contactList): array {
    $statByName = [];
    foreach ($fieldDefinitionList as $definition) {
        $name = textOf($definition['FieldName'] ?? null);
        $statByName[$name] = newFieldStat($name, textOf($definition['SystemCode'] ?? null), textOf($definition['FieldType'] ?? ($definition['Type'] ?? null)), ($definition['IsSystem'] ?? null) === true, textOf($definition['Access'] ?? null), is_array($definition['RulesAndTermsInfo'] ?? null));
    }

    foreach ($contactList as $contact) {
        $fieldValueList = is_array($contact['FieldValues'] ?? null) ? $contact['FieldValues'] : [];
        foreach ($fieldValueList as $fieldValue) {
            if (!is_array($fieldValue)) {
                continue;
            }
            $name = textOf($fieldValue['FieldName'] ?? null);
            $statByName[$name] ??= newFieldStat($name, textOf($fieldValue['SystemCode'] ?? null), '(not in the field list)', false, '', false);
            $value = $fieldValue['Value'] ?? null;
            $statByName[$name]['present']++;
            if (is_string($fieldValue['CustomAccessLevel'] ?? null) && $fieldValue['CustomAccessLevel'] !== '') {
                $level = $fieldValue['CustomAccessLevel'];
                $statByName[$name]['privacyCount'][$level] = ($statByName[$name]['privacyCount'][$level] ?? 0) + 1;
            }
            if (!isFilledValue($value)) {
                continue;
            }
            $statByName[$name]['filled']++;
            if ($value === true) {
                $statByName[$name]['trueCount']++;
            }
            foreach (choiceLabelsOf($value) as $label) {
                $statByName[$name]['labelCount'][$label] = ($statByName[$name]['labelCount'][$label] ?? 0) + 1;
            }
            if (is_string($value) || is_int($value) || is_float($value)) {
                $shape = shapeOf((string) $value);
                $statByName[$name]['shapeCount'][$shape] = ($statByName[$name]['shapeCount'][$shape] ?? 0) + 1;
            }
        }
    }

    return $statByName;
}

/**
 * An empty statistic for one field.
 *
 * @param string $name The field name.
 * @param string $systemCode The field's system code.
 * @param string $type The field type.
 * @param bool $isSystem True for a field the platform defines.
 * @param string $access Who may view it: Public, Members or Nobody.
 * @param bool $hasTermsInfo True when the field carries rules-and-terms details.
 * @return array{name: string, systemCode: string, type: string, isSystem: bool, access: string, hasTermsInfo: bool, present: int, filled: int, trueCount: int, labelCount: array<string, int>, shapeCount: array<string, int>, privacyCount: array<string, int>}
 */
function newFieldStat(string $name, string $systemCode, string $type, bool $isSystem, string $access, bool $hasTermsInfo): array {
    return ['name' => $name, 'systemCode' => $systemCode, 'type' => $type, 'isSystem' => $isSystem, 'access' => $access, 'hasTermsInfo' => $hasTermsInfo, 'present' => 0, 'filled' => 0, 'trueCount' => 0, 'labelCount' => [], 'shapeCount' => [], 'privacyCount' => []];
}

/**
 * The per-contact privacy choices: for each field, how many contacts' values carry each
 * CustomAccessLevel (documented as who may see that contact's value: Public, Members or Nobody).
 *
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats().
 * @return list<string> Report lines.
 */
function describePrivacyChoices(array $statByName): array {
    $lineList = ['Field | the field\'s own access setting | contacts by the level set on their own value'];
    foreach ($statByName as $stat) {
        if ($stat['privacyCount'] === []) {
            continue;
        }
        $partList = [];
        foreach (sortedCounts($stat['privacyCount']) as $level => $count) {
            $partList[] = $level . ' ' . $count;
        }
        $lineList[] = '    ' . $stat['name'] . ' | ' . $stat['access'] . ' | ' . implode(', ', $partList);
    }

    return count($lineList) === 1 ? ['No contact value carried a CustomAccessLevel.'] : $lineList;
}

/**
 * Whether a field value counts as filled.
 *
 * @param array<mixed>|scalar|null $value A decoded field value: text, number, boolean, date text, an {Id, Label}
 *                     object or a list of them.
 * @return bool False for null, blank text, and a list or object none of whose members is filled
 *              (an option with neither id nor label).
 */
function isFilledValue(mixed $value): bool {
    if ($value === null || $value === '' || $value === []) {
        return false;
    }
    if (is_string($value)) {
        return trim($value) !== '';
    }
    if (is_array($value)) {
        return array_filter($value, 'isFilledValue') !== [];
    }

    return true;
}

/**
 * The option labels a choice value holds. Labels are set by the organization's admins, like field
 * names, and are counted, never tied to a person.
 *
 * @param array<mixed>|scalar|null $value A decoded field value.
 * @return list<string> The labels, empty when the value is not a choice.
 */
function choiceLabelsOf(mixed $value): array {
    if (!is_array($value)) {
        return [];
    }
    $optionList = array_is_list($value) ? $value : [$value];
    $labelList = [];
    foreach ($optionList as $option) {
        if (is_array($option) && is_string($option['Label'] ?? null) && $option['Label'] !== '') {
            $labelList[] = $option['Label'];
        }
    }

    return $labelList;
}

/**
 * The flags a field earns from its name and system code.
 *
 * @param string $name The field name.
 * @param string $systemCode The field's system code.
 * @param bool $hasTermsInfo True when the field carries rules-and-terms details.
 * @return list<string> Keys of FLAG_PATTERN_LIST that match.
 */
function flagsForField(string $name, string $systemCode, bool $hasTermsInfo): array {
    $flagList = [];
    $text = $name . ' ' . preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $systemCode);
    foreach (FLAG_PATTERN_LIST as $flag => $pattern) {
        if (preg_match($pattern, $text) === 1 || ($hasTermsInfo && $flag === 'terms or waiver acceptance')) {
            $flagList[] = $flag;
        }
    }

    return $flagList;
}

/**
 * The field table: every field with its kind, type, access and fill rate.
 *
 * @param array{status: int, json: ?array<mixed>, transportError: string} $fieldAnswer The contactfields answer.
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats().
 * @param int $contactCount Contacts read.
 * @return list<string> Report lines.
 */
function describeFieldInventory(array $fieldAnswer, array $statByName, int $contactCount): array {
    $lineList = ['The field list: ' . classifyAnswer($fieldAnswer) . '. Fields: ' . count($statByName) . '. Fill rate is over ' . $contactCount . ' contacts read.'];
    $lineList[] = sprintf('%-44s %-7s %-16s %-8s %7s', 'Field name', 'Kind', 'Type', 'Access', 'Filled');
    foreach ($statByName as $stat) {
        $lineList[] = sprintf(
            '%-44s %-7s %-16s %-8s %7s',
            mb_strimwidth($stat['name'], 0, 44, '~'),
            $stat['isSystem'] ? 'system' : 'custom',
            mb_strimwidth($stat['type'], 0, 16, '~'),
            mb_strimwidth($stat['access'], 0, 8, '~'),
            percentOf($stat['filled'], $contactCount),
        ) . ($stat['present'] === 0 && $contactCount > 0 ? '  (never returned on a contact)' : '');
    }

    return $lineList;
}

/**
 * The fields whose names suggest one of the things the migration must carry over, with how they
 * are filled. Booleans and choices show counts per answer; text shows value shapes only.
 *
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats().
 * @param int $contactCount Contacts read.
 * @return list<string> Report lines.
 */
function describeFlaggedFields(array $statByName, int $contactCount): array {
    $lineList = ['Matched by name only: a field can be listed under more than one heading, and a field named unusually is missed.'];
    foreach (array_keys(FLAG_PATTERN_LIST) as $flag) {
        $lineList[] = 'Looks like ' . $flag . ':';
        $matched = 0;
        foreach ($statByName as $stat) {
            if (!in_array($flag, flagsForField($stat['name'], $stat['systemCode'], $stat['hasTermsInfo']), true)) {
                continue;
            }
            $matched++;
            $lineList[] = '    ' . $stat['name'] . ' (' . $stat['type'] . ', filled ' . percentOf($stat['filled'], $contactCount) . ')';
            if ($stat['type'] === 'Boolean' || $stat['trueCount'] > 0) {
                $lineList[] = '        true: ' . $stat['trueCount'] . ', other or empty: ' . ($contactCount - $stat['trueCount']);
            }
            if ($stat['labelCount'] !== []) {
                array_push($lineList, ...array_map(static fn (string $line): string => '        ' . $line, countLines(sortedCounts($stat['labelCount']), 12)));
            } elseif ($stat['shapeCount'] !== []) {
                $lineList[] = '        value shapes (letters as a, digits as 9):';
                array_push($lineList, ...array_map(static fn (string $line): string => '        ' . $line, countLines(sortedCounts($stat['shapeCount']), 5)));
            }
        }
        if ($matched === 0) {
            $lineList[] = '    (no field name matched)';
        }
    }

    return $lineList;
}

/**
 * Membership levels, renewal dates by month, automatic renewal and bundles.
 *
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $levelListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $bundleListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $contactListing From listAll().
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats().
 * @return list<string> Report lines.
 */
function describeMemberships(array $levelListing, array $bundleListing, array $contactListing, array $statByName): array {
    $lineList = [];
    if (!$levelListing['readable']) {
        $lineList[] = 'Membership levels could not be read: ' . $levelListing['failure'] . '.';
    } else {
        $lineList[] = 'Membership levels: ' . count($levelListing['rowList']) . listingNote($levelListing);
        $lineList[] = '    name | type | renewal period | charged automatically (AutomaticRecurringPayments) | members read on it';
        $levelCount = countBy(
            array_values(array_filter($contactListing['rowList'], static fn (array $contact): bool => ($contact['MembershipEnabled'] ?? null) === true && is_array($contact['MembershipLevel'] ?? null))),
            static fn (array $contact): string => textOf($contact['MembershipLevel']['Id'] ?? null),
        );
        foreach ($levelListing['rowList'] as $level) {
            $period = is_array($level['RenewalPeriod'] ?? null) ? $level['RenewalPeriod'] : [];
            $lineList[] = '    ' . textOf($level['Name'] ?? null) . ' | ' . textOf($level['Type'] ?? null) . ' | ' . textOf($period['Kind'] ?? null)
                . ' | ' . textOf($period['AutomaticRecurringPayments'] ?? null) . ' | ' . ($levelCount[textOf($level['Id'] ?? null)] ?? 0);
        }
        $autoLevelIdSet = [];
        foreach ($levelListing['rowList'] as $level) {
            if (($level['RenewalPeriod']['AutomaticRecurringPayments'] ?? null) === true) {
                $autoLevelIdSet[textOf($level['Id'] ?? null)] = true;
            }
        }
        $lineList[] = 'Members on a level that charges automatically: ' . array_sum(array_intersect_key($levelCount, $autoLevelIdSet))
            . '; on one that does not: ' . array_sum(array_diff_key($levelCount, $autoLevelIdSet)) . '.';
        $lineList[] = 'The level setting says a level may renew automatically. Whether each member really has a saved card on file is not a documented field; see the recurring-payment fields in section 2a.';
    }

    $renewalStat = null;
    foreach ($statByName as $stat) {
        if ($stat['systemCode'] === 'RenewalDue' || strcasecmp($stat['name'], 'Renewal due') === 0) {
            $renewalStat = $stat;
            break;
        }
    }
    $lineList[] = 'Renewal due, by month:';
    if ($renewalStat === null) {
        $lineList[] = '    (no field named Renewal due was found)';
    } else {
        $renewalList = [];
        foreach ($contactListing['rowList'] as $contact) {
            foreach (is_array($contact['FieldValues'] ?? null) ? $contact['FieldValues'] : [] as $fieldValue) {
                if (is_array($fieldValue) && ($fieldValue['FieldName'] ?? null) === $renewalStat['name'] && isFilledValue($fieldValue['Value'] ?? null)) {
                    $renewalList[] = ['month' => monthOf($fieldValue['Value'])];
                }
            }
        }
        array_push($lineList, ...countLines(countBy($renewalList, static fn (array $row): string => textOf($row['month']), true), 400));
    }

    if (!$bundleListing['readable']) {
        $lineList[] = 'Bundles could not be read: ' . $bundleListing['failure'] . '.';
        return $lineList;
    }
    $bundleList = $bundleListing['rowList'];
    $lineList[] = 'Bundles: ' . count($bundleList) . listingNote($bundleListing);
    $lineList[] = 'Bundles by number of members (ParticipantsCount):';
    array_push($lineList, ...countLines(countBy($bundleList, static fn (array $bundle): string => sprintf('%3d members', intOf($bundle['ParticipantsCount'] ?? null)), true), 30));

    return $lineList;
}

/**
 * Invoices and payments by year and type, and what a payment carries that could tie it to the
 * processor's own transaction.
 *
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $invoiceListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $paymentListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $tenderListing From listAll().
 * @param ?int $refundCount The server's count of refunds.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $auditListing From listAll().
 * @return list<string> Report lines.
 */
function describeMoney(array $invoiceListing, array $paymentListing, array $tenderListing, ?int $refundCount, array $auditListing): array {
    $lineList = [];
    if (!$invoiceListing['readable']) {
        $lineList[] = 'Invoices could not be read: ' . $invoiceListing['failure'] . '.';
    } else {
        $invoiceList = $invoiceListing['rowList'];
        $lineList[] = 'Invoices, voided included: ' . count($invoiceList) . listingNote($invoiceListing);
        $lineList[] = 'Voided: ' . count(array_filter($invoiceList, static fn (array $invoice): bool => isFilledValue($invoice['VoidedDate'] ?? null)))
            . '. Fully paid: ' . count(array_filter($invoiceList, static fn (array $invoice): bool => ($invoice['IsPaid'] ?? null) === true)) . '.';
        $lineList[] = 'By year of the document date and order type:';
        array_push($lineList, ...countLines(countBy($invoiceList, static fn (array $invoice): string => yearOf($invoice['DocumentDate'] ?? ($invoice['CreatedDate'] ?? null)) . ' ' . textOf($invoice['OrderType'] ?? null), true), 400));
    }

    if (!$paymentListing['readable']) {
        $lineList[] = 'Payments could not be read: ' . $paymentListing['failure'] . '.';
    } else {
        $paymentList = $paymentListing['rowList'];
        $lineList[] = 'Payments: ' . count($paymentList) . listingNote($paymentListing);
        $lineList[] = 'By year of the document date and payment type:';
        array_push($lineList, ...countLines(countBy($paymentList, static fn (array $payment): string => yearOf($payment['DocumentDate'] ?? ($payment['CreatedDate'] ?? null)) . ' ' . textOf($payment['Type'] ?? null), true), 400));
        $lineList[] = 'By tender (how it was paid, as the organization names its tenders):';
        array_push($lineList, ...countLines(countBy($paymentList, static fn (array $payment): string => textOf(is_array($payment['Tender'] ?? null) ? ($payment['Tender']['Name'] ?? null) : null)), 20));
        $lineList[] = 'Every key a payment carried, with how many payments had it filled:';
        array_push($lineList, ...countLines(keyInventory($paymentList), 80));
        $lineList[] = 'Shapes of PaymentMethodID (documented as card last digits or a cheque number):';
        array_push($lineList, ...countLines(countBy($paymentList, static fn (array $payment): string => shapeOf(textOf($payment['PaymentMethodID'] ?? null))), 8));
        $lineList[] = 'Custom payment fields (FieldValues), with fill counts:';
        $fieldStatList = fieldFillStats([], $paymentList);
        array_push($lineList, ...($fieldStatList === [] ? ['    (none)'] : array_map(static fn (array $stat): string => '    ' . $stat['name'] . ': ' . $stat['filled'], array_values($fieldStatList))));
    }

    $lineList[] = 'Tenders defined: ' . ($tenderListing['readable'] ? count($tenderListing['rowList']) : 'not readable, ' . $tenderListing['failure']);
    $lineList[] = 'Refunds, counted by the server: ' . countText($refundCount);

    if (!$auditListing['readable']) {
        $lineList[] = 'The audit log could not be read: ' . $auditListing['failure'] . '.';
        return $lineList;
    }
    $auditList = $auditListing['rowList'];
    $lineList[] = 'Audit log items in the last ' . AUDIT_WINDOW_DAYS . ' days: ' . count($auditList) . listingNote($auditListing);
    $lineList[] = 'By document type and action:';
    array_push($lineList, ...countLines(countBy($auditList, static fn (array $item): string => textOf($item['DocumentType'] ?? null) . ' ' . textOf($item['DocumentAction'] ?? null)), 20));
    $lineList[] = 'Keys inside Properties (documented as the technical details of the transaction), with value shapes:';
    $propertyStat = propertyKeyStats($auditList);
    if ($propertyStat === []) {
        $lineList[] = '    (none)';
    }
    foreach ($propertyStat as $key => $stat) {
        $lineList[] = '    ' . $key . ': ' . $stat['count'] . '; shapes: ' . implode(' | ', array_slice(array_keys($stat['shapeCount']), 0, 3));
    }

    return $lineList;
}

/**
 * Every key the rows carry, one level of nesting included, with how many rows had it filled. Key
 * names are the API's, never a value.
 *
 * @param list<array<mixed>> $rowList The rows.
 * @return array<string, int> Filled count per key, most common first.
 */
function keyInventory(array $rowList): array {
    $countByKey = [];
    foreach ($rowList as $row) {
        foreach ($row as $key => $value) {
            $countByKey[(string) $key] = ($countByKey[(string) $key] ?? 0) + (isFilledValue($value) ? 1 : 0);
            if (is_array($value) && !array_is_list($value)) {
                foreach ($value as $innerKey => $innerValue) {
                    $path = $key . '.' . $innerKey;
                    $countByKey[$path] = ($countByKey[$path] ?? 0) + (isFilledValue($innerValue) ? 1 : 0);
                }
            }
        }
    }

    return sortedCounts($countByKey);
}

/**
 * The keys inside the audit log items' Properties, with the shapes of their values. Properties is
 * documented only as an object, so both a plain object and a list of name and value pairs are read.
 *
 * @param list<array<mixed>> $itemList Audit log items.
 * @return array<string, array{count: int, shapeCount: array<string, int>}> Per key, most common first.
 */
function propertyKeyStats(array $itemList): array {
    $statByKey = [];
    foreach ($itemList as $item) {
        $propertyList = is_array($item['Properties'] ?? null) ? $item['Properties'] : [];
        $pairList = [];
        if (array_is_list($propertyList)) {
            foreach ($propertyList as $property) {
                if (is_array($property)) {
                    $pairList[textOf($property['Name'] ?? ($property['Key'] ?? null))] = $property['Value'] ?? null;
                }
            }
        } else {
            $pairList = $propertyList;
        }
        foreach ($pairList as $key => $value) {
            $key = (string) $key;
            $statByKey[$key] ??= ['count' => 0, 'shapeCount' => []];
            $statByKey[$key]['count']++;
            $shape = shapeOf(is_scalar($value) ? (string) $value : (is_array($value) ? '(object)' : ''));
            $statByKey[$key]['shapeCount'][$shape] = ($statByKey[$key]['shapeCount'][$shape] ?? 0) + 1;
        }
    }
    uasort($statByKey, static fn (array $left, array $right): int => $right['count'] <=> $left['count']);
    foreach (array_keys($statByKey) as $key) {
        $statByKey[$key]['shapeCount'] = sortedCounts($statByKey[$key]['shapeCount']);
    }

    return $statByKey;
}

/**
 * The PayPal link field: the contact field the legacy PayPal program finds a member by. Without a
 * named field it lists candidates by name and by the shape of their values; with one it reports on
 * that field alone. Each field is checked against the payments that look like PayPal ones, and the
 * contacts that have such payments and no value are checked for the email fallback. Counts, field
 * names, tender names, level and status names and skeletons only.
 *
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats() over the contacts.
 * @param list<array<mixed>> $fieldDefinitionList Rows of the contactfields answer.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $contactListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $paymentListing From listAll().
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $tenderListing From listAll().
 * @param string $namedField The exact field name given with --paypal-field, or empty.
 * @return list<string> Report lines.
 */
function describePaypalLink(array $statByName, array $fieldDefinitionList, array $contactListing, array $paymentListing, array $tenderListing, string $namedField): array {
    $lineList = ['Known shapes, to be confirmed against the real values:'];
    foreach (PAYPAL_SHAPE_LIST as $label => $shape) {
        $lineList[] = '    ' . $label . ': ' . $shape['meaning'];
    }
    $lineList[] = 'A payment counts as PayPal-like when its tender\'s name holds "paypal", or its comment holds 17 capital';
    $lineList[] = '    letters or digits with a digit among them, the shape of a PayPal transaction id.';
    $lineList[] = 'Skeletons show each run of letters and digits by its length: X{n} capitals and digits, x{n} a run with a';
    $lineList[] = '    lowercase letter, 9{n} digits only. Punctuation is kept, and an I or S before a hyphen at the start is shown.';
    if (!$contactListing['readable']) {
        $lineList[] = 'The contact list could not be read: ' . $contactListing['failure'] . '. Nothing here can be counted.';
        return $lineList;
    }

    $contactList = $contactListing['rowList'];
    $readIdSet = [];
    foreach ($contactList as $contact) {
        $contactId = intOf($contact['Id'] ?? null);
        if ($contactId > 0) {
            $readIdSet[$contactId] = true;
        }
    }
    $emailCounts = emailFallbackCounts($contactList, $readIdSet);
    $lineList[] = 'Contacts read: ' . count($contactList) . listingNote($contactListing) . '. Whose email address another contact also has: '
        . $emailCounts['shared'] . '. With no email address: ' . $emailCounts['missing'] . '.';

    $payerIdSet = null;
    if (!$paymentListing['readable']) {
        $lineList[] = 'Payments could not be read: ' . $paymentListing['failure'] . '. The cross-check against payments is left out.';
    } else {
        $paypal = paypalPayments($paymentListing['rowList'], tenderNamesById($tenderListing['rowList']));
        $lineList[] = 'Payments read: ' . count($paymentListing['rowList']) . listingNote($paymentListing) . '. No date filter is sent; the years below show how far back the server listed.';
        $lineList[] = 'PayPal-like payments: ' . $paypal['paymentCount'] . ' (by tender name only ' . $paypal['byTenderOnly'] . ', by comment only ' . $paypal['byCommentOnly'] . ', by both ' . $paypal['byBoth'] . ')';
        $lineList[] = '    tender names that hold paypal: ' . ($paypal['tenderNameList'] === [] ? '(none)' : implode(', ', $paypal['tenderNameList']))
            . ($tenderListing['readable'] ? '' : '; the tender list could not be read, ' . $tenderListing['failure']);
        $lineList[] = '    by year of the document date:';
        array_push($lineList, ...indented(countLines($paypal['yearCount'], 100)));
        $payerIdSet = array_fill_keys(array_keys(array_intersect_key($paypal['contactPaymentCount'], $readIdSet)), true);
        $lineList[] = '    contacts they belong to: ' . count($paypal['contactPaymentCount']) . '; not among the contacts read: '
            . count(array_diff_key($paypal['contactPaymentCount'], $readIdSet)) . '; payments that name no contact: ' . $paypal['noContact'];
    }

    $valueStatByName = paypalValueStats($contactList);
    if ($namedField !== '') {
        if (!isset($statByName[$namedField])) {
            $lineList[] = 'No contact field is named exactly "' . $namedField . '". The field names are listed in section 2.';
            return $lineList;
        }
        $reasonByName = [$namedField => []];
    } else {
        $reasonByName = paypalCandidates($statByName, $valueStatByName);
        $byName = array_keys(array_filter($reasonByName, static fn (array $reasonList): bool => in_array('name', $reasonList, true)));
        $byShape = array_keys(array_filter($reasonByName, static fn (array $reasonList): bool => in_array('shape', $reasonList, true)));
        $lineList[] = 'Candidates by name (holding paypal, pay pal, subscr, profile, payer, recurring or ipn): ' . ($byName === [] ? '(none)' : implode(', ', $byName));
        $lineList[] = 'Candidates by the shape of their values (' . PAYPAL_CANDIDATE_MIN_VALUES . ' or more text values, a quarter or more in a known shape): '
            . ($byShape === [] ? '(none)' : implode(', ', $byShape));
        if ($reasonByName === []) {
            $lineList[] = 'No field is a candidate: the value may be in a field named otherwise and shaped otherwise, or not on the contact record.';
            return $lineList;
        }
    }

    $shown = 0;
    foreach ($reasonByName as $name => $reasonList) {
        if ($shown === PAYPAL_MAX_CANDIDATES) {
            $lineList[] = '(' . (count($reasonByName) - $shown) . ' more candidates not shown; name one with --paypal-field)';
            break;
        }
        $shown++;
        array_push($lineList, ...describePaypalField(
            (string) $name,
            $reasonList,
            $statByName[$name],
            findFieldDefinition($fieldDefinitionList, (string) $name),
            $valueStatByName[$name] ?? emptyPaypalValueStat(),
            count($contactList),
            $payerIdSet,
            $contactList,
            $namedField !== '',
        ));
    }

    return $lineList;
}

/**
 * One field's part of the PayPal section.
 *
 * @param string $name The field name.
 * @param list<string> $reasonList Why it is a candidate ("name", "shape"); empty for a named field.
 * @param array<string, mixed> $fieldStat The field's entry from fieldFillStats().
 * @param array<mixed> $definition The field's row of the contactfields answer, or empty.
 * @param array<string, mixed> $valueStat The field's entry from paypalValueStats().
 * @param int $contactCount Contacts read.
 * @param ?array<int, true> $payerIdSet Read contacts with PayPal-like payments; null when payments could not be read.
 * @param list<array<mixed>> $contactList Contacts read, for the email fallback.
 * @param bool $isNamed True when the field was named with --paypal-field and is treated as the answer.
 * @return list<string> Report lines.
 */
function describePaypalField(string $name, array $reasonList, array $fieldStat, array $definition, array $valueStat, int $contactCount, ?array $payerIdSet, array $contactList, bool $isNamed): array {
    $settingList = fieldSettingFacts($definition);
    $repeatedCount = array_filter($valueStat['valueCount'], static fn (int $count): bool => $count > 1);
    $lineList = [
        $isNamed ? 'The field, as named with --paypal-field: ' . $name : 'Candidate: ' . $name . ' (by ' . implode(' and by ', $reasonList) . ')',
        '    type ' . $fieldStat['type'] . ', ' . ($fieldStat['isSystem'] ? 'system' : 'custom') . ', system code ' . textOf($fieldStat['systemCode'])
            . '; settings: ' . ($settingList === [] ? '(none given)' : implode(', ', $settingList)),
        '    contacts with a value: ' . $valueStat['contactCount'] . ' (' . percentOf($valueStat['contactCount'], $contactCount) . ' of contacts read); distinct values: '
            . count($valueStat['valueCount']) . '; values held by more than one contact: ' . count($repeatedCount) . ' (on ' . array_sum($repeatedCount) . ' contacts)',
        '    text values by shape (' . $valueStat['textCount'] . ' text values):',
    ];
    foreach ([...array_keys(PAYPAL_SHAPE_LIST), PAYPAL_NO_SHAPE] as $shape) {
        $lineList[] = '        ' . $shape . ': ' . ($valueStat['shapeCount'][$shape] ?? 0);
    }
    if ($isNamed) {
        $lineList[] = '    fit no known shape: ' . ($valueStat['shapeCount'][PAYPAL_NO_SHAPE] ?? 0) . '; length of a text value, shortest '
            . ($valueStat['textCount'] === 0 ? '-' : $valueStat['shortest']) . ', longest ' . ($valueStat['textCount'] === 0 ? '-' : $valueStat['longest']);
    }
    $lineList[] = '    skeletons, most common first:';
    array_push($lineList, ...indented(countLines(sortedCounts($valueStat['skeletonCount']), PAYPAL_SKELETON_LIMIT)));
    $lineList[] = '    contacts with a value, by membership status:';
    array_push($lineList, ...indented(countLines(sortedCounts($valueStat['statusCount']), 10)));
    $lineList[] = '    contacts with a value, by membership level:';
    array_push($lineList, ...indented(countLines(sortedCounts($valueStat['levelCount']), 15)));

    if ($payerIdSet === null) {
        $lineList[] = '    against PayPal-like payments: not counted, the payments could not be read';
        return $lineList;
    }
    $cross = crossCheckCounts($valueStat['contactIdSet'], $payerIdSet);
    $fallback = emailFallbackCounts($contactList, array_diff_key($payerIdSet, $valueStat['contactIdSet']));
    $lineList[] = '    against PayPal-like payments, in contacts: a value and such payments ' . $cross['both'] . '; a value and none ' . $cross['valueOnly']
        . '; such payments and no value ' . $cross['paymentsOnly'];
    $lineList[] = '    of the ' . $cross['paymentsOnly'] . ' with such payments and no value (matched by email): whose address another contact also has '
        . $fallback['shared'] . '; with no address ' . $fallback['missing'];

    return $lineList;
}

/**
 * The fields that may hold the PayPal value, with why: their name or system code (PAYPAL_NAME_PATTERN),
 * or the share of their text values in a known PayPal shape.
 *
 * @param array<string, array<string, mixed>> $statByName From fieldFillStats().
 * @param array<string, array<string, mixed>> $valueStatByName From paypalValueStats().
 * @return array<string, list<string>> Field name to its reasons, "name" and or "shape". The strongest come
 *         first, so the likeliest field is read first and is never the one the display limit cuts:
 *         by name and shape, then by shape alone, then by name alone; within each, the field list's order.
 */
function paypalCandidates(array $statByName, array $valueStatByName): array {
    $reasonByName = [];
    foreach ($statByName as $name => $stat) {
        $reasonList = [];
        if (isPaypalNamedField((string) $name, $stat['systemCode'])) {
            $reasonList[] = 'name';
        }
        $valueStat = $valueStatByName[$name] ?? emptyPaypalValueStat();
        if (isPaypalShapeCandidate($valueStat['textCount'], $valueStat['textCount'] - ($valueStat['shapeCount'][PAYPAL_NO_SHAPE] ?? 0))) {
            $reasonList[] = 'shape';
        }
        if ($reasonList !== []) {
            $reasonByName[(string) $name] = $reasonList;
        }
    }
    $rankOf = static fn (array $reasonList): int => count($reasonList) === 2 ? 0 : ($reasonList === ['shape'] ? 1 : 2);
    uasort($reasonByName, static fn (array $left, array $right): int => $rankOf($left) <=> $rankOf($right));

    return $reasonByName;
}

/**
 * Whether a field's name or system code suggests the PayPal value.
 *
 * @param string $name The field name.
 * @param string $systemCode The field's system code.
 * @return bool True when either holds paypal, pay pal, subscr, profile, payer, recurring or ipn.
 */
function isPaypalNamedField(string $name, string $systemCode): bool {
    return preg_match(PAYPAL_NAME_PATTERN, $name . ' ' . $systemCode) === 1;
}

/**
 * Whether a field's text values are shaped enough like PayPal identifiers to be a candidate.
 *
 * @param int $textValueCount The field's filled text values.
 * @param int $knownShapeCount How many of them fit a shape in PAYPAL_SHAPE_LIST.
 * @return bool True for at least PAYPAL_CANDIDATE_MIN_VALUES values, PAYPAL_CANDIDATE_MIN_SHARE of them in a known shape.
 */
function isPaypalShapeCandidate(int $textValueCount, int $knownShapeCount): bool {
    return $textValueCount >= PAYPAL_CANDIDATE_MIN_VALUES && $knownShapeCount / $textValueCount >= PAYPAL_CANDIDATE_MIN_SHARE;
}

/**
 * The known PayPal shape a value fits. The payer id shape excludes all digits, which is the shape of
 * a millisecond timestamp or a barcode.
 *
 * @param string $value A field value; surrounding blanks are ignored.
 * @return string A key of PAYPAL_SHAPE_LIST, or empty when it fits none.
 */
function paypalShapeOf(string $value): string {
    $value = trim($value);
    foreach (PAYPAL_SHAPE_LIST as $label => $shape) {
        if (preg_match($shape['pattern'], $value) === 1) {
            return $label;
        }
    }

    return '';
}

/**
 * Per contact field, what the PayPal section counts: the contacts with a value, how many contacts
 * hold each value, and the shapes, skeletons and lengths of text values. The values are held in
 * memory only to count repeats; nothing that is printed is built from them but counts and skeletons.
 *
 * @param list<array<mixed>> $contactList Contacts with their FieldValues.
 * @return array<string, array{contactCount: int, contactIdSet: array<int, true>, valueCount: array<string, int>, textCount: int, shapeCount: array<string, int>, skeletonCount: array<string, int>, shortest: int, longest: int, statusCount: array<string, int>, levelCount: array<string, int>}>
 *         Keyed by field name; only fields some contact has filled. `shortest` and `longest` are in
 *         characters and 0 when there is no text value.
 */
function paypalValueStats(array $contactList): array {
    $statByName = [];
    foreach ($contactList as $contact) {
        $contactId = intOf($contact['Id'] ?? null);
        $status = textOf($contact['Status'] ?? null);
        $level = is_array($contact['MembershipLevel'] ?? null) ? textOf($contact['MembershipLevel']['Name'] ?? null) : '(no level)';
        foreach (is_array($contact['FieldValues'] ?? null) ? $contact['FieldValues'] : [] as $fieldValue) {
            if (!is_array($fieldValue) || !isFilledValue($fieldValue['Value'] ?? null)) {
                continue;
            }
            $name = textOf($fieldValue['FieldName'] ?? null);
            $value = $fieldValue['Value'];
            $stat = $statByName[$name] ?? emptyPaypalValueStat();
            $stat['contactCount']++;
            if ($contactId > 0) {
                $stat['contactIdSet'][$contactId] = true;
            }
            $valueKey = is_scalar($value) ? trim((string) $value) : (string) json_encode($value);
            $stat['valueCount'][$valueKey] = ($stat['valueCount'][$valueKey] ?? 0) + 1;
            $stat['statusCount'][$status] = ($stat['statusCount'][$status] ?? 0) + 1;
            $stat['levelCount'][$level] = ($stat['levelCount'][$level] ?? 0) + 1;
            if (is_string($value)) {
                $text = trim($value);
                $shape = paypalShapeOf($text);
                $shape = $shape === '' ? PAYPAL_NO_SHAPE : $shape;
                $skeleton = skeletonOf($text);
                $length = mb_strlen($text);
                $stat['textCount']++;
                $stat['shapeCount'][$shape] = ($stat['shapeCount'][$shape] ?? 0) + 1;
                $stat['skeletonCount'][$skeleton] = ($stat['skeletonCount'][$skeleton] ?? 0) + 1;
                $stat['shortest'] = $stat['textCount'] === 1 ? $length : min($stat['shortest'], $length);
                $stat['longest'] = max($stat['longest'], $length);
            }
            $statByName[$name] = $stat;
        }
    }

    return $statByName;
}

/**
 * An empty entry of paypalValueStats(), for a field no contact has filled.
 *
 * @return array{contactCount: int, contactIdSet: array<int, true>, valueCount: array<string, int>, textCount: int, shapeCount: array<string, int>, skeletonCount: array<string, int>, shortest: int, longest: int, statusCount: array<string, int>, levelCount: array<string, int>}
 */
function emptyPaypalValueStat(): array {
    return ['contactCount' => 0, 'contactIdSet' => [], 'valueCount' => [], 'textCount' => 0, 'shapeCount' => [], 'skeletonCount' => [], 'shortest' => 0, 'longest' => 0, 'statusCount' => [], 'levelCount' => []];
}

/**
 * The payments that look like PayPal ones, and whose they are. The contact ids are compared in
 * memory and never printed.
 *
 * @param list<array<mixed>> $paymentList Payments.
 * @param array<int, string> $tenderNameById From tenderNamesById(), for a payment whose Tender carries only its id.
 * @return array{paymentCount: int, byTenderOnly: int, byCommentOnly: int, byBoth: int, noContact: int, contactPaymentCount: array<int, int>, yearCount: array<string, int>, tenderNameList: list<string>}
 *         `contactPaymentCount` is PayPal-like payments per contact id; `yearCount` is by year of
 *         the document date, ordered by year; `tenderNameList` the tender names that matched.
 */
function paypalPayments(array $paymentList, array $tenderNameById): array {
    $result = ['paymentCount' => 0, 'byTenderOnly' => 0, 'byCommentOnly' => 0, 'byBoth' => 0, 'noContact' => 0, 'contactPaymentCount' => [], 'yearCount' => [], 'tenderNameList' => []];
    $matchedList = [];
    foreach ($paymentList as $payment) {
        $tender = is_array($payment['Tender'] ?? null) ? $payment['Tender'] : [];
        $tenderName = is_string($tender['Name'] ?? null) ? $tender['Name'] : ($tenderNameById[intOf($tender['Id'] ?? null)] ?? '');
        $byTender = preg_match(PAYPAL_TENDER_PATTERN, $tenderName) === 1;
        $byComment = hasPaypalTransactionId(implode(' ', array_filter([$payment['Comment'] ?? null, $payment['PublicComment'] ?? null], 'is_string')));
        if (!$byTender && !$byComment) {
            continue;
        }
        $result['paymentCount']++;
        $result[$byTender && $byComment ? 'byBoth' : ($byTender ? 'byTenderOnly' : 'byCommentOnly')]++;
        if ($byTender && !in_array($tenderName, $result['tenderNameList'], true)) {
            $result['tenderNameList'][] = $tenderName;
        }
        $contactId = intOf(is_array($payment['Contact'] ?? null) ? ($payment['Contact']['Id'] ?? null) : null);
        if ($contactId > 0) {
            $result['contactPaymentCount'][$contactId] = ($result['contactPaymentCount'][$contactId] ?? 0) + 1;
        } else {
            $result['noContact']++;
        }
        $matchedList[] = $payment;
    }
    $result['yearCount'] = countBy($matchedList, static fn (array $payment): string => yearOf($payment['DocumentDate'] ?? ($payment['CreatedDate'] ?? null)), true);

    return $result;
}

/**
 * Whether a text holds something shaped like a PayPal transaction id: 17 capital letters or digits,
 * at least one a digit, standing alone. The digit keeps out a 17-letter word in capitals.
 *
 * @param string $text A payment comment.
 * @return bool True when such a run is found.
 */
function hasPaypalTransactionId(string $text): bool {
    return preg_match(PAYPAL_TRANSACTION_PATTERN, $text) === 1;
}

/**
 * Tender names by id, for payments whose Tender is a bare reference.
 *
 * @param list<array<mixed>> $tenderList Rows of the tenders answer.
 * @return array<int, string> Name per tender id.
 */
function tenderNamesById(array $tenderList): array {
    $nameById = [];
    foreach ($tenderList as $tender) {
        $id = intOf($tender['Id'] ?? null);
        if ($id > 0 && is_string($tender['Name'] ?? null)) {
            $nameById[$id] = $tender['Name'];
        }
    }

    return $nameById;
}

/**
 * The three-way cross-check of a field against the PayPal-like payments, in contacts.
 *
 * @param array<int, true> $valueIdSet Contacts with a value in the field.
 * @param array<int, true> $payerIdSet Contacts with PayPal-like payments.
 * @return array{both: int, valueOnly: int, paymentsOnly: int}
 */
function crossCheckCounts(array $valueIdSet, array $payerIdSet): array {
    return [
        'both' => count(array_intersect_key($valueIdSet, $payerIdSet)),
        'valueOnly' => count(array_diff_key($valueIdSet, $payerIdSet)),
        'paymentsOnly' => count(array_diff_key($payerIdSet, $valueIdSet)),
    ];
}

/**
 * For a set of contacts, how many the email fallback could not tell apart: those whose email
 * address another contact read also has, and those with none. Addresses are compared without
 * regard to case or surrounding blanks and never printed.
 *
 * @param list<array<mixed>> $contactList Every contact read.
 * @param array<int, true> $contactIdSet The contacts to count.
 * @return array{shared: int, missing: int}
 */
function emailFallbackCounts(array $contactList, array $contactIdSet): array {
    $countByEmail = [];
    $emailById = [];
    foreach ($contactList as $contact) {
        $email = emailOf($contact);
        if ($email !== '') {
            $countByEmail[$email] = ($countByEmail[$email] ?? 0) + 1;
        }
        $emailById[intOf($contact['Id'] ?? null)] = $email;
    }
    $counts = ['shared' => 0, 'missing' => 0];
    foreach (array_keys($contactIdSet) as $contactId) {
        $email = $emailById[$contactId] ?? '';
        if ($email === '') {
            $counts['missing']++;
        } elseif ($countByEmail[$email] > 1) {
            $counts['shared']++;
        }
    }

    return $counts;
}

/**
 * A contact's email address, for comparison only: the Email property, or the field whose system
 * code is Email when the property is absent.
 *
 * @param array<mixed> $contact A contact.
 * @return string The address in lower case without surrounding blanks, or empty.
 */
function emailOf(array $contact): string {
    $email = $contact['Email'] ?? null;
    if (!is_string($email) || trim($email) === '') {
        foreach (is_array($contact['FieldValues'] ?? null) ? $contact['FieldValues'] : [] as $fieldValue) {
            if (is_array($fieldValue) && ($fieldValue['SystemCode'] ?? null) === 'Email' && is_string($fieldValue['Value'] ?? null)) {
                $email = $fieldValue['Value'];
                break;
            }
        }
    }

    return is_string($email) ? mb_strtolower(trim($email)) : '';
}

/**
 * Who may see or edit a field, as its definition gives it: each setting whose key names access,
 * visibility, editing, admins or members, one level of nesting included, with a yes-or-no or
 * one-word value. Settings are the organization's, never a person's.
 *
 * @param array<mixed> $definition A row of the contactfields answer, or empty.
 * @return list<string> For example "Access Nobody", "MemberAccess.Access ReadOnly".
 */
function fieldSettingFacts(array $definition): array {
    $pairList = [];
    foreach ($definition as $key => $value) {
        if (is_array($value) && !array_is_list($value)) {
            foreach ($value as $innerKey => $innerValue) {
                $pairList[] = [$key . '.' . $innerKey, $innerValue];
            }
        } else {
            $pairList[] = [(string) $key, $value];
        }
    }
    $factList = [];
    foreach ($pairList as [$path, $value]) {
        if (preg_match(FIELD_SETTING_KEY_PATTERN, $path) !== 1) {
            continue;
        }
        if (is_bool($value) || (is_string($value) && preg_match('/^[A-Za-z]{1,30}$/', $value) === 1)) {
            $factList[] = $path . ' ' . textOf($value);
        }
    }

    return $factList;
}

/**
 * A field's definition by its exact name.
 *
 * @param list<array<mixed>> $fieldDefinitionList Rows of the contactfields answer.
 * @param string $name The field name.
 * @return array<mixed> The row, or empty when no definition has that name.
 */
function findFieldDefinition(array $fieldDefinitionList, string $name): array {
    foreach ($fieldDefinitionList as $definition) {
        if (($definition['FieldName'] ?? null) === $name) {
            return $definition;
        }
    }

    return [];
}

/**
 * The invoices section 4b examines. The specification documents each invoice's lines
 * (OrderDetails) on the invoice list as well as on a single invoice, so the list already read for
 * section 4 is used whole when any of its rows carries lines, with no further request. Only when
 * none does are the most recent invoices fetched one at a time, at most $maxInvoices of them,
 * through apiGet() and its pacing. The fetching stops at the first failure while nothing has been
 * read yet, so a refused resource costs one request.
 *
 * @param array<string, mixed> $session From newSession(), updated in place.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $invoiceListing From listAll(), voided included.
 * @param int $maxInvoices The most invoices to fetch one at a time; 0 for none.
 * @return array{method: string, rowList: list<array<mixed>>, listedCount: int, listingNote: string, maxInvoices: int, requestedCount: int, failedCount: int, failure: string}
 *         `method` is one of the TAX_SOURCE_ constants. `listedCount` is how many invoices the list
 *         holds and `listingNote` says when it was not read whole. `requestedCount` and
 *         `failedCount` count the single-invoice requests, and `failure` says how the last one
 *         failed, or how the list failed when `method` is TAX_SOURCE_NONE.
 */
function salesTaxSource(array &$session, array $invoiceListing, int $maxInvoices): array {
    $source = [
        'method' => TAX_SOURCE_LIST,
        'rowList' => $invoiceListing['rowList'],
        'listedCount' => count($invoiceListing['rowList']),
        'listingNote' => listingNote($invoiceListing),
        'maxInvoices' => $maxInvoices,
        'requestedCount' => 0,
        'failedCount' => 0,
        'failure' => '',
    ];
    if (!$invoiceListing['readable']) {
        return ['method' => TAX_SOURCE_NONE, 'rowList' => [], 'failure' => $invoiceListing['failure']] + $source;
    }
    if (invoicesCarryLines($invoiceListing['rowList'])) {
        return $source;
    }
    if ($maxInvoices === 0) {
        return ['method' => TAX_SOURCE_SKIPPED, 'rowList' => []] + $source;
    }

    $source['method'] = TAX_SOURCE_DETAILS;
    $source['rowList'] = [];
    foreach (recentInvoiceIds($invoiceListing['rowList'], $maxInvoices) as $invoiceId) {
        $answer = apiGet($session, resourcePath($session, 'invoices/' . $invoiceId), []);
        recordResource($session, 'invoices, one at a time (section 4b)', $answer);
        $source['requestedCount']++;
        if ($answer['status'] === 200 && is_array($answer['json']) && !array_is_list($answer['json'])) {
            $source['rowList'][] = $answer['json'];
            continue;
        }
        $source['failedCount']++;
        $source['failure'] = classifyAnswer($answer);
        if ($source['rowList'] === []) {
            break;
        }
    }

    return $source;
}

/**
 * Whether invoice rows carry their lines: any row with a non-empty OrderDetails list.
 *
 * @param list<array<mixed>> $invoiceList Invoice rows.
 * @return bool True when at least one row lists its lines.
 */
function invoicesCarryLines(array $invoiceList): bool {
    foreach ($invoiceList as $invoice) {
        if (is_array($invoice['OrderDetails'] ?? null) && $invoice['OrderDetails'] !== []) {
            return true;
        }
    }

    return false;
}

/**
 * The ids of the most recent invoices, by document date (the creation date when there is none),
 * newest first, ties by the higher id. The ids are used to fetch and are never printed.
 *
 * @param list<array<mixed>> $invoiceList Invoice rows.
 * @param int $limit How many ids to give.
 * @return list<int> Invoice ids.
 */
function recentInvoiceIds(array $invoiceList, int $limit): array {
    $keyedList = [];
    foreach ($invoiceList as $invoice) {
        $invoiceId = intOf($invoice['Id'] ?? null);
        if ($invoiceId > 0) {
            $keyedList[] = [textOf($invoice['DocumentDate'] ?? ($invoice['CreatedDate'] ?? null)), $invoiceId];
        }
    }
    usort($keyedList, static fn (array $left, array $right): int => $right <=> $left);

    return array_slice(array_column($keyedList, 1), 0, $limit);
}

/**
 * The kind of invoice, from its documented OrderType. Wild Apricot has no order type for a manual
 * invoice; it is taken to be "Undefined", shown as "manual or other".
 *
 * @param array<mixed>|scalar|null $orderType The invoice's OrderType, a decoded JSON value.
 * @return string "membership", "event", "online store", "donation", "manual or other", "unknown"
 *                when absent, or the order type itself when it is not a documented one.
 */
function invoiceKindOf(mixed $orderType): string {
    if (!is_string($orderType) || $orderType === '') {
        return 'unknown';
    }

    return INVOICE_KIND_LIST[$orderType] ?? $orderType;
}

/**
 * Totals of the sales tax on the invoices examined, from each line's Taxes (SalesTaxInfo): its
 * NetAmount, CalculatedTax1 and CalculatedTax2, and the Tax1 and Tax2 that name the account's
 * taxes. A tax is "named" on a line when its Tax1 or Tax2 has a name or a rate, and "charged" when
 * its calculated amount is not zero; the net amount is added to a tax's total only on lines where
 * it is charged. Voided invoices are counted and left out of everything else. Nothing that names an
 * invoice or a person is kept.
 *
 * @param list<array<mixed>> $invoiceList Invoice rows with their OrderDetails.
 * @return array{examined: int, voided: int, withTaxInfo: int, withTax: int, examinedByKind: array<string, int>, withTaxByKind: array<string, int>, withTaxByYear: array<string, int>, taxByLabel: array<string, array{named: int, charged: int, tax: float, net: float, publicIdSet: bool, byYear: array<string, array{tax: float, net: float}>}>, latestYearExamined: string, latestYearWithTax: string}
 *         `withTaxInfo` counts invoices with any line that carries Taxes; `withTax` those with a
 *         line where a tax is charged. Years are of the document date; "" when there is none.
 */
function salesTaxStats(array $invoiceList): array {
    $stats = ['examined' => 0, 'voided' => 0, 'withTaxInfo' => 0, 'withTax' => 0, 'examinedByKind' => [], 'withTaxByKind' => [], 'withTaxByYear' => [], 'taxByLabel' => [], 'latestYearExamined' => '', 'latestYearWithTax' => ''];
    foreach ($invoiceList as $invoice) {
        if (isFilledValue($invoice['VoidedDate'] ?? null)) {
            $stats['voided']++;
            continue;
        }
        $stats['examined']++;
        $kind = invoiceKindOf($invoice['OrderType'] ?? null);
        $year = yearOf($invoice['DocumentDate'] ?? ($invoice['CreatedDate'] ?? null));
        $stats['examinedByKind'][$kind] = ($stats['examinedByKind'][$kind] ?? 0) + 1;
        $stats['latestYearExamined'] = $year !== 'unknown' ? max($stats['latestYearExamined'], $year) : $stats['latestYearExamined'];

        $hasTaxInfo = false;
        $hasTax = false;
        foreach (is_array($invoice['OrderDetails'] ?? null) ? $invoice['OrderDetails'] : [] as $line) {
            $taxes = is_array($line) && is_array($line['Taxes'] ?? null) ? $line['Taxes'] : null;
            if ($taxes === null) {
                continue;
            }
            $hasTaxInfo = true;
            foreach ([1, 2] as $slot) {
                $calculated = floatOf($taxes['CalculatedTax' . $slot] ?? null);
                $salesTax = is_array($taxes['Tax' . $slot] ?? null) ? $taxes['Tax' . $slot] : [];
                $name = textOf($salesTax['Name'] ?? null);
                $rate = $salesTax['Rate'] ?? null;
                if ($calculated === 0.0 && $name === '(empty)' && floatOf($rate) === 0.0) {
                    continue;
                }
                $label = 'Tax ' . $slot . ' "' . ($name === '(empty)' ? '(no name)' : $name) . '", rate ' . textOf($rate);
                $stats['taxByLabel'][$label] ??= ['named' => 0, 'charged' => 0, 'tax' => 0.0, 'net' => 0.0, 'publicIdSet' => false, 'byYear' => []];
                $stats['taxByLabel'][$label]['named']++;
                $stats['taxByLabel'][$label]['publicIdSet'] = $stats['taxByLabel'][$label]['publicIdSet'] || isFilledValue($salesTax['PublicId'] ?? null);
                if ($calculated === 0.0) {
                    continue;
                }
                $hasTax = true;
                $net = floatOf($taxes['NetAmount'] ?? null);
                $stats['taxByLabel'][$label]['charged']++;
                $stats['taxByLabel'][$label]['tax'] += $calculated;
                $stats['taxByLabel'][$label]['net'] += $net;
                $stats['taxByLabel'][$label]['byYear'][$year] ??= ['tax' => 0.0, 'net' => 0.0];
                $stats['taxByLabel'][$label]['byYear'][$year]['tax'] += $calculated;
                $stats['taxByLabel'][$label]['byYear'][$year]['net'] += $net;
            }
        }
        $stats['withTaxInfo'] += $hasTaxInfo ? 1 : 0;
        if ($hasTax) {
            $stats['withTax']++;
            $stats['withTaxByKind'][$kind] = ($stats['withTaxByKind'][$kind] ?? 0) + 1;
            $stats['withTaxByYear'][$year] = ($stats['withTaxByYear'][$year] ?? 0) + 1;
            $stats['latestYearWithTax'] = $year !== 'unknown' ? max($stats['latestYearWithTax'], $year) : $stats['latestYearWithTax'];
        }
    }
    ksort($stats['taxByLabel'], SORT_STRING);
    ksort($stats['withTaxByYear'], SORT_STRING);
    foreach (array_keys($stats['taxByLabel']) as $label) {
        ksort($stats['taxByLabel'][$label]['byYear'], SORT_STRING);
    }
    $stats['examinedByKind'] = sortedCounts($stats['examinedByKind']);
    $stats['withTaxByKind'] = sortedCounts($stats['withTaxByKind']);

    return $stats;
}

/**
 * The one sentence that says what section 4b found.
 *
 * @param array<string, mixed> $stats From salesTaxStats().
 * @return string A sentence ending in a period.
 */
function salesTaxFinding(array $stats): string {
    if ($stats['examined'] === 0) {
        return 'Not known: no invoice could be examined.';
    }
    if ($stats['withTaxInfo'] === 0) {
        return 'No invoice examined carries tax information at all, so this run cannot say whether tax is charged.';
    }
    if ($stats['withTax'] === 0) {
        return 'No invoice examined carries tax.';
    }

    $kindList = array_keys($stats['withTaxByKind']);
    $isOnly = count($kindList) < count(array_diff_key($stats['examinedByKind'], ['donation' => 0]));

    return 'Tax is charged on ' . wordList($kindList) . ' invoices' . ($isOnly ? ' only' : '') . '.';
}

/**
 * Section 4b: whether sales tax is charged, on which kinds of invoice, under what tax names and
 * rates, and how much. Counts, the account's tax names and rates, kinds, years and totals only;
 * never an invoice's number, memo, contact or single amount.
 *
 * @param array<string, mixed> $source From salesTaxSource().
 * @return list<string> Report lines.
 */
function describeSalesTax(array $source): array {
    $lineList = [
        'Wild Apricot applies up to two tax rates, by its tax settings, to membership, event, online store and',
        '    manual invoices, never to donations. Each invoice line documents its tax (OrderDetails, Taxes).',
    ];
    $lineList[] = match ($source['method']) {
        TAX_SOURCE_NONE => 'Invoices could not be read: ' . $source['failure'] . '.',
        TAX_SOURCE_LIST => 'The invoice list read for section 4 carries each invoice\'s lines, so every invoice listed was examined: '
            . $source['listedCount'] . $source['listingNote'] . '.',
        TAX_SOURCE_SKIPPED => 'The invoice list carries no lines, and --max-invoices=0 asked for no invoice to be fetched one at a time.',
        default => 'The invoice list carries no lines, so the ' . $source['maxInvoices'] . ' most recent invoices were fetched one at a time (--max-invoices), paced as'
            . ' every other request: ' . count($source['rowList']) . ' read of ' . $source['listedCount'] . ' listed' . $source['listingNote']
            . ($source['failedCount'] > 0 ? '; could not be read: ' . $source['failedCount'] . ', the last ' . $source['failure'] : '') . '.',
    };

    $stats = salesTaxStats($source['rowList']);
    if ($source['rowList'] !== []) {
        $lineList[] = 'Invoices examined: ' . $stats['examined'] . ' (voided, left out of everything here: ' . $stats['voided'] . '). With tax information on any line: '
            . $stats['withTaxInfo'] . '. With tax charged on any line: ' . $stats['withTax'] . '.';
        $lineList[] = 'Invoices with tax, by kind, of those examined of that kind:';
        foreach ($stats['examinedByKind'] as $kind => $count) {
            $lineList[] = '    ' . $kind . ': ' . ($stats['withTaxByKind'][$kind] ?? 0) . ' of ' . $count;
        }
        $lineList[] = 'Invoices with tax, by year of the document date:';
        array_push($lineList, ...countLines($stats['withTaxByYear'], 100));
        $lineList[] = 'Taxes named on invoice lines (the account\'s settings), with the lines naming each and the lines charged:';
        foreach ($stats['taxByLabel'] as $label => $tax) {
            $lineList[] = '    ' . $label . ($tax['publicIdSet'] ? ', public tax id set' : '') . ': lines ' . $tax['named'] . ', charged ' . $tax['charged'];
        }
        if ($stats['taxByLabel'] === []) {
            $lineList[] = '    (none)';
        }
        $slotList = array_unique(array_map(static fn (string $label): string => substr($label, 0, 5), array_keys(array_filter($stats['taxByLabel'], static fn (array $tax): bool => $tax['charged'] > 0))));
        $lineList[] = 'Taxes charged: ' . match (count($slotList)) {
            0 => 'none',
            1 => 'one (' . reset($slotList) . ' only)',
            default => 'two (Tax 1 and Tax 2)',
        } . '.';
        $lineList[] = 'Totals, the tax charged and the net amount it was charged on, per tax and per year:';
        foreach ($stats['taxByLabel'] as $label => $tax) {
            if ($tax['charged'] === 0) {
                continue;
            }
            $lineList[] = '    ' . $label . ': tax ' . moneyText($tax['tax']) . ' on net ' . moneyText($tax['net']);
            foreach ($tax['byYear'] as $year => $yearTotal) {
                $lineList[] = '        ' . $year . ': tax ' . moneyText($yearTotal['tax']) . ' on net ' . moneyText($yearTotal['net']);
            }
        }
        if ($stats['withTax'] === 0) {
            $lineList[] = '    (none)';
        }
        $lineList[] = 'Latest year examined: ' . ($stats['latestYearExamined'] === '' ? 'unknown' : $stats['latestYearExamined'])
            . '. Latest year with tax: ' . ($stats['latestYearWithTax'] === '' ? 'none' : $stats['latestYearWithTax']) . '.';
    }
    $lineList[] = 'Event registration types set to use the account\'s tax settings are counted in section 5.';
    $lineList[] = 'Found: ' . salesTaxFinding($stats);

    return $lineList;
}

/**
 * A list of words joined as a sentence would: "a", "a and b", "a, b and c".
 *
 * @param list<string> $wordList The words.
 * @return string The joined words, empty for none.
 */
function wordList(array $wordList): string {
    $last = array_pop($wordList);

    return $wordList === [] ? (string) $last : implode(', ', $wordList) . ' and ' . $last;
}

/**
 * A total of money as text, in the account's currency (section 0), two decimals.
 *
 * @param float $amount The amount.
 * @return string For example "11.90".
 */
function moneyText(float $amount): string {
    return number_format($amount, 2, '.', '');
}

/**
 * A decoded JSON value as a number.
 *
 * @param array<mixed>|scalar|null $value A decoded JSON value.
 * @return float The number, or 0.0 when the value is not a number or numeric text.
 */
function floatOf(mixed $value): float {
    if (is_int($value) || is_float($value)) {
        return (float) $value;
    }

    return is_string($value) && is_numeric($value) ? (float) $value : 0.0;
}

/**
 * The ids of contacts whose membership is enabled, to tell member registrants from others. The
 * ids are compared in memory and never printed.
 *
 * @param list<array<mixed>> $contactList Contacts.
 * @return array<int, true> Member contact ids as keys.
 */
function memberIdSet(array $contactList): array {
    $idSet = [];
    foreach ($contactList as $contact) {
        $id = intOf($contact['Id'] ?? null);
        if ($id > 0 && ($contact['MembershipEnabled'] ?? null) === true) {
            $idSet[$id] = true;
        }
    }

    return $idSet;
}

/**
 * Empty registration counters.
 *
 * @return array{eventsRead: int, eventsRefused: int, eventsTruncated: int, total: int, onWaitlist: int, checkedIn: int, guest: int, memberRegistrant: int, otherRegistrant: int, eventsWithCheckIn: int, byStatus: array<string, int>}
 */
function emptyRegistrationStats(): array {
    return ['eventsRead' => 0, 'eventsRefused' => 0, 'eventsTruncated' => 0, 'total' => 0, 'onWaitlist' => 0, 'checkedIn' => 0, 'guest' => 0, 'memberRegistrant' => 0, 'otherRegistrant' => 0, 'eventsWithCheckIn' => 0, 'byStatus' => []];
}

/**
 * Adds one event's registrations to the counters.
 *
 * @param array<string, mixed> $stats From emptyRegistrationStats() or a previous call.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $listing From listAll().
 * @param array<int, true> $memberIdSet From memberIdSet(); a registrant outside it is counted as
 *                                      not a current member, which includes contacts not read.
 * @return array<string, mixed> The counters with this event added.
 */
function addRegistrationStats(array $stats, array $listing, array $memberIdSet): array {
    if (!$listing['readable']) {
        $stats['eventsRefused']++;
        return $stats;
    }
    $stats['eventsRead']++;
    $stats['eventsTruncated'] += $listing['truncated'] ? 1 : 0;
    $anyCheckIn = false;
    foreach ($listing['rowList'] as $registration) {
        $stats['total']++;
        $stats['onWaitlist'] += ($registration['OnWaitlist'] ?? null) === true ? 1 : 0;
        $stats['guest'] += ($registration['IsGuestRegistration'] ?? null) === true ? 1 : 0;
        if (($registration['IsCheckedIn'] ?? null) === true) {
            $stats['checkedIn']++;
            $anyCheckIn = true;
        }
        $contactId = intOf(is_array($registration['Contact'] ?? null) ? ($registration['Contact']['Id'] ?? null) : null);
        if (isset($memberIdSet[$contactId])) {
            $stats['memberRegistrant']++;
        } else {
            $stats['otherRegistrant']++;
        }
        $status = textOf($registration['Status'] ?? null);
        $stats['byStatus'][$status] = ($stats['byStatus'][$status] ?? 0) + 1;
    }
    $stats['eventsWithCheckIn'] += $anyCheckIn ? 1 : 0;

    return $stats;
}

/**
 * Empty registration type counters.
 *
 * @return array{eventsRead: int, eventsRefused: int, total: int, waitlistEnabled: int, taxScope: int, byAvailability: array<string, int>}
 *         `taxScope` counts the types set to use the account's tax settings (UseTaxScopeSettings).
 */
function emptyRegistrationTypeStats(): array {
    return ['eventsRead' => 0, 'eventsRefused' => 0, 'total' => 0, 'waitlistEnabled' => 0, 'taxScope' => 0, 'byAvailability' => []];
}

/**
 * Adds one event's registration types to the counters.
 *
 * @param array<string, mixed> $stats From emptyRegistrationTypeStats() or a previous call.
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $listing From listAll().
 * @return array<string, mixed> The counters with this event added.
 */
function addRegistrationTypeStats(array $stats, array $listing): array {
    if (!$listing['readable']) {
        $stats['eventsRefused']++;
        return $stats;
    }
    $stats['eventsRead']++;
    foreach ($listing['rowList'] as $type) {
        $stats['total']++;
        $stats['waitlistEnabled'] += ($type['IsWaitlistEnabled'] ?? null) === true ? 1 : 0;
        $stats['taxScope'] += ($type['UseTaxScopeSettings'] ?? null) === true ? 1 : 0;
        $availability = textOf($type['Availability'] ?? null);
        $stats['byAvailability'][$availability] = ($stats['byAvailability'][$availability] ?? 0) + 1;
    }

    return $stats;
}

/**
 * Events by year, registrations, check-in, waitlist and member versus non-member registration.
 *
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $eventListing From listAll().
 * @param int $maxEvents How many of the most recent events had their registrations read.
 * @param array<string, mixed> $registrationStats From addRegistrationStats().
 * @param array<string, mixed> $typeStats From addRegistrationTypeStats().
 * @return list<string> Report lines.
 */
function describeEvents(array $eventListing, int $maxEvents, array $registrationStats, array $typeStats): array {
    if (!$eventListing['readable']) {
        return ['Events could not be read: ' . $eventListing['failure'] . '.'];
    }

    $eventList = $eventListing['rowList'];
    $lineList = ['Events: ' . count($eventList) . listingNote($eventListing)];
    $lineList[] = 'By year of the start date:';
    array_push($lineList, ...countLines(countBy($eventList, static fn (array $event): string => yearOf($event['StartDate'] ?? null), true), 100));
    $lineList[] = 'By event type:';
    array_push($lineList, ...countLines(countBy($eventList, static fn (array $event): string => textOf($event['EventType'] ?? null)), 10));
    $lineList[] = 'As the event list counts them: confirmed registrations ' . array_sum(array_map(static fn (array $event): int => intOf($event['ConfirmedRegistrationsCount'] ?? null), $eventList))
        . ', pending ' . array_sum(array_map(static fn (array $event): int => intOf($event['PendingRegistrationsCount'] ?? null), $eventList))
        . ', checked in ' . array_sum(array_map(static fn (array $event): int => intOf($event['CheckedInAttendeesNumber'] ?? null), $eventList))
        . ', events with any check-in ' . count(array_filter($eventList, static fn (array $event): bool => intOf($event['CheckedInAttendeesNumber'] ?? null) > 0)) . '.';

    $lineList[] = 'Registrations read, for the ' . min($maxEvents, count($eventList)) . ' most recent events (--max-events):';
    $lineList[] = '    events read: ' . $registrationStats['eventsRead'] . ', refused: ' . $registrationStats['eventsRefused'] . ', stopped early: ' . $registrationStats['eventsTruncated'];
    $lineList[] = '    registrations: ' . $registrationStats['total'] . ', on the waitlist: ' . $registrationStats['onWaitlist'] . ', guests: ' . $registrationStats['guest'];
    $lineList[] = '    checked in: ' . $registrationStats['checkedIn'] . ' (' . percentOf($registrationStats['checkedIn'], $registrationStats['total']) . '), events with any check-in: ' . $registrationStats['eventsWithCheckIn'];
    $lineList[] = '    registrant is a current member: ' . $registrationStats['memberRegistrant'] . ', is not (or was not among the contacts read): ' . $registrationStats['otherRegistrant'];
    $lineList[] = '    by status:';
    array_push($lineList, ...array_map(static fn (string $line): string => '    ' . $line, countLines(sortedCounts($registrationStats['byStatus']), 12)));
    $lineList[] = 'Registration types read: ' . $typeStats['total'] . ' across ' . $typeStats['eventsRead'] . ' events (refused for ' . $typeStats['eventsRefused'] . '); with a waitlist enabled: ' . $typeStats['waitlistEnabled']
        . '; set to use the account\'s tax settings (UseTaxScopeSettings): ' . $typeStats['taxScope'];
    $lineList[] = '    by who may use them (Availability):';
    array_push($lineList, ...array_map(static fn (string $line): string => '    ' . $line, countLines(sortedCounts($typeStats['byAvailability']), 10)));

    return $lineList;
}

/**
 * How each resource answered.
 *
 * @param array<string, array<string, int>> $resourceLog From the session.
 * @return list<string> Report lines.
 */
function describeResources(array $resourceLog): array {
    $lineList = [];
    foreach ($resourceLog as $label => $outcomeCount) {
        $partList = [];
        foreach ($outcomeCount as $outcome => $count) {
            $partList[] = $outcome . ($count > 1 ? ' x' . $count : '');
        }
        $lineList[] = $label . ': ' . implode('; ', $partList);
    }

    return $lineList === [] ? ['(nothing was asked)'] : $lineList;
}

/**
 * Whether the run met the rate limit, and how many requests it made.
 *
 * @param array<string, mixed> $session From newSession().
 * @return list<string> Report lines.
 */
function describeRateLimits(array $session): array {
    return [
        'Requests made, the token request included: ' . $session['requestCount'],
        'Rate-limit answers (HTTP 429): ' . $session['rateLimitHitCount'] . '. Each was waited out once for ' . RATE_LIMIT_WAIT_SECONDS . ' seconds.',
        'Requests abandoned after a second rate-limit answer: ' . $session['rateLimitGaveUpCount'] . ($session['rateLimitGaveUpCount'] > 0 ? '. The lists they belong to are marked as stopped early.' : '.'),
    ];
}

/**
 * The guide printed under the numbers.
 *
 * @return list<string> Report lines.
 */
function readingGuide(): array {
    return [
        'Section 2a is the one to read first. For each heading, the question is whether a field holds it.',
        '  A recurring-payment field that is well filled may hold the link to each member\'s saved card.',
        '  None found: the link is not in the contact record this key can read, and has to come from',
        '  the payment company or from an export.',
        'Section 4 says whether a payment carries anything that could name the processor\'s own',
        '  transaction: look at the payment keys, the PaymentMethodID shapes and the audit Properties keys.',
        'Section 4a finds the field the legacy PayPal program matches members by. It is that field when nearly',
        '  every contact with PayPal-like payments has a value in it ("such payments and no value" near 0), no',
        '  value is held by more than one contact, and the values fit one shape. Then run again with',
        '  --paypal-field="that name" to confirm it. Look further when many contacts with such payments have no',
        '  value, values repeat, or the skeletons are mixed or fit no known shape: the field may be named and',
        '  shaped otherwise, or the program may be matching most members by email.',
        'Section 4b: "No invoice examined carries tax", with the latest year examined the current one, means no',
        '  tax is charged today (with fewer invoices examined than listed, it holds for the recent ones only).',
        'Section 4b: "Tax is charged on ..." with the latest year with tax the current one means tax is charged',
        '  today; the new system must carry it on, or the treasurer must decide to stop.',
        'Anything "refused" or "not found" in section 6 is a finding, not a failure of the test.',
        'A list marked "stopped early" or "the server ignored paging" was not read whole; its counts are a floor.',
        'Nothing above contains a name, an email, an id, a field value or the key. It can be shared as it is.',
    ];
}

/**
 * A note for a listing that was not read whole.
 *
 * @param array{readable: bool, rowList: list<array<mixed>>, truncated: bool, pagingIgnored: bool, failure: string} $listing From listAll().
 * @return string Empty, or a parenthesized note with a leading space.
 */
function listingNote(array $listing): string {
    if ($listing['truncated']) {
        return ' (stopped early' . ($listing['failure'] !== '' ? ': ' . $listing['failure'] : ' at the page cap') . '; counts are a floor)';
    }

    return $listing['pagingIgnored'] ? ' (the server ignored paging; only the first page was counted)' : '';
}

/**
 * Finds a row by its Id.
 *
 * @param list<array<mixed>> $rowList Rows.
 * @param int $id The id.
 * @return array<mixed> The row, or the first row when none matches, or empty.
 */
function findById(array $rowList, int $id): array {
    foreach ($rowList as $row) {
        if (intOf($row['Id'] ?? null) === $id) {
            return $row;
        }
    }

    return $rowList[0] ?? [];
}

/**
 * Counts rows by a key taken from each row.
 *
 * @param list<array<mixed>> $rowList The rows.
 * @param callable(array<mixed>): string $keyOf Gives the key for one row.
 * @param bool $orderByKey True to order by key ascending (years, months); false for most common first.
 * @return array<string, int> Count per key, in the order asked for.
 */
function countBy(array $rowList, callable $keyOf, bool $orderByKey = false): array {
    $countByKey = [];
    foreach ($rowList as $row) {
        $key = $keyOf($row);
        $countByKey[$key] = ($countByKey[$key] ?? 0) + 1;
    }
    if (!$orderByKey) {
        return sortedCounts($countByKey);
    }

    $keyList = array_map('strval', array_keys($countByKey));
    sort($keyList, SORT_STRING);
    $ordered = [];
    foreach ($keyList as $key) {
        $ordered[$key] = $countByKey[$key];
    }

    return $ordered;
}

/**
 * Orders counts most common first, ties by key.
 *
 * @param array<array-key, int> $countByKey Counts.
 * @return array<string, int> The same counts, ordered.
 */
function sortedCounts(array $countByKey): array {
    $keyList = array_map('strval', array_keys($countByKey));
    usort($keyList, static fn (string $left, string $right): int => [$countByKey[$right], $left] <=> [$countByKey[$left], $right]);
    $ordered = [];
    foreach ($keyList as $key) {
        $ordered[$key] = $countByKey[$key];
    }

    return $ordered;
}

/**
 * Turns counts into indented report lines.
 *
 * @param array<string, int> $countByKey Counts.
 * @param int $limit How many keys to show before summing the rest into one line.
 * @return list<string> Report lines.
 */
function countLines(array $countByKey, int $limit): array {
    $lineList = [];
    $shown = 0;
    $restTotal = 0;
    foreach ($countByKey as $key => $count) {
        if ($shown < $limit) {
            $lineList[] = '    ' . $key . ': ' . $count;
            $shown++;
        } else {
            $restTotal += $count;
        }
    }
    if ($restTotal > 0) {
        $lineList[] = '    (others: ' . $restTotal . ')';
    }

    return $lineList === [] ? ['    (none)'] : $lineList;
}

/**
 * Reduces a text to its shape so its pattern can be shared without its content: each run of
 * letters becomes "a" and each run of digits "9".
 *
 * @param string $text Any text, or "(empty)".
 * @return string The shape, at most 60 characters.
 */
function shapeOf(string $text): string {
    if (trim($text) === '' || $text === '(empty)') {
        return '(empty)';
    }

    $shape = preg_replace(['/\p{L}+/u', '/\d+/'], ['a', '9'], $text);

    return is_string($shape) ? mb_substr($shape, 0, 60) : '(unreadable)';
}

/**
 * Reduces a value to a skeleton that keeps the lengths shapeOf() drops, for identifiers that mix
 * letters and digits: each run of letters and digits becomes X{n} (capitals and digits), x{n} (it
 * holds a lowercase letter) or 9{n} (digits only), where n is its length; everything else is kept.
 * An I or S followed by a hyphen at the start is kept as itself, being PayPal's type marker and the
 * same for everyone; no other letter or digit of the value survives.
 *
 * @param string $value Any text.
 * @return string The skeleton, at most 60 characters, or "(empty)".
 */
function skeletonOf(string $value): string {
    $value = trim($value);
    if ($value === '') {
        return '(empty)';
    }
    $prefix = '';
    if (preg_match('/^[IS]-/', $value) === 1) {
        $prefix = $value[0];
        $value = substr($value, 1);
    }

    $skeleton = preg_replace_callback('/[\p{L}\p{N}]+/u', static function (array $match): string {
        $class = preg_match('/^\p{N}+$/u', $match[0]) === 1 ? '9' : (preg_match('/\p{Ll}/u', $match[0]) === 1 ? 'x' : 'X');

        return $class . '{' . mb_strlen($match[0]) . '}';
    }, $value);

    return is_string($skeleton) ? mb_substr($prefix . $skeleton, 0, 60) : '(unreadable)';
}

/**
 * Indents report lines one step further.
 *
 * @param list<string> $lineList Report lines.
 * @return list<string> The same lines, four spaces further in.
 */
function indented(array $lineList): array {
    return array_map(static fn (string $line): string => '    ' . $line, $lineList);
}

/**
 * The year and month of a date value.
 *
 * @param array<mixed>|scalar|null $timestamp A decoded JSON value, expected to be ISO 8601 text.
 * @return string "YYYY-MM", or "unknown".
 */
function monthOf(mixed $timestamp): string {
    return is_string($timestamp) && preg_match('/^(\d{4}-\d{2})/', $timestamp, $match) === 1 ? $match[1] : 'unknown';
}

/**
 * The year of a date value.
 *
 * @param array<mixed>|scalar|null $timestamp A decoded JSON value, expected to be ISO 8601 text.
 * @return string "YYYY", or "unknown".
 */
function yearOf(mixed $timestamp): string {
    return is_string($timestamp) && preg_match('/^(\d{4})-/', $timestamp, $match) === 1 ? $match[1] : 'unknown';
}

/**
 * A share as a percentage.
 *
 * @param int $part  The part.
 * @param int $whole The whole.
 * @return string For example "42.5%", or "-" when the whole is 0.
 */
function percentOf(int $part, int $whole): string {
    return $whole <= 0 ? '-' : sprintf('%.1f%%', 100 * $part / $whole);
}

/**
 * A count, or a word saying it is unknown.
 *
 * @param ?int $count A count from the server.
 * @return string The count, or "not given".
 */
function countText(?int $count): string {
    return $count === null ? 'not given (see section 6)' : (string) $count;
}

/**
 * Looks a key up without regard to case.
 *
 * @param array<mixed> $object A decoded JSON object.
 * @param string $key The key.
 * @return mixed The value, or null when the key is absent.
 */
function valueOfKey(array $object, string $key): mixed {
    foreach ($object as $candidate => $value) {
        if (strcasecmp((string) $candidate, $key) === 0) {
            return $value;
        }
    }

    return null;
}

/**
 * A decoded JSON value as text for a count key or a report line.
 *
 * @param array<mixed>|scalar|null $value A decoded JSON value.
 * @return string The value as text; "(empty)" for null, an empty string, a list or an object.
 */
function textOf(mixed $value): string {
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }

    return is_string($value) && $value !== '' ? $value : '(empty)';
}

/**
 * A decoded JSON value as a whole number.
 *
 * @param array<mixed>|scalar|null $value A decoded JSON value.
 * @return int The number, or 0 when the value is not a whole number.
 */
function intOf(mixed $value): int {
    if (is_int($value)) {
        return $value;
    }
    if (is_float($value) && floor($value) === $value) {
        return (int) $value;
    }

    return is_string($value) && ctype_digit($value) ? (int) $value : 0;
}

/**
 * Prints one titled block of the report.
 *
 * @param string $title The block's heading.
 * @param list<string> $lineList Its lines.
 */
function printSection(string $title, array $lineList): void {
    echo "\n" . $title . "\n" . str_repeat('-', strlen($title)) . "\n";
    foreach ($lineList as $line) {
        echo '  ' . $line . "\n";
    }
}

/**
 * The label printed at the top of every run.
 *
 * @return string The banner, ending in a newline.
 */
function bannerText(): string {
    $rule = str_repeat('=', 70) . "\n";

    return $rule
        . " TEST ONLY - PROOF OF CONCEPT - READ ONLY\n"
        . " Inventories what the Wild Apricot account holds. Changes nothing.\n"
        . " Not part of the member system.\n"
        . $rule;
}

/**
 * How to run the test.
 *
 * @return string Usage text, ending in a newline.
 */
function usageText(): string {
    return bannerText() . <<<TEXT

    Usage:
      WILD_APRICOT_API_KEY=... php testInventoryReadOnly.php [--max-events=N] [--max-invoices=N] [--paypal-field="Field name"]
      php testInventoryReadOnly.php --self-test
      php testInventoryReadOnly.php --help

    WILD_APRICOT_API_KEY  The API key of a server application authorized in Wild Apricot
                          (Apps, Authorized applications), ideally with the Read only setting.
                          Read from the environment so it is never on the command line. It is
                          not printed and not stored.
    --max-events=N        Read registrations for the N most recent events. Default 300.
    --max-invoices=N      For section 4b, when the invoice list carries no invoice lines: fetch
                          the N most recent invoices one at a time for their tax details.
                          Default 200, at most 1500, 0 for none. Unused when the list carries them.
    --paypal-field="Name" The exact name of the contact field that holds the PayPal value, once
                          section 4a has found it. That section then reports on that field alone,
                          as the answer, with how many values fit no known shape and their lengths.
    --self-test           Check the script's own helpers with made-up values. No network, no key.

    A full run takes several minutes: the contact list is read at most 40 pages a minute, as
    Wild Apricot's documentation asks. The output holds counts, field names and patterns only.

    TEXT;
}

/**
 * Checks the script's own helpers with made-up values. Uses no network and no key.
 *
 * @return int Exit code: 0 every check passed, 3 at least one failed.
 */
function runSelfTest(): int {
    $fakeSession = newSession('unused');
    $refusedPathList = [];
    foreach (['/v2.3/accounts/1/contacts/5', '/rpc/1/VoidInvoice', '/v2.3/accounts/1/payments/7/AllocateInvoice', '/auth/token', '/v2.3/accounts/1/contacts?x=1'] as $path) {
        try {
            apiGet($fakeSession, $path, []);
            $refusedPathList[] = 'sent ' . $path;
        } catch (LogicException) {
            $refusedPathList[] = 'refused';
        }
    }

    $fieldList = [
        ['FieldName' => 'Renewal due', 'SystemCode' => 'RenewalDue', 'FieldType' => 'DateTime', 'IsSystem' => true, 'Access' => 'Nobody'],
        ['FieldName' => 'Shop key fob', 'SystemCode' => 'custom-1', 'FieldType' => 'String', 'IsSystem' => false, 'Access' => 'Nobody'],
        ['FieldName' => 'Liability form', 'SystemCode' => 'custom-2', 'FieldType' => 'Boolean', 'IsSystem' => false, 'Access' => 'Nobody', 'RulesAndTermsInfo' => ['Text' => 'x']],
    ];
    $contactList = [
        ['Id' => 11, 'MembershipEnabled' => true, 'Status' => 'Active', 'MembershipLevel' => ['Id' => 1, 'Name' => 'Level A'], 'FieldValues' => [
            ['FieldName' => 'Renewal due', 'SystemCode' => 'RenewalDue', 'Value' => '1999-03-09T00:00:00'],
            ['FieldName' => 'Shop key fob', 'SystemCode' => 'custom-1', 'Value' => 'K-0042', 'CustomAccessLevel' => 'Nobody'],
            ['FieldName' => 'Liability form', 'SystemCode' => 'custom-2', 'Value' => true],
            ['FieldName' => 'Tool sign-offs', 'SystemCode' => 'custom-3', 'Value' => [['Id' => 4, 'Label' => 'Lathe'], ['Id' => 5, 'Label' => 'Laser']]],
        ]],
        ['Id' => 12, 'MembershipEnabled' => false, 'FieldValues' => [
            ['FieldName' => 'Renewal due', 'SystemCode' => 'RenewalDue', 'Value' => null],
            ['FieldName' => 'Shop key fob', 'SystemCode' => 'custom-1', 'Value' => '  '],
            ['FieldName' => 'Liability form', 'SystemCode' => 'custom-2', 'Value' => false],
        ]],
    ];
    $stat = fieldFillStats($fieldList, $contactList);
    $listing = static fn (array $rowList): array => ['readable' => true, 'rowList' => $rowList, 'truncated' => false, 'pagingIgnored' => false, 'failure' => ''];
    $refused = ['readable' => false, 'rowList' => [], 'truncated' => false, 'pagingIgnored' => false, 'failure' => 'refused (HTTP 403)'];
    $registrationStats = addRegistrationStats(emptyRegistrationStats(), $listing([
        ['Contact' => ['Id' => 11], 'IsCheckedIn' => true, 'OnWaitlist' => false, 'Status' => 'Paid'],
        ['Contact' => ['Id' => 99], 'IsCheckedIn' => false, 'OnWaitlist' => true, 'Status' => 'OnWaitlist'],
    ]), [11 => true]);
    $registrationStats = addRegistrationStats($registrationStats, $refused, []);
    $typeStats = addRegistrationTypeStats(emptyRegistrationTypeStats(), $listing([['Availability' => 'MembersOnly', 'IsWaitlistEnabled' => true], ['Availability' => 'Everyone']]));
    $memberships = describeMemberships(
        $listing([['Id' => 1, 'Name' => 'Level A', 'Type' => 'Individual', 'RenewalPeriod' => ['Kind' => 'Monthly', 'AutomaticRecurringPayments' => true]]]),
        $listing([['ParticipantsCount' => 3], ['ParticipantsCount' => 3]]),
        $listing($contactList),
        $stat,
    );
    $money = describeMoney(
        $listing([['DocumentDate' => '1999-03-09T10:00:00', 'OrderType' => 'MembershipRenewal', 'IsPaid' => true]]),
        $listing([['DocumentDate' => '1998-01-02', 'Type' => 'InvoicePayment', 'Tender' => ['Name' => 'Tender A'], 'PaymentMethodID' => '4242']]),
        $listing([['Name' => 'Tender A']]),
        7,
        $listing([['DocumentType' => 'Payment', 'DocumentAction' => 'Created', 'Properties' => [['Name' => 'TransactionId', 'Value' => 'ch_9X2']]]]),
    );
    $events = describeEvents($listing([['Id' => 1, 'StartDate' => '1999-03-09T18:00:00', 'EventType' => 'Regular', 'ConfirmedRegistrationsCount' => 2, 'CheckedInAttendeesNumber' => 1]]), 300, $registrationStats, $typeStats);
    $volumes = describeVolumes(2, 1, 0, $listing($contactList));

    $paypalFieldList = [
        ['FieldName' => 'Paypal subscr id', 'SystemCode' => 'custom-9', 'FieldType' => 'String', 'IsSystem' => false, 'Access' => 'Nobody', 'AdminOnly' => true, 'MemberAccess' => ['Access' => 'ReadOnly'], 'Description' => 'not printed'],
        ['FieldName' => 'Notes', 'SystemCode' => 'custom-10', 'FieldType' => 'String', 'IsSystem' => false, 'Access' => 'Nobody'],
    ];
    $paypalContactList = [
        ['Id' => 21, 'Email' => 'one@example.test', 'Status' => 'Active', 'MembershipLevel' => ['Id' => 1, 'Name' => 'Level A'], 'FieldValues' => [
            ['FieldName' => 'Paypal subscr id', 'SystemCode' => 'custom-9', 'Value' => 'I-ABCD1234EFGH'],
            ['FieldName' => 'Member code', 'SystemCode' => 'custom-11', 'Value' => 'ABCDEFGHJK123'],
        ]],
        ['Id' => 22, 'Email' => ' ONE@example.test', 'Status' => 'Lapsed', 'MembershipLevel' => ['Id' => 1, 'Name' => 'Level A'], 'FieldValues' => [
            ['FieldName' => 'Paypal subscr id', 'SystemCode' => 'custom-9', 'Value' => 'S-ABCDE12345FGHIJ6K'],
            ['FieldName' => 'Member code', 'SystemCode' => 'custom-11', 'Value' => 'ZXCVBNMASD456'],
        ]],
        ['Id' => 23, 'Email' => 'three@example.test', 'Status' => 'Active', 'MembershipLevel' => ['Id' => 2, 'Name' => 'Level B'], 'FieldValues' => [
            ['FieldName' => 'Paypal subscr id', 'SystemCode' => 'custom-9', 'Value' => 'I-ABCD1234EFGH '],
        ]],
        ['Id' => 24, 'FieldValues' => [
            ['FieldName' => 'Notes', 'SystemCode' => 'custom-10', 'Value' => 'made-up note'],
            ['FieldName' => 'Paypal subscr id', 'SystemCode' => 'custom-9', 'Value' => ''],
        ]],
        ['Id' => 25, 'FieldValues' => [
            ['FieldName' => 'Email', 'SystemCode' => 'Email', 'Value' => 'Five@Example.test'],
            ['FieldName' => 'Member code', 'SystemCode' => 'custom-11', 'Value' => '1234567890123'],
        ]],
    ];
    $paypalPaymentList = [
        ['Contact' => ['Id' => 21], 'Tender' => ['Id' => 7], 'Comment' => '', 'DocumentDate' => '1999-03-09T10:00:00'],
        ['Contact' => ['Id' => 24], 'Tender' => ['Id' => 8, 'Name' => 'Check'], 'Comment' => 'IPN 1AB23456CD789012E', 'DocumentDate' => '1998-01-02'],
        ['Contact' => ['Id' => 22], 'Tender' => ['Id' => 8, 'Name' => 'Check'], 'Comment' => 'MEMBERSHIPRENEWAL', 'DocumentDate' => '1999-04-01'],
        ['Contact' => ['Id' => 99], 'Tender' => ['Id' => 7, 'Name' => 'PayPal'], 'PublicComment' => 'txn 1AB23456CD789012F', 'DocumentDate' => '1999-05-01'],
        ['Tender' => ['Id' => 7], 'DocumentDate' => '1999-06-01'],
    ];
    $paypalTenderList = [['Id' => 7, 'Name' => 'PayPal'], ['Id' => 8, 'Name' => 'Check']];
    $paypalStat = fieldFillStats($paypalFieldList, $paypalContactList);
    $paypalValueStat = paypalValueStats($paypalContactList);
    $paypalPaymentStat = paypalPayments($paypalPaymentList, tenderNamesById($paypalTenderList));
    $paypalSection = describePaypalLink($paypalStat, $paypalFieldList, $listing($paypalContactList), $listing($paypalPaymentList), $listing($paypalTenderList), '');
    $paypalNamedSection = describePaypalLink($paypalStat, $paypalFieldList, $listing($paypalContactList), $listing($paypalPaymentList), $listing($paypalTenderList), 'Paypal subscr id');
    $paypalSectionText = implode("\n", [...$paypalSection, ...$paypalNamedSection]);

    $salesTax = static fn (string $name, float $rate): array => ['Name' => $name, 'PublicId' => 'PUB-31337', 'Rate' => $rate];
    $taxInvoiceList = [
        ['Id' => 501, 'DocumentNumber' => '90417', 'OrderType' => 'EventRegistration', 'DocumentDate' => '1999-03-09T10:00:00', 'Value' => 53.5, 'Memo' => 'made-up memo', 'PublicMemo' => 'made-up public memo',
            'Contact' => ['Id' => 4321, 'Name' => 'Made Up Person'], 'OrderDetails' => [
                ['Value' => 50.0, 'OrderDetailType' => 'EventRegistration', 'Notes' => 'made-up line note', 'Taxes' => ['NetAmount' => 50.0, 'CalculatedTax1' => 3.5, 'CalculatedTax2' => 0, 'Amount' => 53.5, 'RoundedAmount' => 53.5, 'Tax1' => $salesTax('Sales tax', 7), 'Tax2' => null]],
            ]],
        ['Id' => 502, 'DocumentNumber' => '90418', 'OrderType' => 'EventRegistration', 'DocumentDate' => '1998-11-02', 'Value' => 21.4, 'Contact' => ['Id' => 4322], 'OrderDetails' => [
            ['Value' => 20, 'Taxes' => ['NetAmount' => 20, 'CalculatedTax1' => 1.4, 'CalculatedTax2' => 0.0, 'Tax1' => $salesTax('Sales tax', 7)]],
        ]],
        ['Id' => 503, 'OrderType' => 'MembershipRenewal', 'DocumentDate' => '1999-01-05', 'OrderDetails' => [
            ['Value' => 40, 'Taxes' => ['NetAmount' => 40, 'CalculatedTax1' => 0, 'CalculatedTax2' => 0, 'Tax1' => ['Name' => '', 'Rate' => 0]]],
        ]],
        ['Id' => 504, 'OrderType' => 'Donation', 'DocumentDate' => '1999-02-01', 'OrderDetails' => [['Value' => 10, 'OrderDetailType' => 'Donation']]],
        ['Id' => 505, 'OrderType' => 'OnlineStore', 'DocumentDate' => '1999-02-02', 'VoidedDate' => '1999-02-03', 'OrderDetails' => [
            ['Value' => 10, 'Taxes' => ['NetAmount' => 10, 'CalculatedTax1' => 0.7, 'Tax1' => $salesTax('Sales tax', 7)]],
        ]],
        ['Id' => 506, 'OrderType' => 'Undefined', 'DocumentDate' => '1999-04-01', 'Memo' => 'made-up manual memo', 'OrderDetails' => [
            ['Value' => 108, 'Taxes' => ['NetAmount' => 100, 'CalculatedTax1' => 7, 'CalculatedTax2' => 1, 'Tax1' => $salesTax('Sales tax', 7), 'Tax2' => $salesTax('County surtax', 1)]],
            ['Value' => 5, 'Taxes' => ['NetAmount' => 5, 'CalculatedTax1' => 0, 'CalculatedTax2' => 0, 'Tax1' => $salesTax('Sales tax', 7)]],
        ]],
    ];
    $taxSource = static fn (string $method, array $rowList): array => ['method' => $method, 'rowList' => $rowList, 'listedCount' => 9, 'listingNote' => '', 'maxInvoices' => 6, 'requestedCount' => 7, 'failedCount' => 1, 'failure' => 'not found (HTTP 404)'];
    $taxStat = salesTaxStats($taxInvoiceList);
    $taxSection = describeSalesTax($taxSource(TAX_SOURCE_LIST, $taxInvoiceList));
    $taxDetailSection = describeSalesTax($taxSource(TAX_SOURCE_DETAILS, $taxInvoiceList));
    $taxSectionText = implode("\n", [...$taxSection, ...$taxDetailSection]);
    $noTaxList = [$taxInvoiceList[2], $taxInvoiceList[3]];

    $checkList = [
        ['every path off the read-only list is refused before any request', $refusedPathList, ['refused', 'refused', 'refused', 'refused', 'refused']],
        ['listed paths are allowed', [isAllowedApiPath('/'), isAllowedApiPath('/v2.3/accounts'), isAllowedApiPath('/v2.3/accounts/123/contacts'), isAllowedApiPath('/v2.3/accounts/123/EventRegistrationTypes')], [true, true, true, true]],
        ['an unlisted resource is not allowed', isAllowedApiPath('/v2.3/accounts/123/attachments'), false],
        ['the token answer is read in the documented lower case', readTokenAnswer(['access_token' => 'abc', 'expires_in' => 1800, 'permissions' => [['accountId' => 123, 'availableScopes' => ['contacts_view', 'finances_view']]]]), ['token' => 'abc', 'expiresIn' => 1800, 'accountIdList' => [123], 'scopeList' => ['contacts_view', 'finances_view']]],
        ['the token answer is read in other cases too', readTokenAnswer(['Access_Token' => 'x', 'Permissions' => [['AccountId' => 5]]])['accountIdList'], [5]],
        ['no token in the answer', readTokenAnswer(null)['token'], ''],
        ['a refused key is described without the service text', describeTokenFailure(['status' => 400, 'json' => ['error' => 'invalid_client', 'error_description' => 'secret text'], 'transportError' => '']), 'HTTP 400, the key was not accepted [invalid_client]'],
        ['a token error code that is not a plain word is dropped', describeTokenFailure(['status' => 401, 'json' => ['error' => 'Key abc123 bad'], 'transportError' => '']), 'HTTP 401, the key was not accepted'],
        ['answers are classified', array_map('classifyAnswer', [
            ['status' => 200, 'json' => [], 'transportError' => ''],
            ['status' => 403, 'json' => null, 'transportError' => ''],
            ['status' => 404, 'json' => null, 'transportError' => ''],
            ['status' => 400, 'json' => ['code' => 'Validation', 'message' => 'x'], 'transportError' => ''],
            ['status' => 0, 'json' => null, 'transportError' => 'timeout'],
        ]), ['readable (HTTP 200)', 'refused (HTTP 403)', 'not found (HTTP 404)', 'not understood (HTTP 400) [Validation]', 'no answer (timeout)']],
        ['rows of a plain list', count(rowsOf([['Id' => 1], ['Id' => 2]], 'Contacts')), 2],
        ['rows under a wrapper', count(rowsOf(['Contacts' => [['Id' => 1]], 'ResultId' => 'r'], 'Contacts')), 1],
        ['no rows in an async receipt', rowsOf(['ResultId' => 'r', 'ProcessingState' => 'Waiting'], 'Contacts'), []],
        ['versions are found in the base answer', versionsListed([['Version' => '2.2', 'Url' => 'https://api.wildapricot.org/v2.2/'], ['Url' => 'https://api.wildapricot.org/v2.3/']]), ['v2.2', 'v2.3']],
        ['the specification version is used when listed', pickApiVersion(['v2.1', 'v2.3']), 'v2.3'],
        ['the newest listed is used otherwise', pickApiVersion(['v2', 'v2.1']), 'v2.1'],
        ['the specification version is used when nothing is listed', pickApiVersion([]), 'v2.3'],
        ['a contact-list request waits for its documented gap', pauseNeeded(100.0, 100.5, true), CONTACT_LIST_PAUSE_MICROSECONDS - 500000],
        ['no wait after a long gap', pauseNeeded(100.0, 200.0, false), 0],
        ['filters keep their spaces as %20', queryString(['$filter' => 'Member eq true', '$top' => 100]), '?%24filter=Member%20eq%20true&%24top=100'],
        ['filled values', array_map('isFilledValue', [null, '', '  ', [], ['Id' => null, 'Label' => ''], ['Id' => 3, 'Label' => 'x'], false, 0, 'x', [['Id' => 1]]]), [false, false, false, false, false, true, true, true, true, true]],
        ['choice labels', choiceLabelsOf([['Id' => 1, 'Label' => 'Lathe'], ['Id' => 2, 'Label' => 'Laser']]), ['Lathe', 'Laser']],
        ['a single choice label', choiceLabelsOf(['Id' => 1, 'Label' => 'Yes']), ['Yes']],
        ['flags from a name', flagsForField('Recurring payment profile', '', false), ['recurring payment, card, token or payment profile']],
        ['flags from a system code', flagsForField('Shown', 'ReceiveNewsletters', false), ['email or text-message consent or opt-out']],
        ['flags from terms details', flagsForField('Form one', '', true), ['terms or waiver acceptance']],
        ['several flags at once', flagsForField('Badge card number', '', false), ['recurring payment, card, token or payment profile', 'access card or badge number']],
        ['no flag for a plain field', flagsForField('First name', 'FirstName', false), []],
        ['fill counts a field', [$stat['Shop key fob']['present'], $stat['Shop key fob']['filled']], [2, 1]],
        ['a boolean counts its true answers', [$stat['Liability form']['filled'], $stat['Liability form']['trueCount']], [2, 1]],
        ['a field not in the list is still counted', [$stat['Tool sign-offs']['type'], $stat['Tool sign-offs']['labelCount']], ['(not in the field list)', ['Lathe' => 1, 'Laser' => 1]]],
        ['a value is reduced to its shape', array_keys($stat['Shop key fob']['shapeCount']), ['a-9']],
        ['a per-contact privacy choice is counted', describePrivacyChoices($stat), ['Field | the field\'s own access setting | contacts by the level set on their own value', '    Shop key fob | Nobody | Nobody 1']],
        ['no privacy choices says so', describePrivacyChoices([]), ['No contact value carried a CustomAccessLevel.']],
        ['flagged fields show fill and shapes, not values', array_values(array_intersect(describeFlaggedFields($stat, 2), ['    Shop key fob (String, filled 50.0%)', '            a-9: 1', '    Liability form (Boolean, filled 100.0%)', '        true: 1, other or empty: 1'])), ['    Liability form (Boolean, filled 100.0%)', '        true: 1, other or empty: 1', '    Shop key fob (String, filled 50.0%)', '            a-9: 1']],
        ['the field table has a row per field', count(describeFieldInventory(['status' => 200, 'json' => [], 'transportError' => ''], $stat, 2)), 2 + count($stat)],
        ['the account is described without its name', array_slice(describeAccount(['Name' => 'Not printed', 'Currency' => ['Code' => 'USD'], 'Resources' => [['Name' => 'Contacts', 'AllowedOperations' => ['GET']]]], 1, $fakeSession, ['v2.3']), 0, 1), ['Accounts this key reaches: 1']],
        ['the account name never appears', str_contains(implode("\n", describeAccount(['Name' => 'Not printed'], 1, $fakeSession, [])), 'Not printed'), false],
        ['counts sort most common first', sortedCounts(['b' => 1, 'a' => 1, 'c' => 2]), ['c' => 2, 'a' => 1, 'b' => 1]],
        ['text of decoded values', [textOf(true), textOf(null), textOf(5), countText(null), countText(3)], ['true', '(empty)', '5', 'not given (see section 6)', '3']],
        ['the banner and usage label the run as a test', [str_contains(bannerText(), 'TEST ONLY'), str_contains(usageText(), API_KEY_VARIABLE), count(readingGuide()) > 0], [true, true, true]],
        ['shape hides letters and digits', shapeOf('Renewal for member #10442'), 'a a a #9'],
        ['shape of nothing', shapeOf(' '), '(empty)'],
        ['month from an ISO string', monthOf('1999-03-09T10:11:12'), '1999-03'],
        ['year from an ISO string', yearOf('1999-03-09'), '1999'],
        ['month from nonsense', [monthOf(['x']), yearOf(42)], ['unknown', 'unknown']],
        ['percent', [percentOf(1, 3), percentOf(1, 0)], ['33.3%', '-']],
        ['counts, most common first', countBy([['k' => 'b'], ['k' => 'a'], ['k' => 'b']], static fn (array $row): string => textOf($row['k'])), ['b' => 2, 'a' => 1]],
        ['counts, by key', countBy([['k' => 'b'], ['k' => 'a']], static fn (array $row): string => textOf($row['k']), true), ['a' => 1, 'b' => 1]],
        ['the rest are summed', countLines(['a' => 3, 'b' => 2, 'c' => 1], 1), ['    a: 3', '    (others: 3)']],
        ['no counts says so', countLines([], 3), ['    (none)']],
        ['keys are inventoried with fill counts', keyInventory([['Id' => 1, 'Tender' => ['Name' => 'x'], 'Comment' => ''], ['Id' => 2, 'Comment' => null]]), ['Id' => 2, 'Tender' => 1, 'Tender.Name' => 1, 'Comment' => 0]],
        ['audit properties as name and value pairs', propertyKeyStats([['Properties' => [['Name' => 'TransactionId', 'Value' => 'ch_9X2']]]]), ['TransactionId' => ['count' => 1, 'shapeCount' => ['a_9a9' => 1]]]],
        ['audit properties as an object', array_keys(propertyKeyStats([['Properties' => ['Gateway' => 'x', 'Amount' => 5]]])), ['Gateway', 'Amount']],
        ['member ids', memberIdSet($contactList), [11 => true]],
        ['registrations are counted', [$registrationStats['total'], $registrationStats['checkedIn'], $registrationStats['onWaitlist'], $registrationStats['memberRegistrant'], $registrationStats['otherRegistrant'], $registrationStats['eventsRefused']], [2, 1, 1, 1, 1, 1]],
        ['registration types are counted', [$typeStats['total'], $typeStats['waitlistEnabled'], $typeStats['byAvailability']], [2, 1, ['MembersOnly' => 1, 'Everyone' => 1]]],
        ['a row is found by id', findById([['Id' => 1], ['Id' => 2]], 2), ['Id' => 2]],
        ['an int from a decoded value', [intOf('12'), intOf(3.0), intOf('x')], [12, 3, 0]],
        ['a key is found without regard to case', valueOfKey(['AccountId' => 5], 'accountId'), 5],
        ['a truncated listing says so', listingNote(['readable' => true, 'rowList' => [], 'truncated' => true, 'pagingIgnored' => false, 'failure' => '']), ' (stopped early at the page cap; counts are a floor)'],
        ['volumes count levels and status', array_values(array_intersect($volumes, ['    Level A: 1', '    Active: 1', 'Membership enabled (MembershipEnabled true): 1'])), ['Membership enabled (MembershipEnabled true): 1', '    Level A: 1', '    Active: 1']],
        ['renewals are bucketed by month and bundles by size', array_values(array_intersect($memberships, ['    1999-03: 1', '      3 members: 2', 'Members on a level that charges automatically: 1; on one that does not: 0.'])), ['Members on a level that charges automatically: 1; on one that does not: 0.', '    1999-03: 1', '      3 members: 2']],
        ['money is bucketed by year and type', array_values(array_intersect($money, ['    1999 MembershipRenewal: 1', '    1998 InvoicePayment: 1', '    9: 1', 'Refunds, counted by the server: 7'])), ['    1999 MembershipRenewal: 1', '    1998 InvoicePayment: 1', '    9: 1', 'Refunds, counted by the server: 7']],
        ['events are bucketed by year', array_values(array_intersect($events, ['    1999: 1'])), ['    1999: 1']],
        ['a refused list is reported, not thrown', describeEvents($refused, 1, $registrationStats, $typeStats), ['Events could not be read: refused (HTTP 403).']],
        ['resources are listed with their outcomes', describeResources(['events' => ['readable (HTTP 200)' => 2]]), ['events: readable (HTTP 200) x2']],
        ['rate limits are reported', describeRateLimits($fakeSession)[1], 'Rate-limit answers (HTTP 429): 0. Each was waited out once for 60 seconds.'],
        ['options are read', readOptions(['x', '--max-events=5']), ['maxEvents' => 5, 'maxInvoices' => DEFAULT_MAX_INVOICES, 'paypalField' => '', 'help' => false, 'selfTest' => false, 'problem' => '']],
        ['a bad option is refused', readOptions(['x', '--write'])['problem'], 'Not understood: --write'],
        ['the PayPal field is read whole, spaces kept inside', readOptions(['x', '--paypal-field= Paypal subscr id '])['paypalField'], 'Paypal subscr id'],
        ['an empty PayPal field name is refused', [readOptions(['x', '--paypal-field='])['problem'], readOptions(['x', '--paypal-field'])['problem']], ['The field name after --paypal-field= is empty.', 'Not understood: --paypal-field']],
        ['PayPal shapes are recognized', array_map('paypalShapeOf', ['I-ABCD1234EFGH', ' S-ABCDE12345FGHIJ6K ', 'ABCDEFGHJK123', 'QWERTYUIOPASD']), ['I-X{12}', 'S-X{17}', 'X{13}', 'X{13}']],
        ['near misses fit no PayPal shape', array_map('paypalShapeOf', ['1234567890123', 'i-abcd1234efgh', 'I-ABCD1234EFG', 'S-ABCDE12345FGHIJ6', 'ABCDEFGHJK12', 'X-ABCD1234EFGH']), ['', '', '', '', '', '']],
        ['a PayPal transaction id is found in a comment', array_map('hasPaypalTransactionId', ['IPN 1AB23456CD789012E', 'txn:1AB23456CD789012E.', 'MEMBERSHIPRENEWAL', '1AB23456CD789012EX', 'x1AB23456CD789012E', '']), [true, true, false, false, false, false]],
        ['skeletons keep lengths and the type marker only', array_map('skeletonOf', ['I-ABCD1234EFGH', 'S-ABCDE12345FGHIJ6K', 'A-12 bc', 'Ab.c9', '1234567890123', 'one@example.test', '  ']), ['I-X{12}', 'S-X{17}', 'X{1}-9{2} x{2}', 'x{2}.x{2}', '9{13}', 'x{3}@x{7}.x{4}', '(empty)']],
        ['a skeleton never carries a letter or digit of the value', preg_match('/[A-WYZa-wyz]/', skeletonOf('Qwerty-Uiop 77 zz')), 0],
        ['PayPal field names are recognized', [isPaypalNamedField('PayPal subscription', ''), isPaypalNamedField('Pay Pal id', ''), isPaypalNamedField('Shown', 'RecurringProfileId'), isPaypalNamedField('Payer', ''), isPaypalNamedField('IPN ref', ''), isPaypalNamedField('First name', 'FirstName')], [true, true, true, true, true, false]],
        ['the shape candidate rule', [isPaypalShapeCandidate(3, 1), isPaypalShapeCandidate(4, 1), isPaypalShapeCandidate(5, 1), isPaypalShapeCandidate(2, 2), isPaypalShapeCandidate(0, 0)], [true, true, false, false, false]],
        ['candidates by name and by shape', paypalCandidates($paypalStat, $paypalValueStat), ['Paypal subscr id' => ['name', 'shape'], 'Member code' => ['shape']]],
        ['candidates are ordered strongest first', array_keys(paypalCandidates(
            ['Profile note' => ['systemCode' => 'custom-1'], 'Code' => ['systemCode' => 'custom-2'], 'Payer ref' => ['systemCode' => 'custom-3']],
            ['Code' => ['textCount' => 4] + emptyPaypalValueStat(), 'Payer ref' => ['textCount' => 4] + emptyPaypalValueStat()],
        )), ['Payer ref', 'Code', 'Profile note']],
        ['PayPal field values are counted', [$paypalValueStat['Paypal subscr id']['contactCount'], count($paypalValueStat['Paypal subscr id']['valueCount']), $paypalValueStat['Paypal subscr id']['shapeCount'], $paypalValueStat['Paypal subscr id']['skeletonCount'], $paypalValueStat['Paypal subscr id']['shortest'], $paypalValueStat['Paypal subscr id']['longest']], [3, 2, ['I-X{12}' => 2, 'S-X{17}' => 1], ['I-X{12}' => 2, 'S-X{17}' => 1], 14, 19]],
        ['PayPal field values by status and level', [$paypalValueStat['Paypal subscr id']['statusCount'], $paypalValueStat['Paypal subscr id']['levelCount']], [['Active' => 2, 'Lapsed' => 1], ['Level A' => 2, 'Level B' => 1]]],
        ['PayPal-like payments by tender and comment', [$paypalPaymentStat['paymentCount'], $paypalPaymentStat['byTenderOnly'], $paypalPaymentStat['byCommentOnly'], $paypalPaymentStat['byBoth'], $paypalPaymentStat['noContact'], $paypalPaymentStat['contactPaymentCount'], $paypalPaymentStat['yearCount'], $paypalPaymentStat['tenderNameList']], [4, 2, 1, 1, 1, [21 => 1, 24 => 1, 99 => 1], ['1998' => 1, '1999' => 3], ['PayPal']]],
        ['the three-way cross-check', crossCheckCounts([21 => true, 22 => true, 23 => true], [21 => true, 24 => true]), ['both' => 1, 'valueOnly' => 2, 'paymentsOnly' => 1]],
        ['the email fallback counts shared and missing addresses', [emailFallbackCounts($paypalContactList, [21 => true, 22 => true, 23 => true, 24 => true, 25 => true]), emailFallbackCounts($paypalContactList, [24 => true])], [['shared' => 2, 'missing' => 1], ['shared' => 0, 'missing' => 1]]],
        ['an email is read from the property or the Email field', [emailOf($paypalContactList[1]), emailOf($paypalContactList[4]), emailOf($paypalContactList[3])], ['one@example.test', 'five@example.test', '']],
        ['field settings show access, not the description', fieldSettingFacts($paypalFieldList[0]), ['Access Nobody', 'AdminOnly true', 'MemberAccess.Access ReadOnly']],
        ['the PayPal section lists candidates and the cross-check', array_values(array_unique(array_intersect($paypalSection, [
            'Candidates by name (holding paypal, pay pal, subscr, profile, payer, recurring or ipn): Paypal subscr id',
            'Candidate: Paypal subscr id (by name and by shape)',
            '    contacts with a value: 3 (60.0% of contacts read); distinct values: 2; values held by more than one contact: 1 (on 2 contacts)',
            '    against PayPal-like payments, in contacts: a value and such payments 1; a value and none 2; such payments and no value 1',
            '    of the 1 with such payments and no value (matched by email): whose address another contact also has 0; with no address 1',
        ]))), [
            'Candidates by name (holding paypal, pay pal, subscr, profile, payer, recurring or ipn): Paypal subscr id',
            'Candidate: Paypal subscr id (by name and by shape)',
            '    contacts with a value: 3 (60.0% of contacts read); distinct values: 2; values held by more than one contact: 1 (on 2 contacts)',
            '    against PayPal-like payments, in contacts: a value and such payments 1; a value and none 2; such payments and no value 1',
            '    of the 1 with such payments and no value (matched by email): whose address another contact also has 0; with no address 1',
        ]],
        ['a named PayPal field is the answer, with lengths', array_values(array_intersect($paypalNamedSection, ['The field, as named with --paypal-field: Paypal subscr id', '    fit no known shape: 0; length of a text value, shortest 14, longest 19'])), ['The field, as named with --paypal-field: Paypal subscr id', '    fit no known shape: 0; length of a text value, shortest 14, longest 19']],
        ['a named PayPal field leaves out the other candidates', str_contains(implode("\n", $paypalNamedSection), 'Member code'), false],
        ['an unknown PayPal field name is reported', array_slice(describePaypalLink($paypalStat, $paypalFieldList, $listing($paypalContactList), $refused, $listing([]), 'No such field'), -2), ['Payments could not be read: refused (HTTP 403). The cross-check against payments is left out.', 'No contact field is named exactly "No such field". The field names are listed in section 2.']],
        ['a single invoice may be read, nothing under it', [isAllowedApiPath('/v2.3/accounts/1/invoices/501'), isAllowedApiPath('/v2.3/accounts/1/invoices/501/x'), isAllowedApiPath('/v2.3/accounts/1/payments/7'), isAllowedApiPath('/v2.3/accounts/1/invoices/abc')], [true, false, false, false]],
        ['invoice lines are found on a list row', [invoicesCarryLines($taxInvoiceList), invoicesCarryLines([['Id' => 1, 'OrderDetails' => []], ['Id' => 2]]), invoicesCarryLines([])], [true, false, false]],
        ['the most recent invoices come first', recentInvoiceIds([['Id' => 1, 'DocumentDate' => '1998-01-01'], ['Id' => 2, 'DocumentDate' => '1999-05-01'], ['Id' => 3, 'CreatedDate' => '1999-02-01'], ['Id' => 4, 'DocumentDate' => '1999-05-01'], ['DocumentDate' => '1999-06-01']], 3), [4, 2, 3]],
        ['kinds of invoice', array_map('invoiceKindOf', ['MembershipRenewal', 'MembershipLevelChange', 'EventRegistration', 'OnlineStore', 'Donation', 'Undefined', 'SomethingNew', null]), ['membership', 'membership', 'event', 'online store', 'donation', 'manual or other', 'SomethingNew', 'unknown']],
        ['tax counts leave voided invoices out', [$taxStat['examined'], $taxStat['voided'], $taxStat['withTaxInfo'], $taxStat['withTax'], $taxStat['withTaxByYear'], $taxStat['latestYearExamined'], $taxStat['latestYearWithTax']], [5, 1, 4, 3, ['1998' => 1, '1999' => 2], '1999', '1999']],
        ['tax counts by kind', [$taxStat['examinedByKind'], $taxStat['withTaxByKind']], [['event' => 2, 'donation' => 1, 'manual or other' => 1, 'membership' => 1], ['event' => 2, 'manual or other' => 1]]],
        ['tax totals per tax and per year', array_map(static fn (array $tax): array => [$tax['named'], $tax['charged'], moneyText($tax['tax']), moneyText($tax['net']), $tax['publicIdSet'], array_map(static fn (array $total): string => moneyText($total['tax']) . ' on ' . moneyText($total['net']), $tax['byYear'])], $taxStat['taxByLabel']), [
            'Tax 1 "Sales tax", rate 7' => [4, 3, '11.90', '170.00', true, ['1998' => '1.40 on 20.00', '1999' => '10.50 on 150.00']],
            'Tax 2 "County surtax", rate 1' => [1, 1, '1.00', '100.00', true, ['1999' => '1.00 on 100.00']],
        ]],
        ['the tax finding names the kinds', [salesTaxFinding($taxStat), salesTaxFinding(salesTaxStats([$taxInvoiceList[0], $taxInvoiceList[3]])), salesTaxFinding(salesTaxStats($noTaxList)), salesTaxFinding(salesTaxStats([$taxInvoiceList[3]])), salesTaxFinding(salesTaxStats([]))], [
            'Tax is charged on event and manual or other invoices only.',
            'Tax is charged on event invoices.',
            'No invoice examined carries tax.',
            'No invoice examined carries tax information at all, so this run cannot say whether tax is charged.',
            'Not known: no invoice could be examined.',
        ]],
        ['words are joined as a sentence', [wordList([]), wordList(['a']), wordList(['a', 'b']), wordList(['a', 'b', 'c'])], ['', 'a', 'a and b', 'a, b and c']],
        ['numbers from decoded values', [floatOf(3), floatOf(1.5), floatOf('2.25'), floatOf('x'), floatOf(null), moneyText(0.1 + 0.2)], [3.0, 1.5, 2.25, 0.0, 0.0, '0.30']],
        ['the tax section shows counts, taxes and totals', array_values(array_intersect($taxSection, [
            'The invoice list read for section 4 carries each invoice\'s lines, so every invoice listed was examined: 9.',
            'Invoices examined: 5 (voided, left out of everything here: 1). With tax information on any line: 4. With tax charged on any line: 3.',
            '    event: 2 of 2',
            '    membership: 0 of 1',
            '    Tax 1 "Sales tax", rate 7, public tax id set: lines 4, charged 3',
            'Taxes charged: two (Tax 1 and Tax 2).',
            '    Tax 1 "Sales tax", rate 7: tax 11.90 on net 170.00',
            '        1998: tax 1.40 on net 20.00',
            'Latest year examined: 1999. Latest year with tax: 1999.',
            'Found: Tax is charged on event and manual or other invoices only.',
        ])), [
            'The invoice list read for section 4 carries each invoice\'s lines, so every invoice listed was examined: 9.',
            'Invoices examined: 5 (voided, left out of everything here: 1). With tax information on any line: 4. With tax charged on any line: 3.',
            '    event: 2 of 2',
            '    membership: 0 of 1',
            '    Tax 1 "Sales tax", rate 7, public tax id set: lines 4, charged 3',
            'Taxes charged: two (Tax 1 and Tax 2).',
            '    Tax 1 "Sales tax", rate 7: tax 11.90 on net 170.00',
            '        1998: tax 1.40 on net 20.00',
            'Latest year examined: 1999. Latest year with tax: 1999.',
            'Found: Tax is charged on event and manual or other invoices only.',
        ]],
        ['the tax section says how many were fetched of how many', $taxDetailSection[2], 'The invoice list carries no lines, so the 6 most recent invoices were fetched one at a time (--max-invoices), paced as every other request: 6 read of 9 listed; could not be read: 1, the last not found (HTTP 404).'],
        ['one tax in use is named', array_values(array_filter(describeSalesTax($taxSource(TAX_SOURCE_LIST, [$taxInvoiceList[0]])), static fn (string $line): bool => str_starts_with($line, 'Taxes charged'))), ['Taxes charged: one (Tax 1 only).']],
        ['no tax charged says so', array_slice(describeSalesTax($taxSource(TAX_SOURCE_LIST, $noTaxList)), -6), ['Taxes charged: none.', 'Totals, the tax charged and the net amount it was charged on, per tax and per year:', '    (none)', 'Latest year examined: 1999. Latest year with tax: none.', 'Event registration types set to use the account\'s tax settings are counted in section 5.', 'Found: No invoice examined carries tax.']],
        ['unread invoices are reported, not thrown', [describeSalesTax($taxSource(TAX_SOURCE_NONE, []))[2], describeSalesTax($taxSource(TAX_SOURCE_SKIPPED, []))[2], array_slice(describeSalesTax($taxSource(TAX_SOURCE_NONE, [])), -1)], ['Invoices could not be read: not found (HTTP 404).', 'The invoice list carries no lines, and --max-invoices=0 asked for no invoice to be fetched one at a time.', ['Found: Not known: no invoice could be examined.']]],
        ['the tax section prints no invoice number, memo, contact or single amount', [str_contains($taxSectionText, '9041'), str_contains($taxSectionText, 'made-up'), str_contains($taxSectionText, '4321'), str_contains($taxSectionText, '4322'), str_contains($taxSectionText, 'Made Up'), str_contains($taxSectionText, 'PUB-'), str_contains($taxSectionText, '53.5'), str_contains($taxSectionText, '21.4'), str_contains($taxSectionText, '3.50'), str_contains($taxSectionText, '501')], [false, false, false, false, false, false, false, false, false, false]],
        ['registration types set to use the tax settings are counted', addRegistrationTypeStats(emptyRegistrationTypeStats(), $listing([['UseTaxScopeSettings' => true], ['UseTaxScopeSettings' => false], []]))['taxScope'], 1],
        ['the invoice cap is read and bounded', [readOptions(['x', '--max-invoices=0'])['maxInvoices'], readOptions(['x'])['maxInvoices'], readOptions(['x', '--max-invoices=1501'])['problem']], [0, DEFAULT_MAX_INVOICES, 'Not understood: --max-invoices=1501']],
        ['the PayPal section prints no value, email or comment', [str_contains($paypalSectionText, 'ABCD1234'), str_contains($paypalSectionText, 'example.test'), str_contains($paypalSectionText, '1AB23456'), str_contains($paypalSectionText, 'made-up'), str_contains($paypalSectionText, 'not printed')], [false, false, false, false, false]],
    ];

    echo bannerText() . "\nSelf-test: made-up values only, no network.\n\n";
    $failedCount = 0;
    foreach ($checkList as [$label, $actual, $expected]) {
        $passed = $actual === $expected;
        $failedCount += $passed ? 0 : 1;
        echo ($passed ? '  pass  ' : '  FAIL  ') . $label . "\n";
        if (!$passed) {
            echo '        expected ' . json_encode($expected) . "\n        got      " . json_encode($actual) . "\n";
        }
    }
    echo "\n" . ($failedCount === 0 ? 'All ' . count($checkList) . ' checks passed.' : $failedCount . ' of ' . count($checkList) . ' checks failed.') . "\n";

    return $failedCount === 0 ? 0 : 3;
}
