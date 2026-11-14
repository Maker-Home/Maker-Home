<?php

declare(strict_types=1);

namespace Providers\WildApricot\Tests;

use App\Contracts\Capabilities\ProviderFailure;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use PHPUnit\Framework\TestCase;
use Providers\WildApricot\AccountApi;

/**
 * The account's API as the provider calls it (vendor documentation in docs/design.md section 21): the key
 * exchanged for a token once and the token kept until shortly before it runs out; every contact's id read
 * synchronously in one call and the contacts by id, at most 100 a call; each request paced to the limit
 * of its kind; and an answer outside the documentation refused, saying which.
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

        $this->assertSame(range(1, 250), $ids, 'The ids are not paged.');
        $this->assertIsArray($contacts);
        $this->assertSame([5, 6], array_map(static fn (array $contact): mixed => $contact['Id'], $contacts), 'An id the account no longer holds is not answered.');
        $lists = array_values(array_filter($this->account->requests(), static fn (Request $request): bool => $request->method() === 'GET'));
        $this->assertCount(2, $lists);
        $queries = array_map(static function (Request $request): array {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $query;
        }, $lists);
        $this->assertSame([['$async' => 'false', 'idsOnly' => 'true'], ['$async' => 'false', '$filter' => 'Id in [5,6,9999]', '$top' => '100']], $queries);
        foreach ($lists as $request) {
            $this->assertStringStartsWith('https://api.wildapricot.org/v2.3/accounts/'.RecordedAccount::ACCOUNT_ID.'/contacts?', $request->url());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->api->contactsById(RecordedAccount::KEY, null, range(1, AccountApi::PAGE_MAXIMUM + 1));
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
        $this->assertSame(60_000_000 / 400, AccountApi::OTHER_GAP_MICROSECONDS, 'And 400 requests of other kinds.');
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
        $this->assertSame(AccountApi::TOKEN_ADDRESS, $token->url());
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
        $answer = $this->api->contactIds('another-key', null);

        $this->assertInstanceOf(Refusal::class, $answer);
        $this->assertSame(RefusalCode::Unavailable, $answer->code);
        $this->assertSame('The account refused the key for the token.', $answer->message);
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
            [200, '{"ResultId": "later", "ProcessingState": "Waiting"}', 'The account answered the list of contact ids later, which this provider does not ask for.'],
            [200, '{"ContactIdentifiers": [1, "2"]}', 'The account\'s list of contact ids holds something that is not an id.'],
            [200, '{"Contacts": [1, 2]}', 'The account\'s list of contact ids is not what its documentation gives.'],
            [200, str_repeat(' ', AccountApi::MAXIMUM_BYTES + 1), 'The account\'s answer for the list of contact ids was larger than the provider takes.'],
        ];

        foreach ($cases as [$status, $body, $message]) {
            $this->account->contactsStatus = $status;
            $this->account->contactsBody = $body;

            $answer = $this->api->contactIds(RecordedAccount::KEY, null);

            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Unavailable, $answer->code);
            $this->assertSame($message, $answer->message);
        }
        $byId = [
            [200, '{"ResultId": "later", "ProcessingState": "Waiting"}', 'The account answered the list of contacts later, which this provider does not ask for.'],
            [200, '{"Contacts": [1, 2]}', 'The account\'s list of contacts holds something that is not a contact.'],
            [200, '{"ContactIdentifiers": [1]}', 'The account\'s list of contacts is not what its documentation gives.'],
        ];
        foreach ($byId as [$status, $body, $message]) {
            $this->account->contactsStatus = $status;
            $this->account->contactsBody = $body;

            $answer = $this->api->contactsById(RecordedAccount::KEY, null, [1]);

            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame($message, $answer->message);
        }
    }

    /**
     * An answer that says it is larger than the provider takes is refused as the provider's own fault,
     * when its headers arrive, through the HTTP library's own handler of a queued answer, which calls the headers callback as a
     * transport does.
     */
    public function test_an_answer_announced_larger_than_the_limit_is_refused_as_the_providers_own_fault_at_its_headers(): void
    {
        $handler = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['access_token' => 'token', 'expires_in' => 1800, 'Permissions' => [['AccountId' => 7]]])),
            new Response(200, ['Content-Type' => 'application/json', 'Content-Length' => (string) (AccountApi::MAXIMUM_BYTES + 1)], '[]'),
        ]);
        $http = new Factory;
        $http->globalMiddleware(static fn (callable $next): callable => $handler);
        $api = new AccountApi($http, $this->clock, $this->pause);

        $this->expectException(ProviderFailure::class);
        $this->expectExceptionMessage('The account\'s answer was larger than the provider takes.');
        $api->contactIds(RecordedAccount::KEY, null);
    }
}
