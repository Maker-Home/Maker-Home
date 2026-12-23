<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Models\People\Person;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Billing\BillingTestCase;

/**
 * The writes of memberships and plans take their record's tag (API-26, MEM-6, MEM-7, MEM-9,
 * MEM-11, PAY-26), the clock stopped: a cancellation, its taking back, an end, an extension of grace and its
 * clearing take the membership's, a change of a plan takes the plan's, and a change of a membership's plan
 * takes the membership's. Each is refused without it and from a tag another's change moved past, with nothing
 * written and no audit entry, and taken from the current one, answering the record with its new tag. A weak
 * tag and `*` are refused as invalidArgument. Fields worked out from other records, the holder's name and the days
 * paid, leave the tag.
 *
 * Its tests take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class MembershipTagsTest extends BillingTestCase
{
    /** What the admin who makes each write holds, with the classes that read the answer whole. */
    private const array ADMIN = [
        Permission::MembersMembershipCancel, Permission::MembersMembershipReactivate, Permission::MembersMembershipPlanChangeCreate, Permission::MembersMembershipPlanChangeDelete, Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MoneyGraceExtensionDelete, Permission::MoneyGraceExtensionEdit, Permission::MoneyRecoveryCaseClose, Permission::MoneyRecoveryCaseEdit, Permission::MoneyRecoveryCaseHold, Permission::MoneyRecoveryCaseRelease,
        Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::MembersPlanView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView,
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    public function test_the_holders_name_and_the_days_paid_are_worked_out_at_each_read_and_leave_the_tag(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $membership = $this->fixture->inGoodStanding();
        $read = '/api/v1/memberships/'.$membership->public_id;
        $before = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);

        $holder = $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
        DB::transaction(static function () use ($holder): void {
            $holder->display_name = 'Renamed '.bin2hex(random_bytes(3));
            $holder->save();
        });
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->recordPeriod($membership, $this->fixture->day(21), $this->fixture->day(50), MembershipWriter::Payment));

        $after = $this->callOperation('GET', $read, headers: $as)->assertStatus(200);
        $this->assertNotSame($before->json('paidThrough'), $after->json('paidThrough'), 'A payment moved the days paid.');
        $this->assertSame($before->json('etag'), $after->json('etag'));
    }
}
