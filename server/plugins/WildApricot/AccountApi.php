<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The account's API, as the vendor documents it and as the account answers: the key is exchanged for a
 * token at the token address, and the token is sent with each read; the contacts are read synchronously,
 * the id of every contact in one call (`idsOnly`) and then the contacts by id, at most 100 a call
 * (`$filter=Id in [...]`), so a contact added or removed during a read shifts no other; each list can be
 * counted (`$count`), so a caller can check that what it read is the whole list; the invoices and
 * payments are read from their lists, a page at a time by `$skip` and `$top`, newest first, of one
 * contact where one is named (`contactId`) and voided invoices included (`includeVoided`), and one by its
 * id, with what a payment was allocated to. No list of the ids of invoices or of payments is read: the
 * account answers the payments' a hundred at a time and leaves voided invoices out of the invoices'. The
 * account's contact fields are read by name and system code, its member groups from their list, and its
 * time zone from the account itself. Its events are read from their list, a page at a time by `$skip` and
 * `$top`, and counted, each event by its id, and each event's registrations by the event, counted and
 * listed with their details, where alone the account gives their guests, and without the waiting list.
 * One contact is read by its id, and the contacts of one email address by a filter of their list. A
 * contact is updated, or made, with the key that writes the roll (MIG-42), which no read is sent with: a
 * token is kept for each key apart. A write the account refuses as asked is told apart from one it could
 * not take now.
 * The requests a minute are limited, lowest for the list of contacts. Only these fixed addresses are
 * called, never one from a setting, and only the fixed query keys named here: a count and a list of ids
 * of the contacts may carry the filter on the day their profile last changed (`'Profile last updated'`),
 * and a count and a page of invoices or payments the day they were made since (`StartDate`).
 *
 * A token is kept until shortly before it runs out, and the account it names is the one read unless a
 * number is set. Each request waits first for as long as keeps it inside the documented limit of its
 * type: 40 a minute for the list of contacts, 120 for one contact by its id, 400 a minute for the rest;
 * and, where the plugin's setting gives a lower ceiling over every type ({@see paceTo()}), inside that too. Every call verifies the
 * certificate, follows no redirect, asks for its answer compressed (gzip), which the account gives at a
 * tenth of the size, and gives up past a size limit, held both to the bytes that come and to what they
 * unpack to, and past the time one call of the
 * plugin has: a budget of {@see BUDGET_SECONDS}, begun where a read and the plugin's own test begin
 * ({@see begin()}), of which each request is given what is left, waits included, so the first request
 * of a call has the same room as the last. A request the account does not answer in that time, or one
 * the budget has no time left for, is the plugin's own timeout ({@see PluginTimedOut}), which names
 * what was asked for and carries nothing of the answer. The requests of one call of the plugin go by one
 * connection where the account keeps it open, so only the first sets one up. An answer that the
 * account is over its limit, that the key is refused, or that is anything but what the documentation
 * gives, is a refusal with code `unavailable` that says which, and carries nothing of the answer's body.
 */
final class AccountApi
{
    /** Where the key is exchanged for a token. */
    public const string TOKEN_ADDRESS = 'https://oauth.wildapricot.org/auth/token';

    /** The API's address, at the version this plugin reads. */
    public const string API_ADDRESS = 'https://api.wildapricot.org/v2.3';

    /** The account's invoices, as their addresses name them. */
    public const string INVOICES = 'invoices';

    /** The account's payments, as their addresses name them. */
    public const string PAYMENTS = 'payments';

    /** The most contacts one page holds. */
    public const int PAGE_MAXIMUM = 100;

    /** The most invoices or payments one call to their list asks for. */
    public const int DOCUMENT_PAGE_MAXIMUM = 100;

    /** How many membership levels a page of their list reads: the most the vendor documents a page gives. */
    public const int LEVEL_PAGE = 100;

    /** The least time between two requests for the list of contacts: 40 a minute. */
    public const int CONTACT_LIST_GAP_MICROSECONDS = 1_500_000;

    /** The least time between two other requests: 400 a minute. */
    public const int OTHER_GAP_MICROSECONDS = 150_000;

    /** The least time between two requests for one contact by its id: 120 a minute. */
    public const int CONTACT_GAP_MICROSECONDS = 500_000;

    /** The most contacts asked for by one email address: two, so a second with the same address is seen. */
    public const int EMAIL_MATCHES_ASKED = 2;

    /** How long before a token runs out a new one is asked for. */
    public const int TOKEN_MARGIN_SECONDS = 60;

    /**
     * The seconds of the core's limit on one call of a plugin that are kept back from the account: for
     * the plugin's own work on the last answer, and the core's around the call.
     */
    public const int BUDGET_MARGIN_SECONDS = 3;

    /**
     * The most seconds one call of the plugin spends on the account, waits included: the core's limit on
     * one call of a plugin at its default, which the plugin cannot read as it is set, less the margin.
     */
    public const int BUDGET_SECONDS = IntegrationSettings::DEFAULT_CALL_SECONDS - self::BUDGET_MARGIN_SECONDS;

    /** The largest answer taken, both as it comes and once unpacked. */
    public const int MAXIMUM_BYTES = 20_000_000;

    /** The one compression asked for, as the account names it. */
    public const string COMPRESSION = 'gzip';

    /**
     * How many bytes of a compressed answer are unpacked at a time: a step unpacks to at most about a
     * thousand times its size, so no more than the limit and a megabyte is ever held.
     */
    private const int UNPACK_STEP_BYTES = 1024;

    /** @var array<string, float> When the last request of each type was made, in seconds. */
    private array $lastRequestAt = [];

    /** When the last request of any type was made, in seconds; null before the first. */
    private ?float $lastAnyRequestAt = null;

    /** The least time between two requests of any type, in microseconds, from the plugin's setting; 0 where none is set. */
    private int $ceilingGapMicroseconds = 0;

    /** @var array<string, array{token: string, expiresAt: float, accountId: int}> The token in hand for each key, by the key's fingerprint, with when it runs out, in seconds, and the account it names. */
    private array $tokens = [];

    /** When the budget of the call in hand runs out, in seconds; null before one is begun. */
    private ?float $budgetEndsAt = null;

    /**
     * What sends the requests of the call in hand, kept from one request to the next so they share one
     * connection; null before a call is begun, when each request sets up its own.
     */
    private ?\Closure $handler = null;

    /**
     * The addresses, the authorities and the size limit have defaults, so that the registry gives none of
     * them: only a test, which calls a listener of its own, names them.
     *
     * @param  Factory  $http  Laravel's HTTP client.
     * @param  ClockInterface  $clock  The time now, for the waits and the token's end.
     * @param  Pause  $pause  Waits between requests.
     * @param  string  $tokenAddress  Where the key is exchanged for a token; {@see TOKEN_ADDRESS} in use.
     * @param  string  $apiAddress  The API's address; {@see API_ADDRESS} in use.
     * @param  ?string  $authorities  The file of the authorities a certificate is verified against; null for
     *                                the system's own. A certificate is verified either way.
     * @param  int  $maximumBytes  The largest answer taken; {@see MAXIMUM_BYTES} in use.
     */
    public function __construct(
        private readonly Factory $http,
        private readonly ClockInterface $clock,
        private readonly Pause $pause,
        private readonly string $tokenAddress = self::TOKEN_ADDRESS,
        private readonly string $apiAddress = self::API_ADDRESS,
        private readonly ?string $authorities = null,
        private readonly int $maximumBytes = self::MAXIMUM_BYTES,
    ) {}

    /**
     * Begin the budget of one call of the plugin: every request from now on is given what is left of
     * {@see BUDGET_SECONDS}, and goes by the connection the call's first request set up. Before any budget
     * is begun, each request is given the whole of it and sets up its own connection.
     */
    public function begin(): void
    {
        $this->budgetEndsAt = $this->now() + self::BUDGET_SECONDS;
        // A new call has a sender of its own, so a connection is never kept from one call to the next.
        $this->handler = \Closure::fromCallable(Utils::chooseHandler());
    }

    /**
     * Keep every request to at most so many a minute, over every type of request, for an account whose limit
     * other applications share: each request then waits at least a minute shared by that many since the
     * last of any type, and at least its own type's documented gap since the last of its type, whichever is
     * longer. A type's own limit holds whatever is set. Null, or a value below 1, leaves the documented
     * limits alone.
     *
     * @param  ?int  $requestsPerMinute  The plugin's setting `requestsPerMinute`; null where it is empty.
     */
    public function paceTo(?int $requestsPerMinute): void
    {
        $this->ceilingGapMicroseconds = $requestsPerMinute === null || $requestsPerMinute < 1 ? 0 : intdiv(60_000_000, $requestsPerMinute);
    }

    /**
     * The seconds since the call in hand was begun; 0 before one is begun.
     */
    public function secondsTaken(): float
    {
        return $this->budgetEndsAt === null ? 0.0 : max(0.0, $this->now() - ($this->budgetEndsAt - self::BUDGET_SECONDS));
    }

    /**
     * The account a key's token names, asking for a token when none is in hand.
     *
     * @param  string  $apiKey  The key.
     * @return int|Refusal The account's number; a refusal with code `unavailable`.
     */
    public function account(#[\SensitiveParameter] string $apiKey): int|Refusal
    {
        $token = $this->tokenFor($apiKey);

        return $token instanceof Refusal ? $token : $token['accountId'];
    }

    /**
     * The id of every contact of the account, in one call, as the vendor documents its list of ids
     * (`idsOnly`, which is not paged), so a read of the contacts by id is not shifted by a contact added
     * or removed while it runs.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  ?string  $changedOnOrAfter  Only the contacts whose profile last changed on or after this day, `Y-m-d` in the account's own time; null for every contact.
     * @return list<int>|Refusal The ids, in the account's order; a refusal with code `unavailable`.
     */
    public function contactIds(#[\SensitiveParameter] string $apiKey, ?int $accountId, ?string $changedOnOrAfter = null): array|Refusal
    {
        $answer = $this->contactList($apiKey, $accountId, [...['$async' => 'false', 'idsOnly' => 'true'], ...self::changedQuery($changedOnOrAfter)], 'the list of contact ids');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $ids = $answer['ContactIdentifiers'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids)) {
            return self::refused(isset($answer['ResultId']) ? 'The account answered the list of contact ids later, which this plugin does not ask for.' : 'The account\'s list of contact ids is not what its documentation gives.');
        }
        $list = [];
        foreach ($ids as $id) {
            if (! is_int($id)) {
                return self::refused('The account\'s list of contact ids holds something that is not an id.');
            }
            $list[] = $id;
        }

        return $list;
    }

    /**
     * How many contacts the account holds, archived ones included, as the vendor documents a count of the
     * list of contacts (`$count`), in one call; of those whose profile last changed on or after a day where
     * one is given, by the same filter as their list of ids.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  ?string  $changedOnOrAfter  Only the contacts whose profile last changed on or after this day, `Y-m-d` in the account's own time; null for every contact.
     * @return int|Refusal The count; a refusal with code `unavailable`.
     */
    public function contactCount(#[\SensitiveParameter] string $apiKey, ?int $accountId, ?string $changedOnOrAfter = null): int|Refusal
    {
        $answer = $this->contactList($apiKey, $accountId, [...['$async' => 'false', '$count' => 'true'], ...self::changedQuery($changedOnOrAfter)], 'the count of contacts');

        return $answer instanceof Refusal ? $answer : self::countIn($answer, 'contacts');
    }

    /**
     * The contacts of some ids, in one call, by the filter on ids the vendor documents
     * (`$filter=Id in [...]`), read synchronously; an id the account no longer holds is not answered.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  list<int>  $ids  The ids, 1 to {@see PAGE_MAXIMUM}.
     * @return list<array<array-key, mixed>>|Refusal The contacts of those ids, each once; a refusal with code `unavailable`.
     *
     * @throws \InvalidArgumentException When no ids or more than a page are asked for.
     * @throws PluginTimedOut When the account does not answer within what is left of the budget.
     */
    public function contactsById(#[\SensitiveParameter] string $apiKey, ?int $accountId, array $ids): array|Refusal
    {
        if ($ids === [] || count($ids) > self::PAGE_MAXIMUM) {
            throw new \InvalidArgumentException('Contacts are read by 1 to '.self::PAGE_MAXIMUM.' ids at a time.');
        }
        $answer = $this->contactList($apiKey, $accountId, [
            '$async' => 'false',
            '$filter' => 'Id in ['.implode(',', $ids).']',
            '$top' => count($ids),
        ], 'the list of contacts');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $rows = array_is_list($answer) ? $answer : ($answer['Contacts'] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return self::refused(isset($answer['ResultId']) ? 'The account answered the list of contacts later, which this plugin does not ask for.' : 'The account\'s list of contacts is not what its documentation gives.');
        }
        $asked = array_fill_keys($ids, true);
        $contacts = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return self::refused('The account\'s list of contacts holds something that is not a contact.');
            }
            $id = $row['Id'] ?? null;
            if (is_int($id) && isset($asked[$id])) {
                // Each asked-for contact once; anything the filter should not have answered is left.
                unset($asked[$id]);
                $contacts[] = $row;
            }
        }

        return $contacts;
    }

    /**
     * The account's contact fields, as the vendor documents its list of contact fields, in one call: each
     * field's name, by its name and by its system code.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return array<string, string>|Refusal The name of each field, by its name and by its system code; a refusal with code `unavailable`.
     */
    public function contactFields(#[\SensitiveParameter] string $apiKey, ?int $accountId): array|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/contactfields', [], 'the list of contact fields');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer === null || ! array_is_list($answer)) {
            return self::refused('The account\'s list of contact fields is not what its documentation gives.');
        }
        $fields = [];
        foreach ($answer as $field) {
            $name = is_array($field) ? ($field['FieldName'] ?? null) : null;
            if (! is_string($name)) {
                return self::refused('The account\'s list of contact fields holds something that is not a field.');
            }
            $fields[$name] = $name;
            if (is_string($field['SystemCode'] ?? null)) {
                $fields[$field['SystemCode']] = $name;
            }
        }

        return $fields;
    }

    /**
     * The account's member groups, as the vendor documents its list of member groups (`membergroups`), in
     * one call: each group's id, name and description, in the order listed. Nothing else of a group is
     * read: not the contacts in it, which each contact's own record lists.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return list<array{id: int, name: string, description: string}>|Refusal The groups; a refusal with code `unavailable`.
     */
    public function memberGroups(#[\SensitiveParameter] string $apiKey, ?int $accountId): array|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/membergroups', [], 'the list of member groups');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer === null || ! array_is_list($answer)) {
            return self::refused('The account\'s list of member groups is not what its documentation gives.');
        }
        $groups = [];
        foreach ($answer as $group) {
            $id = is_array($group) ? ($group['Id'] ?? null) : null;
            $name = is_array($group) ? ($group['Name'] ?? null) : null;
            $description = is_array($group) ? ($group['Description'] ?? null) : null;
            if (! is_int($id) || ! is_string($name)) {
                return self::refused('The account\'s list of member groups holds something that is not a group.');
            }
            $groups[] = ['id' => $id, 'name' => $name, 'description' => is_string($description) ? $description : ''];
        }

        return $groups;
    }

    /**
     * The account's membership levels, as the vendor documents its list of levels (`membershiplevels`):
     * counted (`$count`), then read by `$skip` and `$top`, {@see LEVEL_PAGE} at a time, to the end, and held
     * to the count, so a list the account cannot show whole is refused rather than taken short. Each level is
     * answered as the account gives it.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return list<array<array-key, mixed>>|Refusal The levels; a refusal with code `unavailable`.
     */
    public function membershipLevels(#[\SensitiveParameter] string $apiKey, ?int $accountId): array|Refusal
    {
        $counted = $this->other($apiKey, $accountId, '/membershiplevels', ['$count' => 'true'], 'the count of membership levels');
        if ($counted instanceof Refusal) {
            return $counted;
        }
        $count = $counted === null ? self::refused('The account\'s count of membership levels is not what its documentation gives.') : self::countIn($counted, 'membership levels');
        if ($count instanceof Refusal) {
            return $count;
        }
        $levels = [];
        for ($skip = 0; $skip < $count; $skip += self::LEVEL_PAGE) {
            $answer = $this->other($apiKey, $accountId, '/membershiplevels', ['$skip' => $skip, '$top' => self::LEVEL_PAGE], 'the list of membership levels');
            if ($answer instanceof Refusal) {
                return $answer;
            }
            if ($answer === null || ! array_is_list($answer)) {
                return self::refused('The account\'s list of membership levels is not what its documentation gives.');
            }
            $page = self::listOfRecords($answer, 'membership levels');
            if ($page instanceof Refusal) {
                return $page;
            }
            if ($page === []) {
                break;
            }
            array_push($levels, ...$page);
        }

        return count($levels) === $count ? $levels : self::refused("The account's list of membership levels gave ".count($levels)." levels where it counted {$count}, so it is not read short.");
    }

    /**
     * The account's offset from universal time, as the vendor documents the account's time zone
     * (`TimeZone.UtcOffset`, in minutes), in one call. The account writes a document's moments in its own
     * time and with no offset, so they are read in this one.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return int|Refusal The offset in minutes; a refusal with code `unavailable`.
     */
    public function utcOffsetMinutes(#[\SensitiveParameter] string $apiKey, ?int $accountId): int|Refusal
    {
        $answer = $this->accountRecord($apiKey, $accountId);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $zone = $answer['TimeZone'] ?? null;
        $offset = is_array($zone) ? ($zone['UtcOffset'] ?? null) : null;

        return is_int($offset) && abs($offset) <= 14 * 60 ? $offset : self::refused('The account\'s time zone is not what its documentation gives.');
    }

    /**
     * The account's currency, as the vendor documents the account's currency (`Currency.Code`, by ISO 4217),
     * read from the account itself beside its time zone, in one call.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return string|Refusal The code, three capital letters; a refusal with code `unavailable`.
     */
    public function currencyCode(#[\SensitiveParameter] string $apiKey, ?int $accountId): string|Refusal
    {
        $answer = $this->accountRecord($apiKey, $accountId);
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $currency = $answer['Currency'] ?? null;
        $code = is_array($currency) ? ($currency['Code'] ?? null) : null;

        return is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1 ? $code : self::refused('The account\'s currency is not what its documentation gives.');
    }

    /**
     * How many invoices or payments the account's list holds, voided invoices included, of one contact
     * where one is named, as the vendor documents a count of each list (`$count`), in one call.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  string  $documents  {@see INVOICES} or {@see PAYMENTS}.
     * @param  ?int  $contactId  The one contact whose documents are counted; null for every contact's.
     * @param  ?string  $madeOnOrAfter  Only those made on or after this day, `Y-m-d`, by the list's `StartDate`; null for every day.
     * @return int|Refusal The count; a refusal with code `unavailable`.
     *
     * @throws \InvalidArgumentException When the documents are neither invoices nor payments.
     */
    public function documentCount(#[\SensitiveParameter] string $apiKey, ?int $accountId, string $documents, ?int $contactId, ?string $madeOnOrAfter = null): int|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/'.self::listOf($documents), [...self::listQuery($documents, $contactId, $madeOnOrAfter), '$count' => 'true'], "the count of {$documents}");
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return $answer === null ? self::refused("The account's count of {$documents} is not what its documentation gives.") : self::countIn($answer, $documents);
    }

    /**
     * Some invoices or payments from their list, newest first as the account lists them, as the vendor
     * documents each list paged by `$skip` and `$top`, of one contact where one is named, voided invoices
     * included (`includeVoided`), in one call. The list carries no invoice's lines and nothing of what a
     * payment was allocated to. Paged by position, so a document added or removed meanwhile shifts the
     * rest: a caller counts the list before and after, and reads it again where what it read is not the
     * whole.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  string  $documents  {@see INVOICES} or {@see PAYMENTS}.
     * @param  ?int  $contactId  The one contact whose documents are listed; null for every contact's.
     * @param  int  $skip  How many to pass over, from 0.
     * @param  int  $top  How many to read, 1 to {@see DOCUMENT_PAGE_MAXIMUM}.
     * @param  ?string  $madeOnOrAfter  Only those made on or after this day, `Y-m-d`, by the list's `StartDate`; null for every day.
     * @return list<array<array-key, mixed>>|Refusal The documents; a refusal with code `unavailable`.
     *
     * @throws \InvalidArgumentException When the documents are neither invoices nor payments, or the page is out of range.
     */
    public function documentPage(#[\SensitiveParameter] string $apiKey, ?int $accountId, string $documents, ?int $contactId, int $skip, int $top, ?string $madeOnOrAfter = null): array|Refusal
    {
        $list = match ($documents) {
            self::INVOICES => 'Invoices',
            self::PAYMENTS => 'Payments',
            default => throw new \InvalidArgumentException('Only the lists of invoices and payments are read by page.'),
        };
        if ($skip < 0 || $top < 1 || $top > self::DOCUMENT_PAGE_MAXIMUM) {
            throw new \InvalidArgumentException('A page of documents passes over nothing or more and reads 1 to '.self::DOCUMENT_PAGE_MAXIMUM.'.');
        }
        $answer = $this->other($apiKey, $accountId, '/'.$documents, [...self::listQuery($documents, $contactId, $madeOnOrAfter), '$skip' => $skip, '$top' => $top], "the list of {$documents}");
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $rows = $answer === null ? null : ($answer[$list] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return self::refused("The account's list of {$documents} is not what its documentation gives.");
        }
        $found = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['Id'] ?? null)) {
                return self::refused("The account's list of {$documents} holds something that is not one of them.");
            }
            $found[] = $row;
        }

        return $found;
    }

    /**
     * One invoice or payment, by id, as the vendor documents each (`/invoices/{id}`, `/payments/{id}`).
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  string  $documents  {@see INVOICES} or {@see PAYMENTS}.
     * @param  int  $id  Its id.
     * @return array<array-key, mixed>|Refusal|null The document; null when the account no longer holds it; a
     *                                              refusal with code `unavailable`.
     *
     * @throws \InvalidArgumentException When the documents are neither invoices nor payments.
     */
    public function document(#[\SensitiveParameter] string $apiKey, ?int $accountId, string $documents, int $id): array|Refusal|null
    {
        if ($documents !== self::INVOICES && $documents !== self::PAYMENTS) {
            throw new \InvalidArgumentException('Only invoices and payments are read by id.');
        }
        $answer = $this->other($apiKey, $accountId, '/'.$documents.'/'.$id, [], 'a document of '.$documents);
        if ($answer instanceof Refusal || $answer === null) {
            return $answer;
        }

        return ($answer['Id'] ?? null) === $id ? $answer : self::refused("The account's answer for one of its {$documents} is not what its documentation gives.");
    }

    /**
     * What a payment was allocated to, as the vendor documents the list of allocations of one payment
     * (`paymentAllocations?PaymentId=`).
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $paymentId  The payment's id.
     * @return list<array<array-key, mixed>>|Refusal The allocations; a refusal with code `unavailable`.
     */
    public function allocations(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $paymentId): array|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/paymentAllocations', ['PaymentId' => $paymentId], 'the allocations of a payment');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer === null || ! array_is_list($answer)) {
            return self::refused('The account\'s allocations of a payment are not what its documentation gives.');
        }
        $allocations = [];
        foreach ($answer as $allocation) {
            if (! is_array($allocation)) {
                return self::refused('The account\'s allocations of a payment hold something that is not one.');
            }
            $allocations[] = $allocation;
        }

        return $allocations;
    }

    /**
     * How many events the account's list holds, past and coming, as the vendor documents a count of the
     * list of events (`$count`, always answered at once), in one call.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return int|Refusal The count; a refusal with code `unavailable`.
     */
    public function eventCount(#[\SensitiveParameter] string $apiKey, ?int $accountId): int|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/events', ['$async' => 'false', '$count' => 'true'], 'the count of events');
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return $answer === null ? self::refused('The account\'s count of events is not what its documentation gives.') : self::countIn($answer, 'events');
    }

    /**
     * Some events from the account's list, as the vendor documents the list paged by `$skip` and `$top`,
     * read synchronously (`$async=false`), under `Events`, in one call. Paged by position, so an event
     * added or removed meanwhile shifts the rest: a caller counts the list before and after.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $skip  How many to pass over, from 0.
     * @param  int  $top  How many to read, 1 to {@see DOCUMENT_PAGE_MAXIMUM}.
     * @return list<array<array-key, mixed>>|Refusal The events; a refusal with code `unavailable`.
     *
     * @throws \InvalidArgumentException When the page is out of range.
     */
    public function eventPage(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $skip, int $top): array|Refusal
    {
        if ($skip < 0 || $top < 1 || $top > self::DOCUMENT_PAGE_MAXIMUM) {
            throw new \InvalidArgumentException('A page of events passes over nothing or more and reads 1 to '.self::DOCUMENT_PAGE_MAXIMUM.'.');
        }
        $answer = $this->other($apiKey, $accountId, '/events', ['$async' => 'false', '$skip' => $skip, '$top' => $top], 'the list of events');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $rows = $answer === null ? null : ($answer['Events'] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return self::refused(isset($answer['ResultId']) ? 'The account answered the list of events later, which this plugin does not ask for.' : 'The account\'s list of events is not what its documentation gives.');
        }

        return self::listOfRecords($rows, 'events');
    }

    /**
     * One event by its id, as the vendor documents an event read by id (`/events/{eventId}`), with its
     * sessions and its details, its registration types among them, in one call.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $eventId  The event's id.
     * @return array<array-key, mixed>|Refusal|null The event; null when the account no longer holds it; a
     *                                              refusal with code `unavailable`.
     */
    public function event(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $eventId): array|Refusal|null
    {
        $answer = $this->other($apiKey, $accountId, '/events/'.$eventId, [], 'an event');
        if ($answer instanceof Refusal || $answer === null) {
            return $answer;
        }

        return ($answer['Id'] ?? null) === $eventId ? $answer : self::refused('The account\'s answer for an event is not what its documentation gives.');
    }

    /**
     * How many registrations of one event the account holds, not on its waiting list, as the vendor
     * documents a count of the list of event registrations (`$count`), in one call. The count answers
     * `Count` and leaves the waiting list out as the list does (confirmed against the account).
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $eventId  The event's id.
     * @return int|Refusal The count; a refusal with code `unavailable`.
     */
    public function registrationCount(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $eventId): int|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/eventregistrations', [...self::registrationQuery($eventId), '$count' => 'true'], 'the count of an event\'s registrations');
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return $answer === null ? self::refused('The account\'s count of an event\'s registrations is not what its documentation gives.') : self::countIn($answer, 'an event\'s registrations');
    }

    /**
     * The registrations of one event, as the vendor documents the list of event registrations: of that
     * event (`eventId`), with their details (`includeDetails=true`), since only then does each carry its
     * guests' summary (confirmed against the account), and without its waiting list
     * (`includeWaitlist=false`), as one list not paged, in one call. The details bring more of each
     * registrant than the plugin takes: the caller reads each one's guests and nothing else of them, and
     * nothing of the answer is logged or put in a refusal. Canceled ones are given with their status as
     * the vendor documents it, which has not been seen from this account (to confirm).
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $eventId  The event's id.
     * @return list<array<array-key, mixed>>|Refusal The registrations; a refusal with code `unavailable`.
     */
    public function registrations(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $eventId): array|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '/eventregistrations', self::registrationQuery($eventId), 'the registrations of an event');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        if ($answer === null || ! array_is_list($answer)) {
            return self::refused('The account\'s registrations of an event are not what its documentation gives.');
        }

        return self::listOfRecords($answer, 'registrations of an event');
    }

    /**
     * One contact by its id, as the vendor documents a contact read by id (`/contacts/{contactId}`), in
     * one call, paced to that call's own limit.
     *
     * @param  string  $apiKey  The key: the one that reads.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  int  $contactId  The contact's id.
     * @return array<array-key, mixed>|Refusal|null The contact; null when the account holds none of that id;
     *                                              a refusal with code `unavailable`.
     */
    public function contact(#[\SensitiveParameter] string $apiKey, ?int $accountId, int $contactId): array|Refusal|null
    {
        $token = $this->tokenFor($apiKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $account = $accountId ?? $token['accountId'];
        $this->paceFor('contact', self::CONTACT_GAP_MICROSECONDS);
        $response = $this->sent('a contact', fn (float $seconds): Response => $this->request($seconds)->withToken($token['token'])->get($this->apiAddress.'/accounts/'.$account.'/contacts/'.$contactId));
        if ($response->status() === 404) {
            return null;
        }
        $answer = $this->answerOf($response, 'a contact');
        if ($answer instanceof Refusal) {
            return $answer;
        }

        return ($answer['Id'] ?? null) === $contactId ? $answer : self::refused('The account\'s answer for a contact is not what its documentation gives.');
    }

    /**
     * The contacts whose email address is one address, as the vendor documents a filter of the list of
     * contacts by a field (`$filter=Email eq '...'`), read synchronously, at most
     * {@see EMAIL_MATCHES_ASKED}. An address that holds a quotation mark is not asked for, since the
     * vendor does not document how one is written inside the filter.
     *
     * @param  string  $apiKey  The key: the one that reads.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  string  $email  The address.
     * @return list<array<array-key, mixed>>|Refusal The contacts found; a refusal with code `unavailable`, or
     *                                               `invalidArgument` for an address that cannot be asked for.
     */
    public function contactsByEmail(#[\SensitiveParameter] string $apiKey, ?int $accountId, string $email): array|Refusal
    {
        if (str_contains($email, "'") || preg_match('/[\x00-\x1F\x7F]/', $email) === 1) {
            return new Refusal(RefusalCode::InvalidArgument, 'A contact cannot be looked up by an email address that holds a quotation mark.', 'The vendor documents no way to write a quotation mark inside a filter of the list of contacts.');
        }
        $answer = $this->contactList($apiKey, $accountId, [
            '$async' => 'false',
            '$filter' => "Email eq '{$email}'",
            '$top' => self::EMAIL_MATCHES_ASKED,
        ], 'the contacts of an email address');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $rows = array_is_list($answer) ? $answer : ($answer['Contacts'] ?? null);
        if (! is_array($rows) || ! array_is_list($rows)) {
            return self::refused('The account\'s list of contacts is not what its documentation gives.');
        }
        $found = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['Id'] ?? null)) {
                return self::refused('The account\'s list of contacts holds something that is not a contact.');
            }
            $found[] = $row;
        }

        return $found;
    }

    /**
     * Update a contact, as the vendor documents an update of a contact (`PUT /contacts/{contactId}`): only
     * what the body carries is changed. Sent with the key that writes, and never with the one that reads.
     *
     * @param  string  $writeKey  The key that writes.
     * @param  int  $accountId  The account's number.
     * @param  int  $contactId  The contact's id.
     * @param  array<string, mixed>  $body  What to change, with the contact's id.
     * @return array<array-key, mixed>|Refusal The contact as the account answers it; a refusal with code
     *                                         `unavailable` when it cannot be reached, is over its limit or
     *                                         refuses the key, and `invalidArgument` when it refuses the write.
     */
    public function updateContact(#[\SensitiveParameter] string $writeKey, int $accountId, int $contactId, array $body): array|Refusal
    {
        $token = $this->tokenFor($writeKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $this->paceFor('other', self::OTHER_GAP_MICROSECONDS);
        $response = $this->sent('the update of a contact', fn (float $seconds): Response => $this->request($seconds)->withToken($token['token'])->asJson()->put($this->apiAddress.'/accounts/'.$accountId.'/contacts/'.$contactId, $body));

        return $this->writtenOf($response, 'the update of a contact');
    }

    /**
     * Make a contact, as the vendor documents the making of a contact or a member (`POST /contacts`).
     * Sent with the key that writes, and never with the one that reads.
     *
     * @param  string  $writeKey  The key that writes.
     * @param  int  $accountId  The account's number.
     * @param  array<string, mixed>  $body  The contact.
     * @return array<array-key, mixed>|Refusal The contact made, as the account answers it; a refusal as {@see updateContact()} gives.
     */
    public function createContact(#[\SensitiveParameter] string $writeKey, int $accountId, array $body): array|Refusal
    {
        $token = $this->tokenFor($writeKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $this->paceFor('other', self::OTHER_GAP_MICROSECONDS);
        $response = $this->sent('the making of a contact', fn (float $seconds): Response => $this->request($seconds)->withToken($token['token'])->asJson()->post($this->apiAddress.'/accounts/'.$accountId.'/contacts', $body));

        return $this->writtenOf($response, 'the making of a contact');
    }

    /**
     * The address of a list of documents.
     *
     * @param  string  $documents  {@see INVOICES} or {@see PAYMENTS}.
     *
     * @throws \InvalidArgumentException When the documents are neither invoices nor payments.
     */
    private static function listOf(string $documents): string
    {
        if ($documents !== self::INVOICES && $documents !== self::PAYMENTS) {
            throw new \InvalidArgumentException('Only the lists of invoices and payments are read.');
        }

        return $documents;
    }

    /**
     * The query every read of a list of documents carries: voided invoices included, since a voided
     * invoice is listed only when asked for, the one contact where one is named, and the day they were made
     * since where one is given.
     *
     * @param  string  $documents  {@see INVOICES} or {@see PAYMENTS}.
     * @param  ?int  $contactId  The one contact; null for every contact's.
     * @param  ?string  $madeOnOrAfter  The day, `Y-m-d`; null for every day.
     * @return array<string, string|int>
     */
    private static function listQuery(string $documents, ?int $contactId, ?string $madeOnOrAfter = null): array
    {
        $query = $documents === self::INVOICES ? ['includeVoided' => 'true'] : [];
        if ($contactId !== null) {
            $query['contactId'] = $contactId;
        }
        if ($madeOnOrAfter !== null) {
            $query['StartDate'] = self::day($madeOnOrAfter);
        }

        return $query;
    }

    /**
     * The filter of the list of contacts by the day their profile last changed, as the vendor's own example
     * writes it; nothing where no day is given.
     *
     * @param  ?string  $changedOnOrAfter  The day, `Y-m-d`; null for every contact.
     * @return array<string, string>
     */
    private static function changedQuery(?string $changedOnOrAfter): array
    {
        return $changedOnOrAfter === null ? [] : ['$filter' => "'Profile last updated' ge ".self::day($changedOnOrAfter)];
    }

    /**
     * A day as a query carries it, checked to be one.
     *
     * @param  string  $day  The day, `Y-m-d`.
     *
     * @throws \InvalidArgumentException When it is not a day.
     */
    private static function day(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($read === false || $read->format('Y-m-d') !== $day) {
            throw new \InvalidArgumentException('A day is written year, month and day.');
        }

        return $day;
    }

    /**
     * The query every read of an event's registrations carries: the event, its details, where alone
     * each registration's guests are given, and no waiting list.
     *
     * @param  int  $eventId  The event's id.
     * @return array<string, string|int>
     */
    private static function registrationQuery(int $eventId): array
    {
        return ['eventId' => $eventId, 'includeDetails' => 'true', 'includeWaitlist' => 'false'];
    }

    /**
     * The rows of a list as records, each an object with an id; a refusal where one is not.
     *
     * @param  list<mixed>  $rows  The rows.
     * @param  string  $what  What the list holds, for the message.
     * @return list<array<array-key, mixed>>|Refusal
     */
    private static function listOfRecords(array $rows, string $what): array|Refusal
    {
        $found = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['Id'] ?? null)) {
                return self::refused("The account's list of {$what} holds something that is not one of them.");
            }
            $found[] = $row;
        }

        return $found;
    }

    /**
     * The account itself, as the vendor documents it, in one call: its time zone and its currency among it.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @return array<array-key, mixed>|Refusal The account; a refusal with code `unavailable`.
     */
    private function accountRecord(#[\SensitiveParameter] string $apiKey, ?int $accountId): array|Refusal
    {
        $answer = $this->other($apiKey, $accountId, '', [], 'the account');

        return $answer ?? self::refused('The account is not what its documentation gives.');
    }

    /**
     * The count in an answer to `$count`.
     *
     * @param  array<array-key, mixed>  $answer  The answer's body.
     * @param  string  $what  What was counted, for the message.
     */
    private static function countIn(array $answer, string $what): int|Refusal
    {
        $count = $answer['Count'] ?? null;

        return is_int($count) && $count >= 0 ? $count : self::refused("The account's count of {$what} is not what its documentation gives.");
    }

    /**
     * One call to any address but the list of contacts, paced to its limit.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  string  $path  The address under the account, from a fixed list; empty for the account itself.
     * @param  array<string, string|int>  $query  The query.
     * @param  string  $what  What is asked for, for the message.
     * @return array<array-key, mixed>|Refusal|null The answer's body; null for an answer that it is not found;
     *                                              a refusal with code `unavailable`.
     */
    private function other(#[\SensitiveParameter] string $apiKey, ?int $accountId, string $path, array $query, string $what): array|Refusal|null
    {
        $token = $this->tokenFor($apiKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $account = $accountId ?? $token['accountId'];
        $this->paceFor('other', self::OTHER_GAP_MICROSECONDS);
        $response = $this->sent($what, fn (float $seconds): Response => $this->request($seconds)->withToken($token['token'])->get($this->apiAddress.'/accounts/'.$account.$path, $query));
        if ($response->status() === 404) {
            return null;
        }

        return $this->answerOf($response, $what);
    }

    /**
     * One call to the list of contacts, paced to its limit.
     *
     * @param  string  $apiKey  The key.
     * @param  ?int  $accountId  The account's number; the token's account when null.
     * @param  array<string, string|int>  $query  The query.
     * @param  string  $what  What is asked for, for the message.
     * @return array<array-key, mixed>|Refusal The answer's body; a refusal with code `unavailable`.
     */
    private function contactList(#[\SensitiveParameter] string $apiKey, ?int $accountId, array $query, string $what): array|Refusal
    {
        $token = $this->tokenFor($apiKey);
        if ($token instanceof Refusal) {
            return $token;
        }
        $account = $accountId ?? $token['accountId'];
        $this->paceFor('contactList', self::CONTACT_LIST_GAP_MICROSECONDS);
        $response = $this->sent($what, fn (float $seconds): Response => $this->request($seconds)->withToken($token['token'])->get($this->apiAddress.'/accounts/'.$account.'/contacts', $query));

        return $this->answerOf($response, $what);
    }

    /**
     * The token for a key: the one in hand for that key while it lasts, else a new one. Each key has a
     * token of its own, so a token issued for the key that writes is never sent with a read.
     *
     * @param  string  $apiKey  The key.
     * @return array{token: string, accountId: int}|Refusal
     */
    private function tokenFor(#[\SensitiveParameter] string $apiKey): array|Refusal
    {
        $keyPrint = hash('sha256', $apiKey);
        $held = $this->tokens[$keyPrint] ?? null;
        if ($held !== null && $this->now() < $held['expiresAt'] - self::TOKEN_MARGIN_SECONDS) {
            return ['token' => $held['token'], 'accountId' => $held['accountId']];
        }
        $this->paceFor('other', self::OTHER_GAP_MICROSECONDS);
        $response = $this->sent('the token', fn (float $seconds): Response => $this->request($seconds)->withBasicAuth('APIKEY', $apiKey)->asForm()
            ->post($this->tokenAddress, ['grant_type' => 'client_credentials', 'scope' => 'auto']));
        $answer = $this->answerOf($response, 'the token');
        if ($answer instanceof Refusal) {
            return $answer;
        }
        $token = $answer['access_token'] ?? null;
        $expiresIn = $answer['expires_in'] ?? null;
        $permissions = $answer['Permissions'] ?? $answer['permissions'] ?? null;
        $first = is_array($permissions) && array_is_list($permissions) ? ($permissions[0] ?? null) : null;
        $accountId = is_array($first) ? ($first['AccountId'] ?? $first['accountId'] ?? null) : null;
        if (! is_string($token) || $token === '' || ! is_int($expiresIn) || ! is_int($accountId)) {
            return self::refused('The token the account issued is not what its documentation gives.');
        }
        $this->tokens[$keyPrint] = ['token' => $token, 'expiresAt' => $this->now() + $expiresIn, 'accountId' => $accountId];

        return ['token' => $token, 'accountId' => $accountId];
    }

    /**
     * Wait for as long as keeps requests of a type inside their limit, and all requests inside the ceiling
     * set by {@see paceTo()}, then note the request.
     *
     * @param  string  $type  The type of request.
     * @param  int  $gapMicroseconds  The least time between two of its type.
     */
    private function paceFor(string $type, int $gapMicroseconds): void
    {
        $last = $this->lastRequestAt[$type] ?? null;
        $wait = $last === null ? null : $gapMicroseconds - (int) round(($this->now() - $last) * 1_000_000);
        if ($this->ceilingGapMicroseconds > 0 && $this->lastAnyRequestAt !== null) {
            $wait = max($wait ?? PHP_INT_MIN, $this->ceilingGapMicroseconds - (int) round(($this->now() - $this->lastAnyRequestAt) * 1_000_000));
        }
        if ($wait !== null) {
            $this->pause->wait($wait);
        }
        $this->lastRequestAt[$type] = $this->now();
        $this->lastAnyRequestAt = $this->now();
    }

    /**
     * A request with the care every call out takes: the certificate verified, no redirect, HTTPS only,
     * the size limit on the bytes that come, and the time it is given, to connect and to answer whole. It
     * asks for its answer compressed and leaves it as it came, so that {@see answerOf()} unpacks it under
     * the same limit. Inside a call, it goes by the call's own sender, and so by its connection; each
     * request sets every option again, and a connection is only taken up again for the same host and
     * the same certificate checks.
     *
     * @param  float  $seconds  The time it is given: what is left of the budget.
     */
    private function request(float $seconds): PendingRequest
    {
        $maximum = $this->maximumBytes;
        $guard = static function (int|float $expected, int|float $received) use ($maximum): void {
            if ($expected > $maximum || $received > $maximum) {
                throw new PluginFailure('The account\'s answer was larger than the plugin takes.');
            }
        };

        $pending = $this->http->withOptions([
            'verify' => $this->authorities ?? true,
            'allow_redirects' => false,
            'decode_content' => false,
            'timeout' => $seconds,
            'connect_timeout' => $seconds,
            'protocols' => ['https'],
            'on_headers' => static function (ResponseInterface $response) use ($guard): void {
                $length = $response->getHeaderLine('Content-Length');
                $guard(is_numeric($length) ? (int) $length : 0, 0);
            },
            'progress' => static function (int|float $downloadTotal, int|float $downloaded) use ($guard): void {
                $guard($downloadTotal, $downloaded);
            },
        ])->acceptJson()->withHeaders(['Accept-Encoding' => self::COMPRESSION]);

        return $this->handler === null ? $pending : $pending->setHandler($this->handler);
    }

    /**
     * Send a request in what is left of the budget, and give back the plugin's own failure where the HTTP
     * client wrapped it: the size limit is checked inside the client's callbacks, and the client hands
     * what they throw on wrapped as a failure to connect, which the guard would record as the call timing
     * out. A request the budget has no time left for is not sent, and one the account does not answer in
     * time is the plugin's own timeout; any other failure to connect is the client's, as it was thrown.
     *
     * @param  string  $what  What is asked for, for the message.
     * @param  \Closure(float): Response  $send  The request, given the seconds it has.
     *
     * @throws PluginFailure When a callback refused the answer.
     * @throws PluginTimedOut When no time is left for it, or the account did not answer in the time it had.
     */
    private function sent(string $what, \Closure $send): Response
    {
        $seconds = $this->budgetEndsAt === null ? (float) self::BUDGET_SECONDS : $this->budgetEndsAt - $this->now();
        if ($seconds <= 0) {
            throw new PluginTimedOut("The time for one call to the account had run out before {$what} was asked for.");
        }
        try {
            return $send($seconds);
        } catch (\Throwable $thrown) {
            for ($cause = $thrown; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof PluginFailure) {
                    throw $cause;
                }
                if ($thrown instanceof ConnectionException && ($cause instanceof ConnectTimeoutException || $cause instanceof NetworkTimeoutException || $cause instanceof ResponseTimeoutException)) {
                    throw new PluginTimedOut(sprintf('The account did not answer %s within %.1f seconds.', $what, $seconds));
                }
            }
            throw $thrown;
        }
    }

    /**
     * The body of an answer, when it is a whole answer of JSON within the size limit, unpacked first where
     * the account compressed it: the limit holds for what it unpacks to, which is never held past it.
     *
     * @param  Response  $response  The answer.
     * @param  string  $what  What was asked for, for the message.
     * @return array<array-key, mixed>|Refusal
     */
    private function answerOf(Response $response, string $what): array|Refusal
    {
        $status = $response->status();
        if ($status === 429) {
            return self::refused("The account is over its limit of requests a minute; {$what} was not read.");
        }
        if ($status === 401 || $status === 403) {
            return self::refused("The account refused the key for {$what}.");
        }
        if ($status !== 200) {
            return self::refused("The account answered {$what} with status {$status}.");
        }
        $body = $response->body();
        $encoding = strtolower(trim($response->header('Content-Encoding')));
        if ($encoding === self::COMPRESSION) {
            $body = $this->unpacked($body);
            if ($body === null) {
                return self::refused("The account's answer for {$what} was compressed and could not be unpacked.");
            }
        } elseif ($encoding !== '' && $encoding !== 'identity') {
            return self::refused("The account's answer for {$what} was compressed in a way the plugin does not ask for.");
        }
        if (strlen($body) > $this->maximumBytes) {
            return self::refused("The account's answer for {$what} was larger than the plugin takes.");
        }
        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::refused("The account's answer for {$what} is not JSON.");
        }

        return is_array($decoded) ? $decoded : self::refused("The account's answer for {$what} is not what its documentation gives.");
    }

    /**
     * The body of the answer to a write: as {@see answerOf()} reads it where it is accepted, and where it is
     * not, a refusal that says by its code whether the write may succeed later, `unavailable` for a limit,
     * a key refused or a fault of the account's, and `invalidArgument` for a write the account refused as it was
     * asked. A refusal carries nothing of the answer's body.
     *
     * @param  Response  $response  The answer.
     * @param  string  $what  What was asked for, for the message.
     * @return array<array-key, mixed>|Refusal
     */
    private function writtenOf(Response $response, string $what): array|Refusal
    {
        $status = $response->status();
        if ($status >= 400 && $status < 500 && ! in_array($status, [401, 403, 408, 429], true)) {
            return new Refusal(RefusalCode::InvalidArgument, "The account refused {$what} with status {$status}.", 'The import source\'s outside system refused the write as it was asked.');
        }

        return $this->answerOf($response, $what);
    }

    /**
     * A compressed answer unpacked a step at a time, stopped as soon as it passes the size limit, so a
     * small answer that would unpack into a huge one is never held whole.
     *
     * @param  string  $packed  The answer as it came.
     * @return ?string What it unpacks to; one byte past the limit where it unpacks to more, which the caller
     *                 refuses as too large; null where it is not whole compressed data.
     */
    private function unpacked(string $packed): ?string
    {
        $inflate = inflate_init(ZLIB_ENCODING_GZIP);
        if ($inflate === false) {
            return null;
        }
        $unpacked = '';
        for ($at = 0; $at < strlen($packed); $at += self::UNPACK_STEP_BYTES) {
            $step = @inflate_add($inflate, substr($packed, $at, self::UNPACK_STEP_BYTES), ZLIB_SYNC_FLUSH);
            if ($step === false) {
                return null;
            }
            $unpacked .= $step;
            if (strlen($unpacked) > $this->maximumBytes) {
                return substr($unpacked, 0, $this->maximumBytes + 1);
            }
        }

        return inflate_get_status($inflate) === ZLIB_STREAM_END ? $unpacked : null;
    }

    /**
     * The time now, in seconds with their fraction.
     */
    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }

    /**
     * A refusal of the account's.
     *
     * @param  string  $why  What happened, for an admin; nothing of the answer's body.
     */
    private static function refused(string $why): Refusal
    {
        return new Refusal(RefusalCode::Unavailable, $why, 'The import source\'s outside system did not answer as its documentation gives.');
    }
}
