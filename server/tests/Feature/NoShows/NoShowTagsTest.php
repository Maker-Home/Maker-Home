<?php

declare(strict_types=1);

namespace Tests\Feature\NoShows;

use App\Enums\Catalogue\Permission;
use PHPUnit\Framework\Attributes\Group;

/**
 * The writes of a block from registering, of a no-show's appeal, and of a no-show's excuse and acknowledgment
 * take their record's tag (API-26, EVT-21, EVT-22), the clock stopped: a block's, an appeal's,
 * and the registration's for its excuse and its acknowledgment. Each is refused from a tag another's change
 * moved past, with nothing written and no audit entry, and taken from the current one, answering the record
 * with its new tag. A no-show's step on its person's ladder, worked out from their other no-shows, leaves the
 * registration's tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class NoShowTagsTest extends NoShowAppealsTestCase
{
    /** What the admin who makes each write holds. */
    private const array ADMIN = [
        Permission::EventsRegistrationClearNoShowExcuse, Permission::EventsRegistrationExcuseNoShow, Permission::EventsNoShowAppealDecline, Permission::EventsRegistrationBlockApprove,
        Permission::EventsRegistrationBlockDecline, Permission::EventsRegistrationBlockEnd, Permission::EventsRegistrationBlockView, Permission::EventsNoShowAppealView,
        Permission::EventsRegistrationView, Permission::EventsSessionPurchaseView, Permission::EventsSessionWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView,
    ];

    public function test_a_no_shows_step_is_worked_out_from_its_persons_other_no_shows_and_leaves_the_registrations_tag(): void
    {
        $this->freezeTime();
        [, , $missed] = $this->waitingBlock();
        [, $as] = $this->signedIn(self::ADMIN);
        $read = '/api/v1/registrations/'.$missed[1]->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $this->callOperationFromRead('POST', '/api/v1/registrations/'.$missed[0]->public_id.'/excuseNoShow', ['reason' => 'The class moved.'], $as)->assertStatus(200);

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertSame([2, 1], [$before->json('noShow.step'), $after->json('noShow.step')], 'The no-show before it was excused.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
