<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Enums\Catalogue\Permission;
use App\Models\DirectorySyncs\DirectorySync;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;
use Tests\Support\FakeActorContext;

/**
 * Deleting a directory sync takes its tag (docs/design.md API-26, SLK-6), the clock stopped: it is refused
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
    use GuardedWrites;

    public function test_deleting_a_channel_is_refused_without_the_tag_and_from_a_stale_one_and_taken_from_the_current_one(): void
    {
        [, $as] = $this->signedIn([Permission::MessagesChatChannelView, Permission::MessagesDirectorySyncCreate, Permission::MessagesDirectorySyncDelete, Permission::MessagesDirectorySyncView]);
        $chat = $this->keeper();
        $role = $this->role();
        $writes = ['removeDirectorySync' => [
            'record' => fn (): string => '/api/v1/directorySyncs/'.$this->synced($chat, $this->channelId([]), $role)->public_id,
            'write' => fn (string $read, array $headers): TestResponse => $this->callOperation('DELETE', $read, headers: $headers),
            'meanwhile' => function (string $read): void {
                $this->actors->actingAs(FakeActorContext::job('directorySyncs.run'), static fn (): mixed => DB::transaction(static fn (): bool => (new DirectorySync)->newQuery()->where('public_id', basename($read))->sole()->update(['channel_name' => 'renamed-'.bin2hex(random_bytes(3))])));
            },
            'stored' => static fn (string $read): array => (array) DB::table('directory_syncs')->where('public_id', basename($read))->first(),
        ]];

        $this->assertRefusedWithoutTag($writes, $as);
        $this->assertStaleRefusedAndCurrentTaken($writes, $as);
    }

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
