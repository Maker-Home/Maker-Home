<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * Deleting a directory sync takes its tag (API-26, SLK-6), the clock stopped: it is refused
 * without the tag, and from a tag a rename at the chat service moved past, with nothing removed and no audit
 * entry, and taken from the current one. When its last run finished, and what stopped it, are worked out by
 * its runs, so a run leaves its tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class DirectorySyncTagsTest extends DirectorySyncsTestCase
{
    public function test_a_run_of_the_channel_leaves_its_tag(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesDirectorySyncView]);
        $channel = $this->synced($this->keeper(), $this->channelId([]), $this->role());
        $read = '/api/v1/directorySyncs/'.$channel->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->syncOnce($channel);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('syncedAt'), $after->json('syncedAt'));
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
