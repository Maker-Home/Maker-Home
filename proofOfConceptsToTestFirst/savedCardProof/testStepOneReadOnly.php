#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * TEST ONLY. Proof of concept, step 1 of 4. Read only. Not part of the member system.
 *
 * Answers one thing for docs/design.md MIG-10: with the payment account's own secret key, which
 * saved payment methods and recurring charges can be seen, and were recent renewals charged on
 * them? It sends GET requests to one fixed host and a fixed list of paths, and holds no code that
 * can send anything else. It prints counts and patterns, never a name, a card number, an id or the
 * key, so the output can be shared. It writes no file.
 *
 * Run it with --help for usage. Delete this directory once the result is written into the design.
 */

const GATEWAY_HOST = 'api.8am.com';
const READ_ONLY_PATH_LIST = ['/v1/merchant', '/v1/cards', '/v1/banks', '/v1/recurring/charges', '/v1/transactions', '/contacts'];
const SECRET_KEY_VARIABLE = 'GATEWAY_SECRET_KEY';
const PAGE_SIZE = 100;
const MAX_PAGES = 200;
const PAUSE_MICROSECONDS = 250000;
const DEFAULT_WINDOW_DAYS = 35;
const MAX_WINDOW_DAYS = 400;
const EXPIRING_SOON_DAYS = 60;

exit(main($argv));

/**
 * Runs the test and prints its report.
 *
 * @param array<int, string> $argumentList The command line, script name first.
 * @return int Exit code: 0 the report was printed, 1 the account could not be read, 2 wrong usage,
 *             3 the self-test failed.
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

    $secretKey = trim((string) getenv(SECRET_KEY_VARIABLE));
    if ($secretKey === '') {
        fwrite(STDERR, 'Set ' . SECRET_KEY_VARIABLE . " to the payment account's own secret key first.\n\n" . usageText());
        return 2;
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    echo bannerText();

    $merchantAnswer = gatewayGet($secretKey, '/v1/merchant', []);
    if ($merchantAnswer['status'] !== 200 || $merchantAnswer['json'] === null) {
        printSection('The account', [
            'Could not read the account: ' . describeFailure($merchantAnswer) . '.',
            'Nothing else was attempted.',
        ]);
        return 1;
    }
    printSection('1. The account this key belongs to', describeMerchant($merchantAnswer['json']));

    $cardListing = listAll($secretKey, '/v1/cards', []);
    printSection('2. Saved cards this key can see', describeCards($cardListing, $options['findLastFour'], $now));

    $bankListing = listAll($secretKey, '/v1/banks', []);
    printSection('3. Saved bank accounts this key can see', describeBanks($bankListing));

    $recurringListing = listAll($secretKey, '/v1/recurring/charges', []);
    printSection('4. Recurring charges the gateway holds', describeRecurringCharges($recurringListing, $cardListing['rowList']));

    $chargeListing = listAll($secretKey, '/v1/transactions', [
        'qf' => 'type:CHARGE',
        'start_date' => gatewayTime($now->modify('-' . $options['days'] . ' days')),
        'end_date' => gatewayTime($now),
    ]);
    printSection('5. Charges in the last ' . $options['days'] . ' days', describeCharges($chargeListing, $cardListing['rowList']));

    $vaultAnswer = gatewayGet($secretKey, '/contacts', ['page' => 1, 'page_size' => 1]);
    printSection('6. The card vault, asked with this key', describeVaultProbe($vaultAnswer));

    printSection('How to read this', readingGuide());

    return 0;
}

/**
 * Reads the command line options.
 *
 * @param array<int, string> $argumentList The command line, script name first.
 * @return array{days: int, findLastFour: string, help: bool, selfTest: bool, problem: string}
 *         `problem` is empty when the options are usable, otherwise the sentence to show.
 */
function readOptions(array $argumentList): array {
    $options = ['days' => DEFAULT_WINDOW_DAYS, 'findLastFour' => '', 'help' => false, 'selfTest' => false, 'problem' => ''];

    foreach (array_slice($argumentList, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;
        } elseif ($argument === '--self-test') {
            $options['selfTest'] = true;
        } elseif (preg_match('/^--days=(\d{1,3})$/', $argument, $match) === 1 && (int) $match[1] >= 1 && (int) $match[1] <= MAX_WINDOW_DAYS) {
            $options['days'] = (int) $match[1];
        } elseif (preg_match('/^--find-last4=(\d{4})$/', $argument, $match) === 1) {
            $options['findLastFour'] = $match[1];
        } else {
            $options['problem'] = 'Not understood: ' . $argument;
        }
    }

    return $options;
}

/**
 * The one function that talks to the network. It can only send a GET, only to GATEWAY_HOST, and
 * only to a path on READ_ONLY_PATH_LIST; any other path is a bug in this script and throws.
 *
 * @param string $secretKey The account's secret key, sent as the HTTP Basic user with no password.
 * @param string $path      A path from READ_ONLY_PATH_LIST.
 * @param array<string, string|int> $query Query parameters.
 * @return array{status: int, json: ?array<mixed>, transportError: string} `status` is the HTTP
 *         status, or 0 when no answer arrived, in which case `transportError` says why. `json` is
 *         the decoded body when it was a JSON object or list, otherwise null.
 */
function gatewayGet(string $secretKey, string $path, array $query): array {
    if (!in_array($path, READ_ONLY_PATH_LIST, true)) {
        throw new LogicException('Path is not on the read-only list: ' . $path);
    }

    $url = 'https://' . GATEWAY_HOST . $path . ($query === [] ? '' : '?' . http_build_query($query));
    $handle = curl_init($url);
    curl_setopt_array($handle, [
        CURLOPT_HTTPGET => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $secretKey . ':',
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_USERAGENT => 'savedCardProof-testStepOne-readOnly',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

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
 * Reads every page of a list.
 *
 * @param string $secretKey The account's secret key.
 * @param string $path      A list path from READ_ONLY_PATH_LIST.
 * @param array<string, string|int> $query Filters, without the paging parameters.
 * @return array{readable: bool, total: int, rowList: list<array<mixed>>, truncated: bool, failure: string}
 *         `readable` is false when any page was refused, and `failure` then says how. `total` is
 *         the count the gateway reports. `truncated` is true when MAX_PAGES was reached first.
 */
function listAll(string $secretKey, string $path, array $query): array {
    $rowList = [];
    $total = 0;

    for ($page = 1; $page <= MAX_PAGES; $page++) {
        $answer = gatewayGet($secretKey, $path, $query + ['page' => $page, 'page_size' => PAGE_SIZE]);
        if ($answer['status'] !== 200 || $answer['json'] === null) {
            return ['readable' => false, 'total' => $total, 'rowList' => $rowList, 'truncated' => false, 'failure' => describeFailure($answer)];
        }

        $pageRowList = $answer['json']['results'] ?? [];
        $pageRowList = is_array($pageRowList) ? array_values(array_filter($pageRowList, 'is_array')) : [];
        $rowList = array_merge($rowList, $pageRowList);

        $reportedTotal = $answer['json']['total_entries'] ?? null;
        $total = is_int($reportedTotal) ? $reportedTotal : count($rowList);

        $isLastPage = count($pageRowList) < PAGE_SIZE || (is_int($reportedTotal) && count($rowList) >= $reportedTotal);
        if ($isLastPage) {
            return ['readable' => true, 'total' => $total, 'rowList' => $rowList, 'truncated' => false, 'failure' => ''];
        }

        usleep(PAUSE_MICROSECONDS);
    }

    return ['readable' => true, 'total' => $total, 'rowList' => $rowList, 'truncated' => true, 'failure' => ''];
}

/**
 * Says in a few words why a request did not give a usable answer, using only the status and the
 * gateway's own error codes.
 *
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer From gatewayGet().
 * @return string A phrase with no trailing period.
 */
function describeFailure(array $answer): string {
    if ($answer['transportError'] !== '') {
        return 'no connection (' . $answer['transportError'] . ')';
    }

    $codeList = [];
    $messageList = $answer['json']['messages'] ?? [];
    foreach (is_array($messageList) ? $messageList : [] as $message) {
        if (is_array($message) && is_string($message['code'] ?? null)) {
            $codeList[] = $message['code'];
        }
    }

    $meaning = match ($answer['status']) {
        200 => 'an answer that was not the expected JSON',
        401 => 'the key was not accepted for this',
        404 => 'nothing at that address',
        422 => 'the request was refused',
        default => 'an unexpected answer',
    };

    return 'HTTP ' . $answer['status'] . ', ' . $meaning . ($codeList === [] ? '' : ' [' . implode(', ', $codeList) . ']');
}

/**
 * Describes the account the key belongs to, so the person running the test can confirm it is the
 * live account and not a test one.
 *
 * @param array<mixed> $merchant The merchant object.
 * @return list<string> Report lines.
 */
function describeMerchant(array $merchant): array {
    $lineList = ['Name: ' . textOf($merchant['name'] ?? null)];

    $accountList = $merchant['merchant_accounts'] ?? [];
    foreach (is_array($accountList) ? $accountList : [] as $account) {
        if (!is_array($account)) {
            continue;
        }
        $lineList[] = 'Card account: ' . textOf($account['name'] ?? null)
            . ' (' . textOf($account['status'] ?? null) . ', ' . textOf($account['currency'] ?? null)
            . (($account['trust_account'] ?? false) === true ? ', trust account' : '') . ')';
    }

    $bankAccountList = $merchant['ach_accounts'] ?? [];
    $lineList[] = 'Bank debit accounts: ' . (is_array($bankAccountList) ? count($bankAccountList) : 0);
    $lineList[] = 'A test-mode key lists only test accounts. Check the accounts above are the real ones before trusting the counts below.';

    return $lineList;
}

/**
 * Summarizes the saved cards as counts.
 *
 * @param array{readable: bool, total: int, rowList: list<array<mixed>>, truncated: bool, failure: string} $listing From listAll().
 * @param string $findLastFour Four digits to look for among the saved cards, or empty.
 * @param DateTimeImmutable $now The moment expiry is judged against.
 * @return list<string> Report lines.
 */
function describeCards(array $listing, string $findLastFour, DateTimeImmutable $now): array {
    if (!$listing['readable']) {
        return ['Could not list saved cards: ' . $listing['failure'] . '.'];
    }

    $cardList = $listing['rowList'];
    $lineList = ['Saved cards: ' . $listing['total'] . ($listing['truncated'] ? ' (only the first ' . count($cardList) . ' were read)' : '')];
    if ($cardList === []) {
        $lineList[] = 'None. Either no cards are saved on this account, or they are saved somewhere this key cannot list (see section 6).';
        return $lineList;
    }

    $lineList[] = 'Different cards (by fingerprint): ' . count(fingerprintSet($cardList));
    $lineList[] = 'By brand:';
    array_push($lineList, ...countLines(countBy($cardList, static fn (array $card): string => textOf($card['card_type'] ?? null)), 10));
    $lineList[] = 'By expiry:';
    array_push($lineList, ...countLines(countBy($cardList, static fn (array $card): string => expiryState(intOf($card['exp_month'] ?? null), intOf($card['exp_year'] ?? null), $now)), 10));
    $lineList[] = 'By the month each was saved:';
    array_push($lineList, ...countLines(countBy($cardList, static fn (array $card): string => monthOf($card['created'] ?? null), true), 400));
    $lineList[] = 'Shape of the "reference" field (letters shown as a, digits as 9):';
    array_push($lineList, ...countLines(countBy($cardList, static fn (array $card): string => shapeOf(textOf($card['reference'] ?? null))), 6));
    $lineList[] = 'Shape of the "description" field:';
    array_push($lineList, ...countLines(countBy($cardList, static fn (array $card): string => shapeOf(textOf($card['description'] ?? null))), 6));

    if ($findLastFour !== '') {
        $matchList = array_values(array_filter($cardList, static fn (array $card): bool => lastFourOf($card['number'] ?? null) === $findLastFour));
        $lineList[] = 'Saved cards ending in the four digits you gave: ' . count($matchList);
        foreach ($matchList as $card) {
            $lineList[] = '    ' . textOf($card['card_type'] ?? null) . ', '
                . expiryState(intOf($card['exp_month'] ?? null), intOf($card['exp_year'] ?? null), $now)
                . ', saved ' . monthOf($card['created'] ?? null);
        }
    }

    return $lineList;
}

/**
 * Summarizes the saved bank accounts as counts.
 *
 * @param array{readable: bool, total: int, rowList: list<array<mixed>>, truncated: bool, failure: string} $listing From listAll().
 * @return list<string> Report lines.
 */
function describeBanks(array $listing): array {
    if (!$listing['readable']) {
        return ['Could not list saved bank accounts: ' . $listing['failure'] . '.'];
    }

    $lineList = ['Saved bank accounts: ' . $listing['total']];
    if ($listing['rowList'] !== []) {
        $lineList[] = 'By the month each was saved:';
        array_push($lineList, ...countLines(countBy($listing['rowList'], static fn (array $bank): string => monthOf($bank['created'] ?? null), true), 400));
    }

    return $lineList;
}

/**
 * Summarizes the recurring charges the gateway itself runs. If there are none, whatever renews
 * members starts each charge itself.
 *
 * @param array{readable: bool, total: int, rowList: list<array<mixed>>, truncated: bool, failure: string} $listing From listAll().
 * @param list<array<mixed>> $cardList The saved cards read earlier, to see whether each schedule points at one.
 * @return list<string> Report lines.
 */
function describeRecurringCharges(array $listing, array $cardList): array {
    if (!$listing['readable']) {
        return ['Could not list recurring charges: ' . $listing['failure'] . '.'];
    }

    $lineList = ['Recurring charges: ' . $listing['total'] . ($listing['truncated'] ? ' (only the first ' . count($listing['rowList']) . ' were read)' : '')];
    if ($listing['rowList'] === []) {
        $lineList[] = 'None. The gateway holds no schedules, so whatever renews members starts each charge itself.';
        return $lineList;
    }

    $lineList[] = 'By status:';
    array_push($lineList, ...countLines(countBy($listing['rowList'], static fn (array $recurring): string => textOf($recurring['status'] ?? null)), 10));

    $activeList = array_values(array_filter($listing['rowList'], static fn (array $recurring): bool => ($recurring['status'] ?? null) === 'ACTIVE'));
    $lineList[] = 'Active: ' . count($activeList);
    if ($activeList === []) {
        return $lineList;
    }

    $cardIdSet = array_fill_keys(array_map(static fn (array $card): string => textOf($card['id'] ?? null), $cardList), true);
    $cardFingerprintSet = fingerprintSet($cardList);
    $linkedCount = count(array_filter($activeList, static function (array $recurring) use ($cardIdSet, $cardFingerprintSet): bool {
        $method = $recurring['method'] ?? null;
        if (is_string($method)) {
            return isset($cardIdSet[$method]);
        }
        return is_array($method)
            && (isset($cardIdSet[textOf($method['id'] ?? null)]) || isset($cardFingerprintSet[textOf($method['fingerprint'] ?? null)]));
    }));
    $lineList[] = 'Active ones that point at a saved card from section 2: ' . $linkedCount;

    $lineList[] = 'Active, by how often:';
    array_push($lineList, ...countLines(countBy($activeList, static function (array $recurring): string {
        $schedule = is_array($recurring['schedule'] ?? null) ? $recurring['schedule'] : [];
        return 'every ' . max(1, intOf($schedule['interval_delay'] ?? null)) . ' ' . textOf($schedule['interval_unit'] ?? null);
    }), 10));
    $lineList[] = 'Active, by amount (as the gateway reports it, in the smallest currency unit):';
    array_push($lineList, ...countLines(countBy($activeList, static fn (array $recurring): string => textOf($recurring['amount'] ?? null)), 10));
    $lineList[] = 'Active, by the month each was set up:';
    array_push($lineList, ...countLines(countBy($activeList, static fn (array $recurring): string => monthOf($recurring['created'] ?? null), true), 400));

    return $lineList;
}

/**
 * Summarizes recent charges: how many belong to a gateway schedule, and how many were paid with a
 * card that is among the saved cards this key can see.
 *
 * @param array{readable: bool, total: int, rowList: list<array<mixed>>, truncated: bool, failure: string} $listing From listAll().
 * @param list<array<mixed>> $cardList The saved cards read earlier.
 * @return list<string> Report lines.
 */
function describeCharges(array $listing, array $cardList): array {
    if (!$listing['readable']) {
        return ['Could not list charges: ' . $listing['failure'] . '.'];
    }

    $chargeList = $listing['rowList'];
    $lineList = ['Charges: ' . $listing['total'] . ($listing['truncated'] ? ' (only the first ' . count($chargeList) . ' were read)' : '')];
    if ($chargeList === []) {
        return $lineList;
    }

    $lineList[] = 'By status:';
    array_push($lineList, ...countLines(countBy($chargeList, static fn (array $charge): string => textOf($charge['status'] ?? null)), 10));

    $scheduledCount = count(array_filter($chargeList, static fn (array $charge): bool => textOf($charge['recurring_charge_id'] ?? null) !== '(empty)'));
    $lineList[] = 'Started by a gateway schedule: ' . $scheduledCount;
    $lineList[] = 'Started some other way: ' . (count($chargeList) - $scheduledCount);

    $cardFingerprintSet = fingerprintSet($cardList);
    $chargedFingerprintList = [];
    foreach ($chargeList as $charge) {
        $method = is_array($charge['method'] ?? null) ? $charge['method'] : [];
        if (is_string($method['fingerprint'] ?? null) && $method['fingerprint'] !== '') {
            $chargedFingerprintList[] = $method['fingerprint'];
        }
    }
    $lineList[] = 'Paid with a card or account the gateway gave a fingerprint: ' . count($chargedFingerprintList);
    $lineList[] = 'Of those, paid with a saved card from section 2: '
        . count(array_filter($chargedFingerprintList, static fn (string $fingerprint): bool => isset($cardFingerprintSet[$fingerprint])));
    $lineList[] = 'Different cards or accounts charged: ' . count(array_unique($chargedFingerprintList));

    $lineList[] = 'Most common amounts (smallest currency unit):';
    array_push($lineList, ...countLines(countBy($chargeList, static fn (array $charge): string => textOf($charge['amount'] ?? null)), 8));

    return $lineList;
}

/**
 * Says what the card vault answered when asked with the account's own key. The vault is the second
 * place cards can be saved, and the documentation says it works with a partner application.
 *
 * @param array{status: int, json: ?array<mixed>, transportError: string} $answer From gatewayGet().
 * @return list<string> Report lines.
 */
function describeVaultProbe(array $answer): array {
    if ($answer['status'] === 200 && $answer['json'] !== null) {
        $total = $answer['json']['total_entries'] ?? null;
        return ['Readable with this key. Contacts in the vault: ' . (is_int($total) ? (string) $total : 'count not given') . '.'];
    }
    if ($answer['status'] === 401) {
        return [
            'Not readable with this key (HTTP 401).',
            'Cards saved in the vault would then not appear in section 2, even though they exist.',
        ];
    }

    return ['No usable answer: ' . describeFailure($answer) . '. This address is the least certain in the test; treat the result as unknown.'];
}

/**
 * The guide printed under the numbers.
 *
 * @return list<string> Report lines.
 */
function readingGuide(): array {
    return [
        'Compare section 2 with the number of members on automatic renewal in the membership system.',
        '  About equal: the saved cards are visible to this key. Go on to step 2.',
        '  Far fewer, or none: the cards are saved where this key cannot list them. Section 6 and the',
        '  payment company\'s written answer decide what happens next.',
        'Section 4 says who starts each renewal.',
        '  Active schedules about equal to renewing members: the gateway does, and each schedule must',
        '  be canceled as its member is switched.',
        '  None: the membership system starts each charge, and stopping it there is enough.',
        'Section 5 checks section 2 against real charges.',
        '  Most recent charges were paid with a saved card from section 2: those are the cards in use.',
        '  Few or none were: renewals are being charged on something this key did not list.',
        'Nothing above contains a name, a card number, an id or the key. It can be shared as it is.',
    ];
}

/**
 * Counts rows by a key taken from each row.
 *
 * @param list<array<mixed>> $rowList The rows.
 * @param callable(array<mixed>): string $keyOf Gives the key for one row.
 * @param bool $orderByKey True to order by key ascending (months); false for most common first.
 * @return array<string, int> Count per key, in the order asked for.
 */
function countBy(array $rowList, callable $keyOf, bool $orderByKey = false): array {
    $countByKey = [];
    foreach ($rowList as $row) {
        $key = $keyOf($row);
        $countByKey[$key] = ($countByKey[$key] ?? 0) + 1;
    }

    $keyList = array_map('strval', array_keys($countByKey));
    usort($keyList, static fn (string $left, string $right): int => $orderByKey
        ? strcmp($left, $right)
        : [$countByKey[$right], $left] <=> [$countByKey[$left], $right]);

    $ordered = [];
    foreach ($keyList as $key) {
        $ordered[$key] = $countByKey[$key];
    }

    return $ordered;
}

/**
 * Turns counts into indented report lines.
 *
 * @param array<string, int> $countByKey From countBy().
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

    return $lineList;
}

/**
 * The set of fingerprints among saved payment methods. A fingerprint is the gateway's own marker
 * for "the same card", safe to compare and never printed.
 *
 * @param list<array<mixed>> $methodList Saved cards or bank accounts.
 * @return array<string, true> Fingerprints as keys.
 */
function fingerprintSet(array $methodList): array {
    $fingerprintSet = [];
    foreach ($methodList as $method) {
        if (is_string($method['fingerprint'] ?? null) && $method['fingerprint'] !== '') {
            $fingerprintSet[$method['fingerprint']] = true;
        }
    }

    return $fingerprintSet;
}

/**
 * Reduces a text to its shape so its pattern can be shared without its content: each run of
 * letters becomes "a" and each run of digits "9".
 *
 * @param string $text Any text, or "(empty)".
 * @return string The shape, at most 60 characters.
 */
function shapeOf(string $text): string {
    if ($text === '' || $text === '(empty)') {
        return '(empty)';
    }

    $shape = preg_replace(['/\p{L}+/u', '/\d+/'], ['a', '9'], $text);

    return is_string($shape) ? substr($shape, 0, 60) : '(unreadable)';
}

/**
 * The year and month of a timestamp from the gateway.
 *
 * @param array<mixed>|scalar|null $timestamp A decoded JSON value: an ISO 8601 string, or seconds or milliseconds since the epoch.
 * @return string "YYYY-MM", or "unknown".
 */
function monthOf(mixed $timestamp): string {
    if (is_string($timestamp) && preg_match('/^(\d{4}-\d{2})/', $timestamp, $match) === 1) {
        return $match[1];
    }
    if (is_int($timestamp) || (is_string($timestamp) && ctype_digit($timestamp))) {
        $seconds = (int) $timestamp;
        return gmdate('Y-m', $seconds > 99999999999 ? intdiv($seconds, 1000) : $seconds);
    }

    return 'unknown';
}

/**
 * Whether a card has expired, judged at the end of its expiry month.
 *
 * @param int $expMonth 1 to 12.
 * @param int $expYear  Four digits, or two (taken to be in the current century).
 * @param DateTimeImmutable $now The moment to judge against.
 * @return string "expired", "expires within N days", "later" or "unknown".
 */
function expiryState(int $expMonth, int $expYear, DateTimeImmutable $now): string {
    if ($expMonth < 1 || $expMonth > 12 || $expYear < 1 || $expYear > 9999) {
        return 'unknown';
    }
    if ($expYear < 100) {
        $expYear += intdiv((int) $now->format('Y'), 100) * 100;
    }

    $endOfValidity = (new DateTimeImmutable(sprintf('%04d-%02d-01', $expYear, $expMonth), new DateTimeZone('UTC')))->modify('+1 month');
    if ($endOfValidity <= $now) {
        return 'expired';
    }

    return $endOfValidity <= $now->modify('+' . EXPIRING_SOON_DAYS . ' days')
        ? 'expires within ' . EXPIRING_SOON_DAYS . ' days'
        : 'later';
}

/**
 * The last four digits of a masked card number.
 *
 * @param array<mixed>|scalar|null $maskedNumber A decoded JSON value, expected to be like "************4242".
 * @return string Four digits, or empty when the value does not end in four digits.
 */
function lastFourOf(mixed $maskedNumber): string {
    return is_string($maskedNumber) && preg_match('/(\d{4})$/', $maskedNumber, $match) === 1 ? $match[1] : '';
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

    return is_string($value) && ctype_digit($value) ? (int) $value : 0;
}

/**
 * A moment in the format the gateway's date filters take.
 *
 * @param DateTimeImmutable $moment In UTC.
 * @return string For example "0000-00-00T00:00:00.000Z" in shape.
 */
function gatewayTime(DateTimeImmutable $moment): string {
    return $moment->format('Y-m-d\TH:i:s.v\Z');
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
        . " TEST ONLY - PROOF OF CONCEPT - STEP 1 OF 4 - READ ONLY\n"
        . " Lists what is saved on the payment account. Changes nothing.\n"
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
      GATEWAY_SECRET_KEY=... php testStepOneReadOnly.php [--days=N] [--find-last4=NNNN]
      php testStepOneReadOnly.php --self-test
      php testStepOneReadOnly.php --help

    GATEWAY_SECRET_KEY  The payment account's own live secret key, read from the environment so it
                        is never on the command line. It is not printed and not stored.
    --days=N            How far back to read charges. Default 35, so one monthly cycle is covered.
    --find-last4=NNNN   Also say whether a saved card ending in these four digits is visible. Use
                        your own card, to check that a card you know is saved shows up.
    --self-test         Check the script's own counting with made-up values. No network, no key.

    TEXT;
}

/**
 * Checks the script's own helpers with made-up values. Uses no network and no key.
 *
 * @return int Exit code: 0 every check passed, 3 at least one failed.
 */
function runSelfTest(): int {
    $now = new DateTimeImmutable('1999-06-15T12:00:00Z');
    $refusedOtherPath = false;
    try {
        gatewayGet('unused', '/v1/charges', []);
    } catch (LogicException) {
        $refusedOtherPath = true;
    }

    $checkList = [
        ['a path off the read-only list is refused before any request', $refusedOtherPath, true],
        ['shape hides letters and digits', shapeOf('Renewal for Sam Reyes #10442'), 'a a a a #9'],
        ['shape of nothing', shapeOf(''), '(empty)'],
        ['month from an ISO string', monthOf('1999-03-09T10:11:12.000Z'), '1999-03'],
        ['month from milliseconds', monthOf(920973072000), '1999-03'],
        ['month from nonsense', monthOf(['x']), 'unknown'],
        ['a card past its month has expired', expiryState(5, 1999, $now), 'expired'],
        ['a card in its last month has not', expiryState(6, 1999, $now), 'expires within ' . EXPIRING_SOON_DAYS . ' days'],
        ['a two-digit year is read in the century of the moment judged', expiryState(12, 99, $now), 'later'],
        ['a bad month is unknown', expiryState(13, 1999, $now), 'unknown'],
        ['last four of a masked number', lastFourOf('************4242'), '4242'],
        ['last four of something else', lastFourOf('none'), ''],
        ['counts, most common first', countBy([['k' => 'b'], ['k' => 'a'], ['k' => 'b']], static fn (array $row): string => textOf($row['k'])), ['b' => 2, 'a' => 1]],
        ['counts, by key', countBy([['k' => 'b'], ['k' => 'a']], static fn (array $row): string => textOf($row['k']), true), ['a' => 1, 'b' => 1]],
        ['the rest are summed', countLines(['a' => 3, 'b' => 2, 'c' => 1], 1), ['    a: 3', '    (others: 3)']],
        ['fingerprints are collected once', array_keys(fingerprintSet([['fingerprint' => 'x'], ['fingerprint' => 'x'], ['fingerprint' => '']])), ['x']],
        ['a refused key is described without its body', describeFailure(['status' => 401, 'json' => ['messages' => [['code' => 'not_authorized', 'message' => 'secret text']]], 'transportError' => '']), 'HTTP 401, the key was not accepted for this [not_authorized]'],
        ['no saved cards is reported plainly', describeCards(['readable' => true, 'total' => 0, 'rowList' => [], 'truncated' => false, 'failure' => ''], '', $now)[0], 'Saved cards: 0'],
        ['a charge on a saved card is recognized', describeCharges(
            ['readable' => true, 'total' => 2, 'rowList' => [
                ['status' => 'COMPLETED', 'amount' => 5000, 'method' => ['fingerprint' => 'x'], 'recurring_charge_id' => null],
                ['status' => 'COMPLETED', 'amount' => 5000, 'method' => ['fingerprint' => 'y'], 'recurring_charge_id' => 'r1'],
            ], 'truncated' => false, 'failure' => ''],
            [['id' => 'c1', 'fingerprint' => 'x']],
        ), [
            'Charges: 2', 'By status:', '    COMPLETED: 2', 'Started by a gateway schedule: 1', 'Started some other way: 1',
            'Paid with a card or account the gateway gave a fingerprint: 2', 'Of those, paid with a saved card from section 2: 1',
            'Different cards or accounts charged: 2', 'Most common amounts (smallest currency unit):', '    5000: 2',
        ]],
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
