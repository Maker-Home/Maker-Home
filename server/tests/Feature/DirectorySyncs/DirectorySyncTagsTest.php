<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * Deleting a directory sync takes its tag, and what its runs work out leaves it, with the clock stopped (API-26,
 * SLK-6).
 *
 * The tests marked slow are out of the default run: `mh test phpunit integration --group slow`.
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
