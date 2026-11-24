<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\People\Households;
use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Membership;
use App\Support\ActedBy;
use App\Support\Refusal;

/**
 * Whose suspension a household's membership reads (docs/design.md R207, MEM-6, MEM-10): the person it is
 * answered as, the household's payer now, and never its first holder once they are not that person; by
 * id and in the list filtered by standing alike.
 */
final class HouseholdSuspensionStandingTest extends MembershipsTestCase
{
    public function test_a_households_membership_reads_suspended_from_its_payer_now_and_not_from_a_first_holder_who_left(): void
    {
        $households = $this->app->make(Households::class);
        $suspensions = $this->app->make(Suspensions::class);
        [$admin, $as] = $this->signedIn([Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $left = $this->fixture->family();
        $paying = $this->fixture->family();
        foreach ([$left, $paying] as $family) {
            $this->assertTrue($households->changePayer($family['household'], $family['adult']));
        }
        $this->assertTrue($households->remove($left['household'], $left['payer']));
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($left['payer'], 'For the test.', ActedBy::person($admin)));
        $this->assertNotInstanceOf(Refusal::class, $suspensions->suspend($paying['adult'], 'For the test.', ActedBy::person($admin)));

        $this->assertSame('good', $this->standingOf($left['membership'], $as), 'The first holder who left and is suspended does not suspend the household.');
        $this->assertSame('suspended', $this->standingOf($paying['membership'], $as), 'The payer it is answered as is suspended.');
        $listed = [];
        foreach ([$left, $paying] as $family) {
            $page = $this->callOperation('GET', '/api/v1/memberships?standing=suspended&householdId='.$family['household']->public_id, headers: $as)->assertStatus(200);
            $listed[] = array_column((array) $page->json('items'), 'id');
        }
        $this->assertSame([[], [$paying['membership']->public_id]], $listed, 'The list filters by the same standing.');
    }

    /**
     * A membership's standing as readMembership answers it.
     *
     * @param  Membership  $membership  The membership.
     * @param  array<string, string>  $as  The caller's header.
     */
    private function standingOf(Membership $membership, array $as): string
    {
        return (string) $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $as)->assertStatus(200)->json('standing');
    }
}
