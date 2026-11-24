<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\Permission;
use App\Models\Closures\Closure;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Api\GuardedWrites;

/**
 * Lifting a closure takes its tag (docs/design.md API-26, EVT-27), the clock stopped: refused from a tag
 * another's change moved past, with nothing written and no audit entry, and taken from the current one,
 * answering the closure with its new tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class ClosureTagsTest extends ClosuresTestCase
{
    use GuardedWrites;

    public function test_lifting_a_closure_is_refused_from_a_stale_tag_and_taken_from_the_current_one(): void
    {
        $this->freezeTime();
        [, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::EventsClosureView, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);

        $this->assertStaleRefusedAndCurrentTakenAsSent(['liftClosure' => function () use ($as): array {
            $closure = $this->closureOf($this->declareClosure($this->closureBody(), [...$as, 'Idempotency-Key' => 'close-'.$this->unknownId()->value])->assertStatus(201));

            return [
                'method' => 'POST',
                'uri' => '/api/v1/closures/'.$closure->public_id.'/lift',
                'body' => $this->liftBody(),
                'meanwhile' => function () use ($closure): void {
                    DB::transaction(function () use ($closure): void {
                        $stored = $this->stored(Closure::class)->whereKey($closure->id)->firstOrFail();
                        $stored->reason = 'A bigger storm is coming.';
                        $stored->save();
                    });
                },
                'stored' => static fn (): mixed => DB::table('closures')->where('id', $closure->id)->first(),
            ];
        }], $as);
    }
}
