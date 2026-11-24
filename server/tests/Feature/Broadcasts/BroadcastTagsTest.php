<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use App\Models\Broadcasts\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Api\GuardedWrites;

/**
 * The writes of a broadcast take its tag (docs/design.md API-26, MSG-4, MSG-7), the clock stopped: changing it,
 * removing it, ordering its send and canceling that are each refused without the tag, and from a tag another
 * admin's change moved past, with nothing written and no audit entry, and taken from the current one, answering
 * the broadcast with its new tag where it answers it. How many its channels would reach now is worked out at each
 * read, so a new subscriber of its list leaves its tag. Nothing is sent: a send is ordered for tomorrow.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class BroadcastTagsTest extends BroadcastsTestCase
{
    use GuardedWrites;

    public function test_each_write_of_a_broadcast_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);

        $this->assertRefusedWithoutTag($this->writes(), $as);
        $this->assertStaleRefusedAndCurrentTaken($this->writes(), $as);
    }

    public function test_a_new_subscriber_of_its_list_changes_what_it_would_reach_and_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $list = $this->lists->subscribed();
        $read = '/api/v1/broadcasts/'.$this->broadcasts->draft([$list])->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->lists->subscribedTo($list);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotEquals($before->json('recipientCounts'), $after->json('recipientCounts'));
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }

    /**
     * Each guarded write of a broadcast, on a broadcast of its own.
     *
     * @return array<string, array{record: \Closure(): string, write: \Closure(string, array<string, string>): TestResponse<Response>, meanwhile: \Closure(string): void, stored: \Closure(string): mixed}>
     */
    private function writes(): array
    {
        $list = $this->lists->subscribed();
        $draft = fn (): string => '/api/v1/broadcasts/'.$this->broadcasts->draft([$list])->public_id;
        $ordered = fn (): string => '/api/v1/broadcasts/'.$this->broadcasts->ordered($this->broadcasts->draft([$list]), now()->addDay()->toImmutable())->public_id;
        $other = $this->signedIn(self::ADMIN)[1];
        $rename = function (string $read) use ($other): void {
            $this->callOperationFromRead('PATCH', $read, ['name' => 'Renamed '.bin2hex(random_bytes(3))], $other)->assertStatus(200);
        };
        $moved = function (string $read): void {
            $this->broadcasts->ordered((new Broadcast)->newQuery()->where('public_id', basename($read))->sole(), now()->addDays(2)->toImmutable());
        };
        $stored = static fn (string $read): array => (array) DB::table('broadcasts')->where('public_id', basename($read))->first();
        $write = fn (string $method, string $tail, ?array $body = null): \Closure => fn (string $read, array $headers): TestResponse => $this->callOperation($method, $read.$tail, $body, $headers);

        return [
            'changeBroadcast' => ['record' => $draft, 'write' => $write('PATCH', '', ['name' => 'Changed broadcast']), 'meanwhile' => $rename, 'stored' => $stored],
            'removeBroadcast' => ['record' => $draft, 'write' => $write('DELETE', ''), 'meanwhile' => $rename, 'stored' => $stored],
            'sendBroadcast' => ['record' => $draft, 'write' => $write('POST', '/send', ['sendAt' => now()->addDay()->toIso8601String()]), 'meanwhile' => $rename, 'stored' => $stored],
            'cancelBroadcastSend' => ['record' => $ordered, 'write' => $write('POST', '/cancelSend'), 'meanwhile' => $moved, 'stored' => $stored],
        ];
    }
}
