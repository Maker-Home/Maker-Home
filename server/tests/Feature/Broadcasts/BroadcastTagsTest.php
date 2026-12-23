<?php

declare(strict_types=1);

namespace Tests\Feature\Broadcasts;

use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a broadcast take its tag (API-26, MSG-4, MSG-7), the clock stopped: changing it,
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
