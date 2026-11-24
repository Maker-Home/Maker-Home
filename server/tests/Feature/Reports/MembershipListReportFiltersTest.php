<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;

/**
 * The memberships' report takes the filters and orders of the list of memberships (docs/design.md
 * REP-3, ADM-1, API-5), through the whole API layer: by plan and by household it keeps the holders the
 * list keeps, and in an order it gives them as the list does.
 */
final class MembershipListReportFiltersTest extends ReportsTestCase
{
    /** What lets the caller filter and sort the list of memberships. */
    private const array SEES_THE_LIST = [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_the_memberships_report_keeps_to_the_plan_and_the_household_as_the_list_does(): void
    {
        $single = $this->fixture->inGoodStanding();
        $family = $this->fixture->family();
        $plan = $this->stored(Plan::class)->whereKey($single->plan_id)->sole();
        $household = $this->stored(Household::class)->whereKey($family['membership']->household_id)->sole();
        [, $as] = $this->signedIn(self::SEES_THE_LIST);
        $holders = [$this->holderOf($single), $family['payer']->public_id];

        foreach (['planId' => [$plan->public_id, [$this->holderOf($single)]], 'householdId' => [$household->public_id, [$family['payer']->public_id]]] as $filter => [$value, $kept]) {
            $listed = array_values(array_intersect($this->listed($as, [$filter => $value]), $holders));
            $this->assertSame($kept, $listed, "The list kept to {$filter}.");
            $this->assertSame($listed, array_values(array_intersect($this->reported($as, [$filter => $value]), $holders)), "The report kept to {$filter} as the list is.");
        }
    }

    public function test_a_run_in_an_order_of_the_list_gives_its_holders_in_it(): void
    {
        $first = $this->fixture->inGoodStanding();
        $this->travel(1)->days();
        $second = $this->fixture->inGoodStanding();
        $holders = [$this->holderOf($first), $this->holderOf($second)];
        [, $as] = $this->signedIn(self::SEES_THE_LIST);

        foreach (['startedOn', '-startedOn'] as $sort) {
            $listed = array_values(array_intersect($this->listed($as, ['sort' => $sort]), $holders));
            $this->assertCount(2, $listed);
            $this->assertSame($listed, array_values(array_intersect($this->reported($as, [], $sort), $holders)), "In the order {$sort}, as the list orders it.");
        }
        $this->assertSame(array_reverse(array_values(array_intersect($this->reported($as, [], 'startedOn'), $holders))), array_values(array_intersect($this->reported($as, [], '-startedOn'), $holders)));
    }

    /**
     * The public id of a membership's holder.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): string
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->sole()->public_id;
    }

    /**
     * The holders of the memberships the list gives a caller, every page, in its order.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $query  The list's filters and order.
     * @return list<string>
     */
    private function listed(array $as, array $query): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/memberships?'.http_build_query([...$query, 'limit' => 100, ...($cursor === null ? [] : ['cursor' => $cursor])]), null, $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) $item['person']['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The holders a run of the memberships' report gives a caller, in its order.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  array<string, string>  $parameters  The report's parameters.
     * @param  ?string  $sort  Its order.
     * @return list<string>
     */
    private function reported(array $as, array $parameters, ?string $sort = null): array
    {
        $body = ['parameters' => $parameters === [] ? new \stdClass : $parameters, ...($sort === null ? [] : ['sort' => $sort])];
        $run = $this->callOperation('POST', '/api/v1/reports/membershipList/runs', $body, $as)->assertStatus(202)->assertJsonPath('state', 'done');

        return array_map(strval(...), array_column((array) $run->json('result.rows'), 'personId'));
    }
}
