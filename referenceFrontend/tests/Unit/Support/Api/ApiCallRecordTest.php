<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Api;

use App\ApiClient\ApiClient;
use App\Services\Api\ApiCallLog;
use App\Services\Api\RecordingApiTransport;
use App\Support\Api\ApiCallRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\ScriptedApi;

/**
 * What the development bar keeps of one call (docs/design.md D236, R571): kept in the session for the
 * next page as plain values and read back as made before the redirect, with anything of another shape
 * left out; each request begins its log again with what was carried to it; and the recorder names the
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
        $recorder = new RecordingApiTransport($api, $log);

        (new ApiClient($recorder))->readHealth();
        $recorder->send('GET', '/api/v1/health', ['limit' => '5'], null, []);

        $this->assertCount(2, $api->calls, 'Every call reached the transport under it.');
        $this->assertSame(['readHealth', ''], array_map(static fn (ApiCallRecord $call): string => $call->operation, $log->made()));
        $this->assertSame([[], ['limit']], array_map(static fn (ApiCallRecord $call): array => $call->queryNames, $log->made()));
        $this->assertSame([200, 200], array_map(static fn (ApiCallRecord $call): int => $call->status, $log->made()));
    }
}
