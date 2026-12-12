<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Plugins\WildApricot\AccountApi;

/**
 * The account's API as the plugin calls it (vendor documentation in docs/design.md section 21): the key
 * exchanged for a token once and the token kept until shortly before it runs out; every contact's id read
 * synchronously in one call and the contacts by id, at most 100 a call; each request paced to the limit
 * of its type; each request given what is left of one budget, the core's limit on a plugin's call less
 * a margin, and a request that is not answered in time the plugin's own timeout; and an answer outside the
 * documentation refused, saying which.
 */
final class AccountApiTest extends TestCase
{
    private RecordedAccount $account;

    private SteppingClock $clock;

    private RecordedPause $pause;

    private AccountApi $api;

    /**
     * The faked account, its clock and its pacing.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new SteppingClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->account = new RecordedAccount;
        for ($id = 1; $id <= 250; $id++) {
            $this->account->hold(RecordedAccount::contact($id, "Name{$id}", $this->clock->now()));
        }
        $this->pause = new RecordedPause($this->clock);
        $this->api = new AccountApi($this->account->http, $this->clock, $this->pause);
    }

    /**
     * Every id is read in one call, and the contacts by id at most a hundred at a time, as documented.
     */
    public function test_every_id_is_read_in_one_call_and_the_contacts_by_id_at_most_a_hundred_at_a_time(): void
    {
        $ids = $this->api->contactIds(RecordedAccount::KEY, null);
        $contacts = $this->api->contactsById(RecordedAccount::KEY, null, [5, 6, 9999]);

        $this->assertIsArray($ids);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame(range(1, 250), $sorted, 'The ids are not paged, and come in no order.');
        $this->assertIsArray($contacts);
        $this->assertSame([5, 6], array_map(static fn (array $contact): mixed => $contact['Id'], $contacts), 'An id the account no longer holds is not answered.');
        $lists = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() === 'GET'));
        $this->assertCount(2, $lists);
        $queries = array_map(static function (Request $request): array {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query;
        }, $lists);
        $this->assertSame([['$async' => 'false', 'idsOnly' => 'true'], ['$async' => 'false', '$filter' => 'Id in [5,6,9999]', '$top' => '3']], $queries);
        foreach ($lists as $request) {
            $this->assertStringStartsWith('https://api.wildapricot.org/v2.3/accounts/'.RecordedAccount::ACCOUNT_ID.'/contacts?', $request->url());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->api->contactsById(RecordedAccount::KEY, null, range(1, AccountApi::PAGE_MAXIMUM + 1));
    }

    /**
     * The contacts, the invoices and the payments are counted, the documents read from their paged lists
     * of one contact or of all, voided invoices asked for, and the account's time zone and fields read.
     */
    public function test_the_lists_are_counted_and_paged_and_the_account_gives_its_time_zone_and_fields(): void
    {
        $this->account->holdInvoice(10, 3, '2030-01-02T00:00:00', [['Value' => 1.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]]);
        $this->account->holdInvoice(11, 4, '2030-01-03T00:00:00', [['Value' => 1.0, 'OrderDetailType' => 'Unspecified', 'Notes' => 'Fee', 'Taxes' => null]]);
        $this->account->voidInvoice(11, '2030-01-04T00:00:00');

        $this->assertSame(250, $this->api->contactCount(RecordedAccount::KEY, null));
        $this->assertSame(2, $this->api->documentCount(RecordedAccount::KEY, null, AccountApi::INVOICES, null));
        $this->assertSame(1, $this->api->documentCount(RecordedAccount::KEY, null, AccountApi::INVOICES, 4));
        $page = $this->api->documentPage(RecordedAccount::KEY, null, AccountApi::INVOICES, null, 0, 100);
        $this->assertIsArray($page);
        $this->assertSame([11, 10], array_column($page, 'Id'), 'Newest first, the voided one asked for.');
        $this->assertSame(RecordedAccount::UTC_OFFSET_MINUTES, $this->api->utcOffsetMinutes(RecordedAccount::KEY, null));
        $fields = $this->api->contactFields(RecordedAccount::KEY, null);
        $this->assertIsArray($fields);
        $this->assertSame('Bundle ID', $fields['BundleId']);
        $this->assertSame('Bundle ID', $fields['Bundle ID']);
        $queries = array_map(static function (Request $request): array {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query;
        }, array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/invoices'))));
        $this->assertSame([['includeVoided' => 'true', '$count' => 'true'], ['includeVoided' => 'true', 'contactId' => '4', '$count' => 'true'], ['includeVoided' => 'true', '$skip' => '0', '$top' => '100']], $queries);
    }

    /**
     * The membership levels are counted and read a hundred at a time to their end, and held to their count:
     * a list that gives more or fewer than it counted is refused, never taken short. The account's currency
     * is read from the account itself.
     */
    public function test_the_levels_are_read_to_their_end_and_held_to_their_count(): void
    {
        for ($id = 1; $id <= 150; $id++) {
            $this->account->holdLevel($id, "Level {$id}");
        }

        $levels = $this->api->membershipLevels(RecordedAccount::KEY, null);

        $this->assertIsArray($levels);
        $this->assertSame(range(1, 150), array_column($levels, 'Id'));
        $queries = array_map(static function (Request $request): array {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query;
        }, array_values(array_filter($this->account->requests(), static fn (Request $request): bool => str_contains($request->url(), '/membershiplevels'))));
        $this->assertSame([['$count' => 'true'], ['$skip' => '0', '$top' => '100'], ['$skip' => '100', '$top' => '100']], $queries);
        $this->assertSame('USD', $this->api->currencyCode(RecordedAccount::KEY, null));

        $this->account->beforeAnswer = function (Request $request): void {
            if (str_contains($request->url(), 'skip=100')) {
                $this->account->holdLevel(151, 'Level 151');
            }
        };
        $short = $this->api->membershipLevels(RecordedAccount::KEY, null);

        $this->assertInstanceOf(Refusal::class, $short);
        $this->assertSame(RefusalCode::Unavailable, $short->code);
    }

    /**
     * The list of contacts is paced to forty a minute.
     */
    public function test_the_list_of_contacts_is_paced_to_forty_a_minute(): void
    {
        $this->assertIsArray($this->api->contactIds(RecordedAccount::KEY, null));
        foreach ([[1, 2], [3, 4]] as $ids) {
            $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, $ids));
        }
        $this->clock->advance(5_000_000);
        $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, [5]));

        $this->assertSame([AccountApi::CONTACT_LIST_GAP_MICROSECONDS, AccountApi::CONTACT_LIST_GAP_MICROSECONDS, AccountApi::CONTACT_LIST_GAP_MICROSECONDS - 5_000_000], $this->pause->waits);
        $this->assertSame(60_000_000 / 40, AccountApi::CONTACT_LIST_GAP_MICROSECONDS, 'The documented limit is 40 lists of contacts a minute.');
        $this->assertSame(60_000_000 / 400, AccountApi::OTHER_GAP_MICROSECONDS, 'And 400 requests of other types.');
    }

    /**
     * A ceiling of requests a minute lengthens the gap before every type of request and never shortens a
     * type's own documented gap.
     */
    public function test_a_ceiling_of_requests_a_minute_lengthens_every_gap_and_never_shortens_a_types_own(): void
    {
        $this->api->paceTo(60);

        $this->assertIsArray($this->api->contactIds(RecordedAccount::KEY, null));
        foreach ([[1, 2], [3, 4]] as $ids) {
            $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, $ids));
        }
        $this->assertIsInt($this->api->utcOffsetMinutes(RecordedAccount::KEY, null));

        $this->assertSame([1_000_000, AccountApi::CONTACT_LIST_GAP_MICROSECONDS, AccountApi::CONTACT_LIST_GAP_MICROSECONDS, 1_000_000], $this->pause->waits, 'A minute shared by sixty, after the token and before the time zone; the list of contacts keeps its own longer gap.');
        $this->api->paceTo(0);
        $this->pause->waits = [];
        $this->clock->advance(5_000_000);
        $this->assertIsInt($this->api->utcOffsetMinutes(RecordedAccount::KEY, null));
        $this->assertSame([AccountApi::OTHER_GAP_MICROSECONDS - 5_000_000], $this->pause->waits, 'Below one, the documented limits stand alone.');
    }

    /**
     * One token is kept for its life and another asked for shortly before it runs out.
     */
    public function test_one_token_is_kept_for_its_life_and_another_asked_for_shortly_before_it_runs_out(): void
    {
        $this->api->contactIds(RecordedAccount::KEY, null);
        $this->api->contactsById(RecordedAccount::KEY, null, [1, 2]);
        $this->assertSame(1, $this->account->tokensIssued);

        $this->clock->advance((RecordedAccount::TOKEN_SECONDS - AccountApi::TOKEN_MARGIN_SECONDS) * 1_000_000);
        $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, [3]));

        $this->assertSame(2, $this->account->tokensIssued);
        $token = $this->account->requests()[0];
        $this->assertSame(AccountApi::TOKEN_URL, $token->url());
        $this->assertSame('POST', $token->method());
    }

    /**
     * The account the token names is read unless one is set.
     */
    public function test_the_account_the_token_names_is_read_unless_one_is_set(): void
    {
        $this->assertSame(RecordedAccount::ACCOUNT_ID, $this->api->account(RecordedAccount::KEY));

        $elsewhere = $this->api->contactIds(RecordedAccount::KEY, 1);

        $this->assertInstanceOf(Refusal::class, $elsewhere);
        $this->assertStringContainsString('/accounts/1/contacts', $this->account->requests()[1]->url());
    }

    /**
     * A key the account refuses is refused and says so.
     */
    public function test_a_key_the_account_refuses_is_refused_and_says_so(): void
    {
        $response = $this->api->contactIds('another-key', null);

        $this->assertInstanceOf(Refusal::class, $response);
        $this->assertSame(RefusalCode::Unavailable, $response->code);
        $this->assertSame('The account refused the key for the token.', $response->message);
    }

    /**
     * An answer outside the documentation is refused saying which.
     */
    public function test_an_answer_outside_the_documentation_is_refused_saying_which(): void
    {
        $cases = [
            [429, null, 'The account is over its limit of requests a minute; the list of contact ids was not read.'],
            [500, null, 'The account answered the list of contact ids with status 500.'],
            [200, 'not json', 'The account\'s answer for the list of contact ids is not JSON.'],
            [200, '{"ResultId": "later", "ProcessingState": "Waiting"}', 'The account answered the list of contact ids later, which this plugin does not ask for.'],
            [200, '{"ContactIdentifiers": [1, "2"]}', 'The account\'s list of contact ids holds something that is not an id.'],
            [200, '{"Contacts": [1, 2]}', 'The account\'s list of contact ids is not what its documentation gives.'],
            [200, str_repeat(' ', AccountApi::MAXIMUM_BYTES + 1), 'The account\'s answer for the list of contact ids was larger than the plugin takes.'],
        ];

        foreach ($cases as [$status, $body, $message]) {
            $this->account->contactsStatus = $status;
            $this->account->contactsBody = $body;

            $response = $this->api->contactIds(RecordedAccount::KEY, null);

            $this->assertInstanceOf(Refusal::class, $response);
            $this->assertSame(RefusalCode::Unavailable, $response->code);
            $this->assertSame($message, $response->message);
        }
        $byId = [
            [200, '{"ResultId": "later", "ProcessingState": "Waiting"}', 'The account answered the list of contacts later, which this plugin does not ask for.'],
            [200, '{"Contacts": [1, 2]}', 'The account\'s list of contacts holds something that is not a contact.'],
            [200, '{"ContactIdentifiers": [1]}', 'The account\'s list of contacts is not what its documentation gives.'],
        ];
        foreach ($byId as [$status, $body, $message]) {
            $this->account->contactsStatus = $status;
            $this->account->contactsBody = $body;

            $response = $this->api->contactsById(RecordedAccount::KEY, null, [1]);

            $this->assertInstanceOf(Refusal::class, $response);
            $this->assertSame($message, $response->message);
        }
    }

    /**
     * The API with a token answered and then one answer queued, through the HTTP library's own handler of
     * a queued answer.
     *
     * @param  Response  $response  The answer after the token.
     */
    private function queued(Response $response): AccountApi
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['access_token' => 'token', 'expires_in' => 1800, 'Permissions' => [['AccountId' => 7]]])),
            $response,
        ]);
        $http = new Factory;
        $http->globalMiddleware(static fn (callable $next): callable => $handler);

        return new AccountApi($http, $this->clock, $this->pause);
    }

    /**
     * An answer that says it is larger than the plugin takes is refused as the plugin's own fault,
     * when its headers arrive, through the HTTP library's own handler of a queued answer, which calls the headers callback as a
     * transport does.
     */
    public function test_an_answer_announced_larger_than_the_limit_is_refused_as_the_plugins_own_fault_at_its_headers(): void
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['access_token' => 'token', 'expires_in' => 1800, 'Permissions' => [['AccountId' => 7]]])),
            new Response(200, ['Content-Type' => 'application/json', 'Content-Length' => (string) (AccountApi::MAXIMUM_BYTES + 1)], '[]'),
        ]);
        $http = new Factory;
        $http->globalMiddleware(static fn (callable $next): callable => $handler);
        $api = new AccountApi($http, $this->clock, $this->pause);

        $this->expectException(PluginFailure::class);
        $this->expectExceptionMessage('The account\'s answer was larger than the plugin takes.');
        $api->contactIds(RecordedAccount::KEY, null);
    }

    /**
     * Every request asks for its answer compressed.
     */
    public function test_every_request_asks_for_its_answer_compressed(): void
    {
        $this->api->contactIds(RecordedAccount::KEY, null);
        $this->api->utcOffsetMinutes(RecordedAccount::KEY, null);

        $requests = $this->account->requests();
        $this->assertCount(3, $requests, 'A token, the ids and the account.');
        foreach ($requests as $request) {
            $this->assertSame([AccountApi::COMPRESSION], $request->header('Accept-Encoding'));
        }
    }

    /**
     * A compressed answer is read as what it unpacks to; one compressed otherwise, or not whole, is refused.
     */
    public function test_a_compressed_answer_is_read_and_one_that_cannot_be_unpacked_is_refused(): void
    {
        $packed = (string) gzencode('{"ContactIdentifiers": [3, 4]}');
        $cases = [
            [['Content-Encoding' => 'gzip'], $packed, [3, 4]],
            [['Content-Encoding' => 'gzip'], substr($packed, 0, -6), 'The account\'s answer for the list of contact ids was compressed and could not be unpacked.'],
            [['Content-Encoding' => 'gzip'], '{"ContactIdentifiers": [3, 4]}', 'The account\'s answer for the list of contact ids was compressed and could not be unpacked.'],
            [['Content-Encoding' => 'br'], $packed, 'The account\'s answer for the list of contact ids was compressed in a way the plugin does not ask for.'],
        ];
        foreach ($cases as [$headers, $body, $expected]) {
            $response = $this->queued(new Response(200, ['Content-Type' => 'application/json', ...$headers], $body))->contactIds(RecordedAccount::KEY, null);

            if (is_array($expected)) {
                $this->assertSame($expected, $response);
            } else {
                $this->assertInstanceOf(Refusal::class, $response);
                $this->assertSame($expected, $response->message);
            }
        }
    }

    /**
     * A small compressed answer that unpacks past the size limit is refused, and is never held whole.
     */
    public function test_a_small_answer_that_unpacks_past_the_size_limit_is_refused_and_never_held_whole(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
        $this->assertNotFalse($deflate);
        $block = str_repeat(' ', 1_000_000);
        $packed = '';
        for ($megabyte = 0; $megabyte < 10 * AccountApi::MAXIMUM_BYTES / 1_000_000; $megabyte++) {
            $packed .= deflate_add($deflate, $block, ZLIB_NO_FLUSH);
        }
        $packed .= deflate_add($deflate, '', ZLIB_FINISH);
        $this->assertLessThan(AccountApi::MAXIMUM_BYTES / 20, strlen($packed), 'What comes is a small part of the limit.');
        $api = $this->queued(new Response(200, ['Content-Type' => 'application/json', 'Content-Encoding' => 'gzip'], $packed));
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $response = $api->contactIds(RecordedAccount::KEY, null);

        $this->assertInstanceOf(Refusal::class, $response);
        $this->assertSame('The account\'s answer for the list of contact ids was larger than the plugin takes.', $response->message);
        $this->assertLessThan(4 * AccountApi::MAXIMUM_BYTES, memory_get_peak_usage() - $before, 'What it unpacks to, ten times the limit, is never held whole.');
    }

    /**
     * The budget is the core's limit on one call of a plugin, at its default, less a small margin.
     */
    public function test_the_budget_follows_the_cores_limit_on_one_call(): void
    {
        $this->assertSame(IntegrationSettings::DEFAULT_CALL_SECONDS - AccountApi::BUDGET_MARGIN_SECONDS, AccountApi::BUDGET_SECONDS);
        $this->assertGreaterThan(0, AccountApi::BUDGET_MARGIN_SECONDS);
        $this->assertLessThanOrEqual(IntegrationSettings::DEFAULT_CALL_SECONDS / 10, AccountApi::BUDGET_MARGIN_SECONDS, 'The margin is small beside the limit.');
    }

    /**
     * Each request is given what is left of the budget, waits included, so the first has the whole of it.
     */
    public function test_each_request_is_given_what_is_left_of_the_budget_and_the_first_the_whole(): void
    {
        $this->account->beforeAnswer = function (Request $request): void {
            $this->clock->advance(4_000_000);
        };

        $this->api->begin();
        $this->assertIsArray($this->api->contactIds(RecordedAccount::KEY, null));
        $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, [1, 2]));
        $this->api->begin();
        $this->assertIsArray($this->api->contactsById(RecordedAccount::KEY, null, [3]));

        $this->assertEqualsWithDelta([
            (float) AccountApi::BUDGET_SECONDS,
            AccountApi::BUDGET_SECONDS - 4.0,
            AccountApi::BUDGET_SECONDS - 8.0,
            (float) AccountApi::BUDGET_SECONDS,
        ], $this->account->secondsGiven, 0.001, 'The token has the whole budget, each request after it what is left, and a budget begun again is whole.');
    }

    /**
     * A request the account does not answer in time is the plugin's own timeout, naming what was asked
     * for, and one the budget has no time left for is not sent.
     */
    public function test_a_request_not_answered_in_time_is_the_plugins_own_timeout_and_none_is_sent_past_the_budget(): void
    {
        $this->api->begin();
        $this->assertIsArray($this->api->contactIds(RecordedAccount::KEY, null));
        $this->account->timesOut = function (Request $request, float $seconds): bool {
            $this->clock->advance((int) round($seconds * 1_000_000));

            return true;
        };

        try {
            $this->api->contactsById(RecordedAccount::KEY, null, [1, 2]);
            $this->fail('A page not answered in time is a timeout.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertMatchesRegularExpression('/^The account did not answer the list of contacts within \d+\.\d seconds\.$/', $timedOut->getMessage());
        }
        $sent = count($this->account->requests());
        try {
            $this->api->contactCount(RecordedAccount::KEY, null);
            $this->fail('No time is left.');
        } catch (PluginTimedOut $timedOut) {
            $this->assertSame('The time for one call to the account had run out before the count of contacts was asked for.', $timedOut->getMessage());
        }
        $this->assertCount($sent, $this->account->requests(), 'Nothing is sent once the budget is spent.');
    }

    /**
     * A failure to connect that is not a timeout is the client's own, as it was thrown.
     */
    public function test_a_failure_to_connect_that_is_not_a_timeout_is_not_taken_for_one(): void
    {
        $http = new Factory;
        $http->fake(static fn (Request $request): mixed => Create::rejectionFor(new ConnectException('cURL error 6: Could not resolve host', $request->toPsrRequest())));
        $api = new AccountApi($http, $this->clock, $this->pause);

        $this->expectException(ConnectionException::class);
        $api->account(RecordedAccount::KEY);
    }
}
