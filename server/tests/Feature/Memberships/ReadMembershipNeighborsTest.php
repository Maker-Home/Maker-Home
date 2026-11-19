<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Services\Permissions\PermissionFunction;
use App\Support\Memberships\MembershipFilter;
use Tests\Support\Api\HidingPermissionAnswer;

/**
 * readMembershipNeighbors (docs/design.md ADM-1, R526, SEC-10, R129): a membership's place in the list
 * of memberships under the list's own filters and order. The memberships on either side are those beside
 * it on the list's own pages, with equal days in the ordered column; a list kept to one standing answers
 * its neighbors and no place; a membership whose holder the caller may not be given is passed over; and
 * the call is refused as the list is.
 */
final class ReadMembershipNeighborsTest extends MembershipsTestCase
{
    /** What the list's callers hold. */
    private const array LISTS = [Permission::MembersMembershipList, Permission::MembersMembershipView, Permission::MembersPersonView];

    public function test_the_memberships_on_either_side_are_those_beside_it_on_the_lists_own_pages_for_each_order(): void
    {
        $plan = $this->fixture->plan();
        $made = [$this->fixture->inGoodStanding($plan), $this->fixture->lapsed($plan), $this->fixture->inGoodStanding($plan), $this->fixture->inGrace($plan)];
        [, $as] = $this->signedIn(self::LISTS);
        $filter = 'planId='.$plan->public_id;

        foreach (['', 'paidThrough', '-paidThrough', 'startedOn', '-startedOn'] as $sort) {
            $query = $filter.($sort === '' ? '' : '&sort='.$sort);
            $listed = $this->listedIds('/api/v1/memberships?'.$query, $as);
            $this->assertCount(count($made), $listed, $sort);
            foreach ($listed as $place => $id) {
                $placed = $this->callOperation('GET', "/api/v1/memberships/{$id}/neighbors?{$query}", headers: $as)->assertStatus(200);

                $this->assertSame($listed[$place - 1] ?? null, $placed->json('previous.id'), "{$sort}: before the membership at {$place}.");
                $this->assertSame($listed[$place + 1] ?? null, $placed->json('next.id'), "{$sort}: after the membership at {$place}.");
                $this->assertSame([$place + 1, 4, true], [$placed->json('place'), $placed->json('total'), $placed->json('inList')], $sort);
            }
        }
        $newest = $this->callOperation('GET', "/api/v1/memberships/{$made[2]->public_id}/neighbors?{$filter}", headers: $as);
        $this->assertSame($this->holderOf($made[3])->display_name, $newest->json('previous.name'), 'A neighbor is named by its holder.');
    }

    public function test_the_memberships_of_one_standing_answer_their_neighbors_and_no_place(): void
    {
        $plan = $this->fixture->plan();
        $first = $this->fixture->lapsed($plan);
        $between = $this->fixture->inGoodStanding($plan);
        $last = $this->fixture->lapsed($plan);
        [, $as] = $this->signedIn(self::LISTS);
        $query = 'planId='.$plan->public_id.'&standing=lapsed';

        $placed = $this->callOperation('GET', "/api/v1/memberships/{$last->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);
        $outside = $this->callOperation('GET', "/api/v1/memberships/{$between->public_id}/neighbors?{$query}", headers: $as)->assertStatus(200);

        $this->assertSame([null, $first->public_id, true], [$placed->json('previous'), $placed->json('next.id'), $placed->json('inList')], 'The newest first, and the good one between passed over.');
        $this->assertSame([null, null], [$placed->json('place'), $placed->json('total')]);
        $this->assertSame([$last->public_id, $first->public_id, false], [$outside->json('previous.id'), $outside->json('next.id'), $outside->json('inList')]);
    }

    public function test_a_neighbor_whose_holder_the_caller_may_not_be_given_is_passed_over(): void
    {
        $plan = $this->fixture->plan();
        $first = $this->fixture->inGoodStanding($plan);
        $hidden = $this->fixture->inGoodStanding($plan);
        $last = $this->fixture->inGoodStanding($plan);
        $service = $this->app->make(MembershipService::class);
        $filter = new MembershipFilter(planId: $plan->public_id);

        $shown = $service->neighbors($filter, $last, [$this->holderOf($first), $this->holderOf($last)]);
        $every = $service->neighbors($filter, $last);

        $this->assertNull($shown->previous);
        $this->assertSame($first->public_id, $shown->next?->membership->public_id, 'The one whose holder may not be named is passed over.');
        $this->assertSame([1, 2], [$shown->place, $shown->total]);
        $this->assertSame($hidden->public_id, $every->next?->membership->public_id, 'Where every holder may be named, it is beside it.');
    }

    public function test_a_membership_whose_holder_the_caller_may_not_name_is_answered_as_an_id_that_names_nothing(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [, $as] = $this->signedIn(self::LISTS);
        $hiding = new HidingPermissionAnswer($this->app->make(PermissionFunction::class));
        $this->app->instance(PermissionAnswer::class, $hiding);
        $hiding->hide($this->holderOf($membership)->publicId(), VisibilityClass::Name);

        $badInput = $this->callOperation('GET', "/api/v1/memberships/{$membership->public_id}/neighbors?undeclared=1", headers: $as);
        $read = $this->callOperation('GET', "/api/v1/memberships/{$membership->public_id}/neighbors", headers: $as);
        $unknown = $this->callOperation('GET', '/api/v1/memberships/'.$this->unknownId()->value.'/neighbors?undeclared=1', headers: $as);

        $this->assertSame($unknown->assertStatus(404)->getContent(), $badInput->getContent());
        $this->assertSame($unknown->getContent(), $read->getContent());
    }

    public function test_the_call_refuses_what_the_list_refuses(): void
    {
        $membership = $this->fixture->inGoodStanding();
        [$holder, $own] = $this->signedIn(person: $this->holderOf($membership));
        [, $personal] = $this->signedIn([Permission::MembersMembershipList], TokenScope::PersonalToken);
        [, $as] = $this->signedIn(self::LISTS);
        $path = "/api/v1/memberships/{$membership->public_id}/neighbors";

        $this->assertSame($membership->person_id, $holder->id);
        $this->callOperation('GET', $path)->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', $path, headers: $own)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', $path, headers: $personal)->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', $path.'?standing=excellent', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['standing']]]);
        $this->callOperation('GET', $path.'?sort=name', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('GET', $path.'?limit=5', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['limit']]]);
    }

    /**
     * The ids of a list of memberships, every page of two followed.
     *
     * @param  string  $list  The list's address, with its query.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string>
     */
    private function listedIds(string $list, array $as): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', $list.'&limit=2'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            foreach ((array) $page->json('items') as $item) {
                $ids[] = (string) ((array) $item)['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holderOf(Membership $membership): Person
    {
        return $this->stored(Person::class)->whereKey($membership->person_id)->firstOrFail();
    }
}
