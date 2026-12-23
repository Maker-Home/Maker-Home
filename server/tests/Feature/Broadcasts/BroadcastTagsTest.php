<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a broadcast take its tag, and how many its channels would reach now leaves it (API-26, MSG-4, MSG-7).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class BroadcastTagsTest extends BroadcastsTestCase
{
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
}
