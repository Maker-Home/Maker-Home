<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\Health;
use App\ApiClient\Refusal;
use App\Services\Api\ApiCallLog;
use App\Services\Api\ApiCallStarts;
use App\Services\Api\RecordingApiTransport;
use App\Support\Api\ApiCallRecord;
use App\Support\Api\ServerTiming;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScriptedApi;

/**
 * What the development bar keeps of one call (docs/design.md D236, R571): kept in the session for the
 * next page as plain values and read back as made before the redirect, with anything of another shape
 * left out; the server's account of its time read from the answer's `Server-Timing` header and kept
 * with the rest; when the call went out, from its request's start, kept with the rest and read as not
 * known from what was kept without it; each request begins its log again with what was carried to it; and the recorder names the
 * operation by the generated client's method that made the call.
 */
final class ApiCallRecordTest extends TestCase
{
    public function test_a_record_kept_for_the_next_page_reads_back_as_made_before_the_redirect(): void
    {
        $record = new ApiCallRecord('readPerson', 'GET', '/api/v1/people/abc', ['fields'], 404, 'notFound', 12, 'serverId');

        $back = ApiCallRecord::carried($record->toArray());

        $this->assertNotNull($back);
        $this->assertTrue($back->beforeRedirect);
        $this->assertSame($record->toArray(), $back->toArray());
        $this->assertTrue($back->failed());
        $this->assertFalse((new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 1, null))->failed());
    }

    public function test_the_server_s_timing_header_is_read_into_the_record_and_kept_for_the_next_page(): void
    {
        $record = (new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 40, 'serverId'))
            ->timedBy(ServerTiming::read('boot;dur=12.5, app;dur=20.0, db;dur=1.5;desc="4 statements", mem;desc="8 MB"'));

        $this->assertSame([32.5, 12.5, 1.5, 4], [$record->serverMilliseconds, $record->bootMilliseconds, $record->databaseMilliseconds, $record->statements]);
        $this->assertSame($record->toArray(), ApiCallRecord::carried($record->toArray())?->toArray());
        $this->assertNull(ServerTiming::read(''), 'An answer the frontend made itself carries no timing.');
        $this->assertNull((new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 1, null))->timedBy(null)->serverMilliseconds);
    }

    public function test_a_call_sent_with_others_is_kept_with_its_round_and_the_page_waited_for_each_round_once(): void
    {
        $log = new ApiCallLog;
        $carried = new ApiCallRecord('readPerson', 'GET', '/api/v1/people/abc', [], 200, null, 30, null, round: 1, roundSize: 2, roundMilliseconds: 40);
        $back = ApiCallRecord::carried($carried->toArray());
        $this->assertNotNull($back);
        $this->assertSame([1, 2, 40], [$back->round, $back->roundSize, $back->roundMilliseconds]);
        $log->begin([$back, $back]);
        $log->record(new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 25, null, round: $log->nextRound(), roundSize: 1, roundMilliseconds: 26));
        $log->record(new ApiCallRecord('changePerson', 'PATCH', '/api/v1/people/abc', [], 200, null, 7, null));

        $this->assertSame(40 + 26 + 7, $log->waitedMilliseconds(), 'The round carried here, a round of this request with the same number, and a call sent alone.');
        $this->assertSame(26 + 7, $log->waitedHereMilliseconds(), 'This request\'s own round and call alone.');
    }

    public function test_when_a_call_went_out_is_kept_for_the_next_page_and_one_kept_without_it_is_not_known(): void
    {
        $record = new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 40, 'serverId', startedMilliseconds: 12.5);

        $kept = $record->toArray();
        $back = ApiCallRecord::carried($kept);
        unset($kept['startedMilliseconds']);

        $this->assertSame(12.5, $back?->startedMilliseconds);
        $this->assertSame(12.5, $back->timedBy(ServerTiming::read('boot;dur=1, app;dur=2'))->keptAs('anId')->startedMilliseconds, 'Timing and keeping a record keep its start.');
        $this->assertNull(ApiCallRecord::carried($kept)?->startedMilliseconds, 'A call kept before its start was kept reads as not known.');
        $this->assertNotNull(ApiCallRecord::carried($kept));
    }

    public function test_the_recorder_records_each_call_of_a_round_once_by_its_operation_with_its_round(): void
    {
        $api = (new ScriptedApi)
            ->always('GET', '/api/v1/health', 200, ['etag' => '"r9ab175cb13a173166d69aa370b9b7681"', 'status' => 'ok'])
            ->respond('GET', '/api/v1/categories', 403, ['error' => ['code' => 'addressBlocked', 'message' => 'No.', 'devMessage' => 'None.', 'fields' => new \stdClass]]);
        $log = new ApiCallLog;
        $log->begin([]);
        $pool = new ApiPool(new RecordingApiTransport($api, $log, new ApiCallStarts));

        $health = $pool->readHealth();
        $categories = $pool->listCategories(null, 5);
        $pool->send();

        $this->assertInstanceOf(Health::class, $health->answer());
        $this->assertInstanceOf(Refusal::class, $categories->answer());
        $this->assertSame([['readHealth', 'listCategories']], $api->sentTogether);
        $made = $log->made();
        $this->assertSame(['readHealth', 'listCategories'], array_map(static fn (ApiCallRecord $call): string => $call->operation, $made));
        $this->assertSame([[], ['limit']], array_map(static fn (ApiCallRecord $call): array => $call->queryNames, $made));
        $this->assertSame([null, 'addressBlocked'], array_map(static fn (ApiCallRecord $call): ?string => $call->refusalCode, $made));
        $this->assertSame([1, 1], array_map(static fn (ApiCallRecord $call): ?int => $call->round, $made));
        $this->assertSame([2, 2], array_map(static fn (ApiCallRecord $call): int => $call->roundSize, $made));
        $this->assertSame([0, 0], array_map(static fn (ApiCallRecord $call): int => $call->milliseconds, $made), 'An answer with no record of a transfer took no time of its own.');
    }

    public function test_what_is_not_of_the_shape_kept_is_left_out(): void
    {
        $kept = (new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 1, null))->toArray();

        $this->assertNull(ApiCallRecord::carried([...$kept, 'status' => '200']));
        $this->assertNull(ApiCallRecord::carried([...$kept, 'queryNames' => 'limit']));
        $this->assertSame(['limit'], ApiCallRecord::carried([...$kept, 'queryNames' => [3, 'limit']])?->queryNames, 'A name that is not text is left out.');
    }

    public function test_each_request_begins_the_log_again_with_what_was_carried_to_it(): void
    {
        $log = new ApiCallLog;
        $carried = new ApiCallRecord('changePerson', 'PATCH', '/api/v1/people/abc', [], 200, null, 3, null, true);
        $made = new ApiCallRecord('readPerson', 'GET', '/api/v1/people/abc', [], 200, null, 2, null);
        $log->record(new ApiCallRecord('readHealth', 'GET', '/api/v1/health', [], 200, null, 1, null));

        $log->begin([$carried]);
        $log->record($made);

        $this->assertSame([$made], $log->made());
        $this->assertSame([$carried, $made], $log->shown());
    }

    public function test_the_recorder_names_the_operation_by_the_client_s_method_and_passes_the_answer_on(): void
    {
        $api = (new ScriptedApi)->always('GET', '/api/v1/health', 200, ['etag' => '"r9ab175cb13a173166d69aa370b9b7681"', 'status' => 'ok']);
        $log = new ApiCallLog;
        $log->begin([], false, microtime(true));
        $recorder = new RecordingApiTransport($api, $log, new ApiCallStarts);

        (new ApiClient($recorder))->readHealth();
        $recorder->send('GET', '/api/v1/health', ['limit' => '5'], null, []);

        $this->assertCount(2, $api->calls, 'Every call reached the transport under it.');
        $this->assertSame(['readHealth', ''], array_map(static fn (ApiCallRecord $call): string => $call->operation, $log->made()));
        $this->assertSame([[], ['limit']], array_map(static fn (ApiCallRecord $call): array => $call->queryNames, $log->made()));
        $this->assertSame([200, 200], array_map(static fn (ApiCallRecord $call): int => $call->status, $log->made()));
        $started = array_map(static fn (ApiCallRecord $call): ?float => $call->startedMilliseconds, $log->made());
        $this->assertNotContains(null, $started, 'A call sent alone starts when the recorder hands it on, from the request\'s start.');
        $this->assertLessThanOrEqual($started[1], $started[0]);
    }
}
